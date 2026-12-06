<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Command;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * files_sharding:user-move export|import|release <user> [file]
 *
 * The user's state on a node that belongs to Nextcloud itself (and to files_sharding),
 * for files_sharding:user:move. Everything tied to a file is carried by the file's
 * path in the user's home (file ids differ on the new node):
 *   - public links and e-mail links the user made (same token, password, expiry);
 *   - system tags, favorites, comments, file versions, the trash bin, activity;
 *   - preferences (not overwriting those already set on the new node);
 *   - device passwords (only when both nodes have the same 'secret');
 *   - folder visibility rules (files_sharding_folders).
 * Shares with users and groups the user made are not moved: the recipients' copies
 * point at the old node (ARCHITECTURE decision 4). Export lists them.
 * release (old node, after the move): removes the links and device passwords there.
 */
class UserMove extends Command {
	private const CHUNK = 500;
	/** Preferences that belong to the node, not the user. */
	private const SKIP_PREFS = [
		'files_sharding' => ['session_pw', 'assignment_version', 'move_was_enabled'],
		'login_token'    => '*',
		'avatar'         => '*',
		'circles'        => '*',
		'core'           => ['enabled'],   // blocked during the move; the master's state is applied
	];

	public function __construct(
		private IDBConnection $db,
		private IConfig       $config,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('files_sharding:user-move')
			->setDescription('Export, import or release a user\'s Nextcloud state on this node (used by files_sharding:user:move)')
			->addArgument('action', InputArgument::REQUIRED, 'export | import | release')
			->addArgument('user', InputArgument::REQUIRED, 'User ID')
			->addArgument('file', InputArgument::OPTIONAL, 'JSON file to write (export) or read (import)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$uid = (string)$input->getArgument('user');
		$file = (string)$input->getArgument('file');
		switch ((string)$input->getArgument('action')) {
			case 'export':
				$data = $this->export($uid);
				if (file_put_contents($file, json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE)) === false) {
					$output->writeln("Cannot write {$file}");
					return 1;
				}
				$output->writeln(sprintf('%d links, %d shares, %d tags, %d favorites, %d comments, %d versions, %d in trash, %d activities, %d other shares not moved',
					count($data['links']), count($data['shares']), count($data['systemtags']), count($data['favorites']), count($data['comments']),
					count($data['versions']), count($data['trash']), count($data['activity']), count($data['unmoved_shares'])));
				return 0;
			case 'import':
				$data = json_decode((string)file_get_contents($file), true);
				if (!is_array($data)) {
					$output->writeln("Cannot read {$file}");
					return 1;
				}
				$output->writeln($this->import($uid, $data));
				return 0;
			case 'release':
				$output->writeln($this->release($uid));
				return 0;
		}
		$output->writeln('Action must be export, import or release');
		return 1;
	}

	// ── paths and file ids ────────────────────────────────────────────────────

