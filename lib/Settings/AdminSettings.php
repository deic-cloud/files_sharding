<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Settings;

use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\Settings\ISettings;
use OCP\Util;

class AdminSettings implements ISettings {
	public function __construct(
		private IConfig $config,
	) {
	}

	public function getForm(): TemplateResponse {
		Util::addScript('files_sharding', 'admin');
		return new TemplateResponse('files_sharding', 'admin', [
			// This node's own entry in the server registry (config.php), 0 = not set
			'own_server_id' => (int)$this->config->getSystemValue('files_sharding_server_id', 0),
		]);
	}

	public function getSection(): string {
		return 'files-sharding';
	}

	public function getPriority(): int {
		return 50;
	}
}
