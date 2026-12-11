/* global SIAMigration */
(function () {
	'use strict';

	var S = SIAMigration, t = S.i18n;
	var $ = function (sel, root) { return (root || document).querySelector(sel); };
	var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
	var sleep = function (ms) { return new Promise(function (r) { setTimeout(r, ms); }); };

	/** POST to admin-ajax. Retries network/server errors so long jobs survive hiccups. */
	function post(action, data, tries) {
		tries = tries === undefined ? 6 : tries;
		var fd = data instanceof FormData ? data : new FormData();
		if (!(data instanceof FormData)) {
			Object.keys(data || {}).forEach(function (k) {
				var v = data[k];
				if (Array.isArray(v)) { v.forEach(function (x) { fd.append(k + '[]', x); }); } else { fd.append(k, v); }
			});
		}
		fd.append('action', 'sia_migration_' + action);
		fd.append('nonce', S.nonce);
		return fetch(S.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) {
				return r.text().then(function (txt) {
					var json;
					try { json = JSON.parse(txt); } catch (e) {
						var err = new Error('HTTP ' + r.status + ': ' + txt.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300));
						err.retry = true;
						throw err;
					}
					if (!json.success) {
						var e2 = new Error((json.data && json.data.message) || 'Unknown error');
						e2.retry = false;
						throw e2;
					}
					return json.data;
				});
			})
			.catch(function (err) {
				if (err.retry === false || tries <= 1) { throw err; }
				setMessage(t.retrying);
				return sleep(3000 * (7 - tries)).then(function () { return post(action, data, tries - 1); });
			});
	}

	// ---------- Backup ----------
	var progress = $('#sc-progress'), notice = $('#sc-notice'), startBtn = $('#sc-start');
	var startedAt = 0, timerId = null;

	function setMessage(msg) { var m = $('.sc-message', progress); if (m) { m.textContent = msg; } }

	function showProgress(st) {
		progress.hidden = false;
		$('.sc-bar-fill', progress).style.width = st.progress + '%';
		$('.sc-percent', progress).textContent = Math.floor(st.progress) + '%';
		setMessage(st.message);
	}

	function tick() {
		var s = Math.round((Date.now() - startedAt) / 1000);
		$('.sc-elapsed', progress).textContent = Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
	}

	function showNotice(html, isError) {
		notice.hidden = false;
		notice.className = isError ? 'sc-is-error' : '';
		notice.innerHTML = html;
	}

	function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

	function refreshList() {
		return post('list', {}).then(function (d) { $('#sc-list').innerHTML = d.html; });
	}

	function runJob(id) {
		S.currentJob = id;
		startBtn.disabled = true;
		notice.hidden = true;
		startedAt = Date.now();
		timerId = setInterval(tick, 1000);
		var loop = function () {
			return post('step', { id: id }).then(function (st) {
				if (st.status === 'busy') { return sleep(2000).then(loop); }
				showProgress(st);
				if (st.status === 'done') { return st; }
				return loop();
			});
		};
		return loop().then(function (st) {
			clearInterval(timerId);
			progress.hidden = true;
			showNotice('<strong>' + esc(st.message) + '</strong> <code>' + esc(st.meta.file) + '</code>');
			return refreshList();
		}).catch(function (err) {
			clearInterval(timerId);
			if (err && err.cancelled) { return; }
			showNotice('<strong>' + esc(t.failed) + '</strong> ' + esc(err.message), true);
			progress.hidden = true;
			post('cancel', { id: id }).catch(function () {});
		}).then(function () {
			startBtn.disabled = false;
		});
	}

	var full = $('#sc-full'), partsBox = $('.sc-parts');
	function syncFull() {
		var boxes = $$('input[name="parts[]"]');
		if (full.checked) { boxes.forEach(function (b) { b.checked = true; }); }
		partsBox.classList.toggle('sc-disabled', full.checked);
		boxes.forEach(function (b) { b.disabled = full.checked; });
	}
	if (full) {
		full.addEventListener('change', syncFull);
		$$('input[name="parts[]"]').forEach(function (b) {
			b.addEventListener('change', function () {
				if ($$('input[name="parts[]"]:checked').length === 5) { full.checked = true; syncFull(); }
			});
		});
		syncFull();
	}

	if (startBtn) {
		startBtn.addEventListener('click', function () {
			var parts = $$('input[name="parts[]"]:checked').map(function (b) { return b.value; });
			if (!parts.length) { alert(t.chooseOne); return; }
			startBtn.disabled = true;
			showProgress({ progress: 0, message: '…' });
			post('start', { parts: parts, excludes: $('#sc-excludes').value }, 1).then(function (st) {
				showProgress(st);
				return runJob(st.id);
			}).catch(function (err) {
				progress.hidden = true;
				startBtn.disabled = false;
				showNotice('<strong>' + esc(t.failed) + '</strong> ' + esc(err.message), true);
			});
		});
	}

	var cancelBtn = $('#sc-cancel');
	if (cancelBtn) {
		cancelBtn.addEventListener('click', function () {
			if (!confirm(t.confirmCancel)) { return; }
			post('cancel', { id: S.currentJob || S.activeJob }).then(function () { location.reload(); });
		});
	}

	// Resume a job that was running when the page was closed.
	if (S.activeJob) {
		showProgress({ progress: 0, message: '…' });
		runJob(S.activeJob);
	}

	// ---------- Backup list actions ----------
	document.addEventListener('click', function (e) {
		var row = e.target.closest && e.target.closest('tr[data-file]');
		if (!row) { return; }
		var file = row.getAttribute('data-file');

		if (e.target.closest('.sc-download')) {
			var del = $('.sc-delete', row), note = $('.sc-row-note', row);
			setTimeout(function () { del.classList.add('sc-highlight'); note.hidden = false; note.textContent = t.downloaded; }, 1500);
		}
		if (e.target.closest('.sc-delete')) {
			if (!confirm(t.confirmDelete)) { return; }
			post('delete', { file: file }, 1).then(refreshList).catch(function (err) { alert(err.message); });
		}
		if (e.target.closest('.sc-restore')) {
			if (!confirm(t.confirmRestore)) { return; }
			var btn = e.target.closest('.sc-restore');
			btn.disabled = true;
			post('restore', { file: file }, 1).then(function (d) {
				window.location.href = d.url;
			}).catch(function (err) { btn.disabled = false; alert(err.message); });
		}
	});

	// ---------- Chunked upload ----------
	var upBtn = $('#sc-upload-btn'), upBox = $('#sc-upload-progress');
	if (upBtn) {
		upBtn.addEventListener('click', function () {
			var file = $('#sc-file').files[0];
			if (!file) { return; }
			if (!/\.siapkg$/i.test(file.name)) { alert(t.notScpkg); return; }
			var uid = Math.random().toString(36).slice(2) + Date.now().toString(36);
			upBtn.disabled = true;
			upBox.hidden = false;
			var setUp = function (done) {
				var pct = file.size ? done / file.size * 100 : 100;
				$('.sc-bar-fill', upBox).style.width = pct + '%';
				$('.sc-percent', upBox).textContent = Math.floor(pct) + '%';
				$('.sc-message', upBox).textContent = t.uploading + ' ' + file.name;
			};
			var send = function (offset) {
				setUp(offset);
				var fd = new FormData();
				fd.append('uid', uid);
				fd.append('offset', offset);
				fd.append('total', file.size);
				fd.append('name', file.name);
				fd.append('chunk', file.slice(offset, offset + S.chunk), 'chunk');
				return post('upload', fd).then(function (d) {
					if (d.done) { return d; }
					return send(d.offset);
				});
			};
			send(0).then(function (d) {
				setUp(file.size);
				$('.sc-message', upBox).textContent = t.uploaded + ' ' + d.file;
				return refreshList();
			}).catch(function (err) {
				$('.sc-message', upBox).textContent = t.failed + ' ' + err.message;
			}).then(function () { upBtn.disabled = false; });
		});
	}
})();
