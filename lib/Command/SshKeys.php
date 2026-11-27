<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Command;

use OCA\FilesSharding\Service\CertificateService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Rebuild the index of users' SSH keys (<datadirectory>/.files_sharding_ssh_keys) from the
 * certificates on this node. The SSH login for rsync/scp/sftp to one's files looks users up
 * in it by the key they present. Certificate generation and deletion keep it current; this
 * builds it once, or repairs it.
 */
class SshKeys extends Command {
	public function __construct(private CertificateService $certificates) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('files_sharding:ssh-keys')
			->setDescription('Rebuild the index of users\' SSH keys (from their certificates) used by the SSH login');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$n = $this->certificates->rebuildSshKeyIndex();
		$output->writeln("{$n} key(s) in " . $this->certificates->sshKeyIndexPath());
		return 0;
	}
}
