<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Command;

use OCA\FilesSharding\Service\ShardingService;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Migration from the old service: its "data folders" (folders hidden from sync
 * clients, optionally limited to some addresses) become folder rules here, with
 * "Hide from sync clients" set. Run on every node: each node takes the users whose
 * home it is, as the rules are read where the user's WebDAV is served.
 *
 * Folders at any depth. A folder that already has a rule is left alone, so the
 * command can be run again.
 */
class MigrateFolders extends Command {
	public function __construct(
		private ShardingService $shardingService,
		private IUserManager $userManager,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('files_sharding:migrate:folders')
			->setDescription('Create folder rules (hidden from sync clients) from the old service\'s data folders')
			->addArgument('file', InputArgument::REQUIRED, 'folders.json from the export')
			->addOption('only', null, InputOption::VALUE_REQUIRED, 'Comma-separated uids: only their folders')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report what would be done, create nothing');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$list = json_decode((string)file_get_contents((string)$input->getArgument('file')), true);
		if (!is_array($list)) {
			$output->writeln('<error>Cannot read the list.</error>');
			return 1;
		}
		$only = $input->getOption('only') ? array_flip(explode(',', (string)$input->getOption('only'))) : null;
		$dry = (bool)$input->getOption('dry-run');

		$count = ['created' => 0, 'there' => 0, 'skipped' => 0];
		foreach ($list as $entry) {
			$uid = (string)($entry['uid'] ?? '');
			if (!$this->shardingService->isThisNode((string)($entry['home'] ?? ''))
				|| ($only !== null && !isset($only[$uid]))) {
				continue;
			}
			$folder = '/' . trim((string)($entry['folder'] ?? ''), '/');
			$onlyFrom = trim((string)($entry['only_from'] ?? ''));
			$skip = function (string $why) use ($output, &$count, $uid, $folder): void {
				$output->writeln("skipped\t{$uid}\t{$folder}\t{$why}");
				$count['skipped']++;
			};

			if ($folder === '/') {
				$skip('empty folder name');
				continue;
			}
			$user = $this->userManager->get($uid);
			if ($user === null || $user->getUID() !== $uid) {
				$skip('no account here');
				continue;
			}
			$exists = false;
			foreach ($this->shardingService->getFolders($uid) as $rule) {
				if (rtrim($rule->getFolder(), '/') === $folder) {
					$exists = true;
					break;
				}
			}
			if ($exists) {
				$count['there']++;
				continue;
			}
			if (!$dry) {
				$this->shardingService->addFolder($uid, $folder, $onlyFrom, true);
			}
			$output->writeln(($dry ? 'would create' : 'created') . "\t{$uid}\t{$folder}" . ($onlyFrom !== '' ? "\tonly from {$onlyFrom}" : ''));
			$count['created']++;
		}
		$output->writeln(sprintf('%s%d %s, %d already there, %d skipped',
			$dry ? '(dry run) ' : '', $count['created'], $dry ? 'to create' : 'created', $count['there'], $count['skipped']));
		return 0;
	}
}
