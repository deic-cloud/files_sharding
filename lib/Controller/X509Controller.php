<?php

declare(strict_types=1);

namespace OCA\FilesSharding\Controller;

use OCA\FilesSharding\Service\CertificateService;
use OCP\AppFramework\Controller;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Serves certificate and key file downloads for the logged-in user.
 * Plain (non-OCS) controller so we can return binary file responses.
 */
class X509Controller extends Controller {
	public function __construct(
		string                     $appName,
		IRequest                   $request,
		private CertificateService $certificateService,
		private IUserSession       $userSession,
		private IConfig            $config,
		private IAppConfig         $appConfig,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Whose cert/key to serve. Normally the logged-in user. As a trusted-caller
	 * path (the old chooser getkey.php): when the request is authenticated as the
	 * trusted user (user_pods 'trustedUser', e.g. "cloud", or the legacy
	 * 'vlantrusteduser') AND originates on the trusted VLAN, a $user query param
	 * selects any user's cert/key. Otherwise a foreign $user is refused ('').
	 */
	private function targetUserId(string $user): string {
		$current = $this->userSession->getUser()?->getUID() ?? '';
		if ($user === '' || $user === $current) {
			return $current;
		}
		$trustedUser = trim($this->appConfig->getValueString('user_pods', 'trustedUser', ''))
			?: trim($this->config->getSystemValue('vlantrusteduser', ''));
		// The trusted caller ('cloud') runs a batch-server POD on the user-pod VLAN
		// (e.g. 10.2.24.9) and authenticates via its X.509 client cert. X.509 auth
		// is only ever expected from the pod VLAN (uservlannet, 10.2.): inter-server
		// trust on this system is the shared secret, NOT X.509, so there is no reason
		// to accept X.509-mediated impersonation from the infra net (trustednet, 10.0.).
		$net = trim($this->config->getSystemValue('uservlannet', ''));
		$ip = $this->request->getRemoteAddress();
		$onTrustedNet = ($net !== '' && str_starts_with($ip, $net)) || $ip === '127.0.0.1' || $ip === '::1';
		if ($current !== '' && $current === $trustedUser && $onTrustedNet) {
			return $user;
		}
		return '';
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function downloadCert(string $user = ''): Response {
		$userId = $this->targetUserId($user);
		$pem    = $this->certificateService->getCertPem($userId);
		if ($pem === '') {
			$r = new Response();
			$r->setStatus(404);
			return $r;
		}
		return new DataDownloadResponse($pem, 'usercert.pem', 'application/x-pem-file');
	}

	/**
	 * The certificate of the CA that signs users' certificates (system config
	 * my_ca_certificate) — public; needed to verify connections that use those
	 * certificates, e.g. to a database in a container. Public, as on the old
	 * service (the old URL /my_ca_cert.pem redirects here).
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	public function downloadCa(): Response {
		$path = $this->config->getSystemValueString('my_ca_certificate', '');
		$pem = ($path !== '' && is_readable($path)) ? (string)file_get_contents($path) : '';
		if (!str_contains($pem, 'BEGIN CERTIFICATE')) {
			$r = new Response();
			$r->setStatus(404);
			return $r;
		}
		return new DataDownloadResponse($pem, 'ca_cert.pem', 'application/x-pem-file');
	}

	/** The certificate's key as an SSH private key (same key, the name ssh expects). */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function downloadIdRsa(): Response {
		$pem = $this->certificateService->getKeyPem($this->userSession->getUser()?->getUID() ?? '');
		if ($pem === '') {
			$r = new Response();
			$r->setStatus(404);
			return $r;
		}
		// application/octet-stream: with application/x-pem-file browsers save it as id_rsa.pem
		return new DataDownloadResponse($pem, 'id_rsa', 'application/octet-stream');
	}

	/** The matching OpenSSH public key, for authorized_keys. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function downloadIdRsaPub(): Response {
		$uid = $this->userSession->getUser()?->getUID() ?? '';
		$pub = $this->certificateService->getSshPublicKey($uid, $uid);
		if ($pub === '') {
			$r = new Response();
			$r->setStatus(404);
			return $r;
		}
		return new DataDownloadResponse($pub, 'id_rsa.pub', 'text/plain');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function downloadKey(string $user = ''): Response {
		$userId = $this->targetUserId($user);
		$pem    = $this->certificateService->getKeyPem($userId);
		if ($pem === '') {
			$r = new Response();
			$r->setStatus(404);
			return $r;
		}
		return new DataDownloadResponse($pem, 'userkey.pem', 'application/x-pem-file');
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function downloadPkcs12(string $user = ''): Response {
		$userId = $this->targetUserId($user);
		$p12    = $this->certificateService->getPkcs12($userId);
		if ($p12 === '') {
			$r = new Response();
			$r->setStatus(404);
			return $r;
		}
		return new DataDownloadResponse($p12, 'usercert.p12', 'application/x-pkcs12');
	}
}
