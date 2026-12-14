<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Service;

use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ICrypto;

/**
 * The node-local account of a user who lives on this node (a silo). Created the
 * same way whether the user arrives by the master→silo login exchange or is
 * prepared ahead of time (migration: files_sharding:user:prepare on the master), so a
 * prepared account is indistinguishable from one made at first login.
 */
class LocalUserService {
	public function __construct(
		private IUserManager $userManager,
		private IConfig      $config,
		private ICrypto      $crypto,
		private IDBConnection $db,
	) {
	}

	/**
	 * Create the local account if it does not exist yet. A new account gets a
	 * random password that we keep encrypted (SudoPasswordMiddleware hands it to
	 * the change-password form until the user sets their own).
	 *
	 * @return array{user: IUser, created: bool, password: string} password is the
	 *         plaintext of a NEW account's generated password, '' otherwise
	 */
	public function ensure(string $userId, string $displayName = '', string $email = '', string $quota = ''): array {
		// Strict by uid: get() - and even the backends' userExists() - fall back to e-mail
		// and could return ANOTHER account (whose e-mail is this uid), which would then get
		// this user's name and e-mail.
		$user = $this->accountExists($userId) ? $this->userManager->getExistingUser($userId) : null;
		$created = false;
		$password = '';
		if ($user === null) {
			$password = bin2hex(random_bytes(32));
			$user = $this->createKeepingData($userId, $password);
			if ($user === false || $user === null) {
				throw new \RuntimeException("Could not create local account {$userId}");
			}
			$this->config->setUserValue($userId, 'files_sharding', 'session_pw', $this->crypto->encrypt($password));
			$created = true;
		}
		// A uid that is also ANOTHER account's e-mail address is "shadowed": every IUser call
		// on it resolves to that other account. Setting name/e-mail/quota would change the
		// other account - leave them, and report it.
		if (!$this->isShadowed($userId)) {
			if ($displayName !== '' && $user->getDisplayName() !== $displayName) {
				$user->setDisplayName($displayName);
			}
			if ($email !== '' && $user->getEMailAddress() !== $email) {
				$user->setEMailAddress($email);
			}
			if ($quota !== '' && $user->getQuota() !== $quota) {
				$user->setQuota($quota);
			}
		}
		return ['user' => $user, 'created' => $created, 'password' => $password, 'shadowed' => $this->isShadowed($userId)];
	}

	/** True if looking up $userId returns ANOTHER account (one whose e-mail is $userId). */
	public function isShadowed(string $userId): bool {
		$u = $this->userManager->get($userId);
		return $u !== null && $u->getUID() !== $userId;
	}

	/**
	 * Does an account with exactly this uid exist (database or SAML backend)? Reads the
	 * tables: IUserManager::get() and the backends' userExists() fall back to e-mail.
	 */
	public function accountExists(string $userId): bool {
		if ($userId === '') {
			return false;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('uid')->from('users')
			->where($qb->expr()->eq('uid_lower', $qb->createNamedParameter(mb_strtolower($userId))));
		$cursor = $qb->executeQuery();
		$found = $cursor->fetch() !== false;
		$cursor->closeCursor();
		if ($found) {
			return true;
		}
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->select('uid')->from('user_saml_users')
				->where($qb->expr()->eq('uid', $qb->createNamedParameter($userId)));
			$cursor = $qb->executeQuery();
			$found = $cursor->fetch() !== false;
			$cursor->closeCursor();
		} catch (\Throwable) {
			$found = false; // no user_saml on this node
		}
		return $found;
	}

	/**
	 * createUser() refuses a uid whose data folder already exists ("files already exist for this
	 * user") - the case of a migration that copies the data before the account is made. Move the
	 * folder aside for the moment of creation and put it back; Nextcloud creates nothing in it
	 * until the first login, so nothing is lost or merged.
	 */
	private function createKeepingData(string $userId, string $password): IUser|false|null {
		$dataDir = rtrim((string)$this->config->getSystemValue('datadirectory', \OC::$SERVERROOT . '/data'), '/');
		$dir = $dataDir . '/' . $userId;
		$aside = null;
		if ($userId !== '' && !str_contains($userId, '/') && is_dir($dir) && !is_link($dir)) {
			$aside = $dir . '.aside-' . bin2hex(random_bytes(4));
			if (!rename($dir, $aside)) {
				throw new \RuntimeException("Could not move {$dir} aside to create the account");
			}
		}
		try {
			try {
				return $this->userManager->createUser($userId, $password);
			} catch (\InvalidArgumentException $e) {
				// The manager also refuses a uid that is ANOTHER account's e-mail address
				// ("The Login is already being used"). The uid itself is free (checked by
				// accountExists before we got here): create it in the database backend directly.
				// Even the database backend's own userExists() falls back to e-mail, so it
				// refuses too: write the row directly (as storePasswordHash does), with the
				// password hashed as Nextcloud would.
				if (str_contains($e->getMessage(), 'already being used') && !$this->accountExists($userId)) {
					$hash = \OCP\Server::get(\OCP\Security\IHasher::class)->hash($password);
					$qb = $this->db->getQueryBuilder();
					$qb->insert('users')->values([
						'uid'       => $qb->createNamedParameter($userId),
						'uid_lower' => $qb->createNamedParameter(mb_strtolower($userId)),
						'password'  => $qb->createNamedParameter($hash),
					])->executeStatement();
					return $this->userManager->getExistingUser($userId);
				}
				throw $e;
			}
		} finally {
			if ($aside !== null) {
				if (is_dir($dir)) {
					// unexpected: something was created meanwhile; keep it next to the data
					rename($dir, $dir . '.created-' . bin2hex(random_bytes(4)));
				}
				if (!rename($aside, $dir)) {
					throw new \RuntimeException("Could not move {$aside} back to {$dir}");
				}
			}
		}
	}

	/**
	 * Store a password hash for $userId as is, so this node can password-verify the
	 * user. Writes oc_users directly: setPassword() would hash it again,
	 * createUser() refuses a uid already claimed by the SAML backend, and core's
	 * setPasswordHash() rejects the bare bcrypt hashes of the old service (verified
	 * as legacy hashes against 'passwordsalt'). A direct write doesn't dispatch
	 * PasswordUpdatedEvent either, so nothing propagates it back. Creates the
	 * Database-backed row if the user only exists in the SAML backend here.
	 */
	public function storePasswordHash(string $userId, string $hash): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('uid')->from('users')
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($userId)));
		$cursor = $qb->executeQuery();
		$exists = $cursor->fetch() !== false;
		$cursor->closeCursor();

		$qb = $this->db->getQueryBuilder();
		if ($exists) {
			$qb->update('users')
				->set('password', $qb->createNamedParameter($hash))
				->where($qb->expr()->eq('uid', $qb->createNamedParameter($userId)));
		} else {
			$qb->insert('users')->values([
				'uid'       => $qb->createNamedParameter($userId),
				'uid_lower' => $qb->createNamedParameter(mb_strtolower($userId)),
				'password'  => $qb->createNamedParameter($hash),
			]);
		}
		$qb->executeStatement();
	}
}
