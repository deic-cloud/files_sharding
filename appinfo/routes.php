<?php

declare(strict_types=1);

return [
	'routes' => [
		// Silo-side token exchange — browser lands here after master redirect
		['name' => 'login#exchange',     'url' => '/login',        'verb' => 'GET'],
		// Access on request for new accounts outside the open domains (public form)
		['name' => 'access_request#show',   'url' => '/access-request', 'verb' => 'GET'],
		['name' => 'access_request#submit', 'url' => '/access-request', 'verb' => 'POST'],
		// Master-side post-login dispatcher — browser lands here (via redirect_url,
		// which survives the SAML/WAYF round-trip) and gets a fresh token + silo bounce
		['name' => 'login#dispatch',     'url' => '/dispatch',     'verb' => 'GET'],
		// Redirect to master login (for users who don't know their silo password)
		['name' => 'login#masterLogin',  'url' => '/master-login', 'verb' => 'GET'],
		// Master-side logout — "Back to login" link clears session before showing login form
		['name' => 'login#logout',       'url' => '/logout',       'verb' => 'GET'],
		// Home-node side of the cluster SSO hop: master-hosted page found no session but
		// the SsoCookie marker named this node → issue a master token, bounce to master's /login
		['name' => 'login#ssoIssue',     'url' => '/sso/issue',    'verb' => 'GET'],
		// Target-node side of the hop for a "require login" public link: validates the
		// token and records the person as a link VISITOR in the session (no account here)
		['name' => 'login#ssoVisit',     'url' => '/sso/visit',    'verb' => 'GET'],
		// Cluster links: <master>/index.php/apps/files_sharding/f/<owner>/<fileid>/<path> — sign
		// the visitor in (dispatch), then `open` on their own node finds their copy of the file
		['name' => 'clusterLink#f',    'url' => '/f/{owner}/{fileid}',        'verb' => 'GET', 'postfix' => 'bare'],
		['name' => 'clusterLink#f',    'url' => '/f/{owner}/{fileid}/{path}', 'verb' => 'GET', 'requirements' => ['path' => '.+']],
		['name' => 'clusterLink#fid',  'url' => '/fid/{fileid}',              'verb' => 'GET'],
		['name' => 'clusterLink#open', 'url' => '/open',                      'verb' => 'GET'],
		// Infrastructure lookups from the trusted infra net (no session; gated by source address)
		['name' => 'trustedNet#userServer', 'url' => '/trusted/user-server', 'verb' => 'GET'],
		// Inter-server calls (no NC session; gated by shared secret)
		['name' => 'internal#clusterLinkResolve', 'url' => '/internal/cluster-link/resolve', 'verb' => 'POST'],
		['name' => 'internal#clusterLinkShares',  'url' => '/internal/cluster-link/shares',  'verb' => 'POST'],
		['name' => 'internal#clusterLinkOwnerFile',      'url' => '/internal/cluster-link/owner-file',       'verb' => 'POST'],
		['name' => 'internal#clusterLinkOwnerFileLocal', 'url' => '/internal/cluster-link/owner-file-local', 'verb' => 'POST'],
		['name' => 'internal#validateToken', 'url' => '/internal/token/validate',     'verb' => 'POST'],
		// Account policy, asked by silos (AccountPolicy)
		['name' => 'internal#restrictedUsers', 'url' => '/internal/restricted-users',   'verb' => 'GET'],
		['name' => 'internal#userWayf',        'url' => '/internal/users/{uid}/wayf',   'verb' => 'GET'],
		// Login clients of the OpenID Connect provider, for pods (OidcClients)
		['name' => 'internal#oidcClientCreate', 'url' => '/internal/oidc/clients',        'verb' => 'POST'],
		['name' => 'internal#oidcClientDelete', 'url' => '/internal/oidc/clients/delete', 'verb' => 'POST'],
		['name' => 'internal#issueToken',    'url' => '/internal/token',             'verb' => 'POST'],
		['name' => 'internal#updateFree',    'url' => '/internal/servers/{id}/free', 'verb' => 'POST'],
		['name' => 'internal#listServers',        'url' => '/internal/servers',                      'verb' => 'GET'],
		['name' => 'internal#searchUsers',        'url' => '/internal/users/search',                 'verb' => 'GET'],
		['name' => 'internal#exportExternalShares','url' => '/internal/users/{userId}/external-shares','verb' => 'GET'],
		['name' => 'internal#proxyShareAccept',    'url' => '/internal/shares/proxy-accept',           'verb' => 'POST'],
		// Share-authority reconcile backstop: master asks an owner silo which share ids are still live
		['name' => 'internal#liveShareIds',        'url' => '/internal/shares/live-ids',               'verb' => 'POST'],
		// Group fan-out (model A): residency resolution (master) + reconcile (any node)
		['name' => 'internal#groupRemoteMembers',  'url' => '/internal/group-remote-members',          'verb' => 'POST'],
		['name' => 'internal#groupShareReconcile', 'url' => '/internal/group-share-reconcile',         'verb' => 'POST'],
		['name' => 'internal#syncShares',          'url' => '/internal/users/{userId}/sync-shares',    'verb' => 'POST'],
		['name' => 'internal#linkToken',           'url' => '/internal/links/{token}',                  'verb' => 'GET'],
		['name' => 'internal#provisionUser',       'url' => '/internal/users/{userId}/provision',       'verb' => 'POST'],
		['name' => 'internal#updateUser',          'url' => '/internal/users/{userId}/update',          'verb' => 'POST'],
		['name' => 'internal#setPasswordHash',     'url' => '/internal/users/{userId}/pwhash',          'verb' => 'POST'],
		['name' => 'internal#deleteUser',          'url' => '/internal/users/{userId}/delete',          'verb' => 'POST'],
		['name' => 'internal#moveList',            'url' => '/internal/move/{userId}/list',             'verb' => 'POST'],
		['name' => 'internal#moveFetch',           'url' => '/internal/move/{userId}/fetch',            'verb' => 'POST'],
		['name' => 'internal#moveExport',          'url' => '/internal/move/{userId}/export',           'verb' => 'POST'],
		['name' => 'internal#moveRelease',         'url' => '/internal/move/{userId}/release',          'verb' => 'POST'],
		['name' => 'internal#moveHome',            'url' => '/internal/move/{userId}/home',             'verb' => 'GET'],
		['name' => 'internal#moveSetHome',         'url' => '/internal/move/{userId}/home',             'verb' => 'POST'],
		['name' => 'internal#moveShare',           'url' => '/internal/move/share',                     'verb' => 'POST'],
		// Certificate downloads (binary responses; session-authenticated)
		['name' => 'x509#downloadCert',   'url' => '/x509/cert',   'verb' => 'GET'],
		['name' => 'x509#downloadKey',    'url' => '/x509/key',    'verb' => 'GET'],
		['name' => 'x509#downloadPkcs12', 'url' => '/x509/pkcs12', 'verb' => 'GET'],
		['name' => 'x509#downloadCa',     'url' => '/x509/ca',     'verb' => 'GET'],
		// The same key for SSH (old service: id_rsa / id_rsa.pub next to cert/key/p12)
		['name' => 'x509#downloadIdRsa',    'url' => '/x509/id_rsa',     'verb' => 'GET'],
		['name' => 'x509#downloadIdRsaPub', 'url' => '/x509/id_rsa.pub', 'verb' => 'GET'],
		// VO membership: group -> newline-separated member X.509 DNs (batch/GridFactory).
		// The silo Apache config rewrites /vos/<group> to this route.
		['name' => 'vo#members', 'url' => '/vos/{gid}', 'verb' => 'GET'],
		// Master-login sudo confirmation (browser redirect flow; session-authenticated)
		['name' => 'login#sudoInitiate', 'url' => '/sudo/initiate', 'verb' => 'GET'],
		['name' => 'login#sudoConfirm',  'url' => '/sudo/confirm',  'verb' => 'GET'],
		['name' => 'login#sudoCallback', 'url' => '/sudo/callback', 'verb' => 'GET'],
	],
	'ocs' => [
		// Servers
		// Rename a public link's token to a user-chosen name (old-service parity)
		['name' => 'api#setLinkName',  'url' => '/api/v1/link-name',        'verb' => 'PUT'],
		['name' => 'api#setLinkRequireLogin', 'url' => '/api/v1/link-require-login', 'verb' => 'PUT'],
		// One-click mount of a public link into the visitor's own files
		['name' => 'api#saveShare',    'url' => '/api/v1/save-share',       'verb' => 'POST'],
		['name' => 'api#copyShare',    'url' => '/api/v1/copy-share',       'verb' => 'POST'],
		['name' => 'api#getServers',   'url' => '/api/v1/servers',          'verb' => 'GET'],
		// Accounts restricted to known addresses (admin only)
		['name' => 'api#getRestrictedUsers', 'url' => '/api/v1/restricted-users', 'verb' => 'GET'],
		['name' => 'api#setRestrictedUsers', 'url' => '/api/v1/restricted-users', 'verb' => 'PUT'],
		// Access requests of new accounts outside the open domains (admin only, master)
		['name' => 'api#getAccessRequests',   'url' => '/api/v1/access-requests',               'verb' => 'GET'],
		['name' => 'api#decideAccessRequest', 'url' => '/api/v1/access-requests/{uid}/{decision}', 'verb' => 'POST'],
		['name' => 'api#addServer',    'url' => '/api/v1/servers',          'verb' => 'POST'],
		['name' => 'api#updateServer', 'url' => '/api/v1/servers/{id}',     'verb' => 'PUT'],
		['name' => 'api#deleteServer', 'url' => '/api/v1/servers/{id}',     'verb' => 'DELETE'],
		// updateFree is handled by InternalController (plain, public, shared-secret)
		// ['name' => 'api#updateFree', ...]  ← removed; use /internal/servers/{id}/free

		// User→silo assignment
		['name' => 'api#listUsers',      'url' => '/api/v1/users',                 'verb' => 'GET'],
		['name' => 'api#getUserServer',  'url' => '/api/v1/users/{userId}/server', 'verb' => 'GET'],
		['name' => 'api#setUserServer',  'url' => '/api/v1/users/{userId}/server', 'verb' => 'PUT'],
		['name' => 'api#getUserAccess',  'url' => '/api/v1/users/{userId}/access', 'verb' => 'GET'],
		['name' => 'api#setUserAccess',  'url' => '/api/v1/users/{userId}/access', 'verb' => 'PUT'],

		// Token endpoints moved to InternalController (plain routes above)

		// Federation proxy — master proxies OCS share requests to the correct silo
		['name' => 'api#federationLookup', 'url' => '/api/v1/federation/user', 'verb' => 'GET'],

		// Folder visibility rules
		['name' => 'api#getFolders',    'url' => '/api/v1/folders',        'verb' => 'GET'],
		// SSH access (rsync/scp/sftp): the addresses it is allowed from
		['name' => 'api#getSshAccess',  'url' => '/api/v1/ssh-access',     'verb' => 'GET'],
		['name' => 'api#setSshAccess',  'url' => '/api/v1/ssh-access',     'verb' => 'PUT'],
		['name' => 'api#addFolder',     'url' => '/api/v1/folders',        'verb' => 'POST'],
		['name' => 'api#updateFolder',  'url' => '/api/v1/folders/{id}',   'verb' => 'PUT'],
		['name' => 'api#deleteFolder',  'url' => '/api/v1/folders/{id}',   'verb' => 'DELETE'],

		// X.509 client certificate DNs (personal)
		['name' => 'api#getX509Dns',   'url' => '/api/v1/x509',           'verb' => 'GET'],
		['name' => 'api#addX509Dn',    'url' => '/api/v1/x509',           'verb' => 'POST'],
		// Certificate generation — specific paths before the {index} wildcard
		['name' => 'api#generateCert', 'url' => '/api/v1/x509/generate',  'verb' => 'POST'],
		// Device password of the user's own choosing (field injected into Settings → Security)
		['name' => 'devicePassword#create', 'url' => '/api/v1/device-password', 'verb' => 'POST'],
		['name' => 'api#getCertInfo',  'url' => '/api/v1/x509/certinfo',  'verb' => 'GET'],
		['name' => 'api#deleteCertKey','url' => '/api/v1/x509/certkey',   'verb' => 'DELETE'],
		['name' => 'api#deleteX509Dn', 'url' => '/api/v1/x509/{index}',   'verb' => 'DELETE'],
		// Sudo status / token (read-only; for JS status display and auto-fill)
		['name' => 'api#sudoStatus', 'url' => '/api/v1/sudo/status', 'verb' => 'GET'],
		['name' => 'api#sudoToken',  'url' => '/api/v1/sudo/token',  'verb' => 'GET'],
		// Group-share fan-out child ids to hide in the sidebar (js/group-share-hide.js)
		['name' => 'api#groupFanoutShares', 'url' => '/api/v1/group-fanout-shares', 'verb' => 'GET'],
	],
];
