<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Controller;

use OCA\FilesSharding\Service\ClusterLinkService;
use OCA\FilesSharding\Service\LinkLocator;
use OCA\FilesSharding\Service\LocalUserService;
use OCA\FilesSharding\Service\GroupShareFanoutService;
use OCA\FilesSharding\Service\ShareSyncService;
use OCA\FilesSharding\Service\ShardingService;
use OCA\FilesSharding\Service\TokenService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Federation\ICloudFederationFactory;
use OCP\Federation\ICloudFederationProviderManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUserManager;

/**
 * Plain (non-OCS) controller for inter-server calls that arrive without a
 * Nextcloud user session. Access is gated by the shared secret in config.php.
 * Uses plain Controller so #[PublicPage] works correctly (OCSController does
 * not support unauthenticated requests in NC33).
 */
class InternalController extends Controller {
	public function __construct(
		string                                    $appName,
		IRequest                                  $request,
		private ShardingService                   $shardingService,
		private TokenService                      $tokenService,
		private IUserManager                      $userManager,
		private IConfig                           $config,
		private IDBConnection                     $db,
		private ICloudFederationFactory           $cloudFederationFactory,
		private ICloudFederationProviderManager   $cloudFederationProviderManager,
		private ShareSyncService                  $shareSyncService,
		private GroupShareFanoutService           $fanout,
		private ClusterLinkService                $clusterLinks,
		private LocalUserService                  $localUsers,
		private LinkLocator                       $links,
		private \OCA\FilesSharding\Service\AccountPolicy $accountPolicy,
		private \OCA\FilesSharding\Service\OidcClients $oidcClients,
		private \OCA\FilesSharding\Service\UserMoveService $userMove,
	) {
		parent::__construct($appName, $request);
	}

	private function checkSecret(): ?JSONResponse {
		$secret = (string)$this->config->getSystemValue('files_sharding_shared_secret', '');
		if ($secret === '' || $this->request->getHeader('Authorization') !== 'Bearer ' . $secret) {
			return new JSONResponse(['message' => 'Unauthorized'], 401);
		}
		return null;
	}

	// ── Moving a user to another home node (Command\MoveUser) ──────────────────

