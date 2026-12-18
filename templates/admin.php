<?php
/** @var OCP\IL10N $l */
/** @var array $_ */
?>
<div id="fsh-admin" class="section">
<!-- ── Access requests ─────────────────────────────────────────────── -->
<h3>Access requests</h3>
<p class="settings-hint" id="fsh-ar-hint"></p>
<ul id="fsh-ar-list" style="margin-bottom:1.5em;padding:0;list-style:none"></ul>

<!-- ── Accounts restricted to known addresses ─────────────────────── -->
<h3>Accounts restricted to known addresses</h3>
<p class="settings-hint">These accounts can only be used from the addresses below - in the browser and over WebDAV, also with device passwords. Use it for the admin account, privileged service accounts and test accounts. The addresses are the <code>adminips</code> setting in config.php; the list is kept on the master and applies on every server.</p>
<p id="fsh-ru-addresses" style="margin-bottom:.5em"></p>
<ul id="fsh-ru-list" style="margin-bottom:.5em;padding:0;list-style:none"></ul>
<form id="fsh-ru-form" style="display:flex;gap:.5em;align-items:flex-end;flex-wrap:wrap;margin-bottom:1.5em">
 <label>Account (user ID)<br><input type="text" id="fsh-ru-uid" placeholder="test-user" style="width:260px"></label>
 <button type="submit" class="primary">Add</button>
</form>

<!-- ── Servers ─────────────────────────────────────────────────────── -->
<h3>Data servers</h3>
<p class="settings-hint">The servers that hold users' files. Each user lives on one of them (their home server).
<?php if ($_['own_server_id'] > 0): ?>This server is ID <strong><?php p($_['own_server_id']); ?></strong> (<code>files_sharding_server_id</code> in config.php).
<?php else: ?><strong>This server has no ID</strong>: set <code>files_sharding_server_id</code> in config.php to its ID below.<?php endif; ?></p>
<table id="fsh-servers" data-own-id="<?php p($_['own_server_id']); ?>" style="width:100%;border-collapse:collapse;margin-bottom:1em">
 <thead>
  <tr>
   <th title="The server's ID in the registry; each server's config.php names its own ID (files_sharding_server_id)">ID</th>
   <th title="Public address of the server; users' browsers, sync and WebDAV clients connect here">URL</th>
   <th title="Address on the internal network, used for calls between the servers (empty: the public URL)">Internal URL</th>
   <th title="Subject of the server's certificate, for calls between the servers authenticated by certificate">X.509 DN</th>
   <th title="Where the server is, for information">Site</th>
   <th title="New users whose ID matches this pattern get this server as their home server">User regex</th>
   <th title="Free disk space in the server's data folder, in GB, reported by the server itself every hour. — : no report received">Free (GB)</th><th></th>
  </tr>
 </thead>
 <tbody></tbody>
</table>

<details style="margin-bottom:1.5em">
 <summary style="cursor:pointer;font-weight:bold">Add / edit server</summary>
 <form id="fsh-server-form" style="display:grid;grid-template-columns:1fr 1fr;gap:.5em 1em;margin-top:.5em;max-width:700px">
  <input type="hidden" id="fsh-server-id" value="">
  <label>URL<br><input type="url" id="fsh-s-url" placeholder="https://data1.example.org" style="width:100%"></label>
  <label>Internal URL (optional)<br><input type="url" id="fsh-s-iurl" placeholder="http://10.0.0.2" style="width:100%"></label>
  <label>X.509 DN (optional)<br><input type="text" id="fsh-s-dn" placeholder="CN=data1,O=Example" style="width:100%"></label>
  <label>Site (optional)<br><input type="text" id="fsh-s-site" placeholder="Copenhagen" style="width:100%"></label>
  <label style="grid-column:1/-1">Description (optional)<br><input type="text" id="fsh-s-desc" placeholder="Primary Copenhagen server" style="width:100%"></label>
  <label style="grid-column:1/-1">
   User regex (optional PCRE, e.g. <code>/@sdu\.dk$/</code>)<br>
   <input type="text" id="fsh-s-regex" placeholder="/@example\.org$/" style="width:100%;font-family:monospace">
   <small>When set, new users whose ID matches are auto-assigned here (if no server matches, the one with the most free space is used).</small>
  </label>
  <div style="grid-column:1/-1">
   <button type="submit" class="primary">Save server</button>
   <button type="button" id="fsh-server-cancel" style="margin-left:.5em">Cancel</button>
  </div>
 </form>
