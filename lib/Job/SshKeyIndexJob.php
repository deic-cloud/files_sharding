<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Job;

use OCA\FilesSharding\Service\CertificateService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Hourly: rebuild this node's SSH key index, so that a certificate that has expired drops out -
 * SSH access to one's files (rsync, scp, sftp) lasts only as long as the certificate. Certificate
 * generation, deletion and the SSH setting update the index at once; this catches expiry.
 */
class SshKeyIndexJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private CertificateService $certificates,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run(mixed $argument): void {
		try {
			$this->certificates->rebuildSshKeyIndex();
		} catch (\Throwable $e) {
			$this->logger->warning('files_sharding: SSH key index rebuild failed: ' . $e->getMessage(), ['app' => 'files_sharding']);
		}
	}
}
