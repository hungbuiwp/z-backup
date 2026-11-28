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
		var chars = '0123456789abcdefghijklmnopqrstuvwxyz';
		var s = '';
		if (window.crypto && window.crypto.getRandomValues) {
			var buf = new Uint8Array(20);
			window.crypto.getRandomValues(buf);
			for (var i = 0; i < buf.length; i++) {
				s += chars.charAt(buf[i] % chars.length);
			}
			return s;
		}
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

	// Progress box helper (sequential polling so requests never pile up on FastCGI/PHP-FPM).
	function Progress($box) {
		this.$box = $box;
		this.timer = null;
		this.active = false;
		this.xhr = null;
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
	Progress.prototype.poll = function (job, callbacks) {
		var self = this;
		self.stop();
		self.active = true;
		callbacks = callbacks || {};

		function tick() {
			if (!self.active) {
				return;
			}
			self.xhr = $.ajax({
				url: cfg.ajax_url,
				method: 'POST',
				timeout: 10000,
				data: { action: 'zbackup_progress', nonce: cfg.nonce, job: job }
			})
				.done(function (res) {
					if (!self.active || !res || !res.success || !res.data) {
						return;
					}
					self.set(res.data.percent, res.data.label);
					if (res.data.status === 'error' && callbacks.onError) {
						var errCb = callbacks.onError;
						callbacks.onError = null;
						self.stop();
						errCb(res.data.label || t.unknown_error);
						return;
					}
					if (res.data.status === 'done' && callbacks.onDone) {
						var doneCb = callbacks.onDone;
						callbacks.onDone = null;
						self.stop();
						doneCb(res.data.result || null, res.data);
					}
				})
				.always(function () {
					self.xhr = null;
					if (self.active) {
						self.timer = setTimeout(tick, 700);
					}
				});
		}

		self.timer = setTimeout(tick, 500);
	};
	Progress.prototype.stop = function () {
		this.active = false;
		if (this.timer) {
			clearTimeout(this.timer);
			this.timer = null;
		}
		if (this.xhr && this.xhr.readyState !== 4) {
			try {
				this.xhr.abort();
			} catch (e) {}
		}
		this.xhr = null;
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
		var finished = false;

		function handleCreateSuccess(data) {
			if (finished) {
				return;
			}
			finished = true;
			createProgress.stop();
			createProgress.set(100);
			var tables = data && data.db_stats ? data.db_stats.tables : '?';
			var files = data && typeof data.files !== 'undefined' ? data.files : '?';
			showNotice(escapeHtml(fmt(t.backup_done, tables, files)), false);
			setTimeout(function () {
				window.location.reload();
			}, 1200);
		}

		function handleCreateError(msg) {
			if (finished) {
				return;
			}
			finished = true;
			$btn.prop('disabled', false);
			createProgress.hide();
			showNotice(escapeHtml(fmt(t.backup_failed, msg)), true);
		}

		$btn.prop('disabled', true);
		createProgress.set(0, t.starting);
		createProgress.poll(job, {
			onDone: function (result) {
				if (result) {
					handleCreateSuccess(result);
				}
			},
			onError: function (msg) {
				handleCreateError(msg);
			}
		});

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
				if (res && res.success) {
					handleCreateSuccess(res.data);
				} else {
					handleCreateError(errorMessage(res));
				}
			})
			.fail(function (xhr) {
				// If a reverse proxy / gateway timed out while PHP continues in background, let polling finish.
				if (xhr.status === 502 || xhr.status === 503 || xhr.status === 504 || xhr.status === 524 || xhr.status === 0) {
					return;
				}
				handleCreateError(xhr.status + ' ' + xhr.statusText);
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

	function blobToBase64(blob, cb) {
		var reader = new FileReader();
		reader.onload = function () {
			var res = String(reader.result || '');
			var idx = res.indexOf(',');
			cb(null, idx >= 0 ? res.slice(idx + 1) : res);
		};
		reader.onerror = function () {
			cb(new Error('FileReader error'));
		};
		reader.readAsDataURL(blob);
	}

	function uploadBackupFile(file) {
		var chunkSize = Math.max(262144, parseInt(cfg.chunk_size, 10) || 1048576);
		var minChunkSize = 262144; // 256 KB minimum step-down
		var totalSize = Math.max(1, file.size);
		var offset = 0;
		var chunkIndex = 0;
		var uploadId = newJobId();
		var retries = 0;
		var maxRetries = 6;
		var useBase64 = false;

		restoreProgress.set(0, fmt(t.uploading, file.name, 0));

		function sendNextChunk() {
			var end = Math.min(file.size, offset + chunkSize);
			var isLast = end >= file.size;
			var totalChunksEst = chunkIndex + 1 + (isLast ? 0 : Math.ceil((file.size - end) / chunkSize));
			var slice = file.slice(offset, end);

			function onChunkSuccess(res) {
				if (!res || !res.success) {
					if (res && res.data && res.data.retry_b64 && !useBase64) {
						useBase64 = true;
						chunkSize = Math.min(chunkSize, 524288);
						sendNextChunk();
						return;
					}
					if (retries < maxRetries) {
						retries++;
						if (chunkSize > minChunkSize) {
							chunkSize = Math.max(minChunkSize, Math.floor(chunkSize / 2));
						}
						setTimeout(sendNextChunk, 600 * retries);
						return;
					}
					restoreProgress.hide();
					showNotice(escapeHtml(fmt(t.upload_failed, errorMessage(res))), true);
					return;
				}

				retries = 0;
				offset = end;
				chunkIndex++;
				var pct = Math.min(100, Math.round((offset / totalSize) * 100));
				restoreProgress.set(pct, fmt(t.uploading, file.name, pct));

				if (!isLast && !res.data.completed) {
					sendNextChunk();
				} else {
					restoreProgress.set(1, t.upload_done);
					triggerRestore(res.data.filename);
				}
			}

			function onChunkFail(xhr) {
				if (retries < maxRetries) {
					retries++;
					if (xhr.status === 413 || xhr.status === 400 || xhr.status === 500 || xhr.status === 502 || xhr.status === 503 || xhr.status === 504 || xhr.status === 0) {
						if (chunkSize > minChunkSize) {
							chunkSize = Math.max(minChunkSize, Math.floor(chunkSize / 2));
						} else if (!useBase64) {
							useBase64 = true;
						}
					}
					setTimeout(sendNextChunk, 700 * retries);
					return;
				}
				restoreProgress.hide();
				showNotice(escapeHtml(fmt(t.upload_failed, xhr.status + ' ' + xhr.statusText)), true);
			}

			function attachUploadProgress() {
				var xhr = $.ajaxSettings.xhr();
				if (xhr.upload) {
					xhr.upload.addEventListener('progress', function (evt) {
						if (evt.lengthComputable && evt.total > 0) {
							var loadedBytes = offset + Math.min(end - offset, (evt.loaded / evt.total) * (end - offset));
							var livePct = Math.min(99, Math.round((loadedBytes / totalSize) * 100));
							restoreProgress.set(livePct, fmt(t.uploading, file.name, livePct));
						}
					});
				}
				return xhr;
			}

			if (useBase64) {
				blobToBase64(slice, function (err, b64) {
					if (err) {
						restoreProgress.hide();
						showNotice(escapeHtml(fmt(t.upload_failed, err.message)), true);
						return;
					}
					$.ajax({
						url: cfg.ajax_url,
						method: 'POST',
						xhr: attachUploadProgress,
						data: {
							action: 'zbackup_upload_chunk',
							nonce: cfg.nonce,
							upload_id: uploadId,
							file_name: file.name,
							chunk_index: chunkIndex,
							total_chunks: totalChunksEst,
							byte_offset: offset,
							total_size: file.size,
							is_last: isLast ? 1 : 0,
							chunk_base64: b64
						}
					})
						.done(onChunkSuccess)
						.fail(onChunkFail);
				});
			} else {
				var formData = new FormData();
				formData.append('action', 'zbackup_upload_chunk');
				formData.append('nonce', cfg.nonce);
				formData.append('upload_id', uploadId);
				formData.append('file_name', file.name);
				formData.append('chunk_index', chunkIndex);
				formData.append('total_chunks', totalChunksEst);
				formData.append('byte_offset', offset);
				formData.append('total_size', file.size);
				formData.append('is_last', isLast ? 1 : 0);
				formData.append('chunk', slice, file.name);

				$.ajax({
					url: cfg.ajax_url,
					method: 'POST',
					xhr: attachUploadProgress,
					data: formData,
					processData: false,
					contentType: false
				})
					.done(onChunkSuccess)
					.fail(onChunkFail);
			}
		}

		sendNextChunk();
	}

	function triggerRestore(filename) {
		var job = newJobId();
		var finished = false;

		function handleRestoreSuccess(data) {
			if (finished) {
				return;
			}
			finished = true;
			restoreProgress.stop();
			restoreProgress.set(100);
			if (data && data.db_failed > 0) {
				var $list = $('<ul/>');
				$.each(data.db_errors || [], function (i, msg) {
					$list.append($('<li/>').text(msg));
				});
				showNotice(escapeHtml(fmt(t.restore_warning, data.db_failed, data.db_statements)) + $list.prop('outerHTML'), true);
			} else {
				var filesRestored = escapeHtml(data && typeof data.files_restored !== 'undefined' ? data.files_restored : '?');
				var dbStatements = escapeHtml(data && typeof data.db_statements !== 'undefined' ? data.db_statements : '?');
				var replacedRows = escapeHtml(data && typeof data.replaced_rows !== 'undefined' ? data.replaced_rows : '?');
				showNotice(
					fmt(t.restore_done, '<strong>' + escapeHtml(filename) + '</strong>', filesRestored, dbStatements, replacedRows),
					false
				);
				setTimeout(function () {
					window.location.reload();
				}, 2000);
			}
		}

		function handleRestoreError(msg) {
			if (finished) {
				return;
			}
			finished = true;
			restoreProgress.hide();
			showNotice(escapeHtml(fmt(t.restore_failed, msg)), true);
		}

		showNotice(fmt(t.restoring, '<strong>' + escapeHtml(filename) + '</strong>'), false);
		restoreProgress.set(1, t.starting);
		restoreProgress.poll(job, {
			onDone: function (result) {
				if (result) {
					handleRestoreSuccess(result);
				}
			},
			onError: function (msg) {
				handleRestoreError(msg);
			}
		});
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
				if (res && res.success) {
					handleRestoreSuccess(res.data);
				} else {
					handleRestoreError(errorMessage(res));
				}
			})
			.fail(function (xhr) {
				// If a reverse proxy / gateway timed out while PHP continues in background, let polling finish.
				if (xhr.status === 502 || xhr.status === 503 || xhr.status === 504 || xhr.status === 524 || xhr.status === 0) {
					return;
				}
				handleRestoreError(xhr.status + ' ' + xhr.statusText);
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
