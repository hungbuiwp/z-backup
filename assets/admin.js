/* global jQuery, ZBackupConfig */
jQuery(function ($) {
	'use strict';

	var cfg = ZBackupConfig;
	var t = cfg.i18n;

	// Minimal sprintf: supports %s and %1$s style placeholders and %% escapes.
	function fmt(str) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return String(str).replace(/%%|%(\d+)\$s|%s/g, function (m, n) {
			if (m === '%%') {
				return '%';
			}
			return String(n ? args[n - 1] : args[i++]);
		});
	}

	function escapeHtml(s) {
		return $('<div/>').text(String(s)).html();
	}

	function newJobId() {
		var s = '';
		while (s.length < 20) {
			s += Math.random().toString(36).slice(2);
		}
		return s.slice(0, 20);
	}

	function errorMessage(res) {
		return res && res.data && res.data.message ? res.data.message : t.unknown_error;
	}

	function showNotice(html, isError) {
		$('#zbackup-status-notice')
			.removeClass('is-success is-error')
			.addClass(isError ? 'is-error' : 'is-success')
			.html(html)
			.prop('hidden', false);
	}

	// Progress box helper.
	function Progress($box) {
		this.$box = $box;
		this.timer = null;
	}
	Progress.prototype.set = function (percent, label) {
		var p = Math.max(0, Math.min(100, Math.round(percent * 10) / 10));
		this.$box.prop('hidden', false);
		this.$box.find('.zbackup-progress-fill').css('width', p + '%');
		this.$box.find('.zbackup-progress-percent').text(Math.floor(p) + '%');
		if (label) {
			this.$box.find('.zbackup-progress-text').text(label);
		}
	};
	Progress.prototype.poll = function (job) {
		var self = this;
		self.stop();
		self.timer = setInterval(function () {
			$.post(cfg.ajax_url, { action: 'zbackup_progress', nonce: cfg.nonce, job: job }).done(function (res) {
				if (self.timer && res && res.success) {
					self.set(res.data.percent, res.data.label);
				}
			});
			// Errors are ignored: during a restore the database (and the session) may be replaced mid-way.
		}, 1000);
	};
	Progress.prototype.stop = function () {
		if (this.timer) {
			clearInterval(this.timer);
			this.timer = null;
		}
	};
	Progress.prototype.hide = function () {
		this.stop();
		this.$box.prop('hidden', true);
	};

	var createProgress = new Progress($('#zbackup-create-progress'));
	var restoreProgress = new Progress($('#zbackup-restore-progress'));

	// 1. Create a backup.
	$('#zbackup-create-form').on('submit', function (e) {
		e.preventDefault();
		var $form = $(this);
		var $btn = $('#zbackup-btn-create');
		var job = newJobId();

		$btn.prop('disabled', true);
		createProgress.set(0, t.starting);
		createProgress.poll(job);

		$.ajax({
			url: cfg.ajax_url,
			method: 'POST',
			data: {
				action: 'zbackup_create',
				nonce: cfg.nonce,
				job: job,
				format: $form.find('input[name="format"]:checked').val() || 'zbak',
				include_core: $form.find('input[name="include_core"]').is(':checked') ? 1 : 0,
				exclude_uploads: $form.find('input[name="exclude_uploads"]').is(':checked') ? 1 : 0,
				exclude_themes: $form.find('input[name="exclude_themes"]').is(':checked') ? 1 : 0,
				exclude_plugins: $form.find('input[name="exclude_plugins"]').is(':checked') ? 1 : 0
			}
		})
			.done(function (res) {
				createProgress.stop();
				if (res && res.success) {
					createProgress.set(100);
					showNotice(escapeHtml(fmt(t.backup_done, res.data.db_stats.tables, res.data.files)), false);
					setTimeout(function () {
						window.location.reload();
					}, 1200);
				} else {
					$btn.prop('disabled', false);
					createProgress.hide();
					showNotice(fmt(t.backup_failed, errorMessage(res)), true);
				}
			})
			.fail(function (xhr) {
				$btn.prop('disabled', false);
				createProgress.hide();
				showNotice(escapeHtml(fmt(t.server_error, xhr.status + ' ' + xhr.statusText)), true);
			});
	});

	// Highlight the selected format card (for browsers without :has()).
	$('.zbackup-format input').on('change', function () {
		$('.zbackup-format').removeClass('is-checked');
		$(this).closest('.zbackup-format').addClass('is-checked');
	}).filter(':checked').trigger('change');

	// 2. Drag & drop / chunked upload.
	var $dropzone = $('#zbackup-dropzone');
	var $fileInput = $('#zbackup-file-input');

	$('#zbackup-btn-pick').on('click', function (e) {
		e.stopPropagation();
		$fileInput.trigger('click');
	});
	$dropzone.on('click', function (e) {
		if ($(e.target).is('#zbackup-file-input, #zbackup-btn-pick')) {
			return;
		}
		$fileInput.trigger('click');
	});
	$dropzone.on('dragover dragenter', function (e) {
		e.preventDefault();
		$dropzone.addClass('is-dragover');
	});
	$dropzone.on('dragleave drop', function (e) {
		e.preventDefault();
		$dropzone.removeClass('is-dragover');
	});
	$dropzone.on('drop', function (e) {
		var files = e.originalEvent.dataTransfer.files;
		if (files && files.length) {
			uploadBackupFile(files[0]);
		}
	});
	$fileInput.on('change', function () {
		if (this.files && this.files.length) {
			uploadBackupFile(this.files[0]);
			this.value = '';
		}
	});

	function uploadBackupFile(file) {
		var chunkSize = cfg.chunk_size;
		var totalChunks = Math.max(1, Math.ceil(file.size / chunkSize));
		var current = 0;
		var uploadId = newJobId();

		restoreProgress.set(0, fmt(t.uploading, file.name, 0));

		function sendNextChunk() {
			var start = current * chunkSize;
			var formData = new FormData();
			formData.append('action', 'zbackup_upload_chunk');
			formData.append('nonce', cfg.nonce);
			formData.append('upload_id', uploadId);
			formData.append('file_name', file.name);
			formData.append('chunk_index', current);
			formData.append('total_chunks', totalChunks);
			formData.append('chunk', file.slice(start, Math.min(file.size, start + chunkSize)), file.name);

			$.ajax({ url: cfg.ajax_url, method: 'POST', data: formData, processData: false, contentType: false })
				.done(function (res) {
					if (!res || !res.success) {
						restoreProgress.hide();
						showNotice(fmt(t.upload_failed, errorMessage(res)), true);
						return;
					}
					current++;
					var pct = Math.round((current / totalChunks) * 100);
					restoreProgress.set(pct, fmt(t.uploading, file.name, pct));
					if (current < totalChunks) {
						sendNextChunk();
					} else {
						restoreProgress.set(0, t.upload_done);
						triggerRestore(res.data.filename);
					}
				})
				.fail(function (xhr) {
					restoreProgress.hide();
					showNotice(escapeHtml(fmt(t.upload_failed, xhr.status + ' ' + xhr.statusText)), true);
				});
		}

		sendNextChunk();
	}

	function triggerRestore(filename) {
		var job = newJobId();
		showNotice(fmt(t.restoring, '<strong>' + escapeHtml(filename) + '</strong>'), false);
		restoreProgress.set(0, t.starting);
		restoreProgress.poll(job);
		$('html, body').animate({ scrollTop: $('#zbackup-restore-progress').offset().top - 80 }, 200);

		$.ajax({
			url: cfg.ajax_url,
			method: 'POST',
			data: {
				action: 'zbackup_restore',
				nonce: cfg.nonce,
				job: job,
				filename: filename,
				keep_admin: $('#zbackup-keep-admin').is(':checked') ? 1 : 0
			}
		})
			.done(function (res) {
				restoreProgress.stop();
				if (res && res.success && res.data.db_failed > 0) {
					var $list = $('<ul/>');
					$.each(res.data.db_errors || [], function (i, msg) {
						$list.append($('<li/>').text(msg));
					});
					restoreProgress.set(100);
					showNotice(escapeHtml(fmt(t.restore_warning, res.data.db_failed, res.data.db_statements)) + $list.prop('outerHTML'), true);
				} else if (res && res.success) {
					restoreProgress.set(100);
					showNotice(
						fmt(t.restore_done, '<strong>' + escapeHtml(filename) + '</strong>', res.data.files_restored, res.data.db_statements, res.data.replaced_rows),
						false
					);
					setTimeout(function () {
						window.location.reload();
					}, 2000);
				} else {
					restoreProgress.hide();
					showNotice(fmt(t.restore_failed, errorMessage(res)), true);
				}
			})
			.fail(function (xhr) {
				restoreProgress.hide();
				showNotice(escapeHtml(fmt(t.restore_failed, xhr.status + ' ' + xhr.statusText)), true);
			});
	}

	// 3. Table actions.
	$(document).on('click', '.zbackup-btn-restore', function () {
		var file = $(this).data('file');
		if (window.confirm(fmt(t.confirm_restore, file))) {
			triggerRestore(file);
		}
	});

	$(document).on('click', '.zbackup-btn-verify', function () {
		var file = $(this).data('file');
		$.post(cfg.ajax_url, { action: 'zbackup_verify', nonce: cfg.nonce, filename: file }).done(function (res) {
			if (res && res.success) {
				showNotice(escapeHtml(fmt(t.verify_ok, file, res.data.message, res.data.total_entries, res.data.sha256)), false);
			} else {
				showNotice(escapeHtml(fmt(t.verify_failed, errorMessage(res))), true);
			}
		});
	});

	$(document).on('click', '.zbackup-btn-delete', function () {
		var file = $(this).data('file');
		var $row = $(this).closest('tr');
		if (!window.confirm(fmt(t.confirm_delete, file))) {
			return;
		}
		$.post(cfg.ajax_url, { action: 'zbackup_delete', nonce: cfg.nonce, filename: file }).done(function (res) {
			if (res && res.success) {
				$row.fadeOut(200, function () {
					$(this).remove();
				});
				showNotice(escapeHtml(fmt(t.deleted, file)), false);
			} else {
				showNotice(escapeHtml(t.delete_failed), true);
			}
		});
	});
});
