<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Command;

use OCA\FilesSharding\Service\ExternalStoragePurger;
use OCA\FilesSharding\Service\InterServerClient;
use OCA\FilesSharding\Service\ShardingService;
use OCA\FilesSharding\Service\UserMoveService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * After files_sharding:user:move: remove a moved user's files and file records from
 * this, the OLD node. Refuses while the master still has this node as the user's
 * home. The account record stays (every node keeps one for every user).
 *
 * Also the user's sharing state here, which the move does not carry over and which
 * would otherwise stay live on the old node: shares the user made that are still
 * here (those the move could not take along, e.g. re-shares of a received share -
 * including public links), the user's received-share mirrors with their storages,
 * and their remaining mount-cache rows. Shares OTHER users made to this user are
 * left alone (they belong to their owners).
 */
class PurgeMovedUser extends Command {
	public function __construct(
		private ShardingService   $sharding,
		private InterServerClient $client,
		private UserMoveService   $move,
		private IDBConnection     $db,
		private ExternalStoragePurger $storagePurger,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('files_sharding:user:purge')
			->setDescription('Remove a moved user\'s files from this node (the old home), after files_sharding:user:move')
			->addArgument('user', InputArgument::REQUIRED, 'User ID')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would be removed');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$uid = (string)$input->getArgument('user');
		$dir = $this->move->userDir($uid);

		// Only when the user's home is elsewhere (the master holds the user -> server map).
		if ($this->sharding->isMaster()) {
			$s = $this->sharding->getUserServer($uid);
			$homeUrl = $s?->getUrl();
		} else {
			$h = $this->client->getDirect($this->sharding->masterInternalUrl(), 'internal/move/' . rawurlencode($uid) . '/home');
			if (!is_array($h)) {
				$output->writeln('<error>Could not ask the master for the user\'s home.</error>');
				return 1;
			}
			$homeUrl = $h['url'] ?? null;
		}
		if (!is_string($homeUrl) || $homeUrl === '' || $this->sharding->isThisNode($homeUrl)) {
			$output->writeln("<error>{$uid}'s home is " . (!is_string($homeUrl) || $homeUrl === '' ? 'unknown' : 'this node') . ' - nothing removed.</error>');
			return 1;
		}

		$du = is_dir($dir) ? trim((string)shell_exec('du -sh ' . escapeshellarg($dir) . ' 2>/dev/null | cut -f1')) : '0';
		$output->writeln("{$uid}'s home is {$homeUrl}. Here: {$dir} ({$du}).");
		[$shareIds, $links] = $this->ownShares($uid);
		$mirrors = $this->mirrors($uid);
		$output->writeln('Sharing state here: ' . count($shareIds) . ' share(s) made by the user (' . $links . ' public link(s)), '
			. count($mirrors) . ' received-share mirror(s), ' . $this->count('mounts', 'user_id', $uid) . ' mount row(s).');
		if ($input->getOption('dry-run')) {
			$output->writeln('Dry run - nothing removed.');
			return 0;
		}

		// The apps' release (repeated: harmless if the move already did it).
		foreach ($this->move->releaseAll($uid) as $app => $r) {
			if ($r['code'] !== 0) {
				$output->writeln("<comment>{$app}: {$r['output']}</comment>");
			}
		}

		// Records tied to the user's files here, then the files and their cache.
		$qb = $this->db->getQueryBuilder();
		$qb->select('numeric_id')->from('storages')->where($qb->expr()->eq('id', $qb->createNamedParameter('home::' . $uid)));
		$storage = $qb->executeQuery()->fetchOne();
		if ($storage !== false) {
			$ids = [];
			$qb = $this->db->getQueryBuilder();
			$qb->select('fileid')->from('filecache')->where($qb->expr()->eq('storage', $qb->createNamedParameter((int)$storage, IQueryBuilder::PARAM_INT)));
			$r = $qb->executeQuery();
			while (($id = $r->fetchOne()) !== false) {
				$ids[] = (int)$id;
			}
			$r->closeCursor();
			foreach (array_chunk($ids, 500) as $chunk) {
				$s = array_map('strval', $chunk);
				$this->del('systemtag_object_mapping', 'objectid', $s, ['objecttype' => 'files']);
				$this->del('comments', 'object_id', $s, ['object_type' => 'files']);
				$this->del('vcategory_to_object', 'objid', $s, ['type' => 'files']);
				$this->del('files_versions', 'file_id', $chunk);
				$this->del('filecache_extended', 'fileid', $chunk);
				$this->del('files_metadata', 'file_id', $chunk);
			}
		}
		$this->del('files_trash', 'user', [$uid]);
		$this->del('activity', 'affecteduser', [$uid]);
		$this->del('vcategory', 'uid', [$uid]);

		$this->move->remove($dir);
		if ($storage !== false) {
			$this->del('filecache', 'storage', [(int)$storage]);
			$this->del('mounts', 'storage_id', [(int)$storage]);
			$this->del('storages', 'numeric_id', [(int)$storage]);
		}

		// Sharing state (see the class comment). Group-share children go with their parent.
		if ($shareIds !== []) {
			foreach (array_chunk($shareIds, 500) as $chunk) {
				$this->del('share', 'parent', $chunk);
				$this->del('share', 'id', $chunk);
			}
		}
		if ($mirrors !== []) {
			$this->del('share_external', 'id', array_map(static fn ($m) => (int)$m['id'], $mirrors));
			$this->storagePurger->purge(array_map(static fn ($m) => ['token' => (string)$m['share_token'], 'remote' => (string)$m['remote']], $mirrors));
		}
		$this->del('mounts', 'user_id', [$uid]);

		$output->writeln("Removed {$uid}'s files, file records and sharing state here.");
		return 0;
	}

	/** @return array{0: int[], 1: int} ids of shares the user made here (not group-share children), number of public links */
	private function ownShares(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'share_type')->from('share')
			->where($qb->expr()->orX(
				$qb->expr()->eq('uid_owner', $qb->createNamedParameter($uid)),
				$qb->expr()->eq('uid_initiator', $qb->createNamedParameter($uid))))
			->andWhere($qb->expr()->neq('share_type', $qb->createNamedParameter(2, IQueryBuilder::PARAM_INT)));
		$ids = [];
		$links = 0;
		$r = $qb->executeQuery();
		while (($row = $r->fetch()) !== false) {
			$ids[] = (int)$row['id'];
			if (in_array((int)$row['share_type'], [3, 4], true)) {
				$links++;
			}
		}
		$r->closeCursor();
		return [$ids, $links];
	}

	/** @return array<array{id: int, share_token: string, remote: string}> the user's received-share mirrors here */
	private function mirrors(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'share_token', 'remote')->from('share_external')
			->where($qb->expr()->eq('user', $qb->createNamedParameter($uid)));
		$r = $qb->executeQuery();
		$rows = $r->fetchAll();
		$r->closeCursor();
		return $rows;
	}

	private function count(string $table, string $col, string $value): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($table)->where($qb->expr()->eq($col, $qb->createNamedParameter($value)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	private function del(string $table, string $col, array $values, array $where = []): void {
		if ($values === [] || !$this->db->tableExists($table)) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table)->where($qb->expr()->in($col, $qb->createNamedParameter($values,
			is_int($values[0]) ? IQueryBuilder::PARAM_INT_ARRAY : IQueryBuilder::PARAM_STR_ARRAY)));
		foreach ($where as $c => $v) {
			$qb->andWhere($qb->expr()->eq($c, $qb->createNamedParameter($v)));
		}
		$qb->executeStatement();
	}
}
