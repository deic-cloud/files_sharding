<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Service;

use OCP\Defaults;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

/**
 * Master: access on request for new federated (SAML) accounts from outside the
 * open domains.
 *
 * config.php:
 *   'files_sharding.open_signup_suffixes' => ['.dk'],   // unset/empty: gate off
 *   'files_sharding.access_request_notify' => ['admin@example.org', ...],
 *
 * A NEW account (first SAML login, never logged in through SAML before, no home
 * server yet) whose ID's domain does not end in one of the suffixes is disabled
 * at once and sent to a form where the person says why they need access. The
 * request is mailed to the notify list and shown on the admin page; an admin
 * approves (account enabled) or declines (account stays disabled). Existing
 * accounts, and people logging in to accept a group invitation, are never gated.
 *
 * State per user (preferences, app files_sharding): access_state =
 * pending|approved|declined, access_since, access_reason, access_contact,
 * access_email, access_submitted.
 */
class AccessRequestService {
	public const STATE_PENDING = 'pending';
	public const STATE_APPROVED = 'approved';
	public const STATE_DECLINED = 'declined';
	private const TOKEN_TTL = 30 * 86400;

	public function __construct(
		private IConfig $config,
		private IDBConnection $db,
		private IUserManager $userManager,
		private ShardingService $sharding,
		private IMailer $mailer,
		private IURLGenerator $urlGenerator,
		private Defaults $defaults,
		private LoggerInterface $logger,
	) {
	}

	/** @return string[] lower-case suffixes, e.g. ['.dk']; empty = gate off */
	public function openSuffixes(): array {
		$v = $this->config->getSystemValue('files_sharding.open_signup_suffixes', []);
		if (is_string($v)) {
			$v = explode(',', $v);
		}
		return is_array($v) ? array_values(array_filter(array_map(static fn ($s) => strtolower(trim((string)$s)), $v))) : [];
	}

	public function isEnabled(): bool {
		return $this->sharding->isMaster() && $this->openSuffixes() !== [];
	}

	public function state(string $uid): string {
		return $this->config->getUserValue($uid, 'files_sharding', 'access_state', '');
	}

