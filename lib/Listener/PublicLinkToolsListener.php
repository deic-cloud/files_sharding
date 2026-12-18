<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Listener;

use OCA\FilesSharding\Service\ShardingService;
use OCA\Files_Sharing\Event\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\Constants;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Folder;
use OCP\IConfig;
use OCP\Util;

/**
 * Public link pages: addresses for scripts (curl) next to the stock download
 * controls - js/public-link-tools.js. The addresses use the service's public
 * name (files_picocms.public_master_url, else the master's URL): they work
 * whichever server holds the files (the master redirects).
 *
 * @template-implements IEventListener<BeforeTemplateRenderedEvent>
 */
class PublicLinkToolsListener implements IEventListener {
	public function __construct(
		private IInitialState $initialState,
		private IConfig $config,
		private ShardingService $sharding,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof BeforeTemplateRenderedEvent) {
			return;
		}
		try {
			$share = $event->getShare();
			$download = (bool)($share->getPermissions() & Constants::PERMISSION_READ)
				&& $share->getAttributes()?->getAttribute('permissions', 'download') !== false
				&& !$share->getHideDownload();
			$node = $share->getNode();
			$isFolder = $node instanceof Folder;
		} catch (\Throwable) {
			return;
		}
		if (!$download) {
			return;
		}
		$base = rtrim((string)$this->config->getSystemValue('files_picocms.public_master_url', ''), '/');
		if ($base === '') {
			$base = rtrim($this->sharding->masterUrl(), '/');
		}
		$this->initialState->provideInitialState('public_link_tools', [
			'base' => $base,
			'token' => $share->getToken(),
			'password' => (string)$share->getPassword() !== '',
			'folder' => $isFolder,
			'name' => $node->getName(),
		]);
		Util::addStyle('files_sharding', 'public-link-tools');
		// init script: the list header must be registered before the files app mounts its list
		Util::addInitScript('files_sharding', 'public-link-tools');
	}
}