	/** Old node: entries of the user's data folders (rawurlencoded relative paths in dirs[]). */
	#[PublicPage]
	#[NoCSRFRequired]
	public function moveList(string $userId, array $dirs = []): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		try {
			return new JSONResponse(['dirs' => $this->userMove->listDirs($userId, $dirs)]);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['message' => $e->getMessage()], 400);
		}
	}

	/** Old node: a tar stream of the files in 'paths' (rawurlencoded relative paths, one per line). */
	#[PublicPage]
	#[NoCSRFRequired]
	public function moveFetch(string $userId, string $paths = ''): \OCP\AppFramework\Http\Response {
		if ($err = $this->checkSecret()) return $err;
		@set_time_limit(0);
		try {
			$rels = array_map('rawurldecode', array_filter(explode("\n", $paths), 'strlen'));
			$tar = $this->userMove->openTar($userId, $rels);
		} catch (\Throwable $e) {
			return new JSONResponse(['message' => $e->getMessage()], 400);
		}
		return new \OCP\AppFramework\Http\StreamResponse($tar, 200, ['Content-Type' => 'application/x-tar']);
	}

	/** Old node: every app's export of the user's state on this node. */
	#[PublicPage]
	#[NoCSRFRequired]
	public function moveExport(string $userId): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		@set_time_limit(0);
		return new JSONResponse(['apps' => $this->userMove->exportAll($userId)]);
	}

	/** Old node, after the move: every app drops the user's state that would compete with the new node's. */
	#[PublicPage]
	#[NoCSRFRequired]
	public function moveRelease(string $userId): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		@set_time_limit(0);
		return new JSONResponse(['apps' => $this->userMove->releaseAll($userId)]);
	}

	/**
	 * Master (then forwarded to the recipient's home) or recipient's home: a share's owner
	 * moved - change the recipient's received-share record in place (ShareMoveService).
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function moveShare(string $action = '', string $user = '', string $token = '', string $old_remote = '',
		string $new_remote = '', string $new_remote_id = '', string $name = '', string $owner = '', string $mountpoint = ''): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if ($user === '' || $token === '' || !in_array($action, ['update', 'insert', 'drop'], true)) {
			return new JSONResponse(['message' => 'action, user and token required'], 400);
		}
		$ok = \OCP\Server::get(\OCA\FilesSharding\Service\ShareMoveService::class)->apply(compact(
			'action', 'user', 'token', 'old_remote', 'new_remote', 'new_remote_id', 'name', 'owner', 'mountpoint'));
		return new JSONResponse(['success' => $ok], $ok ? 200 : 500);
	}

	/** Master: the user's home node and account state. */
	#[PublicPage]
	#[NoCSRFRequired]
	public function moveHome(string $userId): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if (!$this->shardingService->isMaster()) {
			return new JSONResponse(['message' => 'Ask the master'], 409);
		}
		$user = $this->userManager->get($userId);
		if ($user === null || $user->getUID() !== $userId) {
			return new JSONResponse(['message' => 'User not found'], 404);
		}
		$server = $this->shardingService->getUserServer($userId);
		return new JSONResponse([
			'server_id'    => $server?->getId(),
			'url'          => $server?->getUrl(),
			'internal_url' => $server !== null ? $this->shardingService->apiUrlForServer($server) : null,
			'enabled'      => $user->isEnabled(),
			'display_name' => $user->getDisplayName(),
			'email'        => (string)$user->getEMailAddress(),
			'quota'        => $user->getQuota(),
		]);
	}

	/** Master: set the user's home node (server_id) and/or enable/disable the account here. */
	#[PublicPage]
	#[NoCSRFRequired]
	public function moveSetHome(string $userId, int $server_id = 0, string $enabled = ''): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if (!$this->shardingService->isMaster()) {
			return new JSONResponse(['message' => 'Ask the master'], 409);
		}
		$user = $this->userManager->get($userId);
		if ($user === null || $user->getUID() !== $userId) {
			return new JSONResponse(['message' => 'User not found'], 404);
		}
		if ($server_id > 0 && !$this->shardingService->setUserServer($userId, $server_id)) {
			return new JSONResponse(['message' => 'No such server'], 404);
		}
		if ($enabled !== '') {
			$user->setEnabled($enabled === 'true' || $enabled === '1');
		}
		return new JSONResponse(['success' => true]);
	}

	/** Master: the accounts restricted to known addresses (AccountPolicy). */
	#[PublicPage]
	#[NoCSRFRequired]
	public function restrictedUsers(): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		return new JSONResponse(['users' => $this->accountPolicy->restrictedUsers()]);
	}

	/** Master: create a login client restricted to a group (OidcClients). */
	#[PublicPage]
	#[NoCSRFRequired]
	public function oidcClientCreate(string $name = '', string $redirect_uri = '', string $gid = '', array $gids = []): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if (!$this->shardingService->isMaster()) {
			return new JSONResponse(['message' => 'Login clients are kept on the master'], 409);
		}
		if ($name === '') {
			return new JSONResponse(['message' => 'name is required'], 400);
		}
		try {
			// gids: the groups whose members may log in (none = any account); gid: one (older callers)
			return new JSONResponse($this->oidcClients->create($name, $redirect_uri, $gids !== [] ? $gids : ($gid === '' ? [] : [$gid])));
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['message' => $e->getMessage()], 400);
		} catch (\Throwable $e) {
			return new JSONResponse(['message' => $e->getMessage()], 503);
		}
	}

	/** Master: delete a login client (OidcClients). */
	#[PublicPage]
	#[NoCSRFRequired]
	public function oidcClientDelete(string $client_id = ''): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		return new JSONResponse(['deleted' => $this->oidcClients->delete($client_id)]);
	}

	/** Master: has the account ever logged in through WAYF (AccountPolicy)? */
	#[PublicPage]
	#[NoCSRFRequired]
	public function userWayf(string $uid): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		return new JSONResponse(['wayf' => $this->accountPolicy->hasWayfLogin($uid)]);
	}

	/**
	 * Validate a one-time login token and return the user record.
	 * Called by a silo during the master→silo login redirect flow.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function validateToken(string $token): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if (!$this->shardingService->isMaster()) {
			return new JSONResponse(['message' => 'Only the master validates tokens'], 403);
		}
		$userId = $this->tokenService->consume($token);
		if ($userId === null) {
			return new JSONResponse(['message' => 'Invalid or expired token'], 401);
		}
		$user = $this->userManager->get($userId);
		if ($user === null) {
			return new JSONResponse(['message' => 'User not found'], 404);
		}
		return new JSONResponse([
			'user_id'      => $user->getUID(),
			'display_name' => $user->getDisplayName(),
			'email'        => $user->getEMailAddress() ?? '',
			'quota'        => $user->getQuota(),
		]);
	}

	/**
	 * Issue a one-time login token for $userId.
	 * Called by silos that need to redirect a user to a different silo.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function issueToken(string $userId): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if (!$this->shardingService->isMaster()) {
			return new JSONResponse(['message' => 'Only the master issues tokens'], 403);
		}
		if (!$this->userManager->userExists($userId)) {
			return new JSONResponse(['message' => 'User not found'], 404);
		}
		return new JSONResponse(['token' => $this->tokenService->issue($userId)]);
	}

	/**
	 * Receive a free-space report from a silo.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function updateFree(int $id, int $freeGb): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		$ok = $this->shardingService->updateFree($id, $freeGb);
		return $ok
			? new JSONResponse(['success' => true])
			: new JSONResponse(['message' => 'Server not found'], 404);
	}

	/**
	 * Search local users whose UID or display name contains $q.
	 * Returns [{user_id, display_name, silo_url}] for users that have a silo assigned.
	 * Called by silos to populate the share-dialog search with cross-silo users.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function searchUsers(string $q = '', int $limit = 10): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if (!$this->shardingService->isMaster()) {
			return new JSONResponse(['message' => 'Only the master can search users'], 403);
		}
		if (strlen($q) < 2) {
			return new JSONResponse(['users' => []]);
		}

		$matches = $this->userManager->search($q, $limit);
		$users   = [];
		foreach ($matches as $user) {
			// Service accounts etc. stay out of people-search (share dialog AND
			// group member-add both resolve through this endpoint).
			if ($this->shardingService->isHiddenUser($user->getUID())) {
				continue;
			}
			$server = $this->shardingService->getUserServer($user->getUID());
			if ($server === null) {
				continue;
			}
			$users[] = [
				'user_id'      => $user->getUID(),
				'display_name' => $user->getDisplayName(),
				'silo_url'     => $server->getUrl(),
			];
		}

		return new JSONResponse(['users' => $users]);
	}

	/**
	 * Returns all registered silo server URLs.
	 * Called by SyncSiloTrustJob on silos to build federation trust.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function listServers(): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		$servers = array_map(
			fn($s) => ['id' => $s->getId(), 'url' => $s->getUrl(), 'internal_url' => $this->shardingService->apiUrlForServer($s)],
			$this->shardingService->getAllServers(),
		);
		return new JSONResponse(['servers' => $servers]);
	}

	/**
	 * Export a user's received federated shares from the master's oc_share_external.
	 * Called by silos at login time to mirror pending shares locally so Alice can
	 * accept them without needing to log into the master.
	 * Returns fields sufficient to re-create a pending ExternalShare on the silo.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function exportExternalShares(string $userId): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if (!$this->shardingService->isMaster()) {
			return new JSONResponse(['message' => 'Only the master exports shares'], 403);
		}
		if (!$this->userManager->userExists($userId)) {
			return new JSONResponse(['message' => 'User not found'], 404);
		}

		// (1) Direct incoming shares: rows addressed to this user.
		$qb = $this->db->getQueryBuilder();
		$qb->select('remote', 'remote_id', 'share_token', 'name', 'owner', 'share_type', 'password')
		   ->from('share_external')
		   ->where($qb->expr()->eq('user', $qb->createNamedParameter($userId)));
		$result = $qb->executeQuery();
		$shares  = $result->fetchAllAssociative();
		$result->closeCursor();

		// Group shares are NOT injected here any more. Delivery model A fans a group
		// share out into real per-member federated shares (owner→member@master) that
		// arrive through the ordinary OCM path and appear as direct rows above — so
		// injecting a resolver row too would double-deliver. See GroupShareFanoutService.

		return new JSONResponse(['shares' => $shares]);
	}

	/**
	 * Liveness batch for the master's share-authority reconcile (ShareAuthorityReconcileJob).
	 * Given a list of local oc_share ids (the master's federated mirrors record these as
	 * remote_id), return the subset that still exist here — i.e. shares this silo still
	 * serves. The master prunes any mirror whose owning share this silo no longer reports,
	 * which is the convergent backstop for a missed OCM unshare notification.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function liveShareIds(array $ids = []): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
		if ($ids === []) {
			return new JSONResponse(['live' => []]);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('share')
		   ->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
		$cur = $qb->executeQuery();
		$live = [];
		while ($row = $cur->fetch()) {
			$live[] = (string)$row['id'];
		}
		$cur->closeCursor();
		return new JSONResponse(['live' => $live]);
	}

	/**
	 * Proxy a SHARE_ACCEPTED OCM notification from a silo to the sharer's server.
	 *
	 * When Alice (alice@master-host) accepts a share on her silo, the silo cannot
	 * send the OCM notification directly: Bob's silo validates that the request
	 * originates from the master (the host in alice@master-host) and rejects it
	 * with 400 if it comes from Alice's silo instead.
	 * The silo calls this endpoint so the master — the correct origin — sends the
	 * SHARE_ACCEPTED notification on Alice's behalf.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function proxyShareAccept(string $remote, string $remoteId, string $sharedSecret): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if (!$this->shardingService->isMaster()) {
			return new JSONResponse(['message' => 'Only the master proxies share acceptance'], 403);
		}
		if ($remote === '' || $remoteId === '' || $sharedSecret === '') {
			return new JSONResponse(['message' => 'Missing required parameter'], 400);
		}

		$notification = $this->cloudFederationFactory->getCloudFederationNotification();
		$notification->setMessage(
			'SHARE_ACCEPTED',
			'file',
			$remoteId,
			[
				'sharedSecret' => $sharedSecret,
				'message'      => 'Recipient accept the share',
			],
		);

		$result = $this->cloudFederationProviderManager->sendNotification($remote, $notification);
		if ($result === false) {
			return new JSONResponse(['success' => false, 'message' => 'OCM notification failed'], 502);
		}
		return new JSONResponse(['success' => true]);
	}

	/**
	 * Does this node hold a public link with $token? With cluster=1 on the master:
	 * anywhere in the cluster. Always 200 with {exists}, so an error is not taken
	 * for "not here". Replaces probing public link pages (brute-force throttling).
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function linkToken(string $token, string $cluster = ''): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if ($this->links->isLocal($token)) {
			return new JSONResponse(['exists' => true, 'node' => rtrim((string)$this->config->getSystemValue('overwrite.cli.url', ''), '/')]);
		}
		if ($cluster !== '' && $this->shardingService->isMaster()) {
			$node = $this->links->ownerNode($token, true);
			return new JSONResponse(['exists' => $node !== null, 'node' => $node]);
		}
		return new JSONResponse(['exists' => false]);
	}

	/**
	 * Create the local account of a user assigned to this node ahead of their first
	 * login, as the login exchange would (files_sharding:user:prepare on the master;
	 * used by the migration so data can be copied and scanned before anyone logs in).
	 * Name, e-mail and quota are the master's, as the login exchange applies them.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function provisionUser(string $userId, string $display_name = '', string $email = '', string $quota = ''): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		try {
			$r = $this->localUsers->ensure($userId, $display_name, $email, $quota);
		} catch (\Throwable $e) {
			return new JSONResponse(['message' => $e->getMessage()], 500);
		}
		return new JSONResponse(['success' => true, 'created' => $r['created']]);
	}

	/**
	 * Propagate a user property change from the master to this silo.
	 * Supported features: displayName, eMailAddress, enabled, quota.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function updateUser(string $userId, string $feature, string $value): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		$user = $this->userManager->get($userId);
		if ($user === null) {
			return new JSONResponse(['message' => 'User not found'], 404);
		}
		match ($feature) {
			'displayName'  => $user->setDisplayName($value),
			'eMailAddress' => $user->setEMailAddress($value),
			'enabled'      => $user->setEnabled($value === 'true' || $value === '1'),
			'quota'        => $user->setQuota($value),
			default        => null,
		};
		return new JSONResponse(['success' => true]);
	}

	/**
	 * Receive a password hash propagated from a user's silo (see
	 * PasswordChangedListener) and store it locally so this node can password-verify
	 * the user — e.g. on the master when WAYF is down. Stored as is, see
	 * LocalUserService::storePasswordHash() (no re-hash, no propagation loop).
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function setPasswordHash(string $userId): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		$hash = (string)$this->request->getParam('hash', '');
		if ($hash === '') {
			return new JSONResponse(['message' => 'hash required'], 400);
		}

		$this->localUsers->storePasswordHash($userId, $hash);
		return new JSONResponse(['success' => true]);
	}

	/**
	 * Delete a user on this silo.
	 * Called by the master after the user has been deleted on the master side.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function deleteUser(string $userId): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if ($this->shardingService->isMaster()) {
			return new JSONResponse(['message' => 'Silos only'], 403);
		}
		$user = $this->userManager->get($userId);
		if ($user === null) {
			return new JSONResponse(['success' => true, 'note' => 'user not found']);
		}
		$ok = $user->delete();
		return new JSONResponse(['success' => $ok]);
	}

	/**
	 * Push-trigger share sync for a silo user.
	 * Called by the master's OcmShareReceivedMiddleware immediately after an
	 * OCM share lands for a user assigned to this silo, so the pending share
	 * and its notification appear without requiring a logout/login cycle.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function syncShares(string $userId): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if ($this->shardingService->isMaster()) {
			return new JSONResponse(['message' => 'Silos only'], 403);
		}
		if (!$this->userManager->userExists($userId)) {
			return new JSONResponse(['message' => 'User not found'], 404);
		}
		$inserted = $this->shareSyncService->syncForUser($userId);
		return new JSONResponse(['success' => true, 'inserted' => $inserted]);
	}

	/**
	 * Resolve which members of $gid are NOT resident on $ownerUrl — the ones an owner
	 * node must reach with a federated child share (group fan-out, model A). MASTER
	 * only: residency lives in the master's user→server map. Called by silo owners
	 * during reconcile.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function groupRemoteMembers(string $gid = '', string $ownerUrl = ''): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if (!$this->shardingService->isMaster()) {
			return new JSONResponse(['message' => 'Only the master resolves residency'], 403);
		}
		if ($gid === '' || $ownerUrl === '') {
			return new JSONResponse(['message' => 'Missing required parameter'], 400);
		}
		return new JSONResponse(['members' => $this->fanout->remoteMembersForOwner($gid, $ownerUrl)]);
	}

	/**
	 * Reconcile this node's federated children for group $gid against current
	 * membership (create missing, prune stale/orphaned). Broadcast by the master on a
	 * membership change; idempotent, so safe to receive repeatedly.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function groupShareReconcile(string $gid = ''): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if ($gid === '') {
			return new JSONResponse(['message' => 'Missing required parameter'], 400);
		}
		$this->fanout->reconcileGid($gid);
		return new JSONResponse(['success' => true]);
	}

	/**
	 * Cluster link, MASTER: a visitor's node asks where $owner lives and which
	 * of $owner's shares reaching $recipient cover the file (ClusterLinkService).
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function clusterLinkResolve(string $owner = '', int $fileid = 0, string $path = '', string $recipient = '', string $node = ''): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if (!$this->shardingService->isMaster()) {
			return new JSONResponse(['message' => 'Only the master resolves cluster links'], 403);
		}
		if (($owner === '' && $node === '') || $recipient === '') {
			return new JSONResponse(['message' => 'Missing required parameter'], 400);
		}
		$answer = $this->clusterLinks->resolve($owner, $fileid, $path, $recipient, $node);
		return $answer === null
			? new JSONResponse(['message' => 'Owner not found'], 404)
			: new JSONResponse($answer);
	}

	/** Cluster link for a file in a received share, MASTER: forwards to the owner's node. */
	#[PublicPage]
	#[NoCSRFRequired]
	public function clusterLinkOwnerFile(string $owner = '', string $share_id = '', string $subpath = '', string $recipient = ''): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if (!$this->shardingService->isMaster()) {
			return new JSONResponse(['message' => 'Only the master resolves cluster links'], 403);
		}
		$data = $this->clusterLinks->ownerFileOnBehalf(['owner' => $owner, 'share_id' => $share_id, 'subpath' => $subpath, 'recipient' => $recipient]);
		return $data === null ? new JSONResponse(['message' => 'Not found'], 404) : new JSONResponse($data);
	}

	/** Cluster link for a file in a received share, OWNER's node: the file as the owner has it. */
	#[PublicPage]
	#[NoCSRFRequired]
	public function clusterLinkOwnerFileLocal(string $owner = '', string $share_id = '', string $subpath = '', string $recipient = ''): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		$data = $this->clusterLinks->ownerFile($owner, $share_id, $subpath, $recipient);
		return $data === null ? new JSONResponse(['message' => 'Not found'], 404) : new JSONResponse($data);
	}

	/** Cluster link, OWNER's node: the shares of $owner's that reach $recipient and cover the file. */
	#[PublicPage]
	#[NoCSRFRequired]
	public function clusterLinkShares(string $owner = '', int $fileid = 0, string $path = '', string $recipient = ''): JSONResponse {
		if ($err = $this->checkSecret()) return $err;
		if (($owner === '' && $fileid <= 0) || $recipient === '') {
			return new JSONResponse(['message' => 'Missing required parameter'], 400);
		}
		return new JSONResponse(['matches' => $this->clusterLinks->resolveShared($owner, $fileid, $path, $recipient)]);
	}
}
