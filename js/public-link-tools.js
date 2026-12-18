/**
 * Public link pages: addresses for scripts, next to the stock download controls.
 *  - Above the file list: the current folder as a zip - a link (no password) or
 *    a curl command (password), with a copy button.
 *  - "Copy download link" in a file's menu and in the toolbar of a selection:
 *    <service>/public/<token>/<path> (a folder: ?accept=zip). Works with curl
 *    and in a browser, whichever server holds the files.
 *  - "Open with DICOM Viewer" is not offered on link pages.
 * Uses the files app's registries (window._nc_files_scope.v4_0); if an update
 * reshapes them, nothing is added and the stock page is untouched.
 * Data: initial state files_sharding/public_link_tools (PublicLinkToolsListener).
 */
;(function () {
	'use strict'
	var st
	try {
		st = OCP.InitialState.loadState('files_sharding', 'public_link_tools')
	} catch (e) {
		return
	}
	if (!st || !st.token) { return }

	function tr(s) { return (window.t ? window.t('files_sharding', s) : s) }
	function segs(path) { return String(path || '').split('/').filter(Boolean).map(encodeURIComponent).join('/') }
	function publicUrl(path, isFolder) {
		var p = segs(path)
		var u = st.base + '/public/' + encodeURIComponent(st.token) + '/' + p
		return isFolder ? u + (p ? '/' : '') + '?accept=zip' : u
	}
	function zipUrl(path) {
		if (st.password) { return publicUrl(path, true) }
		var u = st.base + '/shared/' + encodeURIComponent(st.token) + '?download'
		return (path && path !== '/') ? u + '&path=' + encodeURIComponent(path) : u
	}
	function curl(url, out) {
		return 'curl -L --location-trusted -u x:PASSWORD ' + (out ? '-o "' + out + '" ' : '-O ') + '"' + url + '"'
	}
	function copy(text) {
		var done = function () { if (window.OC && OC.Notification) { OC.Notification.showTemporary(tr('Copied to the clipboard')) } }
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done, function () { window.prompt(tr('Copy:'), text) })
		} else {
			window.prompt(tr('Copy:'), text)
		}
	}
	function nodeLink(node) {
		var isFolder = node.type === 'folder'
		var url = publicUrl(node.path, isFolder)
		return st.password ? curl(url, isFolder ? (node.basename || 'folder') + '.zip' : '') : url
	}

	var downloadIcon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="currentColor"><path d="M5,20H19V18H5M19,9H15V3H9V9H5L12,16L19,9Z"/></svg>'
	var copyIcon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="currentColor"><path d="M19,21H8V7H19M19,5H8A2,2 0 0,0 6,7V21A2,2 0 0,0 8,23H19A2,2 0 0,0 21,21V7A2,2 0 0,0 19,5M16,1H4A2,2 0 0,0 2,3V17H4V3H16V1Z"/></svg>'
	var linkIcon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M3.9,12C3.9,10.29 5.29,8.9 7,8.9H11V7H7A5,5 0 0,0 2,12A5,5 0 0,0 7,17H11V15.1H7C5.29,15.1 3.9,13.71 3.9,12M8,13H16V11H8V13M17,7H13V8.9H17C18.71,8.9 20.1,10.29 20.1,12C20.1,13.71 18.71,15.1 17,15.1H13V17H17A5,5 0 0,0 22,12A5,5 0 0,0 17,7Z" /></svg>'

	function drawHeader(el, folder) {
		if (!el) { return }
		var path = (folder && folder.path) || '/'
		var name = (path === '/' || path === '') ? (st.name || st.token) : ((folder && folder.basename) || st.token)
		var value = st.password ? curl(zipUrl(path), name + '.zip') : zipUrl(path)
		el.innerHTML = ''
		var box = document.createElement('div')
		box.className = 'fsh-dl'
		// A download icon in place of a text label; its title says what the address is.
		// Without a password it is itself the download link.
		var label = document.createElement(st.password ? 'span' : 'a')
		label.className = 'fsh-dl-icon'
		label.title = st.password ? tr('Download as Zip archive (curl command)') : tr('Download as Zip archive')
		label.setAttribute('aria-label', label.title)
		label.innerHTML = downloadIcon
		if (!st.password) { label.href = value }
		// The address as plain text (a link without a password), not an input field.
		var shown = document.createElement(st.password ? 'code' : 'a')
		shown.className = 'fsh-dl-url'
		shown.textContent = value
		shown.title = (st.password ? tr('Download as Zip archive (curl command)') : tr('Download as Zip archive')) + ': ' + value
		if (!st.password) { shown.href = value }
		var btn = document.createElement('button')
		btn.type = 'button'
		btn.className = 'fsh-dl-copy'
		btn.title = st.password ? tr('Copy command') : tr('Copy link')
		btn.setAttribute('aria-label', btn.title)
		btn.innerHTML = copyIcon
		btn.addEventListener('click', function () {
			copy(value)
			btn.textContent = '\u2713'
			setTimeout(function () { btn.innerHTML = copyIcon }, 1200)
		})
		box.appendChild(label)
		box.appendChild(shown)
		box.appendChild(btn)
		if (st.password) {
			var hint = document.createElement('span')
			hint.className = 'fsh-dl-hint'
			hint.textContent = tr('Replace PASSWORD by the link\'s password. Single files: "Copy download link" in a file\'s menu.')
			box.appendChild(hint)
		}
		el.appendChild(box)
	}

	// decodeURIComponent anchor: keeps minifiers from dropping the block.
	decodeURIComponent('')

	function install() {
		var scope = window._nc_files_scope && window._nc_files_scope.v4_0
		if (!scope || !scope.fileActions || typeof scope.fileActions.set !== 'function') { return false }
		Array.from(scope.fileActions.keys()).forEach(function (id) {
			if (/dicom/i.test(id)) { scope.fileActions.delete(id) }
		})
		if (!scope.fileActions.has('fsh-copy-download-link')) {
			scope.fileActions.set('fsh-copy-download-link', {
				id: 'fsh-copy-download-link',
				displayName: function () { return tr('Copy download link') },
				iconSvgInline: function () { return linkIcon },
				enabled: function (ctx) { return !!(ctx && ctx.nodes && ctx.nodes.length > 0) },
				exec: function (ctx) { copy(nodeLink(ctx.nodes[0])); return Promise.resolve(null) },
				execBatch: function (ctx) {
					copy(ctx.nodes.map(nodeLink).join('\n'))
					return Promise.resolve(ctx.nodes.map(function () { return null }))
				},
				order: 31,
			})
		}
		if (st.folder && scope.fileListHeaders && !scope.fileListHeaders.has('fsh-download-address')) {
			var lastEl = null
			scope.fileListHeaders.set('fsh-download-address', {
				id: 'fsh-download-address',
				order: 5,
				enabled: function () { return true },
				render: function (el, folder) { lastEl = el; drawHeader(el, folder) },
				updated: function (folder) { drawHeader(lastEl, folder) },
			})
		}
		return true
	}
	// The files app and other apps register while the page loads: try now, again
	// when the page has loaded (the DICOM action may come late).
	install()
	window.addEventListener('DOMContentLoaded', install)
	window.addEventListener('load', function () { install(); setTimeout(install, 1500) })
})()