	/** Is the domain of $uid (user@domain) one of the open ones? */
	public function isOpenDomain(string $uid): bool {
		$at = strrpos($uid, '@');
		$domain = $at === false ? '' : strtolower(substr($uid, $at + 1));
		foreach ($this->openSuffixes() as $suffix) {
			if ($domain !== '' && str_ends_with('.' . $domain, $suffix[0] === '.' ? $suffix : '.' . $suffix)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Should this SAML first login be stopped? $isNew: the account is new to us
	 * (no earlier SAML login recorded, no home server).
	 */
	public function mustGate(string $uid, bool $isNew): bool {
		if (!$this->isEnabled()) {
			return false;
		}
		$state = $this->state($uid);
		if ($state === self::STATE_APPROVED) {
			return false;
		}
		if ($state === self::STATE_PENDING || $state === self::STATE_DECLINED) {
			return true;
		}
		return $isNew && !$this->isOpenDomain($uid);
	}

	/** Disable the account and mark it pending (first time only). */
	public function gate(IUser $user): void {
		$uid = $user->getUID();
		if ($this->state($uid) === '') {
			$this->config->setUserValue($uid, 'files_sharding', 'access_state', self::STATE_PENDING);
			$this->config->setUserValue($uid, 'files_sharding', 'access_since', (string)time());
			$this->logger->info("files_sharding: new account {$uid} is outside the open domains - disabled, access on request");
		}
		if ($user->isEnabled()) {
			$user->setEnabled(false);
		}
	}

	/** A gated account logging in to accept a group invitation: enable it, no mails. */
	public function admitInvited(IUser $user): void {
		$uid = $user->getUID();
		if ($this->state($uid) !== '') {
			$this->config->setUserValue($uid, 'files_sharding', 'access_state', self::STATE_APPROVED);
			$user->setEnabled(true);
			$this->logger->info("files_sharding: {$uid} accepts a group invitation - access granted");
		}
	}

	// ── The link to the request form (no session needed) ───────────────────

	public function formUrl(string $uid): string {
		// (not linkToRouteAbsolute: it needs the app's routes loaded, which they are not in every context)
		return $this->urlGenerator->getAbsoluteURL('/index.php/apps/files_sharding/access-request') . '?t=' . $this->makeToken($uid);
	}

	public function makeToken(string $uid): string {
		$payload = rtrim(strtr(base64_encode($uid . '|' . (time() + self::TOKEN_TTL)), '+/', '-_'), '=');
		return $payload . '.' . substr(hash_hmac('sha256', $payload, $this->secret()), 0, 32);
	}

	/** The uid the token was made for, or null (forged/expired). */
	public function uidFromToken(string $token): ?string {
		$parts = explode('.', $token);
		if (count($parts) !== 2 || !hash_equals(substr(hash_hmac('sha256', $parts[0], $this->secret()), 0, 32), $parts[1])) {
			return null;
		}
		$plain = base64_decode(strtr($parts[0], '-_', '+/'), true);
		if ($plain === false || !str_contains($plain, '|')) {
			return null;
		}
		[$uid, $exp] = explode('|', $plain, 2);
		return ((int)$exp >= time() && $this->userManager->userExists($uid)) ? $uid : null;
	}

	private function secret(): string {
		return 'files_sharding.access_request|' . $this->config->getSystemValueString('secret', '');
	}

	// ── The request ──────────────────────────────────────────────────────────

	/** @return array{uid:string,name:string,email:string,state:string,since:int,submitted:int,reason:string,contact:string} */
	public function describe(string $uid): array {
		$user = $this->userManager->get($uid);
		$get = fn (string $k) => $this->config->getUserValue($uid, 'files_sharding', $k, '');
		return [
			'uid' => $uid,
			'name' => $user?->getDisplayName() ?? $uid,
			'email' => $get('access_email') !== '' ? $get('access_email') : (string)($user?->getEMailAddress() ?? ''),
			'state' => $get('access_state'),
			'since' => (int)$get('access_since'),
			'submitted' => (int)$get('access_submitted'),
			'reason' => $get('access_reason'),
			'contact' => $get('access_contact'),
		];
	}

	public function submit(string $uid, string $reason, string $contact, string $email): void {
		$set = fn (string $k, string $v) => $this->config->setUserValue($uid, 'files_sharding', $k, $v);
		$set('access_reason', mb_substr(trim($reason), 0, 3000));
		$set('access_contact', mb_substr(trim($contact), 0, 500));
		$set('access_email', mb_substr(trim($email), 0, 200));
		$set('access_submitted', (string)time());
		$r = $this->describe($uid);
		$list = $this->config->getSystemValue('files_sharding.access_request_notify', []);
		$list = is_string($list) ? explode(',', $list) : (is_array($list) ? $list : []);
		$list = array_values(array_filter(array_map('trim', $list)));
		if ($list === []) {
			$this->logger->warning('files_sharding: access request from ' . $uid . ', but files_sharding.access_request_notify is empty - nobody was told');
			return;
		}
		$admin = $this->urlGenerator->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => 'files-sharding']);
		$body = "{$r['name']} ({$uid}) asks for access to {$this->defaults->getName()}.\n\n"
			. "E-mail: {$r['email']}\n\n"
			. "Why they need access:\n{$r['reason']}\n\n"
			. "Collaborator or project here:\n{$r['contact']}\n\n"
			. "Approve or decline on the admin page (Data servers, \"Access requests\"):\n{$admin}\n";
		$this->mail($list, 'Access request: ' . $uid, $body, $r['email']);
	}

	/** @return array<int, array> pending and declined requests, newest first */
	public function listRequests(): array {
		$qb = $this->db->getQueryBuilder();
		$res = $qb->select('userid')->from('preferences')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter('files_sharding')))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter('access_state')))
			->andWhere($qb->expr()->in('configvalue', $qb->createNamedParameter([self::STATE_PENDING, self::STATE_DECLINED], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
			->executeQuery();
		$out = [];
		while (($uid = $res->fetchOne()) !== false) {
			$out[] = $this->describe((string)$uid);
		}
		$res->closeCursor();
		usort($out, static fn ($a, $b) => $b['since'] <=> $a['since']);
		return $out;
	}

	public function approve(string $uid): bool {
		$user = $this->userManager->get($uid);
		if ($user === null || $this->state($uid) === '') {
			return false;
		}
		$user->setEnabled(true);
		$this->config->setUserValue($uid, 'files_sharding', 'access_state', self::STATE_APPROVED);
		$r = $this->describe($uid);
		if ($r['email'] !== '') {
			$name = $this->defaults->getName();
			$this->mail([$r['email']], "Your access to {$name}",
				"Dear {$r['name']},\n\nYour access to {$name} has been approved. You can now log in at\n"
				. $this->urlGenerator->getAbsoluteURL('/') . "\nwith the same login as before.\n\nThe {$name} team\n");
		}
		$this->logger->info("files_sharding: access request of {$uid} approved");
		return true;
	}

	public function decline(string $uid): bool {
		$user = $this->userManager->get($uid);
		if ($user === null || $this->state($uid) === '') {
			return false;
		}
		$user->setEnabled(false);
		$this->config->setUserValue($uid, 'files_sharding', 'access_state', self::STATE_DECLINED);
		$r = $this->describe($uid);
		if ($r['email'] !== '') {
			$name = $this->defaults->getName();
			$this->mail([$r['email']], "Your access to {$name}",
				"Dear {$r['name']},\n\nWe are sorry, but we cannot give you access to {$name}. The service is meant for "
				. "people at the institutions it serves and their collaborators. If you work with someone here, "
				. "they can invite you to a group, which gives you access.\n\nThe {$name} team\n");
		}
		$this->logger->info("files_sharding: access request of {$uid} declined");
		return true;
	}

	/** @param string[] $to */
	private function mail(array $to, string $subject, string $body, string $replyTo = ''): void {
		try {
			$m = $this->mailer->createMessage();
			$m->setTo($to);
			$m->setSubject($subject);
			$m->setPlainBody($body);
			if ($replyTo !== '' && $this->mailer->validateMailAddress($replyTo)) {
				$m->setReplyTo([$replyTo]);
			}
			$this->mailer->send($m);
		} catch (\Throwable $e) {
			$this->logger->error('files_sharding: access-request mail to ' . implode(', ', $to) . ' failed: ' . $e->getMessage());
		}
	}
}
