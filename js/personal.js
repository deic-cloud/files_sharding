(function() {
'use strict';
const token = () => OC.requestToken;
const base  = '/ocs/v2.php/apps/files_sharding/api/v1';
const status = (msg, ok) => {
  const el = document.getElementById('fsh-personal-status');
  el.textContent = msg;
  el.style.color = ok ? 'var(--color-success,green)' : 'var(--color-error,red)';
};

async function ocsCall(method, path, body) {
  const opts = {
    method,
    headers: { 'OCS-APIREQUEST': 'true', 'requesttoken': token(), 'Content-Type': 'application/json' },
  };
  if (body) opts.body = JSON.stringify(body);
  const r = await fetch(base + path + (path.includes('?') ? '&' : '?') + 'format=json', opts);
  return r.json();
}

function e(s) { return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

// ── Folder rules ──────────────────────────────────────────────────────────────

async function loadFolders() {
  const d = await ocsCall('GET', '/folders');
  const folders = d.ocs?.data?.folders || [];
  const tb = document.querySelector('#fsh-folders tbody');
  tb.innerHTML = '';
  folders.forEach(f => {
    const tr = document.createElement('tr');
    const checked  = f.hide_from_clients ? 'checked' : '';
    const locked   = f.locked_by && f.locked_by !== '';
    const cbAttrs  = locked ? `${checked} disabled title="Set by ${e(f.locked_by)}"` : `${checked} data-id="${f.id}" class="fsh-hide-toggle" title="Hide from sync clients (mirall / ownCloud desktop)"`;
    const delCell  = locked
      ? `<td><button type="button" class="button icon-password" disabled aria-label="Managed by ${e(f.locked_by)}" title="Managed by ${e(f.locked_by)}" style="cursor:default"></button></td>`
      : `<td><button data-id="${f.id}" class="fsh-del-folder button icon-delete" type="button" title="Remove" aria-label="Remove"></button></td>`;
    tr.innerHTML = `
      <td><code>${e(f.folder)}</code></td>
      <td>${e(f.only_from || '(any)')}</td>
      <td class="fsh-hide-cell"><input type="checkbox" ${cbAttrs}></td>
      ${delCell}`;
    tb.appendChild(tr);
  });
}

document.getElementById('fsh-folders').addEventListener('change', async ev => {
  const cb = ev.target.closest('.fsh-hide-toggle');
  if (!cb) return;
  const r = await ocsCall('PUT', '/folders/' + cb.dataset.id, { hideFromClients: cb.checked });
  if (r.ocs?.meta?.status !== 'ok') {
    cb.checked = !cb.checked; // revert on failure
    status(r.ocs?.meta?.message || 'Error', false);
  }
});

document.getElementById('fsh-folders').addEventListener('click', async ev => {
  const btn = ev.target.closest('.fsh-del-folder');
  if (!btn) return;
  const r = await ocsCall('DELETE', '/folders/' + btn.dataset.id);
  if (r.ocs?.meta?.status === 'ok') { await loadFolders(); status('Removed.', true); }
  else status(r.ocs?.meta?.message || 'Error', false);
});

document.getElementById('fsh-folder-form').addEventListener('submit', async ev => {
  ev.preventDefault();
  const folder          = document.getElementById('fsh-f-folder').value.trim();
  const onlyFrom        = document.getElementById('fsh-f-from').value.trim();
  const hideFromClients = document.getElementById('fsh-f-hide').checked;
  if (!folder) { status('Folder path is required', false); return; }
  const r = await ocsCall('POST', '/folders', { folder, onlyFrom, hideFromClients });
  if (r.ocs?.meta?.status === 'ok') {
    document.getElementById('fsh-f-folder').value = '';
    document.getElementById('fsh-f-from').value   = '';
    document.getElementById('fsh-f-hide').checked = false;
    await loadFolders();
    status('Rule added.', true);
  } else {
    status(r.ocs?.meta?.message || 'Error', false);
  }
});

// ── X.509 DNs ─────────────────────────────────────────────────────────────────

async function loadDns() {
  const d = await ocsCall('GET', '/x509');
  const dns = d.ocs?.data?.dns || [];
  const ul = document.getElementById('fsh-dns');
  ul.innerHTML = '';
  if (dns.length === 0) {
    ul.innerHTML = '<li style="color:var(--color-text-maxcontrast,#888)">No DNs stored.</li>';
    return;
  }
  dns.forEach(entry => {
    const li = document.createElement('li');
    li.innerHTML = '<code>' + e(entry.dn) + '</code>'
      + '<button data-index="' + entry.index + '" class="fsh-del-dn button icon-delete" type="button" title="Remove" aria-label="Remove"></button>';
    ul.appendChild(li);
  });
}

document.getElementById('fsh-dns').addEventListener('click', async ev => {
  const btn = ev.target.closest('.fsh-del-dn');
  if (!btn) return;
  const r = await ocsCall('DELETE', '/x509/' + btn.dataset.index);
  if (r.ocs?.meta?.status === 'ok') { await loadDns(); status('Removed.', true); }
  else status(r.ocs?.meta?.message || 'Error', false);
});

document.getElementById('fsh-dn-form').addEventListener('submit', async ev => {
  ev.preventDefault();
  const dn = document.getElementById('fsh-dn-value').value.trim();
  if (!dn) { status('DN is required', false); return; }
  const r = await ocsCall('POST', '/x509', { dn });
  if (r.ocs?.meta?.status === 'ok') {
    document.getElementById('fsh-dn-value').value = '';
    await loadDns();
    status('DN added.', true);
  } else {
    status(r.ocs?.meta?.message || 'Error', false);
  }
});

// ── Certificate generation ─────────────────────────────────────────────────────

const certBase = OC.generateUrl('/apps/files_sharding');

function renderCertInfo(info) {
  const div = document.getElementById('fsh-cert-info');
  const del = document.getElementById('fsh-cert-delete');
  if (!info || !info.exists) {
    div.innerHTML = '<p style="color:var(--color-text-maxcontrast,#888)">No certificate generated yet.</p>';
    del.style.display = 'none';
    return;
  }
  const keyWarning = info.key_ok === false
    ? '<p style="color:var(--color-error-text,#8A0000)">The private key of this certificate can no longer be read (the server secret has changed). Generate a new certificate before signing or logging in with it.</p>'
    : '';
  div.innerHTML = `
    <dl>
      <dt>Subject</dt><dd><code>${e(info.dn)}</code></dd>
      <dt>Expires</dt><dd>${e(info.expires)}</dd>
    </dl>${keyWarning}
    <div class="fsh-cert-downloads">
      <a class="button" href="${certBase}/x509/cert" download="usercert.pem">Download certificate (PEM)</a>
      <a class="button" href="${certBase}/x509/key"  download="userkey.pem">Download private key (PEM)</a>
      <a class="button" href="${certBase}/x509/pkcs12" download="usercert.p12">Download PKCS#12</a>
      <a class="button" href="${certBase}/x509/id_rsa" download="id_rsa" title="The same key, for ssh (chmod 600)">Download SSH key (id_rsa)</a>
      <a class="button" href="${certBase}/x509/id_rsa.pub" download="id_rsa.pub" title="Paste into authorized_keys, e.g. in a pod">Download SSH public key (id_rsa.pub)</a>
    </div>
    <p class="fsh-cert-ca">Your personal certificate is signed by the ${info.ca_name ? e(info.ca_name) + ' ' : ''}certificate authority (CA).</p>
    <div class="fsh-cert-downloads">
      <a class="button" href="${certBase}/x509/ca" download="ca_cert.pem">Download the CA certificate (PEM)</a>
    </div>`;
  del.style.display = '';
}

async function loadCertInfo() {
  const d = await ocsCall('GET', '/x509/certinfo');
  renderCertInfo(d.ocs?.data || null);
  loadSsh();
}

document.getElementById('fsh-cert-generate').addEventListener('click', async () => {
  const days = parseInt(document.getElementById('fsh-cert-days').value, 10) || 365;
  const btn = document.getElementById('fsh-cert-generate');
  btn.disabled = true;
  btn.textContent = 'Generating…';
  const r = await ocsCall('POST', '/x509/generate', { days });
  btn.disabled = false;
  btn.textContent = 'Generate certificate';
  if (r.ocs?.meta?.status === 'ok') {
    await loadCertInfo();
    status('Certificate generated.', true);
  } else {
    status(r.ocs?.meta?.message || 'Certificate generation failed', false);
  }
});

document.getElementById('fsh-cert-delete').addEventListener('click', async () => {
  if (!confirm('Delete your certificate and private key? This cannot be undone.')) return;
  const r = await ocsCall('DELETE', '/x509/certkey');
  if (r.ocs?.meta?.status === 'ok') {
    renderCertInfo(null);
    status('Certificate deleted.', true);
  } else {
    status(r.ocs?.meta?.message || 'Error', false);
  }
});

// ── SSH access (rsync, scp, sftp) ─────────────────────────────────────────────

function renderSsh(d) {
  const from = (d && d.allowed_from) || '';
  document.getElementById('fsh-ssh-from').value = from.split(',').filter(Boolean).join(', ');
  document.getElementById('fsh-ssh-nokey').style.display = d && d.has_key ? 'none' : '';
  const usage = document.getElementById('fsh-ssh-usage');
  if (from === '' || !(d && d.has_key)) {
    usage.style.display = 'none';
    return;
  }
  const host = 'data@' + window.location.hostname;
  if (d.expired) {
    usage.innerHTML = '<p style="color:var(--color-error-text,#8A0000)">Your certificate expired on ' + e(d.expires)
      + ': SSH access is off until you generate it again (same key).</p>';
    usage.style.display = '';
    return;
  }
  usage.innerHTML = '<p>On for: <code>' + e(from) + '</code>, until your certificate expires on ' + e(d.expires) + '. Log in as <code>' + e(host) + '</code> with your key, e.g.:</p>'
    + '<pre>rsync -av -e "ssh -i id_rsa" results/ ' + e(host) + ':results/\n'
    + 'scp -i id_rsa data.tar ' + e(host) + ':\n'
    + 'sftp -i id_rsa ' + e(host) + '</pre>';
  usage.style.display = '';
}

async function loadSsh() {
  const d = await ocsCall('GET', '/ssh-access');
  renderSsh(d.ocs?.data || null);
}

// "+ My IP" (folder rules, SSH access): add the address this browser comes from to the field
// named by data-target - not saved until the form is submitted
document.querySelectorAll('.fsh-myip').forEach((btn) => btn.addEventListener('click', function() {
  const ip = this.dataset.clientIp || '';
  const input = document.getElementById(this.dataset.target);
  const list = input.value.split(',').map((x) => x.trim()).filter(Boolean);
  if (ip !== '' && !list.some((x) => x === ip || x.split('/')[0] === ip)) {
    list.push(ip);
    input.value = list.join(', ');
  }
  input.focus();
}));

document.getElementById('fsh-ssh-form').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const r = await ocsCall('PUT', '/ssh-access', { allowedFrom: document.getElementById('fsh-ssh-from').value });
  if (r.ocs?.meta?.status === 'ok') {
    await loadSsh();
    status(r.ocs.data.allowed_from ? 'SSH access saved.' : 'SSH access is off.', true);
  } else {
    status(r.ocs?.data?.message || r.ocs?.meta?.message || 'Error', false);
  }
});

// ── Identity confirmation (sudo) ───────────────────────────────────────────

const sudoStatusEl = document.getElementById('fsh-sudo-status');

let sudoCachedToken = sessionStorage.getItem('fsh_sudo_token') || '';

async function loadSudoStatus() {
  if (!sudoStatusEl) return;
  const d = await ocsCall('GET', '/sudo/status');
  const confirmed = d.ocs?.data?.confirmed;
  const expiresIn = d.ocs?.data?.expires_in || 0;
  if (confirmed) {
    const mins = Math.ceil(expiresIn / 60);
    sudoStatusEl.textContent = `Confirmed (expires in ${mins} min)`;
    sudoStatusEl.style.color = 'var(--color-success,green)';
    await fetchSudoToken();
  } else {
    sudoStatusEl.textContent = 'Not confirmed.';
    sudoStatusEl.style.color = 'var(--color-text-maxcontrast,#888)';
    sudoCachedToken = '';
    sessionStorage.removeItem('fsh_sudo_token');
  }
}

async function fetchSudoToken() {
  if (sudoCachedToken) return;
  const d = await ocsCall('GET', '/sudo/token');
  const t = d.ocs?.data?.token || '';
  if (t) {
    sudoCachedToken = t;
    sessionStorage.setItem('fsh_sudo_token', t);
  }
}


loadFolders();
loadDns();
loadCertInfo();
if (sudoStatusEl) loadSudoStatus();
})();
