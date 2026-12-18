<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Command;

use OCA\FilesSharding\Service\AccessRequestService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** List, approve or decline access requests of new accounts outside the open domains (master). */
class AccessRequests extends Command {
	public function __construct(private AccessRequestService $access) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('files_sharding:access-requests')
			->setDescription('List access requests of new accounts outside the open domains, or approve/decline one (master)')
			->addOption('approve', null, InputOption::VALUE_REQUIRED, 'Enable this account and tell the person')
			->addOption('decline', null, InputOption::VALUE_REQUIRED, 'Keep this account disabled and tell the person');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		foreach (['approve', 'decline'] as $d) {
			$uid = (string)($input->getOption($d) ?? '');
			if ($uid !== '') {
				$ok = $this->access->$d($uid);
				$output->writeln($ok ? "{$d}d: {$uid}" : "No access request for {$uid}");
				return $ok ? 0 : 1;
			}
		}
		if (!$this->access->isEnabled()) {
			$output->writeln('Gate off (files_sharding.open_signup_suffixes not set, or not the master).');
		}
		foreach ($this->access->listRequests() as $r) {
			$output->writeln(sprintf('%s  %s <%s>  %s%s', $r['uid'], $r['name'], $r['email'], $r['state'],
				$r['submitted'] ? ' ' . date('Y-m-d H:i', $r['submitted']) : ' (no request sent yet)'));
			if ($r['reason'] !== '') {
				$output->writeln('    why: ' . str_replace("\n", "\n         ", $r['reason']));
				$output->writeln('    collaborator/project: ' . $r['contact']);
			}
		}
		return 0;
	}
}
