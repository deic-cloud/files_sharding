<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Listener;

use OCA\DAV\Events\SabrePluginAddEvent;
use OCA\FilesSharding\DAV\FolderFilterPlugin;
use OCA\FilesSharding\DAV\HomeRedirectPlugin;
use OCA\FilesSharding\Service\ShardingService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/** @implements IEventListener<SabrePluginAddEvent> */
class SabrePluginListener implements IEventListener {
	public function __construct(
		private ShardingService $shardingService,
		private IRequest        $request,
		private IUserSession    $userSession,
		private IUserManager    $userManager,
		private LoggerInterface $logger,
		private \OCA\FilesSharding\Service\AccountPolicy $accountPolicy,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof SabrePluginAddEvent)) {
			return;
		}
		$event->getServer()->addPlugin(
			new \OCA\FilesSharding\DAV\RestrictedAccountPlugin($this->accountPolicy, $this->request, $this->userSession, $this->logger)
		);
		// Received shares off the default WebDAV surface for external clients
		// (same gate as the grant concealment; see Application::concealSharesFromDavClients).
		try {
			if (interface_exists(\OCA\Files_Sharing\ISharedMountPoint::class)
				&& \OCP\Server::get(ConcealGrantsWrapperListener::class)->applies()) {
				$event->getServer()->addPlugin(new \OCA\FilesSharding\DAV\ConcealSharesPlugin($this->logger));
			}
		} catch (\Throwable $e) {
			$this->logger->warning('files_sharding: conceal gate failed: ' . $e->getMessage());
		}
		$event->getServer()->addPlugin(
			new FolderFilterPlugin($this->shardingService, $this->request, $this->userSession, $this->logger)
		);
		// Master: a silo user's WebDAV client is sent to their home silo.
		$event->getServer()->addPlugin(
			new HomeRedirectPlugin($this->shardingService, $this->userManager, $this->request, $this->logger)
		);
	}
}
