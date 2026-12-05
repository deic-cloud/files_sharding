<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Service;

use OCP\App\IAppManager;
use OCP\IConfig;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The node-side half of moving a user to another home node (Command\MoveUser).
 *
 * Files: the user's folder in the data directory (files, files_versions,
 * files_trashbin, files_accounting, ...) is copied as it is on disk, so received
 * shares (mounts, not files) are not copied. listDirs() and openTar() serve the
 * old node's side over internal endpoints; the new node compares and fetches.
 *
 * App state: every app that keeps per-user state on the node ships a command
 * class named UserMove (occ <app>:user-move export|import|release <user> [file]),
 * registered in its info.xml. moveCommands() finds them; runMove() runs one in
 * this process, so the old node can run its exports from an internal endpoint.
 */
class UserMoveService {
	/** Top-level folders of a user's data folder that are never copied. */
	public const SKIP_TOP = ['cache', 'uploads'];

	public function __construct(
		private IConfig         $config,
		private IAppManager     $appManager,
		private LoggerInterface $logger,
	) {
	}

	public function dataDir(): string {
		return rtrim((string)$this->config->getSystemValue('datadirectory', \OC::$SERVERROOT . '/data'), '/');
	}

	/** The user's folder in the data directory (may not exist yet). */
	public function userDir(string $uid): string {
		if ($uid === '' || $uid === '.' || $uid === '..' || str_contains($uid, '/') || str_contains($uid, "\0")) {
			throw new \InvalidArgumentException('Invalid user id');
		}
		return $this->dataDir() . '/' . $uid;
	}

	/** A path relative to the user's folder, checked: no absolute path, no '..'. */
	public function safeRel(string $rel): string {
		$rel = trim($rel, '/');
		if ($rel === '') {
			return '';
		}
		foreach (explode('/', $rel) as $seg) {
			if ($seg === '' || $seg === '.' || $seg === '..' || str_contains($seg, "\0")) {
				throw new \InvalidArgumentException('Invalid path');
			}
		}
		if (in_array(explode('/', $rel)[0], self::SKIP_TOP, true)) {
			throw new \InvalidArgumentException('Path not copied');
		}
		return $rel;
	}

	/**
	 * Entries of one folder: name => [type 'd'|'f', size, mtime]. Symbolic links and
	 * special files are left out; so are the SKIP_TOP folders at the top. Null if the
	 * folder does not exist.
	 */
	public function listDir(string $uid, string $rel): ?array {
		$dir = $this->userDir($uid) . ($rel === '' ? '' : '/' . $this->safeRel($rel));
		if (!is_dir($dir) || is_link($dir)) {
			return null;
		}
		$out = [];
		$dh = opendir($dir);
		if ($dh === false) {
			return null;
		}
		while (($name = readdir($dh)) !== false) {
			if ($name === '.' || $name === '..' || ($rel === '' && in_array($name, self::SKIP_TOP, true))) {
				continue;
			}
			$p = $dir . '/' . $name;
			if (is_link($p)) {
				continue;
			}
			$st = @stat($p);
			if ($st === false) {
				continue;
			}
			if (is_dir($p)) {
				$out[$name] = ['d', 0, 0];
			} elseif (is_file($p)) {
				$out[$name] = ['f', (int)$st['size'], (int)$st['mtime']];
			}
		}
		closedir($dh);
		return $out;
	}

	/**
	 * Several folders at once, for the wire: names are rawurlencoded (file names need
	 * not be valid UTF-8, JSON must be). rel => list of [name, type, size, mtime], or
	 * null for a missing folder.
	 */
	public function listDirs(string $uid, array $rels): array {
		$out = [];
		foreach ($rels as $rel) {
			$rel = rawurldecode((string)$rel);
			$entries = $this->listDir($uid, $rel);
			if ($entries === null) {
				$out[rawurlencode($rel)] = null;
				continue;
			}
			$list = [];
			foreach ($entries as $name => [$t, $size, $mtime]) {
				$list[] = [rawurlencode((string)$name), $t, $size, $mtime];
			}
			$out[rawurlencode($rel)] = $list;
		}
		return $out;
	}

	public function tarBinary(): string {
		foreach (['/usr/bin/tar', '/bin/tar', '/usr/local/bin/tar'] as $t) {
			if (is_executable($t)) {
				return $t;
			}
		}
		return 'tar';
	}