	private function storageId(string $uid): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('numeric_id')->from('storages')->where($qb->expr()->eq('id', $qb->createNamedParameter('home::' . $uid)));
		$v = $qb->executeQuery()->fetchOne();
		return $v === false ? null : (int)$v;
	}

	/** @return array<int,string> fileid => path, for those of $ids in the storage */
	private function pathsFor(int $storage, array $ids): array {
		$out = [];
		foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), self::CHUNK) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('fileid', 'path')->from('filecache')
				->where($qb->expr()->eq('storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->in('fileid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$r = $qb->executeQuery();
			while ($row = $r->fetch()) {
				$out[(int)$row['fileid']] = (string)$row['path'];
			}
			$r->closeCursor();
		}
		return $out;
	}

	/** @return array<string,int> path => fileid, for those of $paths in the storage */
	private function idsFor(int $storage, array $paths): array {
		$out = [];
		foreach (array_chunk(array_values(array_unique($paths)), self::CHUNK) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('fileid', 'path')->from('filecache')
				->where($qb->expr()->eq('storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->in('path_hash', $qb->createNamedParameter(array_map('md5', $chunk), IQueryBuilder::PARAM_STR_ARRAY)));
			$r = $qb->executeQuery();
			while ($row = $r->fetch()) {
				$out[(string)$row['path']] = (int)$row['fileid'];
			}
			$r->closeCursor();
		}
		return $out;
	}

	private function rows(string $table, array $where): array {
		if (!$this->db->tableExists($table)) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($table);
		foreach ($where as $col => $val) {
			$qb->andWhere(is_array($val)
				? $qb->expr()->in($col, $qb->createNamedParameter($val, is_int($val[0] ?? '') ? IQueryBuilder::PARAM_INT_ARRAY : IQueryBuilder::PARAM_STR_ARRAY))
				: $qb->expr()->eq($col, $qb->createNamedParameter($val)));
		}
		$r = $qb->executeQuery();
		$rows = $r->fetchAll();
		$r->closeCursor();
		return $rows;
	}

	private function insert(string $table, array $row): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert($table);
		foreach ($row as $col => $val) {
			$qb->setValue($col, $qb->createNamedParameter($val, $val === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR));
		}
		$qb->executeStatement();
		return $qb->getLastInsertId();
	}

	private function delete(string $table, array $where): int {
		if (!$this->db->tableExists($table)) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table);
		foreach ($where as $col => $val) {
			$qb->andWhere(is_array($val)
				? $qb->expr()->in($col, $qb->createNamedParameter($val, is_int($val[0] ?? '') ? IQueryBuilder::PARAM_INT_ARRAY : IQueryBuilder::PARAM_STR_ARRAY))
				: $qb->expr()->eq($col, $qb->createNamedParameter($val)));
		}
		return $qb->executeStatement();
	}

	private function sharding(): \OCA\FilesSharding\Service\ShardingService {
		return \OCP\Server::get(\OCA\FilesSharding\Service\ShardingService::class);
	}

	private function ownUrl(): string {
		return rtrim((string)$this->config->getSystemValue('overwrite.cli.url', ''), '/');
	}

	/** host[:port] of a URL. */
	private function authority(string $url): string {
		$p = parse_url($url);
		return strtolower(($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : ''));
	}

	/** 'alice@master.host' -> 'alice' (the uid may itself contain '@'). */
	private function uidOf(string $cloudId): string {
		$at = strrpos($cloudId, '@');
		return $at === false ? $cloudId : substr($cloudId, 0, $at);
	}

	private function secretFingerprint(): string {
		return hash('sha256', (string)$this->config->getSystemValue('secret', ''));
	}

	// ── export ────────────────────────────────────────────────────────────────

	private function export(string $uid): array {
		$data = ['secret' => $this->secretFingerprint(), 'node_url' => $this->ownUrl(), 'links' => [], 'shares' => [],
			'unmoved_shares' => [], 'systemtags' => [], 'favorites' => [], 'comments' => [], 'versions' => [],
			'trash' => [], 'activity' => [], 'prefs' => [], 'authtokens' => [], 'folders' => []];
		$storage = $this->storageId($uid);

		// Shares the user made.
		$all = [];
		foreach ($this->rows('share', ['uid_initiator' => $uid]) as $row) {
			$all[(int)$row['id']] = $row;
		}
		$paths = $storage !== null ? $this->pathsFor($storage, array_map(fn ($r) => (int)$r['file_source'], $all)) : [];
		// Federated children of group shares (GroupShareFanoutService), by group share.
		$fanout = [];
		foreach ($this->rows('files_sharding_group_fanout', ['owner' => $uid]) as $f) {
			$child = $all[(int)$f['remote_share_id']] ?? null;
			if ($child !== null) {
				$fanout[(int)$f['group_share_id']][$this->uidOf((string)$f['recipient'])] = ['token' => (string)$child['token'], 'id' => (int)$child['id']];
				unset($all[(int)$f['remote_share_id']]);
			}
		}
		$masterHost = $this->authority($this->sharding()->masterUrl());
		foreach ($all as $id => $row) {
			$path = $paths[(int)$row['file_source']] ?? null;
			$type = (int)$row['share_type'];
			$item = ['path' => $path, 'row' => $row];
			unset($item['row']['id'], $item['row']['parent']);
			if ($path !== null && in_array($type, [3, 4], true)) {
				$data['links'][] = $item;
			} elseif ($path !== null && $type === 0) {
				// A user on this node: a local share; the recipient's folder is its file_target.
				$data['shares'][] = $item + ['kind' => 'user', 'recipient' => (string)$row['share_with'], 'target' => (string)$row['file_target'], 'token' => ''];
			} elseif ($path !== null && $type === 6 && str_contains((string)$row['share_with'], '@')
				&& $this->authority('https://' . substr(strrchr((string)$row['share_with'], '@'), 1)) === $masterHost) {
				// A user on another node of the cluster (user@master): a federated share.
				$data['shares'][] = $item + ['kind' => 'user', 'recipient' => $this->uidOf((string)$row['share_with']), 'target' => '', 'token' => (string)$row['token']];
			} elseif ($path !== null && $type === 1) {
				$members = [];
				foreach ($all as $c) {
					if ((int)$c['share_type'] === 2 && (int)$c['parent'] === $id) {
						$members[(string)$c['share_with']] = (string)$c['file_target'];
					}
				}
				$data['shares'][] = $item + ['kind' => 'group', 'gid' => (string)$row['share_with'], 'local' => $members, 'fanout' => $fanout[$id] ?? []];
			} elseif ($type !== 2) {
				// External servers (federated outside the cluster), circles, ...: not moved.
				$data['unmoved_shares'][] = ['type' => $type, 'with' => (string)$row['share_with'], 'path' => $path ?? (string)$row['file_target']];
			}
		}
		if ($storage === null) {
			return $this->exportUserRows($uid, $data);
		}

		// System tags on the user's files.
		$map = $this->rows('systemtag_object_mapping', ['objecttype' => 'files']);
		$paths = $this->pathsFor($storage, array_column($map, 'objectid'));
		$tags = [];
		foreach ($this->rows('systemtag', []) as $t) {
			$tags[(int)$t['id']] = $t;
		}
		foreach ($map as $m) {
			$p = $paths[(int)$m['objectid']] ?? null;
			$t = $tags[(int)$m['systemtagid']] ?? null;
			if ($p !== null && $t !== null) {
				$data['systemtags'][] = ['path' => $p, 'name' => $t['name'], 'visibility' => (int)$t['visibility'], 'editable' => (int)$t['editable']];
			}
		}

		// Favorites (and other old-style categories) of the user.
		$cats = $this->rows('vcategory', ['uid' => $uid, 'type' => 'files']);
		if ($cats !== []) {
			$byId = array_column($cats, 'category', 'id');
			$objs = $this->rows('vcategory_to_object', ['categoryid' => array_map('intval', array_keys($byId))]);
			$paths = $this->pathsFor($storage, array_column($objs, 'objid'));
			foreach ($objs as $o) {
				if (isset($paths[(int)$o['objid']])) {
					$data['favorites'][] = ['path' => $paths[(int)$o['objid']], 'category' => $byId[$o['categoryid']]];
				}
			}
		}

		// Comments on the user's files.
		$comments = $this->rows('comments', ['object_type' => 'files']);
		$paths = $this->pathsFor($storage, array_column($comments, 'object_id'));
		foreach ($comments as $c) {
			if (isset($paths[(int)$c['object_id']])) {
				$data['comments'][] = ['path' => $paths[(int)$c['object_id']], 'row' => $c];
			}
		}

		// Version records (the version files themselves are in files_versions/, copied with the data).
		if ($this->db->tableExists('files_versions')) {
			$qb = $this->db->getQueryBuilder();
			// mimetype is an id into this node's oc_mimetypes - carried by name.
			$qb->select('v.*', 'f.path', 'm.mimetype AS mime_name')->from('files_versions', 'v')
				->innerJoin('v', 'filecache', 'f', $qb->expr()->eq('f.fileid', 'v.file_id'))
				->leftJoin('v', 'mimetypes', 'm', $qb->expr()->eq('m.id', 'v.mimetype'))
				->where($qb->expr()->eq('f.storage', $qb->createNamedParameter($storage, IQueryBuilder::PARAM_INT)));
			$r = $qb->executeQuery();
			while ($row = $r->fetch()) {
				$path = $row['path'];
				$row['mimetype'] = (string)($row['mime_name'] ?? 'application/octet-stream');
				unset($row['path'], $row['id'], $row['file_id'], $row['mime_name']);
				$data['versions'][] = ['path' => $path, 'row' => $row];
			}
			$r->closeCursor();
		}

		// Activity, with the file each entry is about.
		$act = $this->rows('activity', ['affecteduser' => $uid]);
		$paths = $this->pathsFor($storage, array_map('intval', array_column($act, 'object_id')));
		foreach ($act as $a) {
			$p = $a['object_type'] === 'files' ? ($paths[(int)$a['object_id']] ?? null) : null;
			unset($a['activity_id']);
			$data['activity'][] = ['path' => $p, 'row' => $a];
		}
		return $this->exportUserRows($uid, $data);
	}

	/** State keyed by the user alone. */
	private function exportUserRows(string $uid, array $data): array {
		// The password hash, so a password login keeps working (not the account itself: the new node has one).
		$qb = $this->db->getQueryBuilder();
		$qb->select('password')->from('users')->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)));
		$hash = $qb->executeQuery()->fetchOne();
		$data['pwhash'] = is_string($hash) ? $hash : '';
		foreach ($this->rows('files_trash', ['user' => $uid]) as $row) {
			unset($row['auto_id']);
			$data['trash'][] = $row;
		}
		foreach ($this->config->getAllUserValues($uid) as $app => $keys) {
			foreach ($keys as $key => $value) {
				$skip = self::SKIP_PREFS[$app] ?? [];
				if ($skip === '*' || in_array($key, $skip, true)) {
					continue;
				}
				$data['prefs'][] = [$app, $key, (string)$value];
			}
		}
		foreach ($this->rows('authtoken', ['uid' => $uid]) as $row) {
			if ((int)$row['type'] === 1) {   // permanent: device passwords; not browser sessions
				unset($row['id']);
				$data['authtokens'][] = $row;
			}
		}
		foreach ($this->rows('files_sharding_folders', ['user_id' => $uid]) as $row) {
			unset($row['id']);
			$data['folders'][] = $row;
		}
		return $data;
	}

	// ── import ────────────────────────────────────────────────────────────────

	private function import(string $uid, array $d): string {
		$storage = $this->storageId($uid);
		if ($storage === null) {
			throw new \RuntimeException("No home storage for {$uid} here - scan the user's files first");
		}
		$need = [];
		foreach (['links', 'shares', 'systemtags', 'favorites', 'comments', 'versions', 'activity'] as $k) {
			foreach ($d[$k] ?? [] as $e) {
				if (($e['path'] ?? null) !== null) {
					$need[] = (string)$e['path'];
				}
			}
		}
		$ids = $this->idsFor($storage, $need);
		$missing = 0;
		$n = [];

		if (($d['pwhash'] ?? '') !== '') {
			\OCP\Server::get(\OCA\FilesSharding\Service\LocalUserService::class)->storePasswordHash($uid, (string)$d['pwhash']);
		}

		// Preferences: keep what this node has (the master's provisioning sets name/e-mail/quota).
		$n['prefs'] = 0;
		foreach ($d['prefs'] ?? [] as [$app, $key, $value]) {
			if ($this->config->getUserValue($uid, $app, $key, null) === null) {
				$this->config->setUserValue($uid, $app, $key, $value);
				$n['prefs']++;
			}
		}
		// A first login here must not add the default files to the moved ones.
		if ((int)$this->config->getUserValue($uid, 'login', 'firstLogin', '0') === 0) {
			$this->config->setUserValue($uid, 'login', 'firstLogin', (string)time());
		}

		$this->db->beginTransaction();
		try {
			// Links: same token; a link with that token here is replaced.
			$n['links'] = 0;
			foreach ($d['links'] ?? [] as $l) {
				$fid = $ids[$l['path']] ?? null;
				if ($fid === null) {
					$missing++;
					continue;
				}
				$row = $l['row'];
				$this->delete('share', ['token' => (string)$row['token']]);
				$row['item_source'] = (string)$fid;
				$row['file_source'] = $fid;
				$this->insert('share', $row);
				$n['links']++;
			}

			// System tags: by name; created here if missing.
			$n['tags'] = 0;
			$tagIds = [];
			foreach ($this->rows('systemtag', []) as $t) {
				$tagIds[$t['name'] . "\0" . $t['visibility'] . "\0" . $t['editable']] = (int)$t['id'];
			}
			foreach ($d['systemtags'] ?? [] as $t) {
				$fid = $ids[$t['path']] ?? null;
				if ($fid === null) {
					$missing++;
					continue;
				}
				$k = $t['name'] . "\0" . $t['visibility'] . "\0" . $t['editable'];
				if (!isset($tagIds[$k])) {
					$tagIds[$k] = $this->insert('systemtag', ['name' => $t['name'], 'visibility' => (string)$t['visibility'], 'editable' => (string)$t['editable']]);
				}
				if ($this->rows('systemtag_object_mapping', ['objectid' => (string)$fid, 'objecttype' => 'files', 'systemtagid' => (string)$tagIds[$k]]) === []) {
					$this->insert('systemtag_object_mapping', ['objectid' => (string)$fid, 'objecttype' => 'files', 'systemtagid' => (string)$tagIds[$k]]);
					$n['tags']++;
				}
			}

			// Favorites.
			$n['favorites'] = 0;
			$catIds = array_column($this->rows('vcategory', ['uid' => $uid, 'type' => 'files']), 'id', 'category');
			foreach ($d['favorites'] ?? [] as $f) {
				$fid = $ids[$f['path']] ?? null;
				if ($fid === null) {
					$missing++;
					continue;
				}
				if (!isset($catIds[$f['category']])) {
					$catIds[$f['category']] = $this->insert('vcategory', ['uid' => $uid, 'type' => 'files', 'category' => $f['category']]);
				}
				if ($this->rows('vcategory_to_object', ['objid' => (string)$fid, 'categoryid' => (string)$catIds[$f['category']], 'type' => 'files']) === []) {
					$this->insert('vcategory_to_object', ['objid' => (string)$fid, 'categoryid' => (string)$catIds[$f['category']], 'type' => 'files']);
					$n['favorites']++;
				}
			}

			// Comments: new ids, replies re-linked; a comment already here (same author, time, file) is skipped.
			$n['comments'] = 0;
			$newId = [];
			$comments = $d['comments'] ?? [];
			usort($comments, fn ($a, $b) => (int)$a['row']['id'] <=> (int)$b['row']['id']);
			foreach ($comments as $c) {
				$fid = $ids[$c['path']] ?? null;
				if ($fid === null) {
					$missing++;
					continue;
				}
				$row = $c['row'];
				$old = (int)$row['id'];
				if ($this->rows('comments', ['object_type' => 'files', 'object_id' => (string)$fid, 'actor_id' => (string)$row['actor_id'], 'creation_timestamp' => (string)$row['creation_timestamp']]) !== []) {
					continue;
				}
				unset($row['id']);
				$row['object_id'] = (string)$fid;
				$row['parent_id'] = (string)($newId[(int)$row['parent_id']] ?? 0);
				$row['topmost_parent_id'] = (string)($newId[(int)$row['topmost_parent_id']] ?? 0);
				$newId[$old] = $this->insert('comments', $row);
				$n['comments']++;
			}

			// Version records.
			$n['versions'] = 0;
			if ($this->db->tableExists('files_versions')) {
				foreach ($d['versions'] ?? [] as $v) {
					$fid = $ids[$v['path']] ?? null;
					if ($fid === null) {
						continue;   // a version of a file that is gone
					}
					$row = $v['row'];
					$this->delete('files_versions', ['file_id' => (string)$fid, 'timestamp' => (string)$row['timestamp']]);
					$row['file_id'] = $fid;
					// By name -> this node's id (an id from an export before 1.0.41: the file's own type).
					$row['mimetype'] = is_numeric($row['mimetype'])
						? (string)$this->fileMimeId($fid)
						: (string)\OCP\Server::get(\OCP\Files\IMimeTypeLoader::class)->getId((string)$row['mimetype']);
					$this->insert('files_versions', $row);
					$n['versions']++;
				}
			}

			// Trash bin entries (the files are in files_trashbin/, copied with the data).
			$this->delete('files_trash', ['user' => $uid]);
			foreach ($d['trash'] ?? [] as $row) {
				$this->insert('files_trash', $row);
			}
			$n['trash'] = count($d['trash'] ?? []);

			// Activity: replaces what this node has for the user.
			$n['activity'] = 0;
			if ($this->db->tableExists('activity')) {
				$this->delete('activity', ['affecteduser' => $uid]);
				foreach ($d['activity'] ?? [] as $a) {
					$row = $a['row'];
					if ($row['object_type'] === 'files') {
						$row['object_id'] = (string)($a['path'] !== null ? ($ids[$a['path']] ?? 0) : 0);
					}
					$this->insert('activity', $row);
					$n['activity']++;
				}
			}

			// Device passwords: only usable with the same 'secret' on both nodes.
			$n['device_passwords'] = 0;
			if (($d['secret'] ?? '') === $this->secretFingerprint()) {
				foreach ($d['authtokens'] ?? [] as $row) {
					if ($this->rows('authtoken', ['token' => (string)$row['token']]) === []) {
						$this->insert('authtoken', $row);
						$n['device_passwords']++;
					}
				}
			} elseif (($d['authtokens'] ?? []) !== []) {
				$n['device_passwords'] = 'not copied: the nodes have different secrets';
			}

			// Folder visibility rules.
			$this->delete('files_sharding_folders', ['user_id' => $uid]);
			foreach ($d['folders'] ?? [] as $row) {
				$this->insert('files_sharding_folders', $row);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		// Shares with users and groups: after the commit - they involve the master and the recipients' nodes.
		[$n['shares'], $sharesMissing] = $this->importShares($uid, $d, $ids);
		$missing += $sharesMissing;

		$parts = [];
		foreach ($n as $k => $v) {
			$parts[] = "{$k} {$v}";
		}
		$msg = implode(', ', $parts);
		if ($missing > 0) {
			// Nothing may be lost: the move stops before the old node releases anything.
			throw new \RuntimeException("{$msg}; {$missing} entries for files not found here - the files were not copied or scanned completely");
		}
		$unmoved = $d['unmoved_shares'] ?? [];
		if ($unmoved !== []) {
			$msg .= '; NOT moved, to share again: ' . implode('; ', array_map(
				fn ($s) => $s['path'] . ' with ' . $s['with'], array_slice($unmoved, 0, 20)))
				. (count($unmoved) > 20 ? ' (and ' . (count($unmoved) - 20) . ' more)' : '');
		}
		return $msg;
	}

	// ── shares with users and groups ──────────────────────────────────────────

	/**
	 * Re-create the user's shares with cluster users and groups on this node, each in
	 * the form that fits where the recipient lives now (local share here, federated
	 * share to user@master elsewhere), and have the recipients' records changed in place
	 * (ShareMoveService): same folder, same token where there was one, no notification.
	 * Idempotent: a repeated move finds what it created.
	 * @return array{0:int,1:int} shares placed, entries whose file is missing
	 */
	private function importShares(string $uid, array $d, array $ids): array {
		$sh = $this->sharding();
		$old = rtrim((string)($d['node_url'] ?? ''), '/');
		$new = $this->ownUrl();
		$masterHost = $this->authority($sh->masterUrl());
		$groups = \OCP\Server::get(\OCP\IGroupManager::class);
		$done = 0;
		$missing = 0;
		foreach ($d['shares'] ?? [] as $e) {
			$fid = $ids[$e['path']] ?? null;
			if ($fid === null) {
				$missing++;
				continue;
			}
			$name = basename((string)$e['path']);
			$row = $e['row'];
			$row['item_source'] = (string)$fid;
			$row['file_source'] = $fid;
			$row['parent'] = null;

			if ($e['kind'] === 'user') {
				$this->placeRecipient($uid, (string)$e['recipient'], (string)$e['token'], (string)$e['target'], $row, $fid, $name, $old, $new, $masterHost, null);
				$done++;
				continue;
			}

			// Group share: the group share itself, then each member in the form that fits.
			$gid = (string)$e['gid'];
			$groupId = $this->findShare(['share_type' => '1', 'share_with' => $gid, 'file_source' => (string)$fid])
				?? $this->insert('share', $row);
			// Members: those with an account here, and - from the master, which alone knows
			// where users live - those on other nodes (a silo's group lists only its own).
			$group = $groups->get($gid);
			$members = array_map(fn ($u) => $u->getUID(), $group !== null ? $group->getUsers() : []);
			if ($sh->isMaster()) {
				$remote = \OCP\Server::get(\OCA\FilesSharding\Service\GroupShareFanoutService::class)->remoteMembersForOwner($gid, $new);
			} else {
				$res = \OCP\Server::get(\OCA\FilesSharding\Service\InterServerClient::class)
					->postDirect($sh->masterInternalUrl(), 'internal/group-remote-members', ['gid' => $gid, 'ownerUrl' => $new]);
				if (!is_array($res['members'] ?? null)) {
					throw new \RuntimeException("Could not ask the master for the members of {$gid}");
				}
				$remote = $res['members'];
			}
			foreach (array_unique(array_merge($members, $remote)) as $m) {
				if ($m === $uid) {
					continue;
				}
				$prior = $e['fanout'][$m] ?? null;
				$target = $e['local'][$m] ?? (string)$row['file_target'];
				$this->placeRecipient($uid, $m, (string)($prior['token'] ?? ''), $prior === null ? $target : '', $row, $fid, $name,
					$old, $new, $masterHost, ['gid' => $gid, 'id' => $groupId, 'target' => (string)$row['file_target']]);
			}
			$done++;
		}
		return [$done, $missing];
	}

	/**
	 * One recipient of one share. $token: the federated share's token if the recipient
	 * had one (else ''); $target: the recipient's folder if they had a LOCAL share on the
	 * old node. $group: set for a member of a group share (the group share here).
	 */
	private function placeRecipient(string $uid, string $r, string $token, string $target, array $row, int $fid, string $name,
		string $old, string $new, string $masterHost, ?array $group): void {
		if ($this->livesHere($r)) {
			// Now a local share. The folder they had: their federated record here, else as before.
			$mp = $token !== '' ? $this->mirrorMountpoint($r, $token, $old) : null;
			$mp ??= $target !== '' ? $target : '/' . $name;
			if ($group === null) {
				if ($this->findShare(['share_type' => '0', 'share_with' => $r, 'file_source' => (string)$fid]) === null) {
					$this->insert('share', ['share_type' => 0, 'share_with' => $r, 'file_target' => $mp, 'token' => null, 'accepted' => 1] + $row);
				}
			} elseif ($this->findShare(['share_type' => '2', 'share_with' => $r, 'parent' => (string)$group['id']]) === null) {
				// A member's own row: their folder, and accepted (without it the group share is
				// pending for them - Nextcloud would ask them to accept it).
				$this->insert('share', ['share_type' => 2, 'share_with' => $r, 'parent' => $group['id'], 'file_target' => $mp, 'token' => null, 'accepted' => 1] + $row);
			}
			if ($token !== '') {
				$this->moveRecord(['action' => 'drop', 'user' => $r, 'token' => $token, 'old_remote' => $old]);
			}
			return;
		}
		// Elsewhere: a federated share to user@master, served by this node.
		$federated = $token !== '';
		$token = $federated ? $token : \OCP\Server::get(\OCP\Security\ISecureRandom::class)->generate(15, \OCP\Security\ISecureRandom::CHAR_HUMAN_READABLE);
		$id = $this->findShare(['share_type' => '6', 'token' => $token]);
		if ($id === null) {
			$id = $this->insert('share', ['share_type' => 6, 'share_with' => $r . '@' . $masterHost, 'token' => $token,
				'file_target' => '/' . $name, 'parent' => null] + $row);
		}
		if ($group !== null && $this->rows('files_sharding_group_fanout', ['group_share_id' => (string)$group['id'], 'recipient' => $r . '@' . $masterHost]) === []) {
			$this->insert('files_sharding_group_fanout', ['gid' => $group['gid'], 'group_share_id' => $group['id'], 'node_id' => $fid,
				'recipient' => $r . '@' . $masterHost, 'remote_share_id' => $id, 'owner' => $uid]);
		}
		$this->moveRecord(['action' => $federated ? 'update' : 'insert', 'user' => $r, 'token' => $token, 'old_remote' => $old,
			'new_remote' => $new . '/', 'new_remote_id' => (string)$id, 'name' => $name, 'owner' => $uid,
			'mountpoint' => $target !== '' ? $target : ($group['target'] ?? '/' . $name)]);
	}

	/** @var array<string,bool> */
	private array $here = [];

	private function livesHere(string $r): bool {
		if (!isset($this->here[$r])) {
			$sh = $this->sharding();
			if ($sh->isMaster()) {
				$url = $sh->getUserServer($r)?->getUrl() ?? $sh->masterUrl();
			} else {
				$h = \OCP\Server::get(\OCA\FilesSharding\Service\InterServerClient::class)
					->getDirect($sh->masterInternalUrl(), 'internal/move/' . rawurlencode($r) . '/home');
				if (!is_array($h)) {
					throw new \RuntimeException("Could not ask the master where {$r} lives");
				}
				$url = (string)($h['url'] ?? '') !== '' ? (string)$h['url'] : $sh->masterUrl();
			}
			$this->here[$r] = $sh->isThisNode($url);
		}
		return $this->here[$r];
	}

	/** Have the master (and through it the recipient's node) change the recipient's record. */
	private function moveRecord(array $p): void {
		$sh = $this->sharding();
		if ($sh->isMaster()) {
			$ok = \OCP\Server::get(\OCA\FilesSharding\Service\ShareMoveService::class)->apply($p);
		} else {
			$r = \OCP\Server::get(\OCA\FilesSharding\Service\InterServerClient::class)
				->postDirect($sh->masterInternalUrl(), 'internal/move/share', $p, 'files_sharding', 60);
			$ok = is_array($r) && !empty($r['success']);
		}
		if (!$ok) {
			throw new \RuntimeException("The share record of {$p['user']} could not be changed ({$p['action']}); see the master's nextcloud.log");
		}
	}

	private function mirrorMountpoint(string $r, string $token, string $old): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('mountpoint')->from('share_external')
			->where($qb->expr()->eq('user', $qb->createNamedParameter($r)))
			->andWhere($qb->expr()->eq('share_token', $qb->createNamedParameter($token)))
			->andWhere($qb->expr()->in('remote', $qb->createNamedParameter([$old, $old . '/'], IQueryBuilder::PARAM_STR_ARRAY)));
		$v = $qb->executeQuery()->fetchOne();
		return is_string($v) && $v !== '' ? $v : null;
	}

	private function fileMimeId(int $fid): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('mimetype')->from('filecache')->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fid, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	private function findShare(array $where): ?int {
		$rows = $this->rows('share', $where);
		return $rows === [] ? null : (int)$rows[0]['id'];
	}

	// ── release ───────────────────────────────────────────────────────────────

	private function release(string $uid): string {
		// The links that were moved: those on the user's own files.
		$links = 0;
		$storage = $this->storageId($uid);
		if ($storage !== null) {
			$own = $this->pathsFor($storage, array_map('intval', array_column($this->rows('share', ['uid_initiator' => $uid]), 'file_source')));
			foreach ($this->rows('share', ['uid_initiator' => $uid]) as $row) {
				if (in_array((int)$row['share_type'], [3, 4], true) && isset($own[(int)$row['file_source']])) {
					$links += $this->delete('share', ['id' => (string)$row['id']]);
				}
			}
		}
		// The moved shares with users and groups, directly: an unshare would tell the
		// recipients' nodes to drop records that now point at the new node.
		$shares = 0;
		if ($storage !== null) {
			$masterHost = $this->authority($this->sharding()->masterUrl());
			foreach ($this->rows('share', ['uid_initiator' => $uid]) as $row) {
				$type = (int)$row['share_type'];
				$cluster = $type === 6 && str_contains((string)$row['share_with'], '@')
					&& $this->authority('https://' . substr(strrchr((string)$row['share_with'], '@'), 1)) === $masterHost;
				if (isset($own[(int)$row['file_source']]) && (in_array($type, [0, 1, 2], true) || $cluster)) {
					$shares += $this->delete('share', ['id' => (string)$row['id']]);
				}
			}
			$this->delete('files_sharding_group_fanout', ['owner' => $uid]);
		}
		$tokens = $this->delete('authtoken', ['uid' => $uid]);
		return "removed {$links} links, {$shares} shares, {$tokens} device passwords and sessions";
	}
}