</details>

<!-- ── User assignment overview ─────────────────────────────────────── -->
<h3>Users' home servers</h3>
<div style="display:flex;gap:.5em;align-items:center;margin-bottom:.5em;flex-wrap:wrap">
 <label>Filter by server:
  <select id="fsh-list-server" style="width:220px">
   <option value="0">All servers</option>
  </select>
 </label>
 <button id="fsh-list-reload" type="button">Reload</button>
 <span id="fsh-list-info" style="color:var(--color-text-maxcontrast,#888);font-size:.9em"></span>
</div>
<table id="fsh-users" style="width:100%;border-collapse:collapse;margin-bottom:.5em">
 <thead>
  <tr><th>User ID</th><th>Server</th><th>Site</th><th>Access</th><th></th></tr>
 </thead>
 <tbody><tr><td colspan="5" style="text-align:center;padding:.5em;color:var(--color-text-maxcontrast,#888)">Loading…</td></tr></tbody>
</table>
<div id="fsh-list-pages" style="display:flex;gap:.3em;margin-bottom:1.5em"></div>

<!-- ── Assign / move a user ─────────────────────────────────────────── -->
<h3>Assign / move a user</h3>
<div style="display:flex;gap:.5em;align-items:flex-end;flex-wrap:wrap;margin-bottom:.5em">
 <label>User ID<br><input type="text" id="fsh-user-id" placeholder="alice@sdu.dk" style="width:220px"></label>
 <label>Server<br>
  <select id="fsh-user-server" style="width:260px">
   <option value="">(unassigned)</option>
  </select>
 </label>
 <label>Access<br>
  <select id="fsh-user-access">
   <option value="0">Read-write</option>
   <option value="1">Read-only</option>
  </select>
 </label>
 <button id="fsh-user-lookup" type="button">Look up</button>
 <button id="fsh-user-save" type="button" class="primary" disabled>Save</button>
</div>
<p id="fsh-user-msg" style="color:var(--color-error,red);min-height:1.2em"></p>

<!-- ── Regex tester ─────────────────────────────────────────────────── -->
<h3>Auto-assignment preview</h3>
<p class="settings-hint">Enter a user ID to see which server the automatic placement would pick.</p>
<div style="display:flex;gap:.5em;align-items:flex-end;flex-wrap:wrap;margin-bottom:.5em">
 <label>User ID<br><input type="text" id="fsh-test-uid" placeholder="alice@sdu.dk" style="width:220px"></label>
 <button id="fsh-test-btn" type="button">Preview assignment</button>
</div>
<p id="fsh-test-result" style="min-height:1.2em;font-style:italic"></p>

<p id="fsh-admin-status" style="color:var(--color-error,red);min-height:1.2em"></p>
</div>

<style>
#fsh-servers th, #fsh-servers td,
#fsh-users th, #fsh-users td { padding:.3em .6em; border-bottom:1px solid var(--color-border,#ddd); text-align:left; vertical-align:top; }
#fsh-servers th, #fsh-users th { font-weight:bold; background:var(--color-background-dark,#f4f4f4); }
#fsh-servers .fsh-regex { font-family:monospace; font-size:.85em; word-break:break-all; color:var(--color-text-maxcontrast,#555); }
#fsh-list-pages button { min-width:2em; }
</style>
