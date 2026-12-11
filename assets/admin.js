/* AI Alt Text Generator – admin script */
(function ($) {
	'use strict';

	var cfg = window.AIALT || {};
	var t = cfg.i18n || {};

	function fmt(str) {
		var args = Array.prototype.slice.call(arguments, 1);
		return String(str).replace(/%(\d+)\$d/g, function (m, n) {
			return args[n - 1];
		});
	}

	function esc(s) {
		return $('<div>').text(s == null ? '' : String(s)).html();
	}

	function request(action, data) {
		return $.post(cfg.ajaxUrl, $.extend({ action: action, nonce: cfg.nonce }, data || {}))
			.then(null, function (xhr) {
				// Normalise HTTP failures into the same shape as wp_send_json_error.
				var r = xhr && xhr.responseJSON;
				return $.Deferred().resolve(r && r.data ? r : { success: false, data: { message: 'HTTP ' + (xhr ? xhr.status : '?') } });
			});
	}

	function sleep(ms) {
		return new Promise(function (r) { setTimeout(r, ms); });
	}

	/* ---------- Single image buttons (list column, edit screen, media modal) ---------- */

	$(document).on('click', '.aialt-generate', function (e) {
		e.preventDefault();
		var $b = $(this);
		var id = $b.data('id');
		var $msg = $b.nextAll('.aialt-msg').first();
		if ($b.prop('disabled')) return;

		var label = $b.text();
		$b.prop('disabled', true).text(t.working);
		$msg.removeClass('is-error').text('');

		request('aialt_generate', { id: id, force: 1 }).then(function (r) {
			if (r && r.success) {
				var alt = r.data.alt;
				// Fill whichever alt field is on screen; "change" makes the media modal save it.
				$('#attachment-details-two-column-alt-text, #attachment-details-alt-text, #attachment_alt, [name="attachments[' + id + '][image_alt]"]')
					.val(alt).trigger('change');
				$('.aialt-alt-' + id).text(alt).removeClass('aialt-missing');
				$b.text(t.regen);
				$msg.text('✓');
			} else {
				$b.text(label);
				$msg.addClass('is-error').text((r && r.data && r.data.message) || t.failed);
			}
		}).always(function () {
			$b.prop('disabled', false);
		});
	});

	/* ---------- Settings page ---------- */

	function toggleProviderRows() {
		var p = $('input[name="aialt_settings[provider]"]:checked').val();
		$('.aialt-p').hide();
		$('.aialt-p-' + p).show();
	}
	if ($('input[name="aialt_settings[provider]"]').length) {
		toggleProviderRows();
		$(document).on('change', 'input[name="aialt_settings[provider]"]', toggleProviderRows);
	}

	$('#aialt-test').on('click', function () {
		var $b = $(this), $out = $('#aialt-test-result');
		$b.prop('disabled', true);
		$out.html('<p>' + esc(t.working) + '</p>');
		request('aialt_test').then(function (r) {
			var d = (r && r.data) || {};
			var img = d.thumb ? '<img src="' + esc(d.thumb) + '" alt="" class="aialt-test-img">' : '';
			if (r && r.success) {
				$out.html('<div class="aialt-test ok">' + img + '<div><strong>' + esc(d.title) + '</strong><p>' + esc(d.alt) + '</p></div></div>');
			} else {
				$out.html('<div class="aialt-test err">' + img + '<div><p>' + esc(d.message || t.failed) + '</p></div></div>');
			}
		}).always(function () { $b.prop('disabled', false); });
	});

	/* ---------- Bulk page ---------- */

	var $bulk = $('#aialt-bulk');
	if (!$bulk.length) return;

	var state = { stop: false, total: 0, done: 0, ok: 0, failed: 0 };
	var CONCURRENCY = 2;

	function updateProgress() {
		var pct = state.total ? Math.round((state.done / state.total) * 100) : 0;
		$bulk.find('.aialt-bar').css('width', pct + '%');
		$bulk.find('.aialt-status').text(fmt(t.progress, state.done, state.total, state.ok, state.failed));
	}

	function logRow(r) {
		var d = (r && r.data) || {};
		var cls, text;
		if (r && r.success) {
			cls = 'ok'; text = d.alt;
		} else if (d.code === 'aialt_skipped') {
			cls = 'skip'; text = t.skipped + ': ' + d.message;
		} else {
			cls = 'err'; text = d.message || t.failed;
		}
		var img = d.thumb ? '<img src="' + esc(d.thumb) + '" alt="">' : '';
		var title = d.edit ? '<a href="' + esc(d.edit) + '" target="_blank" rel="noopener">' + esc(d.title || ('#' + d.id)) + '</a>' : esc(d.title || '');
		$bulk.find('.aialt-log tbody').prepend(
			'<tr class="aialt-row-' + cls + '"><td class="aialt-td-img">' + img + '</td><td>' + title + '</td><td>' + esc(text) + '</td></tr>'
		);
	}

	async function processOne(id, force) {
		for (var attempt = 0; attempt < 3; attempt++) {
			var r = await request('aialt_generate', { id: id, force: force ? 1 : 0 });
			var st = r && r.data && r.data.status;
			if (!r.success && (st === 429 || st === 529 || st === 503) && attempt < 2 && !state.stop) {
				$bulk.find('.aialt-status').text(t.retrying);
				await sleep(15000 * (attempt + 1));
				continue;
			}
			return r;
		}
	}

	async function worker(queue, force) {
		while (queue.length && !state.stop) {
			var id = queue.shift();
			var r = await processOne(id, force);
			state.done++;
			if (r && r.success) state.ok++;
			else if (!(r && r.data && r.data.code === 'aialt_skipped')) state.failed++;
			logRow(r);
			updateProgress();
			if (r && r.data && r.data.code === 'aialt_nokey') state.stop = true;
		}
	}

	$('#aialt-start').on('click', async function () {
		var mode = $bulk.find('input[name="aialt_mode"]:checked').val() || 'missing';
		if (mode === 'all' && !window.confirm(t.confirmAll)) return;

		var $start = $(this).prop('disabled', true);
		var $stop = $('#aialt-stop').prop('hidden', false).prop('disabled', false);
		state = { stop: false, total: 0, done: 0, ok: 0, failed: 0 };
		$bulk.find('.aialt-progress, .aialt-log').prop('hidden', false);
		$bulk.find('.aialt-log tbody').empty();
		$bulk.find('.aialt-status').text(t.loading);

		var r = await request('aialt_ids', { mode: mode });
		var ids = (r && r.success && r.data.ids) || [];
		if (!ids.length) {
			$bulk.find('.aialt-status').text(t.none);
			$start.prop('disabled', false);
			$stop.prop('hidden', true);
			return;
		}
		if (mode === 'queued') {
			$bulk.find('input[value="queued"]').closest('label').next('br').addBack().remove();
			$bulk.find('input[value="missing"]').prop('checked', true);
		}

		state.total = ids.length;
		updateProgress();
		var force = mode !== 'missing';
		var workers = [];
		for (var i = 0; i < Math.min(CONCURRENCY, ids.length); i++) workers.push(worker(ids, force));
		await Promise.all(workers);

		$bulk.find('.aialt-status').text(fmt(t.progress, state.done, state.total, state.ok, state.failed) + ' — ' + (state.stop ? t.stopped : t.finished));
		$start.prop('disabled', false);
		$stop.prop('hidden', true);
	});

	$('#aialt-stop').on('click', function () {
		state.stop = true;
		$(this).prop('disabled', true);
	});
})(jQuery);
