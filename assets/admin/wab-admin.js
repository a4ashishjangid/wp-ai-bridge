(function () {
	'use strict';

	var lastFocusedElement = null;
	var pendingConfirmAction = null;
	var toolsCurrentPage = 1;

	function renderToolsView(resetPage) {
		if (resetPage) {
			toolsCurrentPage = 1;
		}
		var searchInput = document.getElementById('wab-tool-search');
		var filterSelect = document.getElementById('wab-tool-filter');
		var countBadge = document.getElementById('wab-tool-count');
		var perPageEl = document.getElementById('wab-tools-per-page');
		var pageInfoEl = document.getElementById('wab-tools-page-info');
		var pageNumEl = document.getElementById('wab-tools-page-num');
		var prevBtn = document.getElementById('wab-tools-prev');
		var nextBtn = document.getElementById('wab-tools-next');
		var rows = document.querySelectorAll('#wab-tools-table tbody tr[data-wab-tool-row="1"]');
		if (!rows.length) {
			return;
		}
		var query = searchInput ? String(searchInput.value || '').toLowerCase().trim() : '';
		var mode = filterSelect ? String(filterSelect.value || 'all') : 'all';
		var perPage = perPageEl ? parseInt(perPageEl.value, 10) : 15;
		if (isNaN(perPage) || perPage < 0) {
			perPage = 15;
		}

		var matched = [];
		for (var i = 0; i < rows.length; i++) {
			var row = rows[i];
			var hay = row.getAttribute('data-wab-search') || '';
			var isExposed = row.getAttribute('data-wab-exposed') === '1';
			var isReadonly = row.getAttribute('data-wab-readonly') === '1';

			var matchesQuery = !query || hay.indexOf(query) !== -1;
			var matchesMode = true;
			if (mode === 'exposed') {
				matchesMode = isExposed;
			} else if (mode === 'closed') {
				matchesMode = !isExposed;
			} else if (mode === 'readonly') {
				matchesMode = isReadonly;
			} else if (mode === 'write') {
				matchesMode = !isReadonly;
			}

			if (matchesQuery && matchesMode) {
				matched.push(row);
			} else {
				row.hidden = true;
			}
		}

		var totalMatched = matched.length;
		var totalPages = perPage === 0 ? 1 : Math.max(1, Math.ceil(totalMatched / perPage));
		if (toolsCurrentPage > totalPages) {
			toolsCurrentPage = totalPages;
		}
		if (toolsCurrentPage < 1) {
			toolsCurrentPage = 1;
		}

		var startIdx = perPage === 0 ? 0 : (toolsCurrentPage - 1) * perPage;
		var endIdx = perPage === 0 ? totalMatched : Math.min(totalMatched, startIdx + perPage);

		for (var j = 0; j < matched.length; j++) {
			matched[j].hidden = !(j >= startIdx && j < endIdx);
		}

		if (countBadge) {
			countBadge.textContent = totalMatched + ' / ' + rows.length;
		}
		if (pageInfoEl) {
			pageInfoEl.textContent = totalMatched === 0
				? 'Showing 0 of 0'
				: 'Showing ' + (startIdx + 1) + '–' + endIdx + ' of ' + totalMatched;
		}
		if (pageNumEl) {
			var pageTpl = (window.wabAdminL10n && window.wabAdminL10n.pageOf) ? window.wabAdminL10n.pageOf : 'Page %1$d of %2$d';
			pageNumEl.textContent = pageTpl.replace('%1$d', String(toolsCurrentPage)).replace('%2$d', String(totalPages));
		}
		if (prevBtn) {
			prevBtn.disabled = toolsCurrentPage <= 1;
		}
		if (nextBtn) {
			nextBtn.disabled = toolsCurrentPage >= totalPages;
		}

		var selectAll = document.getElementById('wab-tools-select-all');
		if (selectAll) {
			selectAll.checked = false;
		}
	}

	function openDialog(dialog, trigger) {
		if (!dialog) {
			return;
		}
		lastFocusedElement = trigger || document.activeElement;
		if (typeof dialog.showModal === 'function') {
			if (!dialog.open) {
				dialog.showModal();
			}
		} else {
			dialog.setAttribute('open', 'open');
		}
	}

	function closeDialog(dialog) {
		if (!dialog) {
			return;
		}
		if (typeof dialog.close === 'function') {
			if (dialog.open) {
				dialog.close();
			}
		} else {
			dialog.removeAttribute('open');
		}
		if (lastFocusedElement && typeof lastFocusedElement.focus === 'function') {
			lastFocusedElement.focus();
		}
		lastFocusedElement = null;
	}

	function requestConfirmation(message, trigger, onConfirm) {
		var dialog = document.getElementById('wab-confirm-dialog');
		var msgEl = document.getElementById('wab-confirm-dialog-message');
		if (!dialog || !msgEl || typeof dialog.showModal !== 'function') {
			if (window.confirm(message)) {
				onConfirm();
			}
			return;
		}
		msgEl.textContent = message;
		pendingConfirmAction = onConfirm;
		openDialog(dialog, trigger);
	}

	function filterToolsTable() {
		renderToolsView(true);
	}

	document.addEventListener('click', function (event) {
		var confirmBtn = event.target.closest ? event.target.closest('[data-wab-confirm]') : null;
		if (confirmBtn) {
			if (confirmBtn.getAttribute('data-wab-confirmed') === '1') {
				confirmBtn.removeAttribute('data-wab-confirmed');
			} else {
				var message = confirmBtn.getAttribute('data-wab-confirm');
				if (message) {
					event.preventDefault();
					requestConfirmation(message, confirmBtn, function () {
						confirmBtn.setAttribute('data-wab-confirmed', '1');
						confirmBtn.click();
					});
					return;
				}
			}
		}

		if (event.target && event.target.id === 'wab-confirm-dialog-cancel') {
			pendingConfirmAction = null;
			closeDialog(document.getElementById('wab-confirm-dialog'));
			return;
		}

		if (event.target && event.target.id === 'wab-confirm-dialog-ok') {
			var action = pendingConfirmAction;
			pendingConfirmAction = null;
			closeDialog(document.getElementById('wab-confirm-dialog'));
			if (typeof action === 'function') {
				action();
			}
			return;
		}

		var detailBtn = event.target.closest ? event.target.closest('.wab-audit-detail-btn') : null;
		if (detailBtn) {
			var dialog = document.getElementById('wab-audit-dialog');
			var body = document.getElementById('wab-audit-dialog-body');
			if (dialog && body) {
				body.textContent = detailBtn.getAttribute('data-wab-details') || '{}';
				openDialog(dialog, detailBtn);
			}
			return;
		}

		if (event.target && event.target.id === 'wab-audit-dialog-close') {
			closeDialog(document.getElementById('wab-audit-dialog'));
			return;
		}

		var diffBtn = event.target.closest ? event.target.closest('.wab-diff-btn') : null;
		if (diffBtn) {
			var diffDialog = document.getElementById('wab-diff-dialog');
			var diffBody = document.getElementById('wab-diff-dialog-body');
			var auditId = diffBtn.getAttribute('data-audit-id') || '';
			var nonce = diffBtn.getAttribute('data-nonce') || '';
			var l10nCfg = window.wabAdminL10n || {};
			var endpoint = l10nCfg.ajaxUrl || window.ajaxurl || '';
			if (diffDialog && diffBody && auditId && endpoint) {
				diffBody.textContent = l10nCfg.diffLoading || 'Loading change diff...';
				openDialog(diffDialog, diffBtn);
				var params = new URLSearchParams();
				params.append('action', 'wab_get_change_diff');
				params.append('audit_id', auditId);
				params.append('nonce', nonce);
				window.fetch(endpoint, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
					body: params.toString()
				}).then(function (resp) { return resp.json(); }).then(function (json) {
					while (diffBody.firstChild) { diffBody.removeChild(diffBody.firstChild); }
					if (!json || !json.success || !json.data || !Array.isArray(json.data.fields)) {
						var errP = document.createElement('p');
						errP.textContent = (json && json.data && json.data.message) ? json.data.message : (l10nCfg.diffError || 'Unable to load change diff.');
						diffBody.appendChild(errP);
						return;
					}
					var tbl = document.createElement('table');
					tbl.className = 'widefat striped wab-table';
					var thead = document.createElement('thead');
					var hr = document.createElement('tr');
					[l10nCfg.fieldLabel || 'Field', l10nCfg.beforeLbl || 'Before', l10nCfg.afterLbl || 'After'].forEach(function (h) {
						var th = document.createElement('th');
						th.textContent = h;
						hr.appendChild(th);
					});
					thead.appendChild(hr);
					tbl.appendChild(thead);
					var tbody = document.createElement('tbody');
					json.data.fields.forEach(function (item) {
						var tr = document.createElement('tr');
						var tdF = document.createElement('td');
						tdF.textContent = String(item.field || '');
						var tdB = document.createElement('td');
						tdB.textContent = String(item.before || '');
						var tdA = document.createElement('td');
						tdA.textContent = String(item.after || '');
						tr.appendChild(tdF);
						tr.appendChild(tdB);
						tr.appendChild(tdA);
						tbody.appendChild(tr);
					});
					tbl.appendChild(tbody);
					diffBody.appendChild(tbl);
				}).catch(function () {
					diffBody.textContent = l10nCfg.diffError || 'Unable to load change diff.';
				});
			}
			return;
		}

		if (event.target && event.target.id === 'wab-diff-dialog-close') {
			closeDialog(document.getElementById('wab-diff-dialog'));
			return;
		}

		if (event.target && event.target.tagName === 'DIALOG' && event.target.classList.contains('wab-dialog')) {
			pendingConfirmAction = null;
			closeDialog(event.target);
			return;
		}

		if (event.target && event.target.id === 'wab-diag-refresh-btn') {
			var diagBtn = event.target;
			var diagLive = document.getElementById('wab-diag-live');
			var l10nDiag = window.wabAdminL10n || {};
			var endpoint = l10nDiag.ajaxUrl || window.ajaxurl || '';
			var diagNonce = diagBtn.getAttribute('data-nonce') || '';
			if (!endpoint || !diagNonce) {
				return;
			}
			diagBtn.disabled = true;
			if (diagLive) {
				diagLive.textContent = l10nDiag.diagLoading || 'Checking diagnostics...';
			}
			var diagParams = new URLSearchParams();
			diagParams.append('action', 'wab_run_diagnostics');
			diagParams.append('nonce', diagNonce);
			window.fetch(endpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: diagParams.toString()
			}).then(function (resp) { return resp.json(); }).then(function (json) {
				if (!json || !json.success || !json.data) {
					diagBtn.disabled = false;
					if (diagLive) {
						diagLive.textContent = (json && json.data && json.data.message) ? json.data.message : (l10nDiag.diagError || 'Unable to refresh diagnostics.');
					}
					return;
				}
				if (diagLive) {
					diagLive.textContent = String(json.data.summary_text || '');
				}
				window.setTimeout(function () {
					window.location.reload();
				}, 250);
			}).catch(function () {
				diagBtn.disabled = false;
				if (diagLive) {
					diagLive.textContent = l10nDiag.diagError || 'Unable to refresh diagnostics.';
				}
			});
			return;
		}

		if (event.target && event.target.id === 'wab-tools-prev') {
			if (toolsCurrentPage > 1) {
				toolsCurrentPage--;
				renderToolsView(false);
			}
			return;
		}

		if (event.target && event.target.id === 'wab-tools-next') {
			toolsCurrentPage++;
			renderToolsView(false);
			return;
		}

		if (event.target && event.target.id === 'wab-tools-bulk-apply') {
			var bulkSel = document.getElementById('wab-tools-bulk-action');
			var bulkAction = bulkSel ? bulkSel.value : '';
			var bulkStatus = document.getElementById('wab-tools-bulk-status');
			if (!bulkAction) {
				return;
			}
			var selectedRows = document.querySelectorAll('#wab-tools-table tbody tr[data-wab-tool-row="1"]');
			var changed = 0;
			for (var t = 0; t < selectedRows.length; t++) {
				var selBox = selectedRows[t].querySelector('.wab-tool-select');
				var expBox = selectedRows[t].querySelector('input[type="checkbox"][name^="wab_tools["]');
				if (selBox && selBox.checked && expBox) {
					expBox.checked = (bulkAction === 'enable');
					changed++;
				}
			}
			if (bulkStatus) {
				bulkStatus.textContent = changed > 0
					? changed + ' tool(s) updated — click Save Tool Governance to apply.'
					: 'Select at least one tool first.';
			}
			return;
		}

		var button = event.target.closest ? event.target.closest('.wab-copy-btn') : null;
		if (!button) {
			return;
		}
		var text = button.getAttribute('data-wab-copy') || '';
		if (!text) {
			return;
		}
		var live = button.parentNode ? button.parentNode.querySelector('.wab-live-region') : null;
		var l10n = window.wabAdminL10n || { copied: 'Copied to clipboard.' };

		function announce(msg) {
			if (live) {
				live.textContent = msg || l10n.copied;
				window.setTimeout(function () {
					live.textContent = '';
				}, 2000);
			}
		}

		function fallbackCopy() {
			var ta = document.createElement('textarea');
			ta.value = text;
			ta.setAttribute('readonly', '');
			ta.style.position = 'fixed';
			ta.style.top = '-1000px';
			document.body.appendChild(ta);
			ta.select();
			var ok = false;
			try {
				ok = !!document.execCommand('copy');
			} catch (e) {
				ok = false;
			}
			document.body.removeChild(ta);
			if (ok) {
				announce(l10n.copied);
			} else {
				announce(l10n.copyFailed || 'Copy failed. Please copy the command manually.');
			}
		}

		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(text).then(function () {
				announce(l10n.copied);
			}, fallbackCopy);
			return;
		}
		fallbackCopy();
	});

	document.addEventListener('input', function (event) {
		if (event.target && event.target.id === 'wab-tool-search') {
			filterToolsTable();
		}
	});

	document.addEventListener('change', function (event) {
		var target = event.target;
		if (!target) {
			return;
		}
		if (target.id === 'wab-tool-filter') {
			filterToolsTable();
			return;
		}
		if (target.id === 'wab-tools-per-page') {
			renderToolsView(true);
			return;
		}
		if (target.id === 'wab-tools-select-all') {
			var toolRows = document.querySelectorAll('#wab-tools-table tbody tr[data-wab-tool-row="1"]:not([hidden]) .wab-tool-select');
			for (var k = 0; k < toolRows.length; k++) {
				toolRows[k].checked = !!target.checked;
			}
			return;
		}
		if (target.classList && target.classList.contains('wab-select-all')) {
			var targetName = target.getAttribute('data-wab-target') || '';
			var panel = target.closest('.wab-panel');
			if (targetName && panel) {
				var boxes = panel.querySelectorAll('input[type="checkbox"][name="' + targetName + '"]');
				for (var m = 0; m < boxes.length; m++) {
					boxes[m].checked = !!target.checked;
				}
			}
			return;
		}
		if (target.classList && target.classList.contains('wab-per-page-select')) {
			if (target.value) {
				window.location.href = target.value;
			}
			return;
		}
		if (target.id !== 'wab-stdio-user') {
			return;
		}
		var opt = target.options && target.selectedIndex >= 0 ? target.options[target.selectedIndex] : null;
		var cmd = opt ? (opt.getAttribute('data-wab-cmd') || '') : '';
		var codeEl = document.getElementById('wab-stdio-command');
		var copyBtn = document.getElementById('wab-stdio-copy-btn');
		if (cmd && codeEl && copyBtn) {
			codeEl.textContent = cmd;
			copyBtn.setAttribute('data-wab-copy', cmd);
		}
	});

	document.addEventListener('submit', function (event) {
		var form = event.target;
		if (!form || !form.querySelectorAll) {
			return;
		}
		if (form.getAttribute('data-wab-confirmed') === '1') {
			form.removeAttribute('data-wab-confirmed');
			return;
		}
		var checkboxes = form.querySelectorAll('input[type="checkbox"][data-wab-was-active="1"]');
		for (var i = 0; i < checkboxes.length; i++) {
			var cb = checkboxes[i];
			if (!cb.checked) {
				var msg = cb.getAttribute('data-wab-disable-confirm');
				if (msg) {
					event.preventDefault();
					requestConfirmation(msg, form.querySelector('button[type="submit"], input[type="submit"]'), function () {
						form.setAttribute('data-wab-confirmed', '1');
						form.submit();
					});
					return;
				}
			}
		}
	});

	document.addEventListener('cancel', function (event) {
		if (event.target && event.target.tagName === 'DIALOG' && event.target.classList.contains('wab-dialog')) {
			pendingConfirmAction = null;
			if (lastFocusedElement && typeof lastFocusedElement.focus === 'function') {
				lastFocusedElement.focus();
			}
			lastFocusedElement = null;
		}
	}, true);

	if (document.getElementById('wab-tools-table')) {
		renderToolsView(true);
	}
})();
