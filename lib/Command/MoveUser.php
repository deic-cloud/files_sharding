<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Command;

use OCA\FilesSharding\Service\InterServerClient;
use OCA\FilesSharding\Service\LocalUserService;
use OCA\FilesSharding\Service\ShardingService;
use OCA\FilesSharding\Service\UserMoveService;
use OCP\IConfig;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Move a user's home to THIS node. Run on the new home node.
 *
 *  1. copy the user's data folder from the old home node (the user keeps working);
 *  2. block the account (master and old node), copy again (only what changed);
 *  3. export each app's state for the user on the old node (<app>:user-move export),
 *     scan the files here and import it (<app>:user-move import);
 *  4. make this node the user's home on the master and unblock the account;
 *  5. the old node drops what would compete (<app>:user-move release): links,
 *     websites, ... The files stay there until files_sharding:user:purge.
 *
 * --copy-only stops after step 1 (a first copy of a large account ahead of time).
 * Running it again repeats what is needed: copies are incremental, imports replace.
 */
class MoveUser extends Command {
	private const BATCH_FILES = 1000;
	private const BATCH_BYTES = 512 * 1024 * 1024;

	public function __construct(
		private ShardingService   $sharding,
		private InterServerClient $client,
		private UserMoveService   $move,
		private LocalUserService  $localUsers,
		private IUserManager      $userManager,
		private IConfig           $config,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('files_sharding:user:move')
			->setDescription('Move a user\'s home (files and app state) to this node; run on the new home node')
			->addArgument('user', InputArgument::REQUIRED, 'User ID')
			->addOption('copy-only', null, InputOption::VALUE_NONE, 'Only copy the files (the user keeps working); run again without it to finish')
			->addOption('from', null, InputOption::VALUE_REQUIRED, 'Old home server ID (default: the user\'s home according to the master)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		@set_time_limit(0);
		ini_set('memory_limit', '-1');
		$uid = (string)$input->getArgument('user');
		try {
			$this->move->userDir($uid);
		} catch (\InvalidArgumentException $e) {
			$output->writeln('<error>Invalid user ID.</error>');
			return 1;
		}

		$servers = $this->servers();
		$self = null;
		foreach ($servers as $s) {
			if ($this->sharding->isThisNode($s['url'])) {
				$self = $s;
			}
		}
		if ($self === null) {
			$output->writeln('<error>This node is not in the master\'s server list (files_sharding:server:list on the master).</error>');
			return 1;
		}
		$home = $this->masterHome($uid);
		if ($home === null) {
			$output->writeln("<error>The master does not know {$uid}, or could not be reached.</error>");
			return 1;
		}
		$fromId = $input->getOption('from') !== null ? (int)$input->getOption('from') : (int)($home['server_id'] ?? 0);
		if ($fromId === 0) {
			$output->writeln("<error>{$uid} has no home node on the master; give --from.</error>");
			return 1;
		}
		if ($fromId === $self['id']) {
			$output->writeln("<error>{$uid}'s home is already this node (server {$fromId}). To repeat a move, give --from with the old server.</error>");
			return 1;
		}
		$old = $servers[$fromId] ?? null;
		if ($old === null) {
			$output->writeln("<error>No server {$fromId}.</error>");
			return 1;
		}
		$oldUrl = $old['internal_url'] ?: $old['url'];
		$output->writeln("Moving {$uid}: server {$old['id']} ({$old['url']}) -> server {$self['id']} ({$self['url']}, this node)");

		// The account here first: Nextcloud refuses to create one whose data folder exists.
		$this->ensureAccount($uid, $home);

		// 1. First copy, while the user works.
		$output->writeln('Copying files ...');
		if (!$this->sync($oldUrl, $uid, $output, false)) {
			return 1;
		}
		if ($input->getOption('copy-only')) {
			$output->writeln('Copy done. Run the command again without --copy-only to finish the move.');
			return 0;
		}

		// 2. Block the account; copy what changed meanwhile.
		$wasEnabled = $this->config->getUserValue($uid, 'files_sharding', 'move_was_enabled', '');
		if ($wasEnabled === '') {
			// A repeated run finds the account already blocked: the first run recorded the state.
			$wasEnabled = !empty($home['enabled']) ? '1' : '0';
			$this->config->setUserValue($uid, 'files_sharding', 'move_was_enabled', $wasEnabled);
		}
		$output->writeln('Blocking the account during the move ...');
		if (!$this->setMasterHome($uid, ['enabled' => 'false'])) {
			$output->writeln('<error>Could not block the account on the master.</error>');
			return 1;
		}
		if (!$this->sharding->sameNode($old['url'], $this->sharding->masterUrl())) {
			$this->client->postDirect($oldUrl, 'internal/users/' . rawurlencode($uid) . '/update', ['feature' => 'enabled', 'value' => 'false']);
		}
		$output->writeln('Copying what changed ...');
		if (!$this->sync($oldUrl, $uid, $output, true)) {
			$output->writeln('<error>The account stays blocked. Fix the problem and run the command again.</error>');
			return 1;
		}

		// 3. App state.
		$output->writeln('Exporting the user\'s app data on the old node ...');
		$export = $this->client->postDirect($oldUrl, 'internal/move/' . rawurlencode($uid) . '/export', [], 'files_sharding', 3600);
		if (!is_array($export) || !is_array($export['apps'] ?? null)) {
			$output->writeln('<error>The export on the old node failed (see its nextcloud.log). The account stays blocked.</error>');
			return 1;
		}
		$local = $this->move->moveCommands();
		$failed = false;
		foreach ($export['apps'] as $app => $r) {
			if ((int)($r['code'] ?? 1) !== 0) {
				$output->writeln("<error>{$app}: export failed: " . ($r['output'] ?? '') . '</error>');
				$failed = true;
			} elseif (!isset($local[$app])) {
				$output->writeln("<error>{$app}: not enabled on this node; its data would be lost.</error>");
				$failed = true;
			}
		}
		if ($failed) {
			$output->writeln('<error>Nothing imported. The account stays blocked.</error>');
			return 1;
		}

		$output->writeln('Scanning the files here ...');
		$this->scan($uid, $output);

		foreach ($export['apps'] as $app => $r) {
			$file = tempnam(sys_get_temp_dir(), 'fsmovei');
			file_put_contents($file, json_encode($r['data'] ?? new \stdClass()));
			[$code, $msg] = $this->move->runMove($app, 'import', $uid, $file);
			@unlink($file);
			$output->writeln("  {$app}: " . ($msg !== '' ? $msg : ($code === 0 ? 'imported' : 'failed')));
			if ($code !== 0) {
				$output->writeln('<error>Import failed. The account stays blocked; fix it and run the command again.</error>');
				return 1;
			}
		}

		// 4. Switch the home and unblock.
		$enabled = $wasEnabled === '1' ? 'true' : 'false';
		if (!$this->setMasterHome($uid, ['server_id' => $self['id'], 'enabled' => $enabled])) {
			$output->writeln('<error>Could not set the new home on the master. The account stays blocked; run the command again.</error>');
			return 1;
		}
		// Directly: a preference imported above may have changed the state behind the User object's back.
		$this->config->setUserValue($uid, 'core', 'enabled', $wasEnabled === '1' ? 'true' : 'false');
		$this->config->deleteUserValue($uid, 'files_sharding', 'move_was_enabled');
		$output->writeln("Home of {$uid} is now server {$self['id']}" . ($wasEnabled === '1' ? ', account unblocked.' : ' (the account was blocked before the move and stays so).'));

		// 5. The old node lets go.
		$rel = $this->client->postDirect($oldUrl, 'internal/move/' . rawurlencode($uid) . '/release', [], 'files_sharding', 600);
		if (!is_array($rel) || !is_array($rel['apps'] ?? null)) {
			$output->writeln('<comment>The old node did not confirm the release; run there: occ files_sharding:user:purge ' . $uid . ' (it releases too).</comment>');
		} else {
			foreach ($rel['apps'] as $app => $r) {
				if ((int)($r['code'] ?? 1) !== 0) {
					$output->writeln("<comment>{$app}: release on the old node failed: " . ($r['output'] ?? '') . '</comment>');
				}
			}
		}
		$output->writeln("Done. The files are still on server {$old['id']}; when the user has checked, remove them there with: occ files_sharding:user:purge {$uid}");
		return 0;
	}

	/** Create the local account (name, e-mail and quota as on the master); a data folder left by an earlier run is kept. */
	private function ensureAccount(string $uid, array $home): void {
		$dir = $this->move->userDir($uid);
		$aside = null;
		$user = $this->userManager->get($uid);
		if (($user === null || $user->getUID() !== $uid) && is_dir($dir)) {
			$aside = $dir . '.move-' . getmypid();
			rename($dir, $aside);
		}
		try {
			$this->localUsers->ensure($uid, (string)($home['display_name'] ?? ''), (string)($home['email'] ?? ''), (string)($home['quota'] ?? ''));
		} finally {
			if ($aside !== null) {
				if (is_dir($dir)) {
					$this->move->remove($dir);
				}
				rename($aside, $dir);
			}
		}
	}

	/**
	 * The cluster's servers, id => [id, url, internal_url]. The registry lives on the
	 * master (silos have none), so a silo asks it.
	 */
	private function servers(): array {
		$out = [];
		if ($this->sharding->isMaster()) {
			foreach ($this->sharding->getAllServers() as $s) {
				$out[$s->getId()] = ['id' => $s->getId(), 'url' => $s->getUrl(), 'internal_url' => $this->sharding->apiUrlForServer($s)];
			}
			return $out;
		}
		$r = $this->client->getDirect($this->sharding->masterInternalUrl(), 'internal/servers');
		foreach ((array)($r['servers'] ?? []) as $s) {
			$out[(int)$s['id']] = ['id' => (int)$s['id'], 'url' => (string)$s['url'], 'internal_url' => (string)($s['internal_url'] ?? '')];
		}
		return $out;
	}

	private function masterHome(string $uid): ?array {
		if ($this->sharding->isMaster()) {
			$user = $this->userManager->get($uid);
			if ($user === null || $user->getUID() !== $uid) {
				return null;
			}
			$s = $this->sharding->getUserServer($uid);
			return ['server_id' => $s?->getId(), 'enabled' => $user->isEnabled(), 'display_name' => $user->getDisplayName(),
				'email' => (string)$user->getEMailAddress(), 'quota' => $user->getQuota()];
		}
		return $this->client->getDirect($this->sharding->masterInternalUrl(), 'internal/move/' . rawurlencode($uid) . '/home');
	}

	private function setMasterHome(string $uid, array $fields): bool {
		if ($this->sharding->isMaster()) {
			if (isset($fields['server_id']) && !$this->sharding->setUserServer($uid, (int)$fields['server_id'])) {
				return false;
			}
			if (isset($fields['enabled'])) {
				$this->userManager->get($uid)?->setEnabled($fields['enabled'] === 'true');
			}
			return true;
		}
		$r = $this->client->postDirect($this->sharding->masterInternalUrl(), 'internal/move/' . rawurlencode($uid) . '/home', $fields);
		return is_array($r) && !empty($r['success']);
	}

	/**
	 * Make the user's data folder here equal to the old node's: fetch new and changed
	 * files (same size and modification time = unchanged), remove what is gone there.
	 * $final: the account is blocked, so any difference left is an error.
	 */
	private function sync(string $oldUrl, string $uid, OutputInterface $output, bool $final): bool {
		$base = $this->move->userDir($uid);
		if (!is_dir($base)) {
			mkdir($base, 0770, true);
		}
		$stats = ['files' => 0, 'bytes' => 0, 'removed' => 0, 'mismatch' => 0];
		$queue = [''];
		$fetch = [];
		$fetchBytes = 0;
		while ($queue !== []) {
			$batch = array_splice($queue, 0, 200);
			$r = $this->client->postDirect($oldUrl, 'internal/move/' . rawurlencode($uid) . '/list',
				['dirs' => array_map('rawurlencode', $batch)], 'files_sharding', 600);
			if (!is_array($r) || !array_key_exists('dirs', $r)) {
				$output->writeln('<error>Could not list the files on the old node (see its nextcloud.log).</error>');
				return false;
			}
			foreach ($batch as $rel) {
				$remote = $r['dirs'][rawurlencode($rel)] ?? null;
				$local = $this->move->listDir($uid, $rel) ?? [];
				$dir = $base . ($rel === '' ? '' : '/' . $rel);
				if ($remote === null) {
					if ($rel !== '') {
						$this->move->remove($dir);
					}
					continue;
				}
				$seen = [];
				foreach ($remote as [$en, $type, $size, $mtime]) {
					$name = rawurldecode((string)$en);
					$seen[$name] = true;
					$child = $rel === '' ? $name : $rel . '/' . $name;
					$l = $local[$name] ?? null;
					if ($l !== null && $l[0] !== $type) {
						$this->move->remove($base . '/' . $child);
						$l = null;
					}
					if ($type === 'd') {
						if ($l === null) {
							@mkdir($base . '/' . $child, 0770, true);
						}
						$queue[] = $child;
					} elseif ($l === null || $l[1] !== (int)$size || $l[2] !== (int)$mtime) {
						$fetch[$child] = (int)$size;
						$fetchBytes += (int)$size;
						if (count($fetch) >= self::BATCH_FILES || $fetchBytes >= self::BATCH_BYTES) {
							if (!$this->fetch($oldUrl, $uid, $fetch, $stats, $output)) {
								return false;
							}
							$fetch = [];
							$fetchBytes = 0;
						}
					}
				}
				foreach (array_keys($local) as $name) {
					if (!isset($seen[(string)$name])) {
						$this->move->remove($dir . '/' . $name);
						$stats['removed']++;
					}
				}
			}
		}
		if ($fetch !== [] && !$this->fetch($oldUrl, $uid, $fetch, $stats, $output)) {
			return false;
		}
		$output->writeln(sprintf('  %d files copied (%s), %d removed%s', $stats['files'], $this->human($stats['bytes']),
			$stats['removed'], $stats['mismatch'] > 0 ? ", {$stats['mismatch']} changed while being copied" : ''));
		if ($final && $stats['mismatch'] > 0) {
			$output->writeln('<error>Files changed on the old node although the account is blocked.</error>');
			return false;
		}
		return true;
	}

	/** @param array<string,int> $files relative path => expected size */
	private function fetch(string $oldUrl, string $uid, array $files, array &$stats, OutputInterface $output): bool {
		$err = null;
		$stream = $this->client->postStream($oldUrl, 'internal/move/' . rawurlencode($uid) . '/fetch',
			['paths' => implode("\n", array_map('rawurlencode', array_keys($files)))], $err);
		if ($stream === null) {
			$output->writeln("<error>Fetching files from the old node failed: {$err}</error>");
			return false;
		}
		$tarErr = $this->move->extractTar($uid, $stream);
		@fclose($stream);
		if ($tarErr !== '') {
			$output->writeln("<error>Unpacking failed: {$tarErr}</error>");
			return false;
		}
		$base = $this->move->userDir($uid);
		foreach ($files as $rel => $size) {
			clearstatcache(true, $base . '/' . $rel);
			$st = @stat($base . '/' . $rel);
			if ($st === false || (int)$st['size'] !== $size) {
				$stats['mismatch']++;
			} else {
				$stats['files']++;
				$stats['bytes'] += $size;
			}
		}
		return true;
	}

	private function scan(string $uid, OutputInterface $output): void {
		$app = $this->getApplication();
		if ($app === null) {
			// Run outside occ: scan through the public API.
			\OCP\Server::get(\OCP\Files\IRootFolder::class)->getUserFolder($uid);
			return;
		}
		$app->find('files:scan')->run(new ArrayInput(['user_id' => [$uid]]), new NullOutput());
	}

	private function human(int $b): string {
		foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $u) {
			if ($b < 1024 || $u === 'TB') {
				return round($b, 1) . ' ' . $u;
			}
			$b /= 1024;
		}
		return (string)$b;
	}
}
