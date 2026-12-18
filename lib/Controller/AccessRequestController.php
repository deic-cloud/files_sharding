<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Controller;

use OCA\FilesSharding\Service\AccessRequestService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Defaults;
use OCP\IRequest;

/** The public form a gated new account fills in (see AccessRequestService). */
class AccessRequestController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private AccessRequestService $access,
		private Defaults $defaults,
	) {
		parent::__construct($appName, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	public function show(string $t = ''): TemplateResponse {
		return $this->page($t, '');
	}

	#[PublicPage]
	public function submit(string $t = '', string $reason = '', string $contact = '', string $email = ''): TemplateResponse {
		$uid = $this->access->uidFromToken($t);
		if ($uid === null || $this->access->state($uid) !== AccessRequestService::STATE_PENDING) {
			return $this->page($t, '');
		}
		if (trim($reason) === '' || trim($contact) === '' || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
			return $this->page($t, 'Please fill in all three fields, with a valid e-mail address.', compact('reason', 'contact', 'email'));
		}
		$this->access->submit($uid, $reason, $contact, $email);
		return $this->page($t, '');
	}

	private function page(string $t, string $error, array $values = []): TemplateResponse {
		$uid = $this->access->uidFromToken($t);
		$r = $uid !== null ? $this->access->describe($uid) : null;
		return new TemplateResponse('files_sharding', 'access_request', [
			'service' => $this->defaults->getName(),
			'request' => $r,
			'token' => $t,
			'error' => $error,
			'values' => $values + ['reason' => $r['reason'] ?? '', 'contact' => $r['contact'] ?? '', 'email' => $r['email'] ?? ''],
		], 'guest');
	}
}
