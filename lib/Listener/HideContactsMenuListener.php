<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Listener;

use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IConfig;
use OCP\Util;

/**
 * CONFIG-GATED: hide the header's contacts menu (the user-directory dropdown).
 *
 * The contacts menu lists every account of the instance - in a cluster also the
 * federation duplicates of users on other nodes - to every user. On a research
 * data service without chat or social features it serves no purpose. Sharing is
 * unaffected (the share dialog has its own recipient search).
 *
 * With `files_sharding_hide_contactsmenu` true, logged-in pages get a stylesheet
 * hiding it - no core change. Unset (default), nothing changes.
 *
 * @implements IEventListener<BeforeTemplateRenderedEvent>
 */
class HideContactsMenuListener implements IEventListener {
	public function __construct(
		private IConfig $config,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof BeforeTemplateRenderedEvent) || !$event->isLoggedIn()) {
			return;
		}
		if (!$this->config->getSystemValueBool('files_sharding_hide_contactsmenu', false)) {
			return;
		}
		Util::addStyle('files_sharding', 'hide-contactsmenu');
	}
}
