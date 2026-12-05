<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Events\InvalidateMountCacheEvent;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

/**
 * A share's owner moved to another node (files_sharding:user:move): the recipient's
 * received-share record (oc_share_external) is changed IN PLACE, on the master and on
 * the recipient's home node, so the recipient keeps the same folder and gets no
 * notification and nothing to accept:
 *   update - the share stays federated, now served by the new node (remote, remote_id);
 *   insert - the recipient had a local share on the owner's old node and now gets a
 *            federated one: an accepted record at the folder they already had;
 *   drop   - the recipient lives on the owner's new node, where the share is now a local
 *            one: the federated record goes, silently.
 * A record keyed by (remote, remote_id) that just changed would otherwise be pruned and
 * re-created by ShareSyncService - with a notification. Both copies are therefore
 * changed in one call: the master applies it, then forwards it to the recipient's home.
 */
class ShareMoveService {
	public function __construct(
		private IDBConnection         $db,
		private ShardingService       $sharding,
		private InterServerClient     $client,
		private ExternalStoragePurger $purger,
		private IUserManager          $userManager,
		private IEventDispatcher      $dispatcher,
		private LoggerInterface       $logger,
	) {
	}

	/**
	 * @param array{action:string,user:string,token:string,old_remote?:string,new_remote?:string,
	 *              new_remote_id?:string,name?:string,owner?:string,mountpoint?:string} $p
	 * @return bool applied here (and, on the master, on the recipient's home)
	 */
	public function apply(array $p): bool {
		$ok = $this->applyLocal($p);
		if ($this->sharding->isMaster()) {
			$home = $this->sharding->getUserServer($p['user']);
			if ($home !== null && !$this->sharding->isSelf($home)) {
				$r = $this->client->postDirect($this->sharding->apiUrlForServer($home), 'internal/move/share', $p + ['forwarded' => '1']);
				if (!is_array($r) || empty($r['success'])) {
					$this->logger->error("files_sharding: share move ({$p['action']}) for {$p['user']} not applied on {$home->getUrl()}");
					return false;
				}
			}
		}
		return $ok;
	}

	private function applyLocal(array $p): bool {
		$user = (string)$p['user'];
		$token = (string)$p['token'];
		$old = rtrim((string)($p['old_remote'] ?? ''), '/');
		$rows = [];
		if ($old !== '') {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'remote')->from('share_external')
				->where($qb->expr()->eq('user', $qb->createNamedParameter($user)))
				->andWhere($qb->expr()->eq('share_token', $qb->createNamedParameter($token)))
				->andWhere($qb->expr()->in('remote', $qb->createNamedParameter([$old, $old . '/'], IQueryBuilder::PARAM_STR_ARRAY)));
			$rows = $qb->executeQuery()->fetchAll();
		}
		$purge = array_map(fn ($r) => ['token' => $token, 'remote' => (string)$r['remote']], $rows);

		switch ($p['action']) {
			case 'update':
				if ($rows === []) {
					// Not known here (yet): same as a new, accepted record.
					return $this->insert($p) && $this->invalidate($user);
				}
				foreach ($rows as $r) {
					$qb = $this->db->getQueryBuilder();
					$qb->update('share_external')
						->set('remote', $qb->createNamedParameter((string)$p['new_remote']))
						->set('remote_id', $qb->createNamedParameter((string)$p['new_remote_id']))
						->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$r['id'], IQueryBuilder::PARAM_INT)))
						->executeStatement();
				}
				break;
			case 'insert':
				if (!$this->insert($p)) {
					return false;
				}
				break;
			case 'drop':
				foreach ($rows as $r) {
					$qb = $this->db->getQueryBuilder();
					$qb->delete('share_external')
						->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$r['id'], IQueryBuilder::PARAM_INT)))
						->executeStatement();
				}
				break;
			default:
				return false;
		}
		// The mount's storage is named after token@remote: the old one's bookkeeping goes.
		if ($purge !== []) {
			$this->purger->purge($purge);
		}
		return $this->invalidate($user);
	}

	/** An accepted record at the given folder (no notification: nothing new for the recipient). */
	private function insert(array $p): bool {
		$mp = '/' . trim((string)($p['mountpoint'] ?? ''), '/');
		if ($mp === '/' || ($p['new_remote'] ?? '') === '') {
			return false;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('share_external')
			->where($qb->expr()->eq('user', $qb->createNamedParameter((string)$p['user'])))
			->andWhere($qb->expr()->eq('share_token', $qb->createNamedParameter((string)$p['token'])))
			->andWhere($qb->expr()->eq('remote', $qb->createNamedParameter((string)$p['new_remote'])));
		if ($qb->executeQuery()->fetchOne() !== false) {
			return true;   // already there (a repeated move)
		}
		$iq = $this->db->getQueryBuilder();
		$iq->insert('share_external')->values([
			// The same JS-safe id scheme as ShareSyncService.
			'id'              => $iq->createNamedParameter((int)floor(microtime(true) * 1000000), IQueryBuilder::PARAM_INT),
			'parent'          => $iq->createNamedParameter('-1'),
			'share_type'      => $iq->createNamedParameter(IShare::TYPE_USER, IQueryBuilder::PARAM_INT),
			'remote'          => $iq->createNamedParameter((string)$p['new_remote']),
			'remote_id'       => $iq->createNamedParameter((string)$p['new_remote_id']),
			'share_token'     => $iq->createNamedParameter((string)$p['token']),
			'password'        => $iq->createNamedParameter(''),
			'name'            => $iq->createNamedParameter('/' . ltrim((string)($p['name'] ?? ''), '/')),
			'owner'           => $iq->createNamedParameter((string)($p['owner'] ?? '')),
			'user'            => $iq->createNamedParameter((string)$p['user']),
			'mountpoint'      => $iq->createNamedParameter($mp),
			'mountpoint_hash' => $iq->createNamedParameter(md5($mp)),
			'accepted'        => $iq->createNamedParameter(IShare::STATUS_ACCEPTED, IQueryBuilder::PARAM_INT),
		]);
		$iq->executeStatement();
		return true;
	}

	private function invalidate(string $uid): bool {
		$user = $this->userManager->get($uid);
		if ($user !== null) {
			$this->dispatcher->dispatchTyped(new InvalidateMountCacheEvent($user));
		}
		return true;
	}
}