	/**
	 * A tar stream (resource) of the given files (relative paths), read by the caller.
	 * The list goes to tar in a file, not on its stdin: tar starts writing before it
	 * has read all names, and a full pipe both ways would block.
	 */
	public function openTar(string $uid, array $rels) {
		$base = $this->userDir($uid);
		$listFile = tempnam(sys_get_temp_dir(), 'fsmove');
		$names = '';
		foreach ($rels as $rel) {
			$rel = $this->safeRel((string)$rel);
			if ($rel !== '' && is_file($base . '/' . $rel) && !is_link($base . '/' . $rel)) {
				$names .= $rel . "\0";
			}
		}
		file_put_contents($listFile, $names);
		$err = tempnam(sys_get_temp_dir(), 'fsmoveerr');
		$proc = proc_open(
			[$this->tarBinary(), '-c', '-f', '-', '-C', $base, '--null', '--no-recursion', '-T', $listFile],
			[0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $err, 'w']],
			$pipes,
		);
		if (!is_resource($proc)) {
			@unlink($listFile);
			@unlink($err);
			throw new \RuntimeException('Could not start tar');
		}
		// Clean up once the response has been sent and tar has finished.
		register_shutdown_function(static function () use ($proc, $pipes, $listFile, $err): void {
			@fclose($pipes[1]);
			@proc_close($proc);
			@unlink($listFile);
			@unlink($err);
		});
		return $pipes[1];
	}

	/**
	 * Unpack a tar stream into the user's folder. Returns tar's error output ('' = fine).
	 * @param resource $in
	 */
	public function extractTar(string $uid, $in): string {
		$base = $this->userDir($uid);
		if (!is_dir($base)) {
			mkdir($base, 0770, true);
		}
		$err = tempnam(sys_get_temp_dir(), 'fsmoveerr');
		$proc = proc_open(
			[$this->tarBinary(), '-x', '-f', '-', '-C', $base],
			[0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $err, 'w']],
			$pipes,
		);
		if (!is_resource($proc)) {
			@unlink($err);
			throw new \RuntimeException('Could not start tar');
		}
		stream_copy_to_stream($in, $pipes[0]);
		fclose($pipes[0]);
		$code = proc_close($proc);
		$msg = trim((string)file_get_contents($err));
		@unlink($err);
		return $code === 0 ? '' : ($msg !== '' ? $msg : "tar exit code {$code}");
	}

	/** Remove a file or a folder with everything in it (never follows links). */
	public function remove(string $path): void {
		if (is_link($path) || is_file($path)) {
			@unlink($path);
			return;
		}
		if (!is_dir($path)) {
			return;
		}
		foreach (scandir($path) ?: [] as $n) {
			if ($n !== '.' && $n !== '..') {
				$this->remove($path . '/' . $n);
			}
		}
		@rmdir($path);
	}

	/** app id => UserMove command class, for the apps enabled on this node. */
	public function moveCommands(): array {
		$out = [];
		foreach ($this->appManager->getEnabledApps() as $app) {
			$info = $this->appManager->getAppInfo($app);
			foreach ((array)($info['commands'] ?? []) as $cls) {
				if (is_string($cls) && str_ends_with($cls, '\\UserMove')) {
					$out[$app] = $cls;
				}
			}
		}
		ksort($out);
		// The core state (files_sharding) is imported first: other apps may look up
		// what it brings (tags, for meta_data).
		if (isset($out['files_sharding'])) {
			$out = ['files_sharding' => $out['files_sharding']] + $out;
		}
		return $out;
	}

	/**
	 * Run <app>:user-move <action> <uid> [file] in this process.
	 * @return array{0:int,1:string} exit code, output
	 */
	public function runMove(string $app, string $action, string $uid, string $file = ''): array {
		$cls = $this->moveCommands()[$app] ?? null;
		if ($cls === null) {
			return [1, "{$app}: no user-move command"];
		}
		try {
			$this->appManager->loadApp($app);
			/** @var \Symfony\Component\Console\Command\Command $cmd */
			$cmd = \OCP\Server::get($cls);
			$args = ['action' => $action, 'user' => $uid];
			if ($file !== '') {
				$args['file'] = $file;
			}
			$out = new BufferedOutput();
			$code = $cmd->run(new ArrayInput($args), $out);
			return [$code, trim($out->fetch())];
		} catch (\Throwable $e) {
			$this->logger->error("files_sharding: {$app}:user-move {$action} {$uid} failed: " . $e->getMessage(), ['exception' => $e]);
			return [1, $e->getMessage()];
		}
	}

	/**
	 * Old node: run every app's export. app => ['code', 'output', 'data' (decoded JSON)].
	 */
	public function exportAll(string $uid): array {
		$out = [];
		foreach (array_keys($this->moveCommands()) as $app) {
			$file = tempnam(sys_get_temp_dir(), 'fsmovex');
			[$code, $msg] = $this->runMove($app, 'export', $uid, $file);
			$data = $code === 0 ? json_decode((string)file_get_contents($file), true) : null;
			@unlink($file);
			$out[$app] = ['code' => $code, 'output' => $msg, 'data' => $data];
		}
		return $out;
	}

	/** Old node: run every app's release. app => ['code', 'output']. */
	public function releaseAll(string $uid): array {
		$out = [];
		foreach (array_keys($this->moveCommands()) as $app) {
			[$code, $msg] = $this->runMove($app, 'release', $uid);
			$out[$app] = ['code' => $code, 'output' => $msg];
		}
		return $out;
	}
}
