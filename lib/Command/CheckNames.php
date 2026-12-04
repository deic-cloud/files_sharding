<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Command;

use OCP\Files\IFilenameValidator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * File names written past Nextcloud (SSH access, ssh/sd_transfer_www): reads NUL-separated paths
 * on stdin. A name in decomposed Unicode (NFD, as macOS may send it) is renamed to the composed
 * form (NFC) - the scanner skips NFD names; a file replaces an existing composed one (sent again).
 * Prints, one per line, the paths whose names Nextcloud still refuses (IFilenameValidator: e.g. a
 * backslash, .htaccess, *.part, not UTF-8): those files stay on disk but are not shown.
 */
class CheckNames extends Command {
	public function __construct(private IFilenameValidator $validator) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('files_sharding:check-names')
			->setDescription('Compose decomposed file names and list names Nextcloud cannot show (NUL-separated paths on stdin)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$paths = array_filter(explode("\0", (string)stream_get_contents(STDIN)), 'strlen');
		// Deepest first, so renaming a folder does not invalidate the paths below it.
		usort($paths, fn ($a, $b) => substr_count($b, '/') <=> substr_count($a, '/'));
		foreach ($paths as $path) {
			if (is_link($path) || !file_exists($path)) {
				continue;
			}
			$dir = dirname($path);
			$name = basename($path);
			if (!mb_check_encoding($name, 'UTF-8')) {
				$output->writeln($path);
				continue;
			}
			if (class_exists(\Normalizer::class)) {
				$nfc = \Normalizer::normalize($name, \Normalizer::FORM_C);
				if (is_string($nfc) && $nfc !== $name) {
					// A file sent again under its decomposed name replaces the composed one (same file).
					if ((!file_exists("$dir/$nfc") || (is_file($path) && is_file("$dir/$nfc"))) && rename($path, "$dir/$nfc")) {
						$name = $nfc;
					} else {
						$output->writeln("$path (decomposed Unicode; on macOS use rsync --iconv=utf-8-mac,utf-8)");
						continue;
					}
				}
			}
			if (!$this->validator->isFilenameValid($name)) {
				$output->writeln("$dir/$name");
			}
		}
		return 0;
	}
}
