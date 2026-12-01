<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Listener;

use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\FilesSharding\Service\ShareSyncService;
use OCA\FilesSharding\Service\ShardingService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\User\Events\UserLoggedInEvent;
use OCP\User\Events\UserLoggedInWithCookieEvent;
use Psr\Log\LoggerInterface;

/**
 * Runs on silos to mirror any federated shares delivered to the master
 * (alice@master-host) into the local oc_share_external, so a silo user sees them
 * without visiting the master. Fires on TWO occasions:
 *   - at an interactive login (UserLoggedIn*) — the initial catch-up. Nextcloud
 *     fires these events on EVERY request a client authenticates with a password
 *     or app token (WebDAV, OCS); those are skipped - one master call per
 *     WebDAV request otherwise. Clients get new shares from the master's push;
 *   - on every Files page load (LoadAdditionalScriptsEvent) — so a plain reload
 *     ALWAYS reflects the user's current shares.
 *
 * The master already PUSHES to the silo the instant an OCM share lands
 * (OcmShareReceivedMiddleware), but that races a user who reloads in the ~1s
 * before the push completes — making "does it show?" non-deterministic. Syncing
 * on Files load closes that race: a reload is a guaranteed refresh, whether or
 * not the push has arrived yet.
 *
 * Also makes silo migrations transparent: after a move, the next load pulls all
 * the user's shares.
 *
 * At most once per request and user: the login request and the Files page each fire
 * more than one of these events, and every sync is a call to the master.
 *
 * @implements IEventListener<UserLoggedInEvent|UserLoggedInWithCookieEvent|LoadAdditionalScriptsEvent>
 */
class SyncExternalSharesListener implements IEventListener {
	/** @var array<string, true> users already synced in this request */
	private static array $synced = [];

	public function __construct(
		private ShardingService  $shardingService,
		private ShareSyncService $syncService,
		private IUserSession     $userSession,
		private IRequest         $request,
		private LoggerInterface  $logger,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserLoggedInEvent || $event instanceof UserLoggedInWithCookieEvent) {
			if (!$this->isInteractiveLogin($event)) {
				return;
			}
			$userId = $event->getUser()->getUID();
		} elseif ($event instanceof LoadAdditionalScriptsEvent) {
			$userId = $this->userSession->getUser()?->getUID() ?? '';
		} else {
			return;
		}
		if ($userId === '' || isset(self::$synced[$userId])) {
			return;
		}
		if ($this->shardingService->isMaster()) {
			return;
		}
		if ($this->shardingService->masterInternalUrl() === '') {
			return;
		}

		self::$synced[$userId] = true;
		$inserted = $this->syncService->syncForUser($userId);

		if ($inserted > 0) {
			$this->logger->info("files_sharding: SyncExternalSharesListener: synced {$inserted} pending share(s) for {$userId} from master");
		}
	}

	/** A browser login, not a client request authenticated per request. */
	private function isInteractiveLogin(Event $event): bool {
		if ($event instanceof UserLoggedInEvent && $event->isTokenLogin()) {
			return false;
		}
		$script = basename($this->request->getScriptName());
		return !in_array($script, ['remote.php', 'public.php', 'legacydav.php', 'v1.php', 'v2.php', 'cron.php', 'occ'], true);
	}
}
