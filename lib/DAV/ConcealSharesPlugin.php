<?php

declare(strict_types=1);

namespace OCA\FilesSharding\DAV;

use OCA\Files_Sharing\ISharedMountPoint;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\INode;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * Received shares (local and federated) are not part of the default WebDAV
 * surface for a user's own external clients (sync clients, curl, WebDAV mounts):
 * syncing a share is a conscious act (the /sharingin addresses), never a default.
 * Added only when ConcealGrantsWrapperListener::applies() (same gate as the grant
 * concealment). See Application::concealSharesFromDavClients().
 *
 * Done at the WebDAV level, as on the old service - the filesystem is set up
 * completely, so Nextcloud's mount cache (oc_mounts) keeps the user's share
 * mounts. (The earlier mount filter hid them during filesystem setup, and core
 * then recorded that reduced picture in oc_mounts: every WebDAV request wiped the
 * user's share entries, and the web UI's lookups by file id failed.)
 *
 * - Any request whose path, or MOVE/COPY destination, lies inside a received share
 *   is answered 404.
 * - Multistatus answers (PROPFIND, REPORT) lose the entries of received shares
 *   (and anything in them).
 */
class ConcealSharesPlugin extends ServerPlugin {
	private ?Server $server = null;
	/** @var array<string, true> Sabre paths (no leading/trailing slash) of hidden nodes in this PROPFIND */
	private array $hidden = [];

	public function __construct(private LoggerInterface $logger) {
	}

	public function initialize(Server $server): void {
		$this->server = $server;
		$server->on('beforeMethod:*', [$this, 'beforeMethod'], 40);
		$server->on('propFind', [$this, 'propFind'], 10);
		$server->on('beforeMultiStatus', [$this, 'beforeMultiStatus']);
	}

	public function beforeMethod(RequestInterface $request, ResponseInterface $response): void {
		if ($this->insideShare($request->getPath())) {
			throw new NotFound('Not found');
		}
		$dest = $request->getHeader('Destination');
		if ($dest !== null && $dest !== '' && in_array($request->getMethod(), ['MOVE', 'COPY'], true)) {
			try {
				$destPath = $this->server->calculateUri($dest);
			} catch (\Throwable) {
				return;
			}
			if ($this->insideShare($destPath)) {
				throw new NotFound('Not found');
			}
		}
	}

	public function propFind(PropFind $propFind, INode $node): void {
		if (self::isShareNode($node)) {
			$this->hidden[trim($propFind->getPath(), '/')] = true;
		}
	}

	/**
	 * Drop the hidden entries from the multistatus answer. The entries may be a
	 * lazy generator (streamed answers): propFind() above runs for each node as
	 * it is produced, so the check after each item sees its verdict.
	 */
	public function beforeMultiStatus(&$fileProperties): void {
		$inner = $fileProperties;
		$fileProperties = (function () use ($inner) {
			foreach ($inner as $key => $entry) {
				$href = trim((string)($entry['href'] ?? ''), '/');
				if (isset($this->hidden[$href])) {
					continue;
				}
				yield $key => $entry;
			}
		})();
	}

	/** Does $path (a Sabre path) lie in a received share? Checks the nearest existing node. */
	private function insideShare(string $path): bool {
		$path = trim($path, '/');
		try {
			while ($path !== '') {
				if ($this->server->tree->nodeExists($path)) {
					return self::isShareNode($this->server->tree->getNodeForPath($path));
				}
				$cut = strrpos($path, '/');
				$path = $cut === false ? '' : substr($path, 0, $cut);
			}
		} catch (\Throwable $e) {
			$this->logger->debug('files_sharding: ConcealSharesPlugin: ' . $e->getMessage());
		}
		return false;
	}

	private static function isShareNode(INode $node): bool {
		if (!method_exists($node, 'getFileInfo')) {
			return false;
		}
		try {
			$mount = $node->getFileInfo()->getMountPoint();
		} catch (\Throwable) {
			return false;
		}
		return $mount instanceof ISharedMountPoint;
	}
}
