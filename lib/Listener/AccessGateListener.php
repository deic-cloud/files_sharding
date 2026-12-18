<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Listener;

use OCA\FilesSharding\Service\AccessRequestService;
use OCA\FilesSharding\Service\AccountPolicy;
use OCA\FilesSharding\Service\ShardingService;
use OCP\App\IAppManager;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IRequest;
use OCP\User\Events\UserFirstTimeLoggedInEvent;
use Psr\Log\LoggerInterface;

/**
 * Master: stop a new SAML account from outside the open domains before it is
 * logged in (see AccessRequestService). user_saml fires UserFirstTimeLoggedInEvent
 * from its assertion consumer while it creates the account (and again on each
 * login while the account has never been logged in), before any session exists.
 * The account is disabled and the browser sent to the request form; the
 * remaining login steps are skipped, as user_saml itself does for its errors.
 *
 * @template-implements IEventListener<UserFirstTimeLoggedInEvent>
 */
class AccessGateListener implements IEventListener {
	public function __construct(
		private AccessRequestService $access,
		private AccountPolicy $policy,
		private ShardingService $sharding,
		private IRequest $request,
		private IAppManager $appManager,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof UserFirstTimeLoggedInEvent || !$this->access->isEnabled()) {
			return;
		}
		// Only the SAML assertion consumer (not password, app-token or CLI logins).
		if (!str_contains($this->request->getRequestUri(), '/apps/user_saml/saml/acs')) {
			return;
		}
		$user = $event->getUser();
		$uid = $user->getUID();
		$isNew = !$this->policy->hasWayfLogin($uid) && $this->sharding->getUserServer($uid) === null;
		if (!$this->access->mustGate($uid, $isNew)) {
			return;
		}
		if ($this->acceptingInvitation()) {
			// Invited to a group: the inviter vouches - let them in (also if gated earlier).
			$this->access->admitInvited($user);
			return;
		}
		$this->access->gate($user);
		header('Location: ' . $this->access->formUrl($uid));
		exit();
	}

	/** Is this login on its way to accepting a valid group invitation? (The inviter vouches.) */
	private function acceptingInvitation(): bool {
		$relay = (string)($this->request->getParam('RelayState') ?? '');
		if (!str_contains($relay, '/apps/user_group_admin/signup/accept')) {
			return false;
		}
		parse_str((string)parse_url($relay, PHP_URL_QUERY), $q);
		$token = (string)($q['token'] ?? '');
		$cls = 'OCA\\UserGroupAdmin\\Service\\InvitationService';
		if ($token === '' || !$this->appManager->isEnabledForAnyone('user_group_admin') || !class_exists($cls)) {
			return false;
		}
		try {
			return \OCP\Server::get($cls)->describeInvite($token) !== null;
		} catch (\Throwable $e) {
			$this->logger->warning('files_sharding: invitation check failed: ' . $e->getMessage());
			return false;
		}
	}
}
