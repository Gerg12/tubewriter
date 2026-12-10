/* Shared AJAX helpers for admin and the front-end account app. */
window.TWAjax = window.TWAjax || {
	stamp: function (fd) {
		if (typeof TW !== 'undefined' && TW.front) {
			fd.append('tw_front', '1');
		}
		return fd;
	},
	notifyUsage: function (data) {
		if (typeof window.TWToast !== 'function' || !data) {
			return;
		}
		if (data.ai_usage) {
			var u = data.ai_usage;
			var bits = [(u.provider === 'openai' ? 'ChatGPT' : 'Gemini') + ' used ' + (u.total || 0) + ' tokens'];
			if (u.prompt || u.completion) {
				bits.push((u.prompt || 0) + ' in / ' + (u.completion || 0) + ' out');
			}
			if (u.reused_cache) {
				bits.push(u.reused_cache + ' cached/reused');
			}
			window.TWToast(bits.join('. ') + '.', 'info');
		}
		if (TW && Number(TW.showQuota) && data && (typeof data.quota === 'number' || data.usage)) {
			var gemini = (data.usage && typeof data.usage.gemini === 'number')
				? data.usage.gemini
				: (typeof data.gemini_today === 'number' ? data.gemini_today : null);
			var yt = typeof data.quota === 'number' ? data.quota : (data.usage && data.usage.youtube);
			var line = 'Gemini: ' + (gemini !== null ? gemini.toLocaleString() : '?')
				+ ' requests today / YouTube: ' + (typeof yt === 'number' ? yt.toLocaleString() : '?')
				+ ' of 10,000 units';
			if (data.usage && data.usage.warn) {
				line += ' — past 80%';
			}
			document.querySelectorAll('.tw-quota, .tw-quota-line').forEach(function (n) {
				n.textContent = line;
			});
		}
	}
};

/* TubeWriter Videos page: refresh one indexed row from YouTube (~1 unit). */
(function () {
	'use strict';
	if (typeof TW === 'undefined' || !TW.ajax) {
		return;
	}
	document.addEventListener('click', function (ev) {
		var btn = ev.target.closest ? ev.target.closest('[data-refresh-video]') : null;
		if (!btn) {
			return;
		}
		ev.preventDefault();
		var id = btn.getAttribute('data-refresh-video');
		if (!id) {
			return;
		}
		if (!window.confirm('Refresh this video from YouTube? About 1 API unit. Nothing on YouTube changes.')) {
			return;
		}
		var label = btn.textContent;
		btn.disabled = true;
		btn.textContent = 'Refreshing...';
		var fd = new FormData();
		fd.append('action', 'tw_refresh');
		fd.append('nonce', TW.nonce);
		fd.append('video', id);
		TWAjax.stamp(fd);
		fetch(TW.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				if (!j.success) {
					throw new Error(typeof j.data === 'string' ? j.data : 'Refresh failed.');
				}
				TWAjax.notifyUsage(j.data);
				window.location.reload();
			})
			.catch(function (err) {
				window.alert(err.message || 'Refresh failed.');
				btn.disabled = false;
				btn.textContent = label;
			});
	});
})();

/* TubeWriter Videos page: index sync, batched so big channels never time out. */
(function () {
	'use strict';
	var box = document.getElementById('tw-sync');
	if (!box) {
		return;
	}
	var status = document.getElementById('tw-sync-status');
	var spinner = document.getElementById('tw-sync-spinner');
	var progress = document.getElementById('tw-sync-progress');
	var progressBar = document.getElementById('tw-sync-progress-bar');
	var buttons = box.querySelectorAll('[data-sync]');

	function setBusy(on) {
		box.classList.toggle('tw-sync--busy', on);
		box.classList.toggle('tw-sync--indeterminate', on);
		box.setAttribute('aria-busy', on ? 'true' : 'false');
		if (spinner) {
			spinner.classList.toggle('is-active', on);
			spinner.setAttribute('aria-hidden', on ? 'false' : 'true');
		}
		if (progress) {
			progress.hidden = !on;
		}
		if (progressBar && on) {
			progressBar.style.width = '35%';
		}
		if (!on && progressBar) {
			progressBar.style.width = '0%';
			box.classList.remove('tw-sync--indeterminate');
		}
	}

	function setProgress(done, total) {
		if (!progressBar) {
			return;
		}
		if (progress) {
			progress.hidden = false;
		}
		if (!total || total < 1) {
			box.classList.add('tw-sync--indeterminate');
			progressBar.style.width = '35%';
			return;
		}
		box.classList.remove('tw-sync--indeterminate');
		var pct = Math.min(100, Math.max(8, Math.round((done / total) * 100)));
		progressBar.style.width = pct + '%';
	}

	function post(data) {
		var fd = new FormData();
		fd.append('action', 'tw_sync');
		fd.append('nonce', TW.nonce);
		Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
		TWAjax.stamp(fd);
		return fetch(TW.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				if (!j.success) {
					throw new Error(typeof j.data === 'string' ? j.data : 'Sync failed.');
				}
				TWAjax.notifyUsage(j.data);
				return j.data;
			});
	}

	function run(mode) {
		var done = 0;
		var channelTotal = 0;
		buttons.forEach(function (b) { b.disabled = true; });
		setBusy(true);
		if (mode === 'drafts') {
			status.textContent = 'Comparing drafts: promoting local private uploads, then searching for missing draft candidates…';
		} else if (mode === 'full') {
			status.textContent = 'Full sync starting…';
		} else {
			status.textContent = 'Quick sync: fetching your newest uploads, drafts and scheduled videos…';
		}
		setProgress(0, 0);
		var step = function (token, runId) {
			return post({ mode: mode, token: token || '', run: runId || '' }).then(function (d) {
				done += d.synced;
				if (d.total) {
					channelTotal = d.total;
				}
				if (d.compare) {
					var bits = [];
					bits.push('Had ' + (d.draft_had || 0) + ' drafts');
					if (d.draft_promoted) {
						bits.push('moved ' + d.draft_promoted + ' private uploads into Draft');
					}
					bits.push('search found ' + (d.draft_candidates || 0) + ' draft candidates');
					bits.push((d.draft_already || 0) + ' already indexed');
					bits.push('added ' + (d.draft_added || 0) + ' missing');
					bits.push('now ' + (d.draft_count || 0) + ' drafts');
					var cmp = bits.join('. ') + '.';
					if (d.scheduled_note) {
						cmp += ' ' + d.scheduled_note;
					}
					setBusy(false);
					status.textContent = 'Draft compare done. ' + cmp + ' Reloading…';
					window.location.reload();
					return;
				}
				if (d.done) {
					status.textContent = 'Finishing: checking for drafts and scheduled uploads not in the uploads playlist…'
						+ (TW && Number(TW.showQuota) && typeof d.quota === 'number' ? ' YouTube today: about ' + d.quota + ' / 10,000.' : '');
					setProgress(channelTotal, channelTotal);
				} else {
					status.textContent = 'Syncing… ' + done + (channelTotal ? ' of about ' + channelTotal : '') + ' videos so far.'
						+ (TW && Number(TW.showQuota) && typeof d.quota === 'number' ? ' YouTube today: about ' + d.quota + ' / 10,000.' : '');
					setProgress(done, channelTotal);
				}
				if (!d.done) {
					return step(d.token, d.run);
				}
				var parts = [];
				if (typeof d.draft_count === 'number') {
					parts.push(d.draft_count + ' drafts');
				}
				if (typeof d.scheduled_count === 'number') {
					parts.push(d.scheduled_count + ' scheduled');
				} else if (d.scheduled) {
					parts.push(d.scheduled + ' scheduled via search');
				}
				var tail = parts.length ? ' ' + parts.join(', ') + ' in the index.' : '';
				if (d.removed) {
					tail += ' Removed ' + d.removed + ' deleted from YouTube.';
				}
				if (d.scheduled_note) {
					tail += ' ' + d.scheduled_note;
				}
				setBusy(false);
				status.textContent = 'Done. ' + d.indexed + ' videos indexed.' + tail + ' Reloading…';
				window.location.reload();
			});
		};
		step('', '').catch(function (e) {
			setBusy(false);
			status.textContent = 'Sync stopped: ' + e.message + ' Everything synced so far is kept. Run it again later to finish.';
			buttons.forEach(function (b) { b.disabled = false; });
		});
	}

	buttons.forEach(function (b) {
		b.addEventListener('click', function () { run(b.getAttribute('data-sync')); });
	});
})();

/* TubeWriter editor: a 7 step wizard. Vanilla JS, no build step.
 *
 * Safety rules enforced here (and again on the server):
 * - Steps 2 to 7 unlock only once there are details to work with.
 * - Step 7 needs a fresh Review. Any edit after Review throws the review away.
 * - Publish needs a ticked checkbox plus a confirm pop-up.
 * - Thumbnail (step 3) never writes to YouTube.
 */
(function () {
	'use strict';

	var root = document.getElementById('tw-editor');
	if (!root) {
		return;
	}

	var boot = JSON.parse(root.getAttribute('data-boot') || '{}');
	var $ = function (id) { return document.getElementById(id); };
	var cur = boot.current || {};
	var saved = boot.state || {};

	var S = {
		step: 1,
		titles: [],
		hasDetails: false,
		plan: null,          // last review result, null when stale
		playlists: null,
		events: null,
		calMonth: null,      // Date anchor for the shown range (1st of month in month view)
		calView: 'upcoming', // upcoming | month | week — used when Schedule it is selected
		schedModeSet: false, // tracks Schedule it so we only default to upcoming on enter
		published: false,    // true after a successful step-7 publish this session
		shots: [],           // up to 2 pasted screenshots {mime, data, url}
		refs: [],            // pasted thumbs saved in the Media Library
		logos: { game: { id: 0, url: '', pos: 'upper-right' }, channel: { id: 0, url: '', pos: 'lower-left' } },
		undoPkg: null        // draft from before the last Generate, for Undo
	};

	var el = {
		msg: $('tw-msg'),
		transcript: $('tw-transcript'), notes: $('tw-notes'),
		seedTitle: $('tw-seed-title'), seedDesc: $('tw-seed-desc'),
		titles: $('tw-titles'), title: $('tw-title'), body: $('tw-body'),
		heading: $('tw-chapters-heading'), chapters: $('tw-chapters'),
		tags: $('tw-tags'), hashtags: $('tw-hashtags'),
		tagCount: $('tw-tag-count'), hashtagCount: $('tw-hashtag-count'),
		category: $('tw-category'), language: $('tw-language'),
		preview: $('tw-preview'), titleCount: $('tw-title-count'), descCount: $('tw-desc-count'),
		searchPreview: $('tw-search-preview'), tweak: $('tw-tweak'),
		thumbZone: $('tw-thumb-zone'), thumbShots: $('tw-thumb-shots'),
		thumbDesc: $('tw-thumb-desc'), thumbResult: $('tw-thumb-result'),
		thumbPreview: $('tw-thumb-preview'), thumbDownload: $('tw-thumb-download'),
		thumbFile: $('tw-thumb-file'), thumbClear: $('tw-thumb-clear'),
		thumbStylePreset: $('tw-thumb-style-preset'), thumbStyleEffect: $('tw-thumb-style-effect'),
		thumbStyleLine1: $('tw-thumb-style-line1'), thumbStyleLine2: $('tw-thumb-style-line2'),
		thumbStyleStroke: $('tw-thumb-style-stroke'), thumbStyleClear: $('tw-thumb-style-clear-colors'),
		thumbStyleResolved: $('tw-thumb-style-resolved'),
		thumbStylePreviewL1: $('tw-thumb-style-preview-l1'),
		thumbStylePreviewL2: $('tw-thumb-style-preview-l2'),
		thumbStylePreviewMeta: $('tw-thumb-style-preview-meta'),
		thumbStyleCycle: $('tw-thumb-style-cycle'),
		thumbStyleCustom: $('tw-thumb-style-custom'),
		thumbLine1: $('tw-thumb-line1'),
		thumbLine2: $('tw-thumb-line2'),
		thumbGame: $('tw-thumb-game'),
		thumbGameList: $('tw-thumb-game-list'),
		plSelect: $('tw-pl-select'), plSearch: $('tw-pl-search'), plFilterHint: $('tw-pl-filter-hint'),
		plRough: $('tw-pl-rough'), plTitle: $('tw-pl-title'),
		plDesc: $('tw-pl-desc'), plPrivacy: $('tw-pl-privacy'),
		schedDate: $('tw-sched-date'), schedTime: $('tw-sched-time'),
		review: $('tw-review'), actions: $('tw-actions'), ack: $('tw-ack'),
		publish: $('tw-publish'), publishFooter: $('tw-publish-footer'),
		publishFooterWrap: $('tw-publish-footer-wrap'),
		results: $('tw-results'), history: $('tw-history-list'),
		back: $('tw-back'), next: $('tw-next'), savedAt: $('tw-saved')
	};

	/* ================================================================ helpers */

	function esc(s) {
		var d = document.createElement('div');
		d.textContent = s == null ? '' : String(s);
		return d.innerHTML;
	}

	function radio(name) {
		var r = document.querySelector('input[name="' + name + '"]:checked');
		return r ? r.value : '';
	}

	function setRadio(name, value) {
		var r = document.querySelector('input[name="' + name + '"][value="' + value + '"]');
		if (r) {
			r.checked = true;
		}
	}

	function isMostlyInView(node) {
		if (!node) {
			return true;
		}
		var r = node.getBoundingClientRect();
		var vh = window.innerHeight || document.documentElement.clientHeight;
		if (r.height <= 0 && r.width <= 0) {
			return false;
		}
		return r.top < vh * 0.72 && r.bottom > vh * 0.18;
	}

	/* Only nudge when the target is mostly off-screen. Never yank to the top. */
	function softReveal(node) {
		if (!node || isMostlyInView(node)) {
			return;
		}
		node.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
	}

	function clearTip() {
		var tip = document.getElementById('tw-action-tip');
		if (tip && tip.parentNode) {
			tip.parentNode.removeChild(tip);
		}
		if (el.next) {
			el.next.classList.remove('tw-next-pulse');
		}
		document.querySelectorAll('.tw-stepper button.is-hint').forEach(function (b) {
			b.classList.remove('is-hint');
		});
	}

	function tipNear(anchor, text, kind) {
		clearTip();
		if (!anchor || !text) {
			return null;
		}
		var tip = document.createElement('div');
		tip.id = 'tw-action-tip';
		tip.className = 'tw-action-tip tw-action-tip--' + (kind || 'info');
		tip.setAttribute('role', 'status');
		tip.textContent = text;
		/* Never inject into the footer bar — that used to become a flex/grid
		   sibling and shove Back / Save / Publish toward the middle. */
		var footerBar = anchor.closest('.tw-footer-bar');
		if (footerBar) {
			footerBar.insertAdjacentElement('beforebegin', tip);
			return tip;
		}
		var host = anchor.closest('.tw-actions-left, .tw-actions, .tw-footer-mid, .tw-footer-action, .tw-footer-end, .tw-inline, .tw-pull-wrap, p') || anchor.parentNode;
		host.insertAdjacentElement('afterend', tip);
		return tip;
	}

	function hintNext(stepNum) {
		if (el.next && !el.next.hidden && !el.next.disabled) {
			el.next.classList.add('tw-next-pulse');
		}
		if (stepNum) {
			document.querySelectorAll('.tw-stepper button').forEach(function (b) {
				if (parseInt(b.getAttribute('data-go'), 10) === stepNum) {
					b.classList.add('is-hint');
				}
			});
		}
	}

	function say(text, type, list, stay, working) {
		el.msg.hidden = false;
		el.msg.className = 'tw-msg tw-msg-' + (type || 'info') + (working ? ' tw-msg-working' : '');
		el.msg.innerHTML = (working ? '<span class="tw-spin" aria-hidden="true"></span>' : '') + esc(text);
		if (list && list.length) {
			el.msg.innerHTML += '<ul>' + list.map(function (w) { return '<li>' + esc(w) + '</li>'; }).join('') + '</ul>';
		}
		if ((type || 'info') === 'error' && TW.settingsUrl && /connection expired|not connected|sign in again/i.test(text)) {
			el.msg.innerHTML += '<p><a class="button" href="' + esc(TW.settingsUrl) + '">Sign in to YouTube again</a></p>';
		}
		/* stay is kept for callers, but we never jump the viewport to the top banner. */
		if (typeof window.TWToast === 'function' && text && !working && (type === 'error' || type === 'success')) {
			window.TWToast(text, type === 'error' ? 'error' : 'success');
		}
		void stay;
	}

	function clearMsg() {
		el.msg.hidden = true;
		clearTip();
	}

	function busy(button, on, label) {
		var spinner = button.nextElementSibling;
		var hasSpinner = spinner && spinner.classList.contains('tw-busy-spinner');
		if (on) {
			button.dataset.label = button.textContent;
			button.textContent = label;
			button.disabled = true;
			button.setAttribute('aria-busy', 'true');
			if (!hasSpinner) {
				spinner = document.createElement('span');
				spinner.className = 'tw-spin tw-busy-spinner';
				spinner.setAttribute('aria-hidden', 'true');
				button.insertAdjacentElement('afterend', spinner);
			}
			spinner.classList.add('is-active');
		} else {
			button.textContent = button.dataset.label || button.textContent;
			button.disabled = false;
			button.removeAttribute('aria-busy');
			if (hasSpinner) {
				spinner.classList.remove('is-active');
			}
		}
	}

	/* ================================================================ data in and out */

	function pkgFromForm() {
		return {
			titles: S.titles,
			title: el.title.value,
			body: el.body.value,
			chapters_heading: el.heading.value,
			chapters: el.chapters.value,
			tags: el.tags.value,
			hashtags: el.hashtags.value
		};
	}

	function optsFromForm() {
		var plMode = radio('tw-pl-mode') || 'none';
		var opt = el.plSelect.options[el.plSelect.selectedIndex];
		return {
			language: el.language.value,
			category: el.category.value,
			playlist: {
				mode: plMode,
				id: plMode === 'existing' ? el.plSelect.value : '',
				title: plMode === 'existing' && opt ? opt.getAttribute('data-title') || '' : '',
				rough: el.plRough.value,
				new_title: el.plTitle.value,
				new_desc: el.plDesc.value,
				privacy: el.plPrivacy.value
			},
			schedule: {
				mode: radio('tw-sched-mode') || 'keep',
				date: el.schedDate.value,
				time: el.schedTime.value
			}
		};
	}

	function fillDetails(pkg) {
		S.titles = pkg.titles || [];
		var chosen = pkg.title || '';
		if (titleLen(chosen) > 100) {
			chosen = Array.from(chosen).slice(0, 100).join('');
		}
		el.title.value = chosen;
		el.body.value = pkg.body || '';
		el.heading.value = pkg.chapters_heading || '';
		el.chapters.value = Array.isArray(pkg.chapters)
			? pkg.chapters.map(function (c) { return c.time + ' ' + c.label; }).join('\n')
			: (pkg.chapters || '');
		el.tags.value = Array.isArray(pkg.tags) ? pkg.tags.join(', ') : (pkg.tags || '');
		el.hashtags.value = Array.isArray(pkg.hashtags) ? pkg.hashtags.join(' ') : (pkg.hashtags || '');
		renderTitles();
		S.hasDetails = true;
		refreshCounts();
		staleReview();
		updateNav();
	}

	function fillOpts(o) {
		o = o || {};
		el.language.value = o.language || boot.defaults.language;
		el.category.value = o.category || boot.defaults.category;
		var pl = o.playlist || {};
		setRadio('tw-pl-mode', pl.mode || 'none');
		el.plRough.value = pl.rough || '';
		el.plTitle.value = pl.new_title || '';
		el.plDesc.value = pl.new_desc || '';
		el.plPrivacy.value = pl.privacy || 'public';
		if (pl.id) {
			el.plSelect.dataset.want = pl.id;
		}
		var sc = o.schedule || {};
		setRadio('tw-sched-mode', sc.mode || 'keep');
		el.schedDate.value = sc.date || (boot.publishAtLocal ? boot.publishAtLocal.date : '');
		el.schedTime.value = sc.time || (boot.publishAtLocal ? boot.publishAtLocal.time : boot.defaults.time);
		togglePlaylist();
		toggleSchedule();
	}

	/** Keep POSTs under nginx body limits (thumb calls also carry base64 shots). */
	function clipField(s, max) {
		s = String(s || '');
		if (s.length <= max) {
			return s;
		}
		return s.slice(0, max) + '\n\n[truncated for request size]';
	}

	function call(action, extra) {
		var data = new FormData();
		var transcript = el.transcript.value;
		var seedDesc = el.seedDesc.value;
		var notes = el.notes.value;
		// Thumbnail AJAX often ships screenshots; a full caption track alone can exceed nginx.
		if (String(action).indexOf('thumb_') === 0) {
			transcript = clipField(transcript, 32000);
			seedDesc = clipField(seedDesc, 8000);
			notes = clipField(notes, 4000);
		}
		data.append('action', 'tw_' + action);
		data.append('nonce', TW.nonce);
		data.append('video', boot.videoId);
		data.append('duration', boot.duration || 0);
		data.append('current_title', el.seedTitle.value);
		data.append('current_description', seedDesc);
		data.append('transcript', transcript);
		data.append('notes', notes);
		data.append('thumb_game', thumbCopyGame());
		Object.keys(extra || {}).forEach(function (k) { data.append(k, extra[k]); });
		TWAjax.stamp(data);

		return fetch(TW.ajax, { method: 'POST', body: data, credentials: 'same-origin' })
			.then(function (r) {
				return r.text().then(function (txt) {
					try {
						return JSON.parse(txt);
					} catch (e) {
						if (r.status === 413) {
							throw new Error('Request too large for the server (HTTP 413). The transcript or screenshots blew past the nginx upload limit. Try again after this update, or raise client_max_body_size.');
						}
						throw new Error('Server error (HTTP ' + r.status + '). Check debug.log. ' + txt.slice(0, 200));
					}
				});
			})
			.then(function (json) {
				if (!json.success) {
					var msg = 'Something went wrong.';
					if (typeof json.data === 'string') {
						msg = json.data;
					} else if (json.data && json.data.message) {
						msg = json.data.message;
					}
					var err = new Error(msg);
					if (json.data && typeof json.data === 'object') {
						err.tw = json.data;
					}
					throw err;
				}
				TWAjax.notifyUsage(json.data);
				return json.data;
			});
	}

	/** YouTube writes: soft pace dialog once, then retry with pace_ack. */
	function callWrite(action, extra) {
		return call(action, extra).catch(function (err) {
			if (err && err.tw && err.tw.needs_confirm) {
				if (!window.confirm(err.tw.message || err.message)) {
					throw new Error('Cancelled.');
				}
				var retry = Object.assign({}, extra || {}, { pace_ack: '1' });
				return call(action, retry);
			}
			throw err;
		});
	}

	function wire(button, label, run) {
		button.addEventListener('click', function () {
			busy(button, true, label);
			tipNear(button, label.replace(/\.\.\.$/, '') + '. Stay here.', 'working');
			Promise.resolve().then(run).then(function () {
				var tip = document.getElementById('tw-action-tip');
				if (tip && tip.classList.contains('tw-action-tip--working')) {
					clearTip();
				}
			}).catch(function (e) {
				tipNear(button, e.message, 'error');
				say(e.message, 'error', null, true);
			}).finally(function () {
				busy(button, false);
			});
		});
	}

	function stepStorageKey() {
		return 'twStep:' + (boot.videoId || '');
	}

	function rememberStep(n) {
		try {
			localStorage.setItem(stepStorageKey(), String(n));
		} catch (err) {}
	}

	function recalledStep() {
		/* localStorage is written on every go(); server step can lag a beat. */
		try {
			var n = parseInt(localStorage.getItem(stepStorageKey()), 10);
			if (n >= 1 && n <= 7) {
				return n;
			}
		} catch (err) {}
		var fromState = parseInt(saved.step, 10);
		if (fromState >= 1 && fromState <= 7) {
			return fromState;
		}
		return 1;
	}

	function saveDraft(quiet) {
		return call('save', {
			pkg: JSON.stringify(pkgFromForm()),
			opts: JSON.stringify(optsFromForm()),
			thumb_description: el.thumbDesc ? el.thumbDesc.value : '',
			step: String(S.step)
		}).then(function (d) {
			el.savedAt.textContent = 'Draft saved ' + d.saved;
			if (!quiet) {
				say('Draft saved. Nothing on YouTube changed.', 'success', null, true);
				tipNear($('tw-save') || el.next, 'Draft saved. Nothing on YouTube changed.', 'success');
			}
		});
	}

	/* ================================================================ steps */

	function canGo(n) {
		if (n === 1 || n === 2) { return true; }
		if (!S.hasDetails) { return false; }
		if (n === 7) {
			return S.published || !!(S.plan && !S.plan.errors.length && S.plan.actions.length);
		}
		return true;
	}

	function updateNav() {
		var onSource = S.step <= 2;
		var donePublish = S.step === 7 && S.published && !!boot.backUrl;
		document.querySelectorAll('.tw-stepper button').forEach(function (b) {
			var n = parseInt(b.getAttribute('data-go'), 10);
			b.classList.toggle('is-current', n === S.step && !S.published);
			b.classList.toggle('is-done', S.published || (n < S.step && !(onSource && n <= 2)));
			b.disabled = !canGo(n) && n !== S.step;
		});
		el.back.disabled = S.step === 1 || donePublish;
		el.next.hidden = (S.step === 7 && !donePublish) || (S.step === 1 && !S.hasDetails);
		if (donePublish) {
			el.next.textContent = 'Done — back to videos →';
			el.next.disabled = false;
		} else if (S.step === 6) {
			el.next.textContent = 'Continue to publish →';
			el.next.disabled = !canGo(7);
		} else {
			el.next.textContent = 'Next →';
			el.next.disabled = S.step === 1 ? false : !canGo(S.step + 1);
		}
		syncPublishButtons();
	}

	function goBackToVideos() {
		if (!boot.backUrl) {
			return;
		}
		window.location.href = boot.backUrl;
	}

	function go(n, opts) {
		opts = opts || {};
		if (!canGo(n)) {
			if (n === 7) {
				say('Run the Review in step 6 first, and fix any red errors.', 'error');
			} else {
				say('Generate with AI or click Fill in by hand in step 1 first.', 'error');
			}
			return;
		}
		if (S.step === 3 && n > 3 && saved.thumb_url && !saved.thumb_uploaded) {
			if (!window.confirm('You have a thumbnail staged that is not on YouTube yet. Upload it first, or continue without uploading.')) {
				return;
			}
		}
		var prev = S.step;
		var changed = prev !== n;
		clearMsg();
		/* Set step before saveDraft so the draft stores the page we landed on. */
		S.step = n;
		rememberStep(n);
		if (changed && S.hasDetails) {
			saveDraft(true).catch(function () {});
		}
		document.querySelectorAll('.tw-step').forEach(function (sec) {
			var s = parseInt(sec.getAttribute('data-step'), 10);
			if (n <= 2) {
				sec.hidden = s > 2;
			} else {
				sec.hidden = s !== n;
			}
		});
		if (n === 3 && el.thumbZone) {
			try {
				el.thumbZone.focus({ preventScroll: true });
			} catch (err) {
				/* older browsers */
			}
		}
		if (n === 4) { loadPlaylists(false); }
		if (n === 5) { loadCalendar(false); }
		if (n === 6) { runReview(); }
		if (n === 7) { renderConfirm(); }
		updateNav();
		if (!opts.stay) {
			var target = document.querySelector('.tw-step[data-step="' + n + '"]') || root;
			/* Steps 1 and 2 share one page. Any other move changes pages — pin the
			   new step to the top. Same-page → Details also scrolls to its heading. */
			var sharedPage = prev <= 2 && n <= 2;
			if (!sharedPage || n === 2) {
				target.scrollIntoView({ block: 'start', behavior: 'smooth' });
			} else {
				softReveal(target);
			}
		}
	}

	document.querySelectorAll('.tw-stepper button').forEach(function (b) {
		b.addEventListener('click', function () { go(parseInt(b.getAttribute('data-go'), 10)); });
	});
	el.back.addEventListener('click', function () { go(S.step - 1); });
	el.next.addEventListener('click', function () {
		if (S.step === 7 && S.published && boot.backUrl) {
			goBackToVideos();
			return;
		}
		go(S.step + 1);
	});
	wire($('tw-save'), 'Saving...', function () { return saveDraft(false); });

	/* Any edit after a review makes it stale, so step 7 needs a fresh one.
	 * Source (1) and Thumbnail (3) edits do not touch the YouTube write plan. */
	function staleReview() {
		if (S.plan) {
			S.plan = null;
			el.review.innerHTML = '';
		}
		el.ack.checked = false;
		syncPublishButtons();
		updateNav();
	}
	function ignoresStale(target) {
		return !target || target === el.ack ||
			!!target.closest('.tw-step[data-step="1"]') ||
			!!target.closest('.tw-step[data-step="3"]');
	}
	root.addEventListener('input', function (e) {
		if (ignoresStale(e.target)) {
			return;
		}
		staleReview();
	});
	root.addEventListener('change', function (e) {
		if (ignoresStale(e.target)) {
			return;
		}
		staleReview();
	});

	/* ================================================================ step 1 */

	function isJunkTitle(t) {
		return !t.trim() || /^[\d\s_.:-]+$/.test(t.trim());
	}
	function toggleGuide() {
		$('tw-guide').hidden = el.transcript.value.trim() !== '';
	}
	el.transcript.addEventListener('input', toggleGuide);

	var captionsStatus = saved.captions_status === 'ok' || saved.captions_status === 'none' ? saved.captions_status : '';
	// Remember paid AI / image runs so a second click asks before spending again.
	var spent = {
		generate: !!(saved.ai_generated || (saved.pkg && Array.isArray(saved.pkg.titles) && saved.pkg.titles.length)),
		revise: !!saved.ai_revised,
		thumbDescribe: !!(saved.thumb_described || (saved.thumb_description || '').trim()),
		thumbGenerate: !!(saved.thumb_generated || saved.thumb_url),
		playlist: !!saved.playlist_polished
	};

	function warnIfSpent(key, what) {
		if (!spent[key]) {
			return true;
		}
		var label = what || 'this';
		return window.confirm('You already used credits on ' + label + '. Are you sure you want to try again and waste the points?');
	}

	function setPullStatus(text, state) {
		var status = $('tw-pull-status');
		if (!status) {
			return;
		}
		status.className = 'tw-pull-status' + (state ? ' is-' + state : '');
		if (!text) {
			status.textContent = '';
			status.hidden = true;
			return;
		}
		status.hidden = false;
		status.innerHTML = (state === 'working' ? '<span class="tw-spin" aria-hidden="true"></span>' : '') + esc(text);
	}

	function refreshPullLabel() {
		var btn = $('tw-pull');
		if (!btn) {
			return;
		}
		btn.textContent = captionsStatus ? 'Pull captions again' : 'Pull YouTube captions';
	}

	function showSavedPullStatus() {
		if (captionsStatus === 'ok') {
			var n = (el.transcript.value || '').trim() ? el.transcript.value.trim().split(/\n+/).length : 0;
			setPullStatus(n ? ('Captions already pulled (' + n + ' line' + (n === 1 ? '' : 's') + ').') : 'Captions already pulled.', 'success');
			return;
		}
		if (captionsStatus === 'none') {
			setPullStatus('Already tried. No captions found for this video.', 'error');
		}
	}

	(function () {
		var pullBtn = $('tw-pull');
		if (!pullBtn) {
			return;
		}
		pullBtn.addEventListener('click', function () {
			var forcePull = false;
			if (captionsStatus === 'ok' || captionsStatus === 'none') {
				if (!window.confirm('You already tried this. Are you sure you want to try again and waste the points?')) {
					return;
				}
				forcePull = true;
			}
			busy(pullBtn, true, 'Pulling...');
			setPullStatus('Pulling captions from YouTube…', 'working');
			call('captions', { force: forcePull ? '1' : '0' }).then(function (d) {
				el.transcript.value = d.transcript || '';
				captionsStatus = d.captions_status === 'ok' || d.captions_status === 'none' ? d.captions_status : captionsStatus;
				saved.captions_status = captionsStatus;
				toggleGuide();
				var n = (d.transcript || '').trim() ? (d.transcript.trim().split(/\n+/).length) : 0;
				if (d.cached) {
					setPullStatus(d.message || 'Using saved captions.', captionsStatus === 'none' ? 'error' : 'success');
					say(d.message || 'Using saved captions (no YouTube call).', captionsStatus === 'none' ? 'error' : 'info');
					return;
				}
				if (captionsStatus === 'none' || !n) {
					var noneMsg = d.message || 'No caption text came back. Paste a transcript instead.';
					setPullStatus(noneMsg, 'error');
					say(noneMsg, 'error');
					return;
				}
				setPullStatus('Pulled ' + n + ' line' + (n === 1 ? '' : 's') + '.', 'success');
				say('Captions pulled. Add notes, then Generate with AI.', 'success');
			}).catch(function (e) {
				setPullStatus(e.message || 'Caption pull failed.', 'error');
				say(e.message, 'error');
			}).finally(function () {
				busy(pullBtn, false);
				refreshPullLabel();
			});
		});
	})();

	function youtubePkg() {
		return {
			titles: [],
			title: cur.title || '',
			body: cur.description || '',
			chapters_heading: '',
			chapters: '',
			tags: cur.tags || [],
			hashtags: ''
		};
	}

	function textProvider() {
		var sel = $('tw-text-provider');
		return sel && sel.value === 'openai' ? 'openai' : 'gemini';
	}
	function textProviderLabel() {
		return textProvider() === 'openai' ? 'ChatGPT' : 'Gemini';
	}

	function descriptionAtRisk() {
		return !!((el.body.value || '').trim() || (el.title.value || '').trim() || (el.seedDesc.value || '').trim() || (cur.description || '').trim());
	}

	function showUndo(on) {
		var note = $('tw-draft-undo');
		if (note) {
			note.hidden = !on;
		}
	}

	function draftMatchesYoutube() {
		var tags = Array.isArray(cur.tags) ? cur.tags.join(', ') : (cur.tags || '');
		return el.title.value === (cur.title || '') && el.body.value === (cur.description || '') && el.tags.value === tags && !el.chapters.value.trim() && !el.hashtags.value.trim();
	}

	function showReplaceWarn(on) {
		var note = $('tw-replace-warn');
		if (note) {
			note.hidden = !on;
			if (on) {
				clearTip();
				var go = $('tw-replace-go');
				if (go) {
					go.focus({ preventScroll: true });
				}
				/* Always bring the warning into view — softReveal can skip when
				   it peeks under the sticky footer, so users miss why Generate stopped. */
				requestAnimationFrame(function () {
					note.scrollIntoView({ block: 'center', behavior: 'smooth' });
				});
			} else {
				clearTip();
			}
		}
	}

	function startGenerate() {
		showReplaceWarn(false);
		var button = $('tw-generate');
		var previousUndo = S.undoPkg;
		var undoPkg = S.hasDetails ? pkgFromForm() : youtubePkg();
		var who = textProviderLabel();
		busy(button, true, 'Writing...');
		tipNear(button, who + ' is writing. Stay here. This can take 20 to 60 seconds.', 'working');
		say(who + ' is writing. This can take 20 to 60 seconds. Nothing is saved to YouTube.', 'info', null, true, true);
		var forceEl = $('tw-force-generate');
		var force = forceEl && forceEl.checked ? '1' : '0';
		call('generate', { provider: textProvider(), force: force }).then(function (d) {
			S.undoPkg = undoPkg;
			if (!d.from_cache) {
				spent.generate = true;
			}
			saved.ai_generated = 1;
			saved.thumb_game = thumbCopyGame();
			rememberThumbGameLocal(saved.thumb_game);
			fillDetails(d.pkg);
			showUndo(true);
			if (S.step === 2) {
				saveDraft(true).catch(function () {});
			}
			go(2, { stay: true });
			var doneMsg = d.from_cache
				? 'Loaded a cached AI package for these inputs (no API call). Check Force regenerate if you want a fresh write.'
				: 'Done with ' + who + '. The draft below was replaced. Your starting title, description and notes are still above. Nothing was saved to YouTube.';
			say(doneMsg, 'success', d.warnings, true);
			tipNear(button, 'Draft ready in Details below. Review it, then click Next.', 'success');
			hintNext(3);
		}).catch(function (e) {
			S.undoPkg = previousUndo;
			showUndo(!!previousUndo);
			tipNear(button, e.message, 'error');
			say(e.message, 'error', null, true);
		}).finally(function () {
			busy(button, false);
		});
	}

	$('tw-generate').addEventListener('click', function () {
		var button = $('tw-generate');
		if (!el.transcript.value.trim()) {
			var info = (isJunkTitle(el.seedTitle.value) ? '' : el.seedTitle.value) + ' ' + el.seedDesc.value + ' ' + el.notes.value;
			if (info.trim().length < 60) {
				$('tw-guide').hidden = false;
				var needMore = 'No transcript, so the AI needs more to go on. Fill in the starting title, a short description and a few timed notes above.';
				tipNear(button, needMore, 'error');
				say(needMore, 'error', null, true);
				softReveal($('tw-guide'));
				return;
			}
		}
		if (!warnIfSpent('generate', 'a description for this video')) {
			return;
		}
		if (descriptionAtRisk()) {
			showReplaceWarn(true);
			return;
		}
		startGenerate();
	});
	if ($('tw-replace-go')) {
		$('tw-replace-go').addEventListener('click', startGenerate);
	}
	if ($('tw-replace-cancel')) {
		$('tw-replace-cancel').addEventListener('click', function () {
			showReplaceWarn(false);
			say('Kept the current description.', 'info', null, true);
		});
	}

	$('tw-undo-generate').addEventListener('click', function () {
		if (!S.undoPkg) {
			return;
		}
		fillDetails(S.undoPkg);
		S.undoPkg = null;
		showUndo(false);
		say('Restored the description from before Generate. Nothing was saved to YouTube.', 'info', null, true);
		saveDraft(true).catch(function () {});
	});

	$('tw-manual').addEventListener('click', function () {
		if (S.hasDetails && !draftMatchesYoutube() && !window.confirm('Replace the details in your draft with what is on YouTube right now?')) {
			return;
		}
		S.undoPkg = null;
		showUndo(false);
		fillDetails(youtubePkg());
		go(2, { stay: true });
		say('Loaded what is on YouTube now, under your starting notes. Edit anything. Nothing changes until step 7.', 'info', null, true);
		tipNear($('tw-manual'), 'Details are filled in below. Review them, then click Next.', 'success');
		hintNext(3);
	});

	function applyLiveHeader(d) {
		var titleEl = $('tw-head-title');
		if (titleEl && d.current && typeof d.current.title === 'string') {
			titleEl.textContent = d.current.title;
		}
		var badge = $('tw-head-badge');
		if (badge && d.privacy) {
			badge.className = 'tw-badge tw-badge-' + d.privacy;
			badge.textContent = d.privacy;
		}
		var dur = $('tw-head-duration');
		if (dur) {
			dur.textContent = d.duration_label || '';
		}
		var img = $('tw-head-thumb-img');
		if (img && d.thumb) {
			img.src = d.thumb;
		}
	}

	(function () {
		var refreshBtn = $('tw-refresh');
		if (!refreshBtn) {
			return;
		}
		refreshBtn.addEventListener('click', function () {
			var label = refreshBtn.textContent;
			refreshBtn.disabled = true;
			refreshBtn.textContent = 'Refreshing...';
			tipNear(refreshBtn, 'Refreshing from YouTube. Stay here.', 'working');
			call('refresh', {}).then(function (d) {
				cur = d.current || {};
				boot.current = cur;
				boot.duration = typeof d.duration === 'number' ? d.duration : boot.duration;
				boot.publishAtLocal = d.publishAtLocal || null;
				applyLiveHeader(d);
				staleReview();
				// Step 5 helpers are declared later in this scope (hoisted); refresh can update schedule UI.
				try { toggleSchedule(); } catch (e) { /* step 5 not wired yet */ }

				var notes = ['Updated the local list and header from YouTube.'];
				var dirty = false;
				var liveTitle = cur.title || '';
				var liveDesc = cur.description || '';
				if (el.seedTitle.value !== liveTitle || el.seedDesc.value !== liveDesc) {
					if (window.confirm('Replace the starting title and description with what is on YouTube now?')) {
						el.seedTitle.value = liveTitle;
						el.seedDesc.value = liveDesc;
						dirty = true;
						notes.push('Starting title and description were replaced.');
					}
				}
				if (S.hasDetails && !draftMatchesYoutube()) {
					if (window.confirm('Replace the draft Details with what is on YouTube right now?')) {
						S.undoPkg = null;
						showUndo(false);
						fillDetails(youtubePkg());
						dirty = true;
						notes.push('Draft Details were replaced.');
					}
				} else if (!S.hasDetails && (liveTitle || liveDesc)) {
					fillDetails(youtubePkg());
					dirty = true;
				}

				say(notes.join(' '), 'success', null, true);
				tipNear(refreshBtn, 'Live details loaded. About 1 API unit.', 'success');
				if (dirty) {
					return saveDraft(true);
				}
			}).catch(function (err) {
				tipNear(refreshBtn, err.message, 'error');
				say(err.message, 'error', null, true);
			}).finally(function () {
				refreshBtn.disabled = false;
				refreshBtn.textContent = label;
			});
		});
	})();

	/* ================================================================ step 2 */

	function titleLen(str) {
		/* Match PHP mb_strlen / YouTube's 100-character title limit. */
		return Array.from(String(str || '')).length;
	}

	function renderTitles() {
		el.titles.innerHTML = '';
		S.titles.forEach(function (t) {
			var label = document.createElement('label');
			var over = titleLen(t) > 100;
			if (over) {
				label.className = 'tw-title-over';
			}
			var r = document.createElement('input');
			r.type = 'radio';
			r.name = 'tw-title-pick';
			r.checked = t === el.title.value;
			r.addEventListener('change', function () {
				el.title.value = titleLen(t) > 100 ? Array.from(t).slice(0, 100).join('') : t;
				refreshCounts();
			});
			label.appendChild(r);
			label.appendChild(document.createTextNode(' ' + t + (over ? ' (' + titleLen(t) + '/100)' : '')));
			el.titles.appendChild(label);
		});
	}

	function assemble() {
		var parts = [];
		if (el.body.value.trim()) { parts.push(el.body.value.trim()); }
		var ch = el.chapters.value.trim();
		if (ch) { parts.push((el.heading.value.trim() ? el.heading.value.trim() + '\n\n' : '') + ch); }
		if (el.hashtags.value.trim()) { parts.push(el.hashtags.value.trim()); }
		return parts.join('\n\n');
	}

	function parseTags(str) {
		var seen = {};
		return str.split(',').map(function (t) { return t.trim(); }).filter(function (t) {
			var k = t.toLowerCase();
			if (!t || seen[k]) { return false; }
			seen[k] = true;
			return true;
		});
	}

	function tagCost(list) {
		return list.reduce(function (sum, t, i) {
			return sum + t.length + (t.indexOf(' ') > -1 ? 2 : 0) + (i ? 1 : 0);
		}, 0);
	}

	function parseHashtags(str) {
		var seen = {};
		return str.trim().split(/\s+/).filter(function (t) {
			if (!t) { return false; }
			var k = t.toLowerCase();
			if (seen[k]) { return false; }
			seen[k] = true;
			return true;
		});
	}

	function refreshCounts() {
		/* Title: 100 characters. Independent of the description byte budget. */
		var t = titleLen(el.title.value);
		if (el.titleCount) {
			el.titleCount.textContent = t + ' / 100';
			el.titleCount.classList.toggle('tw-warn', t > 90 && t <= 100);
			el.titleCount.classList.toggle('tw-over', t > 100);
		}
		if (el.title) {
			el.title.classList.toggle('tw-bad', t > 100);
		}

		/* Description: assembled body + chapters + hashtags, YouTube's 5000-byte cap. */
		var desc = assemble();
		if (el.preview) {
			el.preview.textContent = desc;
		}
		var b = new TextEncoder().encode(desc).length;
		if (el.descCount) {
			el.descCount.textContent = b + ' / 5000';
			el.descCount.classList.toggle('tw-warn', b > 4500 && b <= 5000);
			el.descCount.classList.toggle('tw-over', b > 5000);
		}
		if (el.body) {
			el.body.classList.toggle('tw-bad', b > 5000);
		}

		if (el.searchPreview) {
			var snippet = desc.replace(/\s+/g, ' ').trim().slice(0, 100);
			el.searchPreview.textContent = snippet
				? 'Search preview: ' + snippet + (desc.replace(/\s+/g, ' ').trim().length > 100 ? '...' : '')
				: 'Search preview: (empty)';
		}

		var tags = parseTags(el.tags.value);
		var tagChars = tagCost(tags);
		var tagN = tags.length;
		if (el.tagCount) {
			el.tagCount.textContent = tagN + ' tag' + (tagN === 1 ? '' : 's') + ', ' + tagChars + ' / 500 characters (aim for 4 to 6)';
			el.tagCount.classList.toggle('tw-warn', tagN > 6 && tagN <= 8);
			el.tagCount.classList.toggle('tw-over', tagN > 8 || tagChars > 500);
		}

		var hashes = parseHashtags(el.hashtags.value);
		var hashN = hashes.length;
		if (el.hashtagCount) {
			el.hashtagCount.textContent = hashN + ' hashtag' + (hashN === 1 ? '' : 's') + ' (only 3 show above the title)';
			el.hashtagCount.classList.toggle('tw-warn', hashN > 3);
			el.hashtagCount.classList.toggle('tw-over', false);
		}

		var first = el.chapters.value.trim().split('\n')[0] || '';
		el.chapters.classList.toggle('tw-bad', !!el.chapters.value.trim() && !/^0?0:00(\s|$)/.test(first));
	}
	['title', 'body', 'heading', 'chapters', 'tags', 'hashtags'].forEach(function (k) {
		el[k].addEventListener('input', refreshCounts);
	});

	wire($('tw-revise'), 'Applying...', function () {
		if (!el.tweak.value.trim()) {
			throw new Error('Type what you want changed.');
		}
		if (!warnIfSpent('revise', 'an AI tweak for this description')) {
			return null;
		}
		return call('revise', { instruction: el.tweak.value, pkg: JSON.stringify(pkgFromForm()), provider: textProvider() }).then(function (d) {
			spent.revise = true;
			spent.generate = true;
			saved.ai_revised = 1;
			saved.ai_generated = 1;
			fillDetails(d.pkg);
			el.tweak.value = '';
			say('Change applied to your draft.', 'success', d.warnings);
		});
	});

	/* ================================================================ step 3: thumbnail */

	function shotPayload() {
		return S.shots.map(function (s) {
			return { mime: s.mime, data: s.data };
		});
	}

	function reorderShots(from, to) {
		from = parseInt(from, 10);
		to = parseInt(to, 10);
		if (!S.shots.length || from === to || from < 0 || to < 0 || from >= S.shots.length || to >= S.shots.length) {
			return;
		}
		var moved = S.shots.splice(from, 1)[0];
		S.shots.splice(to, 0, moved);
		renderShots();
		say('Swapped. First image is background, second is picture-in-picture.', 'success');
	}

	function renderShots() {
		if (!el.thumbShots) {
			return;
		}
		el.thumbShots.innerHTML = '';
		S.shots.forEach(function (shot, i) {
			var card = document.createElement('div');
			card.className = 'tw-thumb-shot' + (S.shots.length > 1 ? ' is-draggable' : '');
			card.dataset.index = String(i);
			var img = document.createElement('img');
			img.src = shot.url;
			img.alt = i === 0 ? 'Screenshot 1, main background' : 'Screenshot 2, picture-in-picture';
			img.draggable = false;
			var role = document.createElement('p');
			role.className = 'description tw-thumb-shot-role';
			role.textContent = i === 0 ? '1. Main background' : '2. Picture-in-picture';
			var rm = document.createElement('button');
			rm.type = 'button';
			rm.className = 'button-link tw-thumb-remove';
			rm.textContent = 'Remove';
			rm.addEventListener('click', function (e) {
				e.stopPropagation();
				S.shots.splice(i, 1);
				renderShots();
			});
			if (S.shots.length > 1) {
				card.draggable = true;
				card.setAttribute('title', 'Drag to swap background and picture-in-picture');
				card.addEventListener('dragstart', function (e) {
					e.stopPropagation();
					e.dataTransfer.effectAllowed = 'move';
					e.dataTransfer.setData('application/x-tw-shot-index', String(i));
					e.dataTransfer.setData('text/plain', 'tw-shot:' + i);
					card.classList.add('is-dragging');
					if (el.thumbZone) {
						el.thumbZone.classList.add('is-reordering');
					}
				});
				card.addEventListener('dragend', function () {
					card.classList.remove('is-dragging');
					if (el.thumbZone) {
						el.thumbZone.classList.remove('is-reordering', 'is-drag');
					}
					Array.prototype.forEach.call(el.thumbShots.querySelectorAll('.tw-thumb-shot'), function (node) {
						node.classList.remove('is-drop-target');
					});
				});
				card.addEventListener('dragover', function (e) {
					if (!el.thumbZone || !el.thumbZone.classList.contains('is-reordering')) {
						return;
					}
					e.preventDefault();
					e.stopPropagation();
					e.dataTransfer.dropEffect = 'move';
					card.classList.add('is-drop-target');
				});
				card.addEventListener('dragleave', function () {
					card.classList.remove('is-drop-target');
				});
				card.addEventListener('drop', function (e) {
					if (!el.thumbZone || !el.thumbZone.classList.contains('is-reordering')) {
						return;
					}
					e.preventDefault();
					e.stopPropagation();
					card.classList.remove('is-drop-target');
					el.thumbZone.classList.remove('is-reordering', 'is-drag');
					var raw = e.dataTransfer.getData('application/x-tw-shot-index') || e.dataTransfer.getData('text/plain');
					var from = String(raw || '').replace(/^tw-shot:/, '');
					reorderShots(from, i);
				});
			}
			card.appendChild(img);
			card.appendChild(role);
			card.appendChild(rm);
			el.thumbShots.appendChild(card);
		});
		if (el.thumbClear) {
			el.thumbClear.hidden = !S.shots.length;
		}
		if (el.thumbZone) {
			el.thumbZone.classList.toggle('has-shots', S.shots.length > 0);
		}
		syncLogoForShots();
	}

	function syncLogoForShots() {
		var note = $('tw-game-logo-note');
		var game = S.logos.game;
		if (!game) {
			return;
		}
		if (S.shots.length > 1 && game.pos === 'upper-right') {
			game.pos = 'lower-right';
			game.autoPip = true;
			renderLogo('game');
			saveLogos();
		} else if (S.shots.length < 2 && game.autoPip && game.pos === 'lower-right') {
			game.pos = 'upper-right';
			game.autoPip = false;
			renderLogo('game');
			saveLogos();
		}
		if (note) {
			if (S.shots.length > 1 && game.pos === 'upper-left') {
				note.textContent = 'First screenshot is the main background. Second is the picture-in-picture in the top right. The game logo stays top left.';
			} else if (S.shots.length > 1) {
				note.textContent = 'First screenshot is the main background. Second is the picture-in-picture in the top right, so the game logo moves to the bottom right.';
			} else {
				note.textContent = 'Headline stays top left. With one screenshot the game logo sits top right, or top left if you pick that.';
			}
		}
	}

	function readImageFile(file) {
		return new Promise(function (resolve, reject) {
			if (!file || !/^image\/(png|jpeg|jpg|webp|gif)$/i.test(file.type)) {
				reject(new Error('Use a PNG, JPEG, WebP or GIF screenshot.'));
				return;
			}
			var reader = new FileReader();
			reader.onerror = function () { reject(new Error('Could not read that image.')); };
			reader.onload = function () {
				var dataUrl = String(reader.result || '');
				var img = new Image();
				img.onload = function () {
					var max = 1280;
					var w = img.width;
					var h = img.height;
					if (w > max || h > max) {
						var scale = Math.min(max / w, max / h);
						w = Math.round(w * scale);
						h = Math.round(h * scale);
					}
					var canvas = document.createElement('canvas');
					canvas.width = w;
					canvas.height = h;
					var ctx = canvas.getContext('2d');
					ctx.drawImage(img, 0, 0, w, h);
					// Always JPEG — pasted PNGs stay huge even after resize and trip nginx 413.
					var mime = 'image/jpeg';
					var out = canvas.toDataURL(mime, 0.72);
					var comma = out.indexOf(',');
					resolve({
						mime: mime,
						data: out.slice(comma + 1),
						url: out
					});
				};
				img.onerror = function () { reject(new Error('Could not decode that image.')); };
				img.src = dataUrl;
			};
			reader.readAsDataURL(file);
		});
	}

	function addShotFromFile(file) {
		if (S.shots.length >= 2) {
			say('Two screenshots max. Remove one first.', 'error');
			return Promise.resolve();
		}
		return readImageFile(file).then(function (shot) {
			S.shots.push(shot);
			renderShots();
			say(S.shots.length === 1 ? 'Main background ready. Paste a second shot for picture-in-picture, or write the description.' : 'Background and picture-in-picture ready.', 'success');
		});
	}

	function normThumbUrl(url) {
		var raw = String(url || '').trim().split(/\s+/)[0];
		if (!raw || raw.charAt(0) === '#') {
			return '';
		}
		try {
			var abs = new URL(raw, window.location.href);
			abs.hash = '';
			return abs.href;
		} catch (err) {
			return raw;
		}
	}

	function findRefById(id) {
		var want = parseInt(id, 10);
		if (!want) {
			return null;
		}
		for (var i = 0; i < S.refs.length; i++) {
			if (parseInt(S.refs[i].id, 10) === want) {
				return S.refs[i];
			}
		}
		return null;
	}

	function findRefByUrl(url) {
		var want = normThumbUrl(url);
		if (!want) {
			return null;
		}
		for (var i = 0; i < S.refs.length; i++) {
			var item = S.refs[i];
			if (normThumbUrl(item.url) === want || normThumbUrl(item.thumb) === want) {
				return item;
			}
		}
		return null;
	}

	function transferImageUrl(dt) {
		if (!dt) {
			return '';
		}
		var uri = '';
		try {
			uri = dt.getData('text/uri-list') || '';
		} catch (err) {}
		uri = String(uri).split('\n').map(function (line) {
			return line.trim();
		}).filter(function (line) {
			return line && line.charAt(0) !== '#';
		})[0] || '';
		if (uri) {
			return uri;
		}
		var html = '';
		try {
			html = dt.getData('text/html') || '';
		} catch (err2) {}
		var match = String(html).match(/<img[^>]+src=["']([^"']+)["']/i);
		return match ? match[1] : '';
	}

	function transferKnownRef(dt) {
		if (!dt) {
			return null;
		}
		var id = '';
		try {
			id = dt.getData('application/x-tw-ref-id') || '';
		} catch (err) {}
		var byId = findRefById(id);
		if (byId) {
			return byId;
		}
		return findRefByUrl(transferImageUrl(dt));
	}

	function takeClipboardImages(e) {
		var items = e.clipboardData && e.clipboardData.items;
		if (!items) {
			return false;
		}
		var files = [];
		for (var i = 0; i < items.length; i++) {
			if (items[i].type && items[i].type.indexOf('image/') === 0) {
				var f = items[i].getAsFile();
				if (f) {
					files.push(f);
				}
			}
		}
		if (!files.length) {
			return false;
		}
		e.preventDefault();
		var known = transferKnownRef(e.clipboardData);
		var chain = Promise.resolve();
		files.slice(0, 2 - S.shots.length).forEach(function (file) {
			chain = chain.then(function () { return addShotFromFile(file); });
			if (!known) {
				saveReference(file);
			}
		});
		chain.catch(function (err) { say(err.message, 'error'); });
		return true;
	}

	if (el.thumbZone) {
		el.thumbZone.addEventListener('click', function (e) {
			if (e.target.closest('button') || e.target.closest('a') || e.target.closest('input')) {
				return;
			}
			el.thumbZone.focus();
		});
		el.thumbZone.addEventListener('paste', function (e) {
			if (takeClipboardImages(e)) {
				e.stopPropagation();
			}
		});
		el.thumbZone.addEventListener('dragover', function (e) {
			e.preventDefault();
			if (el.thumbZone.classList.contains('is-reordering')) {
				return;
			}
			el.thumbZone.classList.add('is-drag');
		});
		el.thumbZone.addEventListener('dragleave', function () {
			el.thumbZone.classList.remove('is-drag');
		});
		el.thumbZone.addEventListener('drop', function (e) {
			e.preventDefault();
			el.thumbZone.classList.remove('is-drag');
			var types = e.dataTransfer && e.dataTransfer.types ? Array.prototype.slice.call(e.dataTransfer.types) : [];
			if (types.indexOf('application/x-tw-shot-index') !== -1 || el.thumbZone.classList.contains('is-reordering')) {
				el.thumbZone.classList.remove('is-reordering');
				return;
			}
			var known = transferKnownRef(e.dataTransfer);
			if (known) {
				addShotFromAttachment({
					url: known.url,
					mime: 'image/png',
					filename: 'tw-ref-' + known.id + '.png'
				}).catch(function (err) { say(err.message, 'error'); });
				return;
			}
			var files = e.dataTransfer && e.dataTransfer.files;
			if (!files || !files.length) {
				return;
			}
			var chain = Promise.resolve();
			Array.prototype.slice.call(files, 0, 2 - S.shots.length).forEach(function (file) {
				chain = chain.then(function () { return addShotFromFile(file); });
				saveReference(file);
			});
			chain.catch(function (err) { say(err.message, 'error'); });
		});
		document.addEventListener('paste', function (e) {
			if (S.step !== 3) {
				return;
			}
			var t = e.target;
			if (t && (t.tagName === 'TEXTAREA' || t.tagName === 'INPUT') && t !== el.thumbZone) {
				return;
			}
			takeClipboardImages(e);
		});
	}
	function addShotFromAttachment(attachment) {
		var data = attachment.toJSON ? attachment.toJSON() : attachment;
		var url = data.url || '';
		var mime = data.mime || 'image/jpeg';
		if (!url) {
			return Promise.reject(new Error('That library image has no file URL.'));
		}
		return fetch(url, { credentials: 'same-origin' }).then(function (res) {
			if (!res.ok) {
				throw new Error('Could not load that image from the Media Library.');
			}
			return res.blob();
		}).then(function (blob) {
			var type = blob.type && /^image\//.test(blob.type) ? blob.type : mime;
			var file = new File([blob], data.filename || 'screenshot', { type: type });
			return addShotFromFile(file);
		});
	}

	function openMediaLibrary() {
		if (S.shots.length >= 2) {
			say('Two screenshots max. Remove one first.', 'error');
			return;
		}
		if (!window.wp || !wp.media) {
			if (el.thumbFile) {
				el.thumbFile.click();
			}
			return;
		}
		var remaining = 2 - S.shots.length;
		var frame = wp.media({
			title: remaining > 1 ? 'Add screenshots' : 'Add a screenshot',
			button: { text: 'Use image' },
			library: { type: 'image' },
			multiple: remaining > 1
		});
		frame.on('select', function () {
			var picked = frame.state().get('selection').toArray().slice(0, 2 - S.shots.length);
			var chain = Promise.resolve();
			picked.forEach(function (attachment) {
				chain = chain.then(function () { return addShotFromAttachment(attachment); });
			});
			chain.catch(function (err) { say(err.message, 'error'); });
		});
		frame.open();
	}

	if ($('tw-thumb-add')) {
		$('tw-thumb-add').addEventListener('click', function (e) {
			e.preventDefault();
			e.stopPropagation();
			openMediaLibrary();
		});
	}
	if (el.thumbFile) {
		el.thumbFile.addEventListener('change', function () {
			var file = el.thumbFile.files && el.thumbFile.files[0];
			el.thumbFile.value = '';
			if (!file) {
				return;
			}
			saveReference(file);
			addShotFromFile(file).catch(function (err) { say(err.message, 'error'); });
		});
	}

	function saveReference(file) {
		if (!file) {
			return;
		}
		var data = new FormData();
		data.append('action', 'tw_thumb_ref_save');
		data.append('nonce', TW.nonce);
		data.append('video', boot.videoId || '');
		data.append('image', file, file.name || 'tw-ref.png');
		TWAjax.stamp(data);
		fetch(TW.ajax, { method: 'POST', body: data, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (json) {
				if (!json.success) {
					throw new Error(typeof json.data === 'string' ? json.data : 'Could not save that image.');
				}
				var item = json.data;
				var already = S.refs.some(function (ref) { return ref.id === item.id; });
				S.refs = [item].concat(S.refs.filter(function (ref) { return ref.id !== item.id; })).slice(0, 24);
				renderRefs();
				if (!already) {
					say('Saved in the Media Library. Click it below to look or copy.', 'success');
				}
			})
			.catch(function (err) { say(err.message, 'error'); });
	}

	function renderRefs() {
		var list = $('tw-thumb-ref-list');
		if (!list) {
			return;
		}
		list.innerHTML = '';
		if (!S.refs.length) {
			var empty = document.createElement('p');
			empty.className = 'description';
			empty.textContent = 'Nothing saved for this video yet. Paste a thumbnail and it stays here.';
			list.appendChild(empty);
			return;
		}
		S.refs.forEach(function (item) {
			var card = document.createElement('div');
			card.className = 'tw-thumb-ref';
			var img = document.createElement('img');
			img.src = item.thumb || item.url;
			img.alt = item.title || 'Saved thumbnail';
			img.draggable = true;
			img.addEventListener('dragstart', function (e) {
				if (!e.dataTransfer) {
					return;
				}
				e.dataTransfer.setData('application/x-tw-ref-id', String(item.id));
				e.dataTransfer.setData('text/uri-list', item.url || item.thumb || '');
				e.dataTransfer.effectAllowed = 'copy';
			});
			img.addEventListener('click', function () { openRef(item, 'ref'); });
			var row = document.createElement('p');
			row.className = 'tw-inline';
			var look = document.createElement('button');
			look.type = 'button';
			look.className = 'button';
			look.textContent = 'Look';
			look.addEventListener('click', function () { openRef(item, 'ref'); });
			var copy = document.createElement('button');
			copy.type = 'button';
			copy.className = 'button';
			copy.textContent = 'Copy';
			copy.addEventListener('click', function () { copyRef(item, copy); });
			var del = document.createElement('button');
			del.type = 'button';
			del.className = 'button';
			del.textContent = 'Delete';
			del.addEventListener('click', function () { deleteRef(item); });
			row.appendChild(look);
			row.appendChild(copy);
			row.appendChild(del);
			card.appendChild(img);
			card.appendChild(row);
			list.appendChild(card);
		});
	}

	var libraryBackfilled = false;

	/** Import older loose generated files into the Media Library once per session. */
	function ensureLibraryBackfill() {
		if (libraryBackfilled) {
			return Promise.resolve(null);
		}
		return call('thumb_library').then(function (d) {
			libraryBackfilled = true;
			if (d && d.usage && typeof TW !== 'undefined') {
				TW.thumbLibrary = d.usage;
			}
			if (d && d.imported > 0) {
				say('Brought ' + d.imported + ' earlier generated thumbnail' + (d.imported === 1 ? '' : 's') + ' into the Media Library.', 'success');
			}
			return d;
		}).catch(function () {
			libraryBackfilled = true;
			return null;
		});
	}

	function injectThumbPickerNote(frame) {
		try {
			var root = frame && frame.$el ? frame.$el : null;
			if (!root || !root.length) {
				return;
			}
			if (root.find('.tw-thumb-picker-note').length) {
				return;
			}
			var note = document.createElement('p');
			note.className = 'tw-thumb-picker-note description';
			note.textContent = 'This is where your previously generated thumbnails live. Search is prefilled for UploadWriter generations — clear it to browse the rest of the Media Library.';
			var host = root.find('.media-frame-title').first();
			if (host.length) {
				host.append(note);
			} else {
				root.find('.media-frame-content').first().prepend(note);
			}
		} catch (e) {}
	}

	var refReturnFocus = null;
	var refInertSiblings = [];
	var refBodyOverflow = '';

	function openRef(item, kind) {
		var box = $('tw-thumb-lightbox');
		var img = $('tw-thumb-lightbox-img');
		var edit = $('tw-thumb-lightbox-edit');
		if (!box || !img) {
			return;
		}
		kind = kind || 'ref';
		img.src = item.url;
		img.alt = item.title || 'Saved thumbnail';
		if (edit) {
			edit.href = item.edit || item.url;
		}
        if (box.hidden) {
            refReturnFocus = document.activeElement;
            refBodyOverflow = document.body.style.overflow;
            var branch = box;
            while (branch.parentElement) {
                Array.prototype.forEach.call(branch.parentElement.children, function (sibling) {
                    if (sibling !== branch && !sibling.inert) {
                        refInertSiblings.push(sibling);
                        sibling.inert = true;
                    }
                });
                branch = branch.parentElement;
            }
        }
        box.hidden = false;
        box.dataset.id = String(item.id);
        box.dataset.kind = kind;
        document.body.style.overflow = 'hidden';
        var close = $('tw-thumb-lightbox-close');
        if (close) { close.focus(); }
	}

	function closeRef() {
		var box = $('tw-thumb-lightbox');
        if (box && !box.hidden) {
            box.hidden = true;
            refInertSiblings.forEach(function (sibling) { sibling.inert = false; });
            refInertSiblings = [];
            document.body.style.overflow = refBodyOverflow;
            if (refReturnFocus && refReturnFocus.isConnected) { refReturnFocus.focus(); }
            refReturnFocus = null;
        }
	}

	function deleteRef(item) {
		if (!item || !item.id) {
			return;
		}
		if (!window.confirm('Delete this saved reference from the Media Library?')) {
			return;
		}
		call('thumb_ref_delete', { id: String(item.id) }).then(function () {
			S.refs = S.refs.filter(function (ref) { return ref.id !== item.id; });
			renderRefs();
			var box = $('tw-thumb-lightbox');
			if (box && !box.hidden && String(box.dataset.id) === String(item.id)) {
				closeRef();
			}
			say('Deleted that reference.', 'success');
		}).catch(function (err) {
			say(err.message, 'error');
		});
	}

	function lightboxItem() {
		var box = $('tw-thumb-lightbox');
		if (!box) {
			return null;
		}
		var id = parseInt(box.dataset.id, 10);
		var kind = box.dataset.kind || 'ref';
		var found = null;
		(S.refs || []).forEach(function (ref) {
			if (ref.id === id) {
				found = ref;
			}
		});
		return found ? { item: found, kind: kind } : null;
	}

	function copyRef(item, button) {
		var label = button ? button.textContent : '';
		fetch(item.url, { credentials: 'same-origin' })
			.then(function (r) {
				if (!r.ok) {
					throw new Error('Could not read that image.');
				}
				return r.blob();
			})
			.then(function (blob) {
				if (blob.type === 'image/png') {
					return blob;
				}
				return new Promise(function (resolve, reject) {
					var img = new Image();
					img.onload = function () {
						var canvas = document.createElement('canvas');
						canvas.width = img.naturalWidth;
						canvas.height = img.naturalHeight;
						canvas.getContext('2d').drawImage(img, 0, 0);
						canvas.toBlob(function (png) {
							if (png) {
								resolve(png);
							} else {
								reject(new Error('Could not copy that image.'));
							}
						}, 'image/png');
					};
					img.onerror = function () { reject(new Error('Could not copy that image.')); };
					img.src = URL.createObjectURL(blob);
				});
			})
			.then(function (png) {
				if (!navigator.clipboard || !window.ClipboardItem) {
					throw new Error('This browser cannot copy images. Use Open in Media Library.');
				}
				return navigator.clipboard.write([new ClipboardItem({ 'image/png': png })]);
			})
			.then(function () {
				if (button) {
					button.textContent = 'Copied';
					setTimeout(function () { button.textContent = label || 'Copy'; }, 1200);
				}
				say('Image copied. Paste it wherever you need it.', 'success');
			})
			.catch(function (err) { say(err.message, 'error'); });
	}

	function renderLogo(which) {
		var logo = S.logos[which];
		var img = $('tw-' + which + '-logo-preview');
		var pos = $('tw-' + which + '-logo-pos');
		var clear = $('tw-' + which + '-logo-clear');
		var wrap = $('tw-' + which + '-logo-selected');
		var has = !!(logo && logo.id && logo.url);
		if (pos && logo) {
			pos.value = logo.pos || (which === 'game' ? 'upper-right' : 'lower-left');
			logo.pos = pos.value;
		}
		if (wrap) {
			wrap.hidden = !has;
		}
		if (img) {
			if (has) {
				img.src = logo.url;
				img.hidden = logo.pos === 'none';
				img.alt = which === 'game' ? 'Selected game logo' : 'Selected channel logo';
			} else {
				img.removeAttribute('src');
				img.hidden = true;
			}
		}
		if (clear) {
			clear.hidden = !has;
		}
	}

	function guessGameName() {
		var picked = thumbCopyGame();
		if (picked) {
			return picked;
		}
		var title = (el.title && el.title.value) || (el.seedTitle && el.seedTitle.value) || '';
		title = String(title).replace(/\s+/g, ' ').trim();
		if (!title) {
			return '';
		}
		var cut = title.split(/[:|\-–—]/);
		return (cut[0] || title).trim();
	}

	function syncGameEcho() {
		var echo = $('tw-thumb-game-echo');
		if (!echo) {
			return;
		}
		var name = thumbCopyGame();
		echo.textContent = name
			? ('Game from step 1: ' + name + '. Change it there if the wrong title is leaking into the brief.')
			: 'Game is set in step 1 (Source). Change it there if the wrong title is leaking into the brief.';
	}

	function saveLogos(extra) {
		var payload = {
			game_logo_id: S.logos.game.id || 0,
			game_logo_pos: S.logos.game.pos,
			channel_logo_id: S.logos.channel.id || 0,
			channel_logo_pos: S.logos.channel.pos,
			game_name: guessGameName()
		};
		if (extra && typeof extra === 'object') {
			Object.keys(extra).forEach(function (key) {
				payload[key] = extra[key];
			});
		}
		return call('thumb_logos_save', payload).catch(function (err) { say(err.message, 'error'); });
	}

	function setGameLogo(item) {
		if (!item || !item.id) {
			return;
		}
		S.logos.game.id = item.id;
		S.logos.game.url = item.url;
		S.logos.game.cleared = false;
		renderLogo('game');
		renderLogoSuggestions(S.logoSuggestions || []);
		saveLogos();
		say('Game logo set. Create thumbnail will place this PNG in the corner, not as the finished card.', 'success');
	}

	function clearLogo(which) {
		var prevId = S.logos[which].id || 0;
		S.logos[which].id = 0;
		S.logos[which].url = '';
		if (which === 'game') {
			S.logos.game.cleared = true;
			S.logoSuggestions = (S.logoSuggestions || []).filter(function (item) {
				return parseInt(item.id, 10) !== prevId;
			});
			renderLogoSuggestions(S.logoSuggestions);
		}
		renderLogo(which);
		var extra = which === 'game' && prevId ? { forget_logo_id: prevId } : {};
		saveLogos(extra).then(function () {
			say(which === 'game' ? 'Game logo removed. It will not be remembered for this game name.' : 'Channel logo removed.', 'success');
		});
	}

	function renderLogoSuggestions(items) {
		var box = $('tw-game-logo-suggestions');
		if (!box) {
			return;
		}
		S.logoSuggestions = items || [];
		box.innerHTML = '';
		if (!S.logoSuggestions.length) {
			var empty = document.createElement('p');
			empty.className = 'description';
			empty.textContent = 'No matching logos yet. Upload a transparent PNG to the Media Library, then Find or Choose logo PNG.';
			box.appendChild(empty);
			return;
		}
		S.logoSuggestions.forEach(function (item) {
			var btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'tw-logo-suggestion' + (item.id === S.logos.game.id ? ' is-active' : '');
			btn.title = item.title || 'Game logo';
			var img = document.createElement('img');
			img.src = item.thumb || item.url;
			img.alt = item.title || 'Game logo';
			var label = document.createElement('span');
			label.textContent = item.title || 'Logo';
			btn.appendChild(img);
			btn.appendChild(label);
			btn.addEventListener('click', function () { setGameLogo(item); });
			box.appendChild(btn);
		});
	}

	function findGameLogos(q) {
		var query = (q || '').trim();
		if (!query && $('tw-game-logo-search')) {
			query = $('tw-game-logo-search').value.trim();
		}
		if (!query) {
			query = guessGameName();
			if ($('tw-game-logo-search') && query) {
				$('tw-game-logo-search').value = query;
			}
		}
		return call('thumb_logo_search', { q: query, game_name: query }).then(function (d) {
			renderLogoSuggestions(d.items || []);
			if ((d.items || []).length === 1 && !S.logos.game.id && !S.logos.game.cleared) {
				setGameLogo(d.items[0]);
			} else if (!(d.items || []).length) {
				say('No logo found for that name. Upload the PNG to the Media Library, then search again.', 'info');
			}
		}).catch(function (err) { say(err.message, 'error'); });
	}

	function pickLogo(which) {
		if (!window.wp || !wp.media) {
			say('The Media Library did not load. Refresh the page and try again.', 'error');
			return;
		}
		var search = which === 'game' ? (($('tw-game-logo-search') && $('tw-game-logo-search').value.trim()) || guessGameName()) : '';
		var frame = wp.media({
			title: which === 'game' ? 'Game logo' : 'Channel logo',
			button: { text: 'Use this logo' },
			library: { type: 'image', search: search },
			multiple: false
		});
		frame.on('open', function () {
			if (!search || !frame.library) {
				return;
			}
			var lib = frame.state().get('library');
			if (lib && lib.props) {
				lib.props.set({ search: search });
			}
		});
		frame.on('select', function () {
			var att = frame.state().get('selection').first().toJSON();
			S.logos[which].id = att.id;
			S.logos[which].url = att.url;
			renderLogo(which);
			saveLogos();
			if (which === 'game') {
				findGameLogos(search || guessGameName());
			}
		});
		frame.open();
	}

	if (boot.logos) {
		['game', 'channel'].forEach(function (which) {
			var saved = boot.logos[which] || {};
			S.logos[which] = {
				id: saved.id || 0,
				url: saved.url || '',
				pos: saved.pos || S.logos[which].pos
			};
			renderLogo(which);
			var pos = $('tw-' + which + '-logo-pos');
			var pick = $('tw-' + which + '-logo-pick');
			var clear = $('tw-' + which + '-logo-clear');
			if (pos) {
				pos.addEventListener('change', function () {
					S.logos[which].pos = pos.value;
					if (which === 'game') {
						S.logos.game.autoPip = false;
					}
					var before = S.logos[which].pos;
					syncLogoForShots();
					if (S.logos[which].pos === before) {
						renderLogo(which);
						saveLogos();
					}
				});
			}
			if (pick) {
				pick.addEventListener('click', function () { pickLogo(which); });
			}
			if (clear) {
				clear.addEventListener('click', function () { clearLogo(which); });
			}
		});
		syncLogoForShots();
		if ($('tw-game-logo-find')) {
			$('tw-game-logo-find').addEventListener('click', function () { findGameLogos(); });
		}
		if ($('tw-game-logo-search')) {
			$('tw-game-logo-search').addEventListener('keydown', function (e) {
				if (e.key === 'Enter') {
					e.preventDefault();
					findGameLogos();
				}
			});
			if (!$('tw-game-logo-search').value) {
				$('tw-game-logo-search').value = guessGameName();
			}
			findGameLogos($('tw-game-logo-search').value || guessGameName());
		}
	}

	if ($('tw-thumb-ref-list')) {
		call('thumb_refs').then(function (d) {
			S.refs = d.items || [];
			renderRefs();
		}).catch(function () {
			renderRefs();
		});
	}
	if ($('tw-thumb-lightbox')) {
		$('tw-thumb-lightbox').addEventListener('click', function (e) {
			if (e.target === $('tw-thumb-lightbox')) {
				closeRef();
			}
		});
	}
	if ($('tw-thumb-lightbox-close')) {
		$('tw-thumb-lightbox-close').addEventListener('click', closeRef);
	}
	if ($('tw-thumb-lightbox-copy')) {
		$('tw-thumb-lightbox-copy').addEventListener('click', function () {
			var hit = lightboxItem();
			if (hit) {
				copyRef(hit.item, $('tw-thumb-lightbox-copy'));
			}
		});
	}
	if ($('tw-thumb-lightbox-delete')) {
		$('tw-thumb-lightbox-delete').addEventListener('click', function () {
			var hit = lightboxItem();
			if (hit) {
				deleteRef(hit.item);
			}
		});
	}
    document.addEventListener('keydown', function (e) {
        var box = $('tw-thumb-lightbox');
        if (!box || box.hidden) { return; }
        if (e.key === 'Escape') { e.preventDefault(); closeRef(); return; }
        if (e.key !== 'Tab') { return; }
        var focusable = Array.prototype.filter.call(box.querySelectorAll('a[href],button,input,select,textarea,[tabindex]'), function (node) {
            return !node.disabled && node.tabIndex >= 0 && node.getClientRects().length > 0;
        });
        if (!focusable.length) { e.preventDefault(); return; }
        var first = focusable[0], last = focusable[focusable.length - 1];
        if (e.shiftKey && (document.activeElement === first || !box.contains(document.activeElement))) {
            e.preventDefault(); last.focus();
        } else if (!e.shiftKey && (document.activeElement === last || !box.contains(document.activeElement))) {
            e.preventDefault(); first.focus();
        }
    });
	if (el.thumbClear) {
		el.thumbClear.addEventListener('click', function () {
			S.shots = [];
			renderShots();
		});
	}

	function updateThumbStatus() {
		var status = $('tw-thumb-status');
		if (!status) {
			return;
		}
		if (!saved.thumb_url) {
			status.hidden = true;
			status.textContent = '';
			status.className = 'description tw-thumb-status';
			return;
		}
		status.hidden = false;
		if (saved.thumb_uploaded) {
			status.textContent = 'Uploaded to YouTube.';
			status.className = 'description tw-thumb-status is-uploaded';
		} else {
			status.textContent = 'Staged. Not on YouTube yet.';
			status.className = 'description tw-thumb-status is-staged';
		}
	}

	function showThumbCompare(finishedUrl) {
		var compare = $('tw-thumb-compare');
		var before = $('tw-thumb-compare-before');
		var after = $('tw-thumb-compare-after');
		if (!compare || !before || !after) {
			return;
		}
		var source = S.shots[0] && S.shots[0].url ? S.shots[0].url : '';
		if (!source || !finishedUrl) {
			compare.hidden = true;
			before.removeAttribute('src');
			after.removeAttribute('src');
			return;
		}
		before.src = source;
		after.src = finishedUrl;
		compare.hidden = false;
	}

	function showThumbResult(url) {
		if (!el.thumbResult || !url) {
			return;
		}
		el.thumbResult.hidden = false;
		el.thumbPreview.src = url;
		saved.thumb_url = url;
		showThumbCompare(url);
		if (el.thumbDownload) {
			el.thumbDownload.href = url;
			var stamp = new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-');
			el.thumbDownload.setAttribute('download', 'tw-thumb-' + (boot.videoId || 'video') + '-' + stamp + '.png');
		}
		if ($('tw-thumb-upload')) {
			$('tw-thumb-upload').disabled = false;
		}
		updateThumbStatus();
	}

	function hideThumbResult() {
		if (!el.thumbResult) {
			return;
		}
		el.thumbResult.hidden = true;
		if (el.thumbPreview) {
			el.thumbPreview.removeAttribute('src');
		}
		if (el.thumbDownload) {
			el.thumbDownload.href = '#';
		}
		showThumbCompare('');
		saved.thumb_url = '';
		saved.thumb_generated = 0;
		saved.thumb_uploaded = 0;
		spent.thumbGenerate = false;
		updateThumbStatus();
	}

	function pickFinishedThumbnail() {
		if (!window.wp || !wp.media) {
			say('The Media Library did not load. Refresh the page and try again.', 'error');
			return;
		}
		var frame = wp.media({
			title: 'Choose finished thumbnail',
			button: { text: 'Use this image' },
			library: { type: 'image' },
			multiple: false
		});
		function preferGeneratedLibrary() {
			try {
				var lib = frame.state().get('library');
				if (lib && lib.props) {
					// Prefer UploadWriter generations (title starts with that). Clear search to see everything.
					lib.props.set({ search: 'UploadWriter thumbnail' });
				}
			} catch (e) {}
		}
		frame.on('ready', function () {
			preferGeneratedLibrary();
			injectThumbPickerNote(frame);
		});
		frame.on('open', function () {
			injectThumbPickerNote(frame);
		});
		frame.on('select', function () {
			var att = frame.state().get('selection').first().toJSON();
			if (!att || !att.id) {
				say('Pick an image from the Media Library.', 'error');
				return;
			}
			var mime = (att.mime || att.subtype || '').toLowerCase();
			var name = (att.filename || att.url || '').toLowerCase();
			if (mime.indexOf('webp') > -1 || /\.webp(\?|$)/.test(name)) {
				say('YouTube needs PNG or JPEG. Convert this image, or pick a different one.', 'error');
				return;
			}
			say('Setting thumbnail…', 'info');
			call('thumb_set', { attachment_id: att.id }).then(function (d) {
				spent.thumbGenerate = true;
				var title = (att.title || '').toLowerCase();
				saved.thumb_generated = title.indexOf('uploadwriter thumbnail') === 0 ? 1 : 0;
				saved.thumb_uploaded = 0;
				showThumbResult(d.url || att.url);
				say('Thumbnail set. Upload to YouTube when you like it, or download a copy.', 'success');
			}).catch(function (err) {
				say(err.message, 'error');
			});
		});
		// Purge resized impostors / import loose files before the frame queries the library.
		ensureLibraryBackfill().finally(function () {
			frame.open();
			preferGeneratedLibrary();
		});
	}

	if ($('tw-thumb-pick')) {
		$('tw-thumb-pick').addEventListener('click', function () {
			pickFinishedThumbnail();
		});
	}

	if ($('tw-thumb-remove')) {
		wire($('tw-thumb-remove'), 'Removing...', function () {
			if (!window.confirm('Remove this thumbnail from the draft?\n\nThe image stays in the Media Library. YouTube is not changed.')) {
				return null;
			}
			return call('thumb_clear').then(function () {
				hideThumbResult();
				say('Thumbnail removed from this draft.', 'success');
			});
		});
	}

	function canThumbnails() {
		return !!Number(TW.canThumbnails || 0);
	}

	function imageFamilyLabel() {
		return textProvider() === 'openai' ? 'ChatGPT / OpenAI image' : 'Gemini image';
	}

	function thumbColorValue(input) {
		if (!input || input.getAttribute('data-empty') === '1') {
			return '';
		}
		return String(input.value || '').toUpperCase();
	}

	function thumbPresets() {
		return (typeof TW !== 'undefined' && TW.thumbStylePresets) ? TW.thumbStylePresets : {};
	}

	function thumbEffects() {
		return (typeof TW !== 'undefined' && TW.thumbStyleEffects) ? TW.thumbStyleEffects : {};
	}

	function thumbPresetKeys() {
		return Object.keys(thumbPresets());
	}

	function pickAutoThumbPreset(exclude) {
		var presets = thumbPresets();
		var keys = thumbPresetKeys();
		var bag = [];
		keys.forEach(function (key) {
			if (exclude && key === exclude && keys.length > 1) {
				return;
			}
			var n = parseInt(presets[key].weight, 10) || 0;
			// weight 0 = manual-only (kept out of Proven auto / Next look rotation).
			if (n <= 0) {
				return;
			}
			for (var i = 0; i < n; i++) {
				bag.push(key);
			}
		});
		if (!bag.length) {
			return keys[0] || 'white_yellow_fire';
		}
		return bag[Math.floor(Math.random() * bag.length)];
	}

	function nextThumbPresetKey(current) {
		var presets = thumbPresets();
		var keys = thumbPresetKeys().filter(function (key) {
			return (parseInt(presets[key].weight, 10) || 0) > 0;
		});
		if (!keys.length) {
			keys = thumbPresetKeys();
		}
		if (!keys.length) {
			return 'white_yellow_fire';
		}
		var idx = keys.indexOf(current);
		if (idx < 0) {
			return keys[0];
		}
		return keys[(idx + 1) % keys.length];
	}

	function lockThumbColorInputs(style) {
		if (!style) {
			return;
		}
		function lock(input, hex, fallback) {
			if (!input) {
				return;
			}
			var val = String(hex || fallback || '#FFFFFF').toUpperCase();
			if (!/^#[0-9A-F]{6}$/.test(val)) {
				val = String(fallback || '#FFFFFF').toUpperCase();
			}
			input.value = val;
			input.setAttribute('data-empty', '0');
		}
		lock(el.thumbStyleLine1, style.line1, '#FFFFFF');
		lock(el.thumbStyleLine2, style.line2, '#FFE600');
		lock(el.thumbStyleStroke, style.stroke, '#FF4500');
	}

	function clearThumbColorOverrides() {
		if (el.thumbStyleLine1) {
			el.thumbStyleLine1.value = '#ffffff';
			el.thumbStyleLine1.setAttribute('data-empty', '1');
		}
		if (el.thumbStyleLine2) {
			el.thumbStyleLine2.value = '#ffe600';
			el.thumbStyleLine2.setAttribute('data-empty', '1');
		}
		if (el.thumbStyleStroke) {
			el.thumbStyleStroke.value = '#ff4500';
			el.thumbStyleStroke.setAttribute('data-empty', '1');
		}
	}

	function syncThumbColorInputsFromPack(pack) {
		if (!pack) {
			return;
		}
		if (el.thumbStyleLine1) {
			el.thumbStyleLine1.value = pack.line1 || '#ffffff';
			el.thumbStyleLine1.setAttribute('data-empty', '1');
		}
		if (el.thumbStyleLine2) {
			el.thumbStyleLine2.value = pack.line2 || '#ffe600';
			el.thumbStyleLine2.setAttribute('data-empty', '1');
		}
		if (el.thumbStyleStroke) {
			el.thumbStyleStroke.value = pack.stroke || '#ff4500';
			el.thumbStyleStroke.setAttribute('data-empty', '1');
		}
	}

	function resolveThumbPreviewPack() {
		var presets = thumbPresets();
		var effects = thumbEffects();
		var presetVal = el.thumbStylePreset ? el.thumbStylePreset.value : 'random';
		var effectVal = el.thumbStyleEffect ? el.thumbStyleEffect.value : 'random';
		var auto = !presetVal || presetVal === 'random' || presetVal === 'auto' || !presets[presetVal];
		var key;
		if (auto) {
			if (!S.thumbAutoPick || !presets[S.thumbAutoPick]) {
				S.thumbAutoPick = pickAutoThumbPreset(saved.thumb_style_last_preset || '');
			}
			key = S.thumbAutoPick;
		} else {
			key = presetVal;
			S.thumbAutoPick = key;
		}
		var pack = presets[key] || {
			label: 'White + yellow fire',
			why: '',
			line1: '#FFFFFF',
			line2: '#FFE600',
			stroke: '#FF4500',
			effect: 'distressed_block'
		};
		var effectKey = effectVal;
		if (!effectKey || effectKey === 'random' || effectKey === 'auto' || !effects[effectKey]) {
			effectKey = pack.effect && effects[pack.effect] ? pack.effect : 'distressed_block';
		}
		var fx = effects[effectKey] || { label: 'Distressed block' };
		return {
			key: key,
			auto: auto,
			label: (pack.label || key) + ' · ' + (fx.label || effectKey),
			why: pack.why || '',
			line1: thumbColorValue(el.thumbStyleLine1) || String(pack.line1 || '#FFFFFF').toUpperCase(),
			line2: thumbColorValue(el.thumbStyleLine2) || String(pack.line2 || '#FFE600').toUpperCase(),
			stroke: thumbColorValue(el.thumbStyleStroke) || String(pack.stroke || '#FF4500').toUpperCase(),
			effect: effectKey,
			baseLine1: String(pack.line1 || '#FFFFFF').toUpperCase(),
			baseLine2: String(pack.line2 || '#FFE600').toUpperCase(),
			baseStroke: String(pack.stroke || '#FF4500').toUpperCase()
		};
	}

	function thumbPreviewShadow(fill, stroke, effect) {
		var layers = [];
		var o = 1;
		for (o = 1; o <= 2; o++) {
			layers.push(o + 'px 0 0 #000', '-' + o + 'px 0 0 #000', '0 ' + o + 'px 0 #000', '0 -' + o + 'px 0 #000');
			layers.push(o + 'px ' + o + 'px 0 #000', '-' + o + 'px -' + o + 'px 0 #000', o + 'px -' + o + 'px 0 #000', '-' + o + 'px ' + o + 'px 0 #000');
		}
		if (effect === 'neon_glow') {
			layers.push('0 0 6px ' + stroke, '0 0 14px ' + stroke);
		} else if (effect === 'sticker_cut') {
			// Thick stroke plate so dark fills stay readable on the dark preview canvas.
			for (o = 3; o <= 6; o++) {
				layers.push(o + 'px 0 0 ' + stroke, '-' + o + 'px 0 0 ' + stroke, '0 ' + o + 'px 0 ' + stroke, '0 -' + o + 'px 0 ' + stroke);
				layers.push(o + 'px ' + o + 'px 0 ' + stroke, '-' + o + 'px -' + o + 'px 0 ' + stroke, o + 'px -' + o + 'px 0 ' + stroke, '-' + o + 'px ' + o + 'px 0 ' + stroke);
			}
			layers.push('4px 4px 0 #fff', '6px 6px 0 #000');
		} else {
			for (o = 3; o <= 4; o++) {
				layers.push(o + 'px 0 0 ' + stroke, '-' + o + 'px 0 0 ' + stroke, '0 ' + o + 'px 0 ' + stroke, '0 -' + o + 'px 0 ' + stroke);
			}
			layers.push('3px 4px 0 rgba(0,0,0,.55)');
		}
		return { color: fill, textShadow: layers.join(', ') };
	}

	function syncThumbColorsIntoBrief() {
		if (!el.thumbDesc) {
			return;
		}
		var pack = resolveThumbPreviewPack();
		var text = el.thumbDesc.value || '';
		if (!/Line 1 fill is /i.test(text)) {
			return;
		}
		text = text.replace(/Line 1 fill is #[0-9A-Fa-f]{6}/i, 'Line 1 fill is ' + pack.line1);
		text = text.replace(/Line 2 fill is #[0-9A-Fa-f]{6}/i, 'Line 2 fill is ' + pack.line2);
		text = text.replace(/using outer accent #[0-9A-Fa-f]{6}/i, 'using outer accent ' + pack.stroke);
		el.thumbDesc.value = text;
	}

	function thumbCopyLine1() {
		return el.thumbLine1 ? String(el.thumbLine1.value || '').trim() : '';
	}

	function thumbCopyLine2() {
		return el.thumbLine2 ? String(el.thumbLine2.value || '').trim() : '';
	}

	function thumbCopyGame() {
		return el.thumbGame ? String(el.thumbGame.value || '').trim() : '';
	}

	function parseThumbBriefFacts(text) {
		text = String(text || '');
		var m1 = text.match(/Line 1:\s*([^\n]+)/i);
		var m2 = text.match(/Line 2:\s*([^\n]+)/i);
		var mg = text.match(/authentic official\s+(.+?)\s+logo/i);
		return {
			line1: m1 ? m1[1].trim() : '',
			line2: m2 ? m2[1].trim() : '',
			game: mg ? mg[1].trim().replace(/[.\s]+$/, '') : ''
		};
	}

	function setThumbCopyFields(line1, line2, game, syncBrief) {
		if (el.thumbLine1 && line1 != null) {
			el.thumbLine1.value = String(line1 || '');
		}
		if (el.thumbLine2 && line2 != null) {
			el.thumbLine2.value = String(line2 || '');
		}
		if (el.thumbGame && game != null) {
			el.thumbGame.value = String(game || '');
			syncGameEcho();
		}
		if (syncBrief !== false) {
			syncThumbFactsIntoBrief();
		}
		refreshThumbStylePreview();
	}

	function syncThumbFactsIntoBrief() {
		if (!el.thumbDesc) {
			return;
		}
		var text = el.thumbDesc.value || '';
		var line1 = thumbCopyLine1().toUpperCase();
		var line2 = thumbCopyLine2().toUpperCase();
		var game = thumbCopyGame();
		if (!text.trim()) {
			return;
		}
		if (line1) {
			if (/Line 1:\s*[^\n]*/i.test(text)) {
				text = text.replace(/Line 1:\s*[^\n]*/i, 'Line 1: ' + line1);
			} else {
				text = text.replace(/\s*$/, '') + '\n\nLine 1: ' + line1;
			}
		}
		if (line2) {
			if (/Line 2:\s*[^\n]*/i.test(text)) {
				text = text.replace(/Line 2:\s*[^\n]*/i, 'Line 2: ' + line2);
			} else {
				text = text.replace(/\s*$/, '') + '\n\nLine 2: ' + line2;
			}
		}
		if (game) {
			if (/authentic official\s+.+?\s+logo/i.test(text)) {
				text = text.replace(/authentic official\s+.+?\s+logo/i, 'authentic official ' + game + ' logo');
			}
		}
		el.thumbDesc.value = text;
	}

	function fillThumbGameList(games) {
		if (!el.thumbGameList) {
			return;
		}
		var list = Array.isArray(games) ? games : ((typeof TW !== 'undefined' && TW.thumbGames) ? TW.thumbGames : []);
		el.thumbGameList.innerHTML = '';
		list.forEach(function (name) {
			if (!name) {
				return;
			}
			var opt = document.createElement('option');
			opt.value = String(name);
			el.thumbGameList.appendChild(opt);
		});
		if (typeof TW !== 'undefined') {
			TW.thumbGames = list.slice();
		}
	}

	function rememberThumbGameLocal(name) {
		name = String(name || '').trim();
		if (!name || typeof TW === 'undefined') {
			return;
		}
		var list = Array.isArray(TW.thumbGames) ? TW.thumbGames.slice() : [];
		var lower = name.toLowerCase();
		list = list.filter(function (n) { return String(n).toLowerCase() !== lower; });
		list.unshift(name);
		TW.thumbGames = list.slice(0, 40);
		fillThumbGameList(TW.thumbGames);
	}

	function paintThumbStylePreview(pack) {
		if (!el.thumbStylePreviewL1 || !pack) {
			return;
		}
		var l1 = thumbPreviewShadow(pack.line1, pack.stroke, pack.effect);
		var l2 = thumbPreviewShadow(pack.line2, pack.stroke, pack.effect);
		el.thumbStylePreviewL1.style.color = l1.color;
		el.thumbStylePreviewL1.style.textShadow = l1.textShadow;
		el.thumbStylePreviewL2.style.color = l2.color;
		el.thumbStylePreviewL2.style.textShadow = l2.textShadow;
		el.thumbStylePreviewL1.textContent = thumbCopyLine1() || 'TITLE LINE';
		el.thumbStylePreviewL2.textContent = thumbCopyLine2() || 'SUBTITLE LINE';
		if (el.thumbStylePreviewMeta) {
			var custom = !!(thumbColorValue(el.thumbStyleLine1) || thumbColorValue(el.thumbStyleLine2) || thumbColorValue(el.thumbStyleStroke));
			if (custom) {
				el.thumbStylePreviewMeta.textContent = 'Colors from the swatches next to title / subtitle'
					+ (pack.label ? ' · ' + pack.label : '');
			} else {
				el.thumbStylePreviewMeta.textContent = pack.auto
					? 'Next Write uses: ' + pack.label + (pack.why ? ' — ' + pack.why : '')
					: 'Locked: ' + pack.label + (pack.why ? ' — ' + pack.why : '');
			}
		}
	}

	function refreshThumbStylePreview() {
		paintThumbStylePreview(resolveThumbPreviewPack());
	}

	/**
	 * @param {boolean} forDescribe When true and combo is auto, send the staged preview combo
	 * so the brief matches the preview. Create keeps auto as random so an existing brief is not overwritten.
	 */
	function thumbStylePayload(forDescribe) {
		var pack = resolveThumbPreviewPack();
		var l1 = thumbColorValue(el.thumbStyleLine1);
		var l2 = thumbColorValue(el.thumbStyleLine2);
		var st = thumbColorValue(el.thumbStyleStroke);
		var hasCustomColors = !!(l1 || l2 || st);
		var preset;
		if (pack.auto) {
			preset = (forDescribe || hasCustomColors) ? pack.key : 'random';
		} else {
			preset = el.thumbStylePreset ? el.thumbStylePreset.value : 'random';
		}
		var effect = el.thumbStyleEffect && el.thumbStyleEffect.value !== 'random'
			? el.thumbStyleEffect.value
			: (hasCustomColors ? pack.effect : 'random');
		return {
			thumb_style_preset: preset,
			thumb_style_effect: effect,
			thumb_style_line1: l1,
			thumb_style_line2: l2,
			thumb_style_stroke: st,
			thumb_style_exclude: saved.thumb_style_last_preset || '',
			thumb_style_auto: pack.auto ? '1' : '0',
			thumb_line1: thumbCopyLine1(),
			thumb_line2: thumbCopyLine2(),
			thumb_game: thumbCopyGame()
		};
	}

	function showThumbStyleResolved(label, why) {
		if (!el.thumbStyleResolved) {
			return;
		}
		if (label) {
			el.thumbStyleResolved.hidden = false;
			el.thumbStyleResolved.textContent = why
				? 'This brief uses: ' + label + ' — ' + why
				: 'This brief uses: ' + label;
		} else {
			el.thumbStyleResolved.hidden = true;
			el.thumbStyleResolved.textContent = '';
		}
	}

	function cycleThumbStyleLook() {
		var presets = thumbPresets();
		var current = '';
		if (el.thumbStylePreset && el.thumbStylePreset.value !== 'random' && presets[el.thumbStylePreset.value]) {
			current = el.thumbStylePreset.value;
		} else {
			current = S.thumbAutoPick || saved.thumb_style_last_preset || '';
		}
		var next = nextThumbPresetKey(current);
		clearThumbColorOverrides();
		if (el.thumbStyleEffect) {
			el.thumbStyleEffect.value = 'random';
		}
		// Stay on Proven (auto) and only stage the next combo — unless they already locked one.
		if (el.thumbStylePreset && el.thumbStylePreset.value !== 'random') {
			el.thumbStylePreset.value = next;
		}
		S.thumbAutoPick = next;
		syncThumbColorInputsFromPack({
			line1: (presets[next] && presets[next].line1) || '#FFFFFF',
			line2: (presets[next] && presets[next].line2) || '#FFE600',
			stroke: (presets[next] && presets[next].stroke) || '#FF4500'
		});
		refreshThumbStylePreview();
	}

	function applyThumbPresetSelection() {
		var presets = thumbPresets();
		var val = el.thumbStylePreset ? el.thumbStylePreset.value : 'random';
		clearThumbColorOverrides();
		if (el.thumbStyleEffect) {
			el.thumbStyleEffect.value = 'random';
		}
		if (!val || val === 'random' || val === 'auto' || !presets[val]) {
			S.thumbAutoPick = pickAutoThumbPreset(saved.thumb_style_last_preset || '');
		} else {
			S.thumbAutoPick = val;
			syncThumbColorInputsFromPack({
				line1: presets[val].line1,
				line2: presets[val].line2,
				stroke: presets[val].stroke
			});
		}
		refreshThumbStylePreview();
	}

	function wireThumbStyleColors() {
		['thumbStyleLine1', 'thumbStyleLine2', 'thumbStyleStroke'].forEach(function (key) {
			var input = el[key];
			if (!input) {
				return;
			}
			input.addEventListener('input', function () {
				input.setAttribute('data-empty', '0');
				if (key === 'thumbStyleStroke' && el.thumbStyleCustom) {
					el.thumbStyleCustom.open = true;
				}
				refreshThumbStylePreview();
				syncThumbColorsIntoBrief();
				saved.thumb_style_line1 = thumbColorValue(el.thumbStyleLine1);
				saved.thumb_style_line2 = thumbColorValue(el.thumbStyleLine2);
				saved.thumb_style_stroke = thumbColorValue(el.thumbStyleStroke);
			});
			input.addEventListener('change', function () {
				input.setAttribute('data-empty', '0');
				refreshThumbStylePreview();
				syncThumbColorsIntoBrief();
				saved.thumb_style_line1 = thumbColorValue(el.thumbStyleLine1);
				saved.thumb_style_line2 = thumbColorValue(el.thumbStyleLine2);
				saved.thumb_style_stroke = thumbColorValue(el.thumbStyleStroke);
			});
		});
		if (el.thumbStyleClear) {
			el.thumbStyleClear.addEventListener('click', function () {
				clearThumbColorOverrides();
				syncThumbColorInputsFromPack(resolveThumbPreviewPack());
				refreshThumbStylePreview();
				syncThumbColorsIntoBrief();
				saved.thumb_style_line1 = '';
				saved.thumb_style_line2 = '';
				saved.thumb_style_stroke = '';
			});
		}
		if (el.thumbStylePreset) {
			el.thumbStylePreset.addEventListener('change', applyThumbPresetSelection);
		}
		if (el.thumbStyleEffect) {
			el.thumbStyleEffect.addEventListener('change', refreshThumbStylePreview);
		}
		if (el.thumbStyleCycle) {
			el.thumbStyleCycle.addEventListener('click', function (e) {
				e.preventDefault();
				cycleThumbStyleLook();
			});
		}
		['thumbLine1', 'thumbLine2', 'thumbGame'].forEach(function (key) {
			var input = el[key];
			if (!input) {
				return;
			}
			input.addEventListener('input', function () {
				if (key === 'thumbGame') {
					syncGameEcho();
				} else {
					syncThumbFactsIntoBrief();
					refreshThumbStylePreview();
				}
			});
			input.addEventListener('change', function () {
				if (key === 'thumbLine1' || key === 'thumbLine2') {
					input.value = String(input.value || '').toUpperCase();
					syncThumbFactsIntoBrief();
					refreshThumbStylePreview();
				}
				if (key === 'thumbGame') {
					rememberThumbGameLocal(input.value);
					saved.thumb_game = thumbCopyGame();
					syncGameEcho();
					syncThumbFactsIntoBrief();
					refreshThumbStylePreview();
				}
			});
		});
		if (el.thumbDesc) {
			el.thumbDesc.addEventListener('input', function () {
				var facts = parseThumbBriefFacts(el.thumbDesc.value);
				if (el.thumbLine1 && facts.line1) {
					el.thumbLine1.value = facts.line1;
				}
				if (el.thumbLine2 && facts.line2) {
					el.thumbLine2.value = facts.line2;
				}
				if (el.thumbGame && facts.game) {
					el.thumbGame.value = facts.game;
				}
				refreshThumbStylePreview();
			});
		}
	}

	function bootThumbStyle() {
		S.thumbAutoPick = '';
		var presets = thumbPresets();
		// Keep Proven (auto) as the default UX; only restore a locked combo / effect / colors.
		var lockedPreset = saved.thumb_style_preset || '';
		if (el.thumbStylePreset && lockedPreset && lockedPreset !== 'random' && lockedPreset !== 'auto' && presets[lockedPreset]) {
			el.thumbStylePreset.value = lockedPreset;
			S.thumbAutoPick = lockedPreset;
		} else if (el.thumbStylePreset) {
			el.thumbStylePreset.value = 'random';
			S.thumbAutoPick = pickAutoThumbPreset(saved.thumb_style_last_preset || '');
		}
		if (el.thumbStyleEffect && saved.thumb_style_effect && saved.thumb_style_effect !== 'random' && saved.thumb_style_effect !== 'auto') {
			el.thumbStyleEffect.value = saved.thumb_style_effect;
		} else if (el.thumbStyleEffect) {
			el.thumbStyleEffect.value = 'random';
		}
		clearThumbColorOverrides();
		// Show the staged combo colors in the swatches (still "empty" until the editor locks them).
		syncThumbColorInputsFromPack(resolveThumbPreviewPack());
		function restoreColor(input, hex) {
			if (!input || !hex || !/^#[0-9A-Fa-f]{6}$/.test(hex)) {
				return;
			}
			input.value = hex;
			input.setAttribute('data-empty', '0');
			if (input === el.thumbStyleStroke && el.thumbStyleCustom) {
				el.thumbStyleCustom.open = true;
			}
		}
		restoreColor(el.thumbStyleLine1, saved.thumb_style_line1);
		restoreColor(el.thumbStyleLine2, saved.thumb_style_line2);
		restoreColor(el.thumbStyleStroke, saved.thumb_style_stroke);
		fillThumbGameList();
		var facts = parseThumbBriefFacts(saved.thumb_description || '');
		setThumbCopyFields(
			saved.thumb_line1 || facts.line1 || '',
			saved.thumb_line2 || facts.line2 || '',
			saved.thumb_game || facts.game || '',
			false
		);
		syncGameEcho();
		showThumbStyleResolved(saved.thumb_style_resolved || '', saved.thumb_style_why || '');
		wireThumbStyleColors();
		refreshThumbStylePreview();
	}

	if ($('tw-thumb-describe')) {
		wire($('tw-thumb-describe'), 'Writing brief...', function () {
			if (!canThumbnails()) {
				throw new Error('AI thumbnail tools are turned off for this account.');
			}
			if (!warnIfSpent('thumbDescribe', 'a thumbnail brief for this video')) {
				return null;
			}
			if (!S.shots.length && S.refs && S.refs.length) {
				say('Saved references alone are not sent. Drag up to two into the paste box above (1 = background, 2 = PiP), then try again.', 'error');
				return null;
			}
			var who = textProviderLabel();
			say(S.shots.length
				? who + ' is reading the screenshots plus title, description and transcript…'
				: who + ' is drafting a thumbnail brief from the title, description and transcript (no screenshots pasted)…', 'info');
			var wasAuto = !el.thumbStylePreset || el.thumbStylePreset.value === 'random';
			var stylePayload = thumbStylePayload(true);
			return call('thumb_describe', Object.assign({
				images: JSON.stringify(shotPayload()),
				pkg: JSON.stringify(pkgFromForm()),
				provider: textProvider()
			}, stylePayload)).then(function (d) {
				spent.thumbDescribe = true;
				saved.thumb_described = 1;
				el.thumbDesc.value = d.description || '';
				var label = (d.thumb_style && d.thumb_style.label) || '';
				var why = (d.thumb_style && d.thumb_style.why) || '';
				var usedKey = (d.thumb_style && d.thumb_style.preset) || stylePayload.thumb_style_preset || '';
				saved.thumb_style_resolved = label;
				saved.thumb_style_why = why;
				saved.thumb_style_last_preset = usedKey;
				// Stay on Proven (auto) in the dropdown; colors lock to what this brief used.
				saved.thumb_style_preset = wasAuto ? 'random' : stylePayload.thumb_style_preset;
				saved.thumb_style_effect = stylePayload.thumb_style_effect;
				if (wasAuto && el.thumbStylePreset) {
					el.thumbStylePreset.value = 'random';
				}
				if (d.thumb_games) {
					fillThumbGameList(d.thumb_games);
				}
				if (d.thumb_style) {
					// Keep title/subtitle swatches on the look that was baked into the brief.
					lockThumbColorInputs(d.thumb_style);
					saved.thumb_style_line1 = d.thumb_style.line1 || '';
					saved.thumb_style_line2 = d.thumb_style.line2 || '';
					saved.thumb_style_stroke = d.thumb_style.stroke || '';
					if (usedKey) {
						S.thumbAutoPick = usedKey;
					}
				} else {
					saved.thumb_style_line1 = stylePayload.thumb_style_line1;
					saved.thumb_style_line2 = stylePayload.thumb_style_line2;
					saved.thumb_style_stroke = stylePayload.thumb_style_stroke;
				}
				setThumbCopyFields(
					d.line_1 || stylePayload.thumb_line1 || '',
					d.line_2 || stylePayload.thumb_line2 || '',
					d.game_name || stylePayload.thumb_game || '',
					false
				);
				saved.thumb_line1 = thumbCopyLine1();
				saved.thumb_line2 = thumbCopyLine2();
				saved.thumb_game = thumbCopyGame();
				rememberThumbGameLocal(saved.thumb_game);
				showThumbStyleResolved(label, why);
				if (d.thumb_style) {
					paintThumbStylePreview({
						key: usedKey,
						auto: wasAuto,
						label: label,
						why: why,
						line1: d.thumb_style.line1,
						line2: d.thumb_style.line2,
						stroke: d.thumb_style.stroke,
						effect: d.thumb_style.effect
					});
				} else {
					refreshThumbStylePreview();
				}
				say(label
					? 'Brief ready (' + label + '). Tweak title, subtitle, or colors above, then create the thumbnail.'
					: 'Brief ready. Tweak title, subtitle, or colors above, then create the thumbnail.', 'success');
			});
		});
	}

	if ($('tw-thumb-create')) {
		wire($('tw-thumb-create'), 'Creating thumbnail...', function () {
			if (!canThumbnails()) {
				throw new Error('AI thumbnail tools are turned off for this account.');
			}
			if (!el.thumbDesc.value.trim()) {
				throw new Error('Write or generate a thumbnail description first.');
			}
			if (!S.shots.length && S.refs && S.refs.length) {
				say('Saved references alone are not sent. Drag up to two into the paste box above (1 = background, 2 = PiP), then try again.', 'error');
				return null;
			}
			if (spent.thumbGenerate) {
				if (!warnIfSpent('thumbGenerate', 'a thumbnail image for this video')) {
					return null;
				}
			} else {
				var confirmMsg = S.shots.length
					? 'Create a thumbnail from this description and your pasted screenshots?\n\nImage 1 = background. Image 2 = picture-in-picture.\nUses ' + imageFamilyLabel() + '.\nThis only generates the image. It does not upload to YouTube yet.'
					: 'Create a thumbnail from this description (no screenshots pasted)?\n\nUses ' + imageFamilyLabel() + '.\nThis only generates the image. It does not upload to YouTube yet.';
				if (!window.confirm(confirmMsg)) {
					return null;
				}
			}
			syncThumbFactsIntoBrief();
			say('Creating the thumbnail with ' + imageFamilyLabel() + '. This can take a minute.', 'info');
			var qualityEl = $('tw-thumb-quality');
			var imageQuality = qualityEl && qualityEl.value === 'high' ? 'high' : 'standard';
			var enhanceEl = $('tw-thumb-enhance');
			var enhanceIntensity = enhanceEl && enhanceEl.value ? enhanceEl.value : '4';
			var stylePayload = thumbStylePayload(false);
			return call('thumb_generate', Object.assign({
				images: JSON.stringify(shotPayload()),
				thumb_description: el.thumbDesc.value,
				pkg: JSON.stringify(pkgFromForm()),
				provider: textProvider(),
				image_quality: imageQuality,
				enhance_intensity: enhanceIntensity,
				game_logo_id: S.logos.game.id || 0,
				game_logo_pos: S.logos.game.pos,
				channel_logo_id: S.logos.channel.id || 0,
				channel_logo_pos: S.logos.channel.pos
			}, stylePayload)).then(function (d) {
				spent.thumbGenerate = true;
				saved.thumb_generated = 1;
				saved.thumb_uploaded = 0;
				saved.thumb_enhance_intensity = d.enhance_intensity || enhanceIntensity;
				if (d.description && el.thumbDesc) {
					el.thumbDesc.value = d.description;
					saved.thumb_description = d.description;
				}
				if (d.line_1 || d.line_2 || d.game_name) {
					setThumbCopyFields(
						d.line_1 || null,
						d.line_2 || null,
						d.game_name || null,
						false
					);
					saved.thumb_line1 = thumbCopyLine1();
					saved.thumb_line2 = thumbCopyLine2();
					saved.thumb_game = thumbCopyGame();
				}
				if (d.thumb_games) {
					fillThumbGameList(d.thumb_games);
				}
				rememberThumbGameLocal(thumbCopyGame());
				showThumbResult(d.url);
				libraryBackfilled = true;
				if (d.library && d.library.usage && typeof TW !== 'undefined') {
					TW.thumbLibrary = d.library.usage;
				}
				if (d.credits && typeof TW !== 'undefined') {
					TW.credits = d.credits;
				}
				say('Thumbnail ready and saved to the Media Library. Upload to YouTube when you like it, or pick an earlier one with Choose finished thumbnail.', 'success');
			});
		});
	}

	if ($('tw-thumb-upload')) {
		wire($('tw-thumb-upload'), 'Uploading...', function () {
			if (!el.thumbPreview || !el.thumbPreview.src || !saved.thumb_url) {
				throw new Error('Create or choose a thumbnail first, then upload it.');
			}
			if (!window.confirm('Upload this thumbnail to YouTube for this video?\n\nThis changes the live thumbnail now (about 50 API units). Metadata publish is separate.')) {
				return null;
			}
			say('Uploading thumbnail to YouTube…', 'info');
			return callWrite('thumb_upload').then(function (d) {
				saved.thumb_uploaded = d.uploaded || Math.floor(Date.now() / 1000);
				// Keep the staged local 16:9 card in the editor. YouTube CDN "high"
				// (hqdefault) is a letterboxed 4:3 frame and looks broken here.
				var head = document.querySelector('.tw-head-thumb img');
				if (head && d.list_url) {
					head.src = d.list_url + (d.list_url.indexOf('?') > -1 ? '&' : '?') + 'v=' + Date.now();
				}
				updateThumbStatus();
				say(d.message || 'Thumbnail uploaded to YouTube.', 'success');
			});
		});
	}

	/* ================================================================ step 4 */

	function togglePlaylist() {
		var m = radio('tw-pl-mode');
		$('tw-pl-existing').hidden = m !== 'existing';
		$('tw-pl-new').hidden = m !== 'new';
	}
	document.querySelectorAll('input[name="tw-pl-mode"]').forEach(function (r) {
		r.addEventListener('change', togglePlaylist);
	});

	function playlistFilterQuery(q) {
		return String(q || '').trim().toLowerCase();
	}

	function playlistMatchesQuery(p, q) {
		if (!q) {
			return true;
		}
		return String(p.title || '').toLowerCase().indexOf(q) !== -1;
	}

	function playlistFiltered(list, q, keepId) {
		list = list || [];
		q = playlistFilterQuery(q);
		var out = list.filter(function (p) { return playlistMatchesQuery(p, q); });
		if (keepId && q) {
			var kept = list.filter(function (p) { return p.id === keepId; })[0];
			if (kept && !out.some(function (p) { return p.id === keepId; })) {
				out = [kept].concat(out);
			}
		}
		return out;
	}

	function playlistOptionsHtml(list, want) {
		return '<option value="">Pick a playlist...</option>' + (list || []).map(function (p) {
			return '<option value="' + esc(p.id) + '" data-title="' + esc(p.title) + '"' + (p.id === want ? ' selected' : '') + '>' +
				esc(p.title) + ' (' + p.count + ' videos, ' + esc(p.privacy) + ')</option>';
		}).join('');
	}

	function playlistFilterHintText(shown, total, q) {
		q = playlistFilterQuery(q);
		if (!total) {
			return '';
		}
		if (!q) {
			return total === 1 ? '1 playlist' : (total + ' playlists');
		}
		if (!shown) {
			return 'No playlists match "' + q + '"';
		}
		return 'Showing ' + shown + ' of ' + total;
	}

	function renderPlaylistSelect(selectEl, hintEl, query, want) {
		if (!selectEl) {
			return;
		}
		want = want || selectEl.dataset.want || selectEl.value || '';
		var all = S.playlists || [];
		var filtered = playlistFiltered(all, query, want);
		selectEl.innerHTML = playlistOptionsHtml(filtered, want);
		if (want) {
			selectEl.value = want;
			if (selectEl.value !== want) {
				selectEl.value = '';
			}
		}
		if (hintEl) {
			var text = playlistFilterHintText(filtered.length, all.length, query);
			hintEl.textContent = text;
			hintEl.hidden = !text;
		}
	}

	function fillStepPlaylistSelect() {
		renderPlaylistSelect(
			el.plSelect,
			el.plFilterHint,
			el.plSearch ? el.plSearch.value : '',
			el.plSelect.dataset.want || ''
		);
	}

	function loadPlaylists(force) {
		if (S.playlists && !force) {
			fillStepPlaylistSelect();
			return Promise.resolve();
		}
		el.plSelect.innerHTML = '<option value="">Loading playlists...</option>';
		if (el.plFilterHint) {
			el.plFilterHint.hidden = true;
			el.plFilterHint.textContent = '';
		}
		return call('playlists').then(function (list) {
			S.playlists = list;
			fillStepPlaylistSelect();
		}).catch(function (e) {
			el.plSelect.innerHTML = '<option value="">Could not load playlists</option>';
			if (el.plFilterHint) {
				el.plFilterHint.hidden = true;
			}
			say(e.message, 'error');
		});
	}
	wire($('tw-pl-refresh'), 'Loading...', function () { return loadPlaylists(true); });
	el.plSelect.addEventListener('change', function () { el.plSelect.dataset.want = el.plSelect.value; });
	if (el.plSearch) {
		el.plSearch.addEventListener('input', fillStepPlaylistSelect);
		el.plSearch.addEventListener('search', fillStepPlaylistSelect);
	}

	wire($('tw-pl-polish'), 'Polishing...', function () {
		if (!warnIfSpent('playlist', 'playlist SEO polish for this video')) {
			return null;
		}
		return call('playlist_suggest', { rough: el.plRough.value, pkg: JSON.stringify(pkgFromForm()) }).then(function (d) {
			spent.playlist = true;
			saved.playlist_polished = 1;
			el.plTitle.value = d.title;
			el.plDesc.value = d.description;
			staleReview();
			say('Suggested a playlist title and description. Edit them if you want.', 'success');
		});
	});

	/* ================================================================ step 5 */

	var canSchedule = cur.privacyStatus === 'private' || cur.privacyStatus === 'unlisted';

	function privacyLabel(status) {
		status = status || cur.privacyStatus || '';
		if (status === 'private' && boot.publishAtLocal) {
			return 'scheduled';
		}
		return status || 'unknown';
	}

	function syncPrivacyLabel() {
		var label = $('tw-privacy-label');
		if (label) {
			label.textContent = privacyLabel();
		}
	}

	function currentScheduleText() {
		if (boot.publishAtLocal) {
			return 'Right now on YouTube: scheduled for ' + boot.publishAtLocal.date + ' at ' + boot.publishAtLocal.time + '.';
		}
		if (cur.privacyStatus === 'private') {
			return 'Right now on YouTube: private, not scheduled.';
		}
		if (cur.privacyStatus === 'unlisted') {
			return 'Right now on YouTube: unlisted. Scheduling will set it private until the go-live time.';
		}
		return 'Right now on YouTube: ' + (cur.privacyStatus || 'unknown') + '.';
	}

	function toggleSchedule() {
		canSchedule = cur.privacyStatus === 'private' || cur.privacyStatus === 'unlisted';
		$('tw-sched-locked').hidden = canSchedule;
		$('tw-sched-controls').hidden = !canSchedule;
		// Public videos hide Go live controls; force Leave as is so Review/Publish
		// still send a valid schedule (playlist-only retries after publish-now).
		if (!canSchedule && radio('tw-sched-mode') !== 'keep') {
			setRadio('tw-sched-mode', 'keep');
		}
		var scheduling = radio('tw-sched-mode') === 'set';
		$('tw-sched-set').hidden = !scheduling;
		var views = $('tw-cal-views');
		if (views) {
			views.hidden = !scheduling;
		}
		if (scheduling && !S.schedModeSet) {
			S.calView = 'upcoming';
			var anchor = el.schedDate.value && el.schedDate.value >= boot.today ? el.schedDate.value : boot.today;
			var ap = anchor.split('-');
			S.calMonth = new Date(parseInt(ap[0], 10), parseInt(ap[1], 10) - 1, parseInt(ap[2], 10));
		}
		S.schedModeSet = scheduling;
		syncCalViewButtons();
		$('tw-sched-current').textContent = currentScheduleText();
		syncPrivacyLabel();
		renderCalendar();
	}

	(function wirePrivacy() {
		var sel = $('tw-privacy');
		var hint = $('tw-privacy-hint');
		var apply = $('tw-privacy-apply');
		if (!sel || !apply) {
			return;
		}
		syncPrivacyLabel();
		sel.addEventListener('change', function () {
			if (hint) {
				hint.hidden = sel.value !== 'unlisted';
			}
		});
		wire(apply, 'Saving...', function () {
			var next = sel.value;
			if (!next) {
				say('Pick Private, Unlisted, or Public, then Apply. Keep current does nothing.', 'info');
				return null;
			}
			if (next === cur.privacyStatus) {
				say('Already ' + next + ' on YouTube.', 'info');
				sel.value = '';
				if (hint) {
					hint.hidden = true;
				}
				return null;
			}
			var msg = 'Set this video to ' + next + ' on YouTube now? About 50 API units.';
			if (next === 'unlisted') {
				msg += '\n\nUnlisted is not searchable and not on the channel page, but anyone with the link can watch it.';
			}
			if (!window.confirm(msg)) {
				return null;
			}
			return call('privacy', { privacy: next }).then(function (d) {
				cur.privacyStatus = d.privacyStatus || next;
				canSchedule = cur.privacyStatus === 'private' || cur.privacyStatus === 'unlisted';
				if (d.privacy) {
					applyLiveHeader({ privacy: d.privacy, current: { title: $('tw-head-title') ? $('tw-head-title').textContent : '' } });
				}
				sel.value = '';
				if (hint) {
					hint.hidden = true;
				}
				if (cur.privacyStatus !== 'private') {
					boot.publishAtLocal = null;
				}
				toggleSchedule();
				say(d.message || ('Visibility set to ' + next + '.'), 'success');
			});
		});
	})();
	document.querySelectorAll('input[name="tw-sched-mode"]').forEach(function (r) {
		r.addEventListener('change', function () {
			if (radio('tw-sched-mode') === 'set' && !el.schedTime.value) {
				el.schedTime.value = boot.defaults.time;
			}
			toggleSchedule();
		});
	});
	el.schedDate.addEventListener('change', renderCalendar);

	function ymd(d) {
		return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
	}

	function addDaysYmd(key, n) {
		var p = key.split('-');
		return ymd(new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10) + n));
	}

	function weekStartSunday(d) {
		var copy = new Date(d.getFullYear(), d.getMonth(), d.getDate());
		copy.setDate(copy.getDate() - copy.getDay());
		return copy;
	}

	function prettyDayRange(firstKey, lastKey) {
		var a = firstKey.split('-');
		var b = lastKey.split('-');
		var start = new Date(parseInt(a[0], 10), parseInt(a[1], 10) - 1, parseInt(a[2], 10));
		var end = new Date(parseInt(b[0], 10), parseInt(b[1], 10) - 1, parseInt(b[2], 10));
		var sameYear = start.getFullYear() === end.getFullYear();
		return start.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: sameYear ? undefined : 'numeric' }) +
			' to ' +
			end.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
	}

	/** Month on week starts, the first visible day, and each 1st — bare numbers stay readable while scrolling. */
	function calDayNumLabel(cellDate, isFirstVisible) {
		var day = cellDate.getDate();
		if (isFirstVisible || day === 1 || cellDate.getDay() === 0) {
			return cellDate.toLocaleString(undefined, { month: 'short' }) + ' ' + day;
		}
		return String(day);
	}

	function activeCalView() {
		return radio('tw-sched-mode') === 'set' ? (S.calView || 'upcoming') : 'month';
	}

	function syncCalViewButtons() {
		var views = $('tw-cal-views');
		if (!views) {
			return;
		}
		var current = activeCalView();
		views.querySelectorAll('[data-view]').forEach(function (btn) {
			btn.setAttribute('aria-pressed', btn.getAttribute('data-view') === current ? 'true' : 'false');
		});
	}

	function syncCalNavLabels() {
		var view = activeCalView();
		var unit = view === 'month' ? 'month' : 'week';
		var prev = $('tw-cal-prev');
		var next = $('tw-cal-next');
		if (prev) {
			prev.setAttribute('aria-label', 'Previous ' + unit);
		}
		if (next) {
			next.setAttribute('aria-label', 'Next ' + unit);
		}
	}

	function calendarRange() {
		var view = activeCalView();
		var anchor = S.calMonth || new Date();
		if (view === 'week') {
			var weekFirst = weekStartSunday(anchor);
			return { first: weekFirst, days: 7, blanks: 0 };
		}
		if (view === 'upcoming') {
			var upFirst = weekStartSunday(anchor);
			return { first: upFirst, days: 28, blanks: 0 };
		}
		var monthFirst = new Date(anchor.getFullYear(), anchor.getMonth(), 1);
		var daysInMonth = new Date(anchor.getFullYear(), anchor.getMonth() + 1, 0).getDate();
		return { first: monthFirst, days: daysInMonth, blanks: monthFirst.getDay() };
	}

	function loadCalendar(force) {
		if (!S.calMonth) {
			var base = el.schedDate.value || boot.today;
			var p = base.split('-');
			S.calMonth = radio('tw-sched-mode') === 'set'
				? new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10))
				: new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, 1);
		}
		if (S.events && !force) {
			renderCalendar();
			return Promise.resolve();
		}
		$('tw-cal-grid').innerHTML = '<p class="description">Loading your local schedule...</p>';
		return call('calendar', { force: force ? '1' : '0' }).then(function (ev) {
			S.events = ev;
			renderCalendar();
		}).catch(function (e) {
			$('tw-cal-grid').innerHTML = '';
			say(e.message, 'error');
		});
	}

	function renderCalendar() {
		if (!S.calMonth) {
			return;
		}
		var view = activeCalView();
		var range = calendarRange();
		var firstKey = ymd(range.first);
		var lastKey = addDaysYmd(firstKey, range.days - 1);
		if (view === 'month') {
			$('tw-cal-title').textContent = S.calMonth.toLocaleString(undefined, { month: 'long', year: 'numeric' });
		} else {
			$('tw-cal-title').textContent = prettyDayRange(firstKey, lastKey);
		}
		syncCalViewButtons();
		syncCalNavLabels();
		var byDay = {};
		(S.events || []).forEach(function (e) {
			(byDay[e.date] = byDay[e.date] || []).push(e);
		});
		var html = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map(function (d) { return '<div class="tw-cal-dow">' + d + '</div>'; }).join('');
		for (var i = 0; i < range.blanks; i++) {
			html += '<div class="tw-cal-day is-blank"></div>';
		}
		var picked = radio('tw-sched-mode') === 'set' ? el.schedDate.value : '';
		for (var d = 0; d < range.days; d++) {
			var cellDate = new Date(range.first.getFullYear(), range.first.getMonth(), range.first.getDate() + d);
			var key = ymd(cellDate);
			var ev = byDay[key] || [];
			var past = key < boot.today;
			var showMonth = d === 0 || cellDate.getDate() === 1 || cellDate.getDay() === 0;
			var dayLabel = calDayNumLabel(cellDate, d === 0);
			var ariaDate = cellDate.toLocaleDateString(undefined, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' });
			var cls = 'tw-cal-day' + (past ? ' is-past' : '') + (!ev.length && !past ? ' is-open' : '') + (key === picked ? ' is-picked' : '') + (key === boot.today ? ' is-today' : '');
			html += '<div class="' + cls + '" data-date="' + key + '" role="button" tabindex="' + (past || !canSchedule ? '-1' : '0') + '" aria-disabled="' + (past || !canSchedule ? 'true' : 'false') + '" aria-pressed="' + (key === picked ? 'true' : 'false') + '" aria-label="' + esc(ariaDate + ', ' + ev.length + ' uploads') + '"><span class="tw-cal-day-head"><span class="tw-cal-num' + (showMonth ? ' has-month' : '') + '">' + esc(dayLabel) + '</span>' + (ev.length ? '<span class="tw-cal-day-count" aria-hidden="true">' + ev.length + '<span class="tw-cal-count-label"> video' + (ev.length === 1 ? '' : 's') + '</span></span>' : '') + '</span>';
			ev.forEach(function (e) {
				var mine = e.id === boot.videoId ? ' is-mine' : '';
				var thumb = e.thumb ? '<img class="tw-chip-thumb" src="' + esc(e.thumb) + '" alt="" loading="lazy">' : '';
				var state = e.type === 'scheduled' ? 'Scheduled' : 'Published';
				html += '<span class="tw-chip tw-chip-' + e.type + mine + '" title="' + esc(e.time + ' · ' + e.title) + '">' + thumb + '<span class="tw-chip-body"><span class="tw-chip-meta"><span class="tw-chip-state">' + state + '</span><span class="tw-chip-time">' + esc(e.time) + '</span></span><span class="tw-chip-title">' + esc(e.title) + '</span></span></span>';
			});
			html += '</div>';
		}
		$('tw-cal-grid').innerHTML = html;
	}

	function pickScheduleDate(key) {
		if (!canSchedule) {
			say('This video is public, so it cannot be scheduled. Set visibility to Private or Unlisted first.', 'error');
			return;
		}
		var alreadySet = radio('tw-sched-mode') === 'set';
		var keepView = alreadySet ? (S.calView || 'upcoming') : 'upcoming';
		setRadio('tw-sched-mode', 'set');
		el.schedDate.value = key;
		if (!el.schedTime.value) {
			el.schedTime.value = boot.defaults.time;
		}
		var p = key.split('-');
		S.calView = keepView;
		S.calMonth = keepView === 'month'
			? new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, 1)
			: new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10));
		S.schedModeSet = true;
		staleReview();
		var views = $('tw-cal-views');
		if (views) {
			views.hidden = false;
		}
		$('tw-sched-set').hidden = false;
		$('tw-sched-current').textContent = currentScheduleText();
		syncPrivacyLabel();
		syncCalViewButtons();
		renderCalendar();
	}

	/** First empty day on or after today, or after the current pick when one is set. */
	function findNextOpenDate() {
		var occupied = {};
		(S.events || []).forEach(function (e) {
			occupied[e.date] = true;
		});
		var start = boot.today;
		if (radio('tw-sched-mode') === 'set' && el.schedDate.value && el.schedDate.value >= boot.today) {
			start = addDaysYmd(el.schedDate.value, 1);
		}
		var key = start;
		for (var i = 0; i < 730; i++) {
			if (!occupied[key]) {
				return key;
			}
			key = addDaysYmd(key, 1);
		}
		return null;
	}

    $('tw-cal-grid').addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') { return; }
        var cell = e.target.closest('.tw-cal-day[data-date]');
        if (!cell || cell.getAttribute('aria-disabled') === 'true') { return; }
        e.preventDefault();
        var key = cell.dataset.date;
        cell.click();
        var selected = $('tw-cal-grid').querySelector('[data-date="' + key + '"]');
        if (selected) { selected.focus({ preventScroll: true }); }
    });
	$('tw-cal-grid').addEventListener('click', function (e) {
		var cell = e.target.closest('.tw-cal-day');
		if (!cell || !cell.dataset.date || cell.classList.contains('is-past')) {
			return;
		}
		pickScheduleDate(cell.dataset.date);
	});
	$('tw-cal-prev').addEventListener('click', function () {
		var view = activeCalView();
		if (view === 'month') {
			S.calMonth = new Date(S.calMonth.getFullYear(), S.calMonth.getMonth() - 1, 1);
		} else {
			S.calMonth = new Date(S.calMonth.getFullYear(), S.calMonth.getMonth(), S.calMonth.getDate() - 7);
		}
		renderCalendar();
	});
	$('tw-cal-next').addEventListener('click', function () {
		var view = activeCalView();
		if (view === 'month') {
			S.calMonth = new Date(S.calMonth.getFullYear(), S.calMonth.getMonth() + 1, 1);
		} else {
			S.calMonth = new Date(S.calMonth.getFullYear(), S.calMonth.getMonth(), S.calMonth.getDate() + 7);
		}
		renderCalendar();
	});
	var calViews = $('tw-cal-views');
	if (calViews) {
		calViews.addEventListener('click', function (e) {
			var btn = e.target.closest('[data-view]');
			if (!btn || radio('tw-sched-mode') !== 'set') {
				return;
			}
			var next = btn.getAttribute('data-view');
			if (!next || next === S.calView) {
				return;
			}
			S.calView = next;
			if (next === 'month') {
				S.calMonth = new Date(S.calMonth.getFullYear(), S.calMonth.getMonth(), 1);
			} else if (S.calMonth.getDate() === 1 && boot.today) {
				var tp = boot.today.split('-');
				var today = new Date(parseInt(tp[0], 10), parseInt(tp[1], 10) - 1, parseInt(tp[2], 10));
				if (today.getFullYear() === S.calMonth.getFullYear() && today.getMonth() === S.calMonth.getMonth()) {
					S.calMonth = today;
				}
			}
			renderCalendar();
		});
	}
	function jumpToScheduleDate(key) {
		if (!key) {
			return;
		}
		pickScheduleDate(key);
		var cell = $('tw-cal-grid').querySelector('.tw-cal-day[data-date="' + key + '"]');
		if (cell) {
			cell.scrollIntoView({ block: 'center', inline: 'center', behavior: 'smooth' });
		}
	}
	$('tw-cal-today').addEventListener('click', function () {
		if (!canSchedule) {
			say('This video is public, so it cannot be scheduled. Set visibility to Private or Unlisted first.', 'error');
			return;
		}
		function jump() {
			jumpToScheduleDate(boot.today);
		}
		if (!S.events) {
			loadCalendar(false).then(jump);
		} else {
			jump();
		}
	});
	$('tw-cal-next-open').addEventListener('click', function () {
		if (!canSchedule) {
			say('This video is public, so it cannot be scheduled. Set visibility to Private or Unlisted first.', 'error');
			return;
		}
		function jump() {
			var next = findNextOpenDate();
			if (!next) {
				say('No open day found in the next two years.', 'error');
				return;
			}
			jumpToScheduleDate(next);
		}
		if (!S.events) {
			loadCalendar(false).then(jump);
		} else {
			jump();
		}
	});
	wire($('tw-cal-refresh'), 'Refreshing...', function () { return loadCalendar(true); });

	/* ================================================================ step 6 */

	function fixTargetForError(msg) {
		var m = String(msg || '').toLowerCase();
		if (m.indexOf('playlist') !== -1) {
			return {
				step: 4,
				focus: (m.indexOf('title') !== -1 || m.indexOf('give the new') !== -1) ? 'tw-pl-title' : 'tw-pl-select',
				key: 'playlist'
			};
		}
		if (m.indexOf('schedule') !== -1 || m.indexOf('go live') !== -1 || m.indexOf('date and time') !== -1) {
			return { step: 5, focus: 'tw-sched-date', key: 'schedule' };
		}
		if (m.indexOf('title') !== -1) {
			return { step: 2, focus: 'tw-title', key: 'title' };
		}
		if (m.indexOf('description') !== -1 || m.indexOf('chapter') !== -1) {
			return { step: 2, focus: 'tw-body', key: 'description' };
		}
		if (m.indexOf('tag') !== -1 || m.indexOf('hashtag') !== -1) {
			return { step: 2, focus: 'tw-tags', key: 'tags' };
		}
		return null;
	}

	function fixTargetForRow(key) {
		var map = {
			playlist: { step: 4, focus: 'tw-pl-select', key: 'playlist' },
			schedule: { step: 5, focus: 'tw-sched-date', key: 'schedule' },
			title: { step: 2, focus: 'tw-title', key: 'title' },
			description: { step: 2, focus: 'tw-body', key: 'description' },
			tags: { step: 2, focus: 'tw-tags', key: 'tags' },
			category: { step: 2, focus: 'tw-category', key: 'category' },
			language: { step: 2, focus: 'tw-language', key: 'language' },
			audio: { step: 2, focus: 'tw-language', key: 'audio' }
		};
		return map[key] || null;
	}

	function goFix(target) {
		if (!target || !target.step) {
			return;
		}
		go(target.step);
		if (target.key === 'playlist') {
			togglePlaylist();
		}
		if (target.key === 'schedule') {
			var setMode = document.querySelector('input[name="tw-sched-mode"][value="set"]');
			if (setMode && setMode.checked) {
				var setBox = $('tw-sched-set');
				if (setBox) {
					setBox.hidden = false;
				}
			}
		}
		window.setTimeout(function () {
			var node = target.focus ? $(target.focus) : null;
			if (!node) {
				node = document.querySelector('.tw-step[data-step="' + target.step + '"]');
			}
			if (!node) {
				return;
			}
			try {
				if (typeof node.focus === 'function') {
					node.focus({ preventScroll: true });
				}
			} catch (err) { /* older browsers */ }
			node.scrollIntoView({ block: 'center', behavior: 'smooth' });
		}, 80);
	}

	function playlistPickOptionsHtml(query) {
		var want = el.plSelect.dataset.want || el.plSelect.value || '';
		return playlistOptionsHtml(playlistFiltered(S.playlists || [], query, want), want);
	}

	function applyPlaylistFromReview(id) {
		setRadio('tw-pl-mode', 'existing');
		togglePlaylist();
		el.plSelect.dataset.want = id;
		if (el.plSearch) {
			el.plSearch.value = '';
		}
		if (S.playlists) {
			fillStepPlaylistSelect();
		}
		el.plSelect.value = id;
		return runReview();
	}

	function applyPlaylistNoneFromReview() {
		setRadio('tw-pl-mode', 'none');
		togglePlaylist();
		el.plSelect.dataset.want = '';
		el.plSelect.value = '';
		if (el.plSearch) {
			el.plSearch.value = '';
		}
		if (S.playlists) {
			fillStepPlaylistSelect();
		}
		return runReview();
	}

	function renderReviewPlan(plan) {
		var h = '';
		if (plan.errors.length) {
			h += '<div class="tw-msg tw-msg-error"><strong>Fix required before publishing.</strong><ul>';
			plan.errors.forEach(function (x) {
				var fix = fixTargetForError(x);
				var needsPick = /pick a playlist/i.test(x);
				h += '<li>';
				if (fix) {
					h += '<button type="button" class="tw-fix-link" data-fix-step="' + fix.step + '" data-fix-focus="' + esc(fix.focus) + '" data-fix-key="' + esc(fix.key) + '">' +
						esc(x) + '</button>';
				} else {
					h += esc(x);
				}
				if (needsPick) {
					h += '<div class="tw-fix-inline" data-fix-playlist>' +
						'<label for="tw-review-pl-search">Playlist</label>' +
						'<input type="search" id="tw-review-pl-search" class="regular-text tw-pl-search" placeholder="Search playlists by name" autocomplete="off">' +
						'<div class="tw-inline">' +
						'<select id="tw-review-pl-select">' + playlistPickOptionsHtml() + '</select>' +
						'<button type="button" class="button" data-fix-pl-none>Leave playlists as they are</button>' +
						'</div>' +
						'<p class="description" id="tw-review-pl-filter-hint"></p>' +
						'<p class="description">Or <button type="button" class="tw-fix-link" data-fix-step="4" data-fix-focus="tw-pl-select" data-fix-key="playlist">open the Playlist step</button>.</p>' +
						'</div>';
				}
				h += '</li>';
			});
			h += '</ul></div>';
		}
		if (plan.warnings.length) {
			h += '<div class="tw-msg tw-msg-info"><strong>Heads up:</strong><ul>' + plan.warnings.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul></div>';
		}
		var outcome = planOutcome(plan);
		if (outcome.kind === 'scheduled' || outcome.kind === 'keep_scheduled') {
			h += '<div class="tw-msg tw-msg-warning"><strong>' + esc(outcome.headline) + '</strong><p>' + esc(outcome.detail) + '</p></div>';
		} else if (outcome.kind === 'live_now') {
			h += '<div class="tw-msg tw-msg-success"><strong>' + esc(outcome.headline) + '</strong><p>' + esc(outcome.detail) + '</p></div>';
		}
		h += '<table class="widefat tw-diff"><thead><tr><th>Field</th><th>On YouTube now</th><th>After publishing</th></tr></thead><tbody>';
		plan.rows.forEach(function (r) {
			var rowErr = plan.errors.some(function (err) {
				return String(err).toLowerCase().indexOf(String(r.label).toLowerCase()) !== -1;
			});
			var fix = rowErr ? fixTargetForRow(r.key) : null;
			var cls = rowErr ? 'is-error' : (r.changed ? 'is-changed' : 'is-same');
			if (fix) {
				cls += ' tw-fix-row';
			}
			var badge = rowErr
				? ' <span class="tw-badge tw-badge-error">Error</span>'
				: (r.changed
					? ' <span class="tw-badge tw-badge-changed">' + (r.current ? 'Changed' : 'Added') + '</span>'
					: ' <span class="description">no change</span>');
			var attrs = fix
				? ' tabindex="0" role="button" data-fix-step="' + fix.step + '" data-fix-focus="' + esc(fix.focus) + '" data-fix-key="' + esc(fix.key) + '" title="Go fix this"'
				: '';
			h += '<tr class="' + cls + '"' + attrs + '><th>' + esc(r.label) + badge + '</th>' +
				'<td><div class="tw-cell">' + esc(r.current || '(empty)') + '</div></td>' +
				'<td><div class="tw-cell">' + esc(r.next || '(empty)') + '</div></td></tr>';
		});
		h += '</tbody></table>';
		el.review.innerHTML = h;

		el.review.querySelectorAll('[data-fix-step]').forEach(function (node) {
			function activate(ev) {
				if (ev.type === 'keydown' && ev.key !== 'Enter' && ev.key !== ' ') {
					return;
				}
				ev.preventDefault();
				goFix({
					step: parseInt(node.getAttribute('data-fix-step'), 10),
					focus: node.getAttribute('data-fix-focus') || '',
					key: node.getAttribute('data-fix-key') || ''
				});
			}
			node.addEventListener('click', activate);
			if (node.getAttribute('role') === 'button') {
				node.addEventListener('keydown', activate);
			}
		});

		var plFix = el.review.querySelector('[data-fix-playlist]');
		if (plFix) {
			var pick = plFix.querySelector('#tw-review-pl-select');
			var reviewSearch = plFix.querySelector('#tw-review-pl-search');
			var reviewHint = plFix.querySelector('#tw-review-pl-filter-hint');
			function fillReviewPlaylistSelect() {
				renderPlaylistSelect(
					pick,
					reviewHint,
					reviewSearch ? reviewSearch.value : '',
					el.plSelect.dataset.want || (pick ? pick.value : '') || ''
				);
			}
			if (pick) {
				fillReviewPlaylistSelect();
				pick.addEventListener('change', function () {
					if (!pick.value) {
						return;
					}
					applyPlaylistFromReview(pick.value);
				});
			}
			if (reviewSearch) {
				reviewSearch.addEventListener('input', fillReviewPlaylistSelect);
				reviewSearch.addEventListener('search', fillReviewPlaylistSelect);
			}
			var noneBtn = plFix.querySelector('[data-fix-pl-none]');
			if (noneBtn) {
				noneBtn.addEventListener('click', function () {
					applyPlaylistNoneFromReview();
				});
			}
		}
		updateNav();
	}

	function runReview() {
		el.review.innerHTML = '<p class="description">Checking against what is on YouTube right now...</p>';
		return call('review', { pkg: JSON.stringify(pkgFromForm()), opts: JSON.stringify(optsFromForm()) }).then(function (plan) {
			S.plan = plan;
			var needsPl = plan.errors.some(function (x) {
				return /pick a playlist/i.test(String(x));
			});
			var ready = needsPl ? loadPlaylists(false) : Promise.resolve();
			return ready.then(function () {
				renderReviewPlan(plan);
			});
		}).catch(function (e) {
			el.review.innerHTML = '';
			say(e.message, 'error');
		});
	}
	wire($('tw-review-reload'), 'Checking...', runReview);

	/* ================================================================ step 7 */

	function planOutcome(plan) {
		var o = plan && plan.outcome;
		if (o && o.kind) {
			return o;
		}
		var mode = plan && plan.schedule ? plan.schedule.mode : 'keep';
		if (mode === 'now') {
			return {
				kind: 'live_now',
				label: 'Public now',
				headline: 'Goes live when you publish',
				detail: 'Confirming writes the details and makes this video public on YouTube right away.',
				button: 'Publish & go live'
			};
		}
		if (mode === 'set') {
			var label = (plan.schedule && plan.schedule.label) || 'the chosen time';
			return {
				kind: 'scheduled',
				label: label,
				headline: 'Details publish now — video stays scheduled',
				detail: 'Confirming saves the listing to YouTube and schedules it for ' + label + '. It will not go live until that time.',
				button: 'Publish & schedule'
			};
		}
		return {
			kind: 'details_only',
			label: '',
			headline: 'Details publish — visibility unchanged',
			detail: 'Confirming updates the listing on YouTube. Go live was left as is, so visibility and schedule do not change.',
			button: 'Publish changes'
		};
	}

	function setPublishButtonLabels(label) {
		var text = label || 'Publish changes';
		el.publish.textContent = text;
		if (el.publishFooter) {
			el.publishFooter.textContent = text;
		}
	}

	function syncPublishButtons() {
		var ready = S.step === 7 && !S.published && el.ack.checked && !!S.plan;
		el.publish.disabled = !ready;
		if (el.publishFooter) {
			el.publishFooter.disabled = !ready;
		}
		if (el.publishFooterWrap) {
			el.publishFooterWrap.hidden = !ready;
		}
	}

	function renderConfirm() {
		if (S.published) {
			$('tw-confirm').hidden = true;
			el.results.hidden = false;
			syncPublishButtons();
			return;
		}
		$('tw-confirm').hidden = false;
		el.results.hidden = true;
		el.ack.checked = false;
		el.actions.innerHTML = (S.plan ? S.plan.actions : []).map(function (a) { return '<li>' + esc(a) + '</li>'; }).join('');
		var outcomeEl = $('tw-publish-outcome');
		var outcome = planOutcome(S.plan);
		if (outcomeEl) {
			var kindClass = outcome.kind === 'live_now'
				? 'tw-msg-success'
				: (outcome.kind === 'scheduled' || outcome.kind === 'keep_scheduled' ? 'tw-msg-warning' : 'tw-msg-info');
			outcomeEl.hidden = false;
			outcomeEl.className = 'tw-publish-outcome tw-msg ' + kindClass;
			outcomeEl.innerHTML = '<strong>' + esc(outcome.headline) + '</strong><p>' + esc(outcome.detail) + '</p>';
		}
		setPublishButtonLabels(outcome.button);
		syncPublishButtons();
	}

	el.ack.addEventListener('change', syncPublishButtons);

	function runPublish() {
		if (!S.plan || !el.ack.checked) {
			throw new Error('Run the review and tick the box first.');
		}
		var outcome = planOutcome(S.plan);
		var list = S.plan.actions.map(function (a) { return '• ' + a; }).join('\n');
		var lead = 'Last check. TubeWriter will back up the current details, then:\n\n' + list;
		if (outcome.kind === 'scheduled' || outcome.kind === 'keep_scheduled') {
			lead += '\n\nThis publishes the listing now. The video stays scheduled for ' + outcome.label + ' and will NOT go live until then.';
		} else if (outcome.kind === 'live_now') {
			lead += '\n\nThis makes the video public on YouTube right away.';
		}
		if (!window.confirm(lead + '\n\nGo ahead?')) {
			return null;
		}
		return callWrite('publish', {
			pkg: JSON.stringify(pkgFromForm()),
			opts: JSON.stringify(optsFromForm()),
			fingerprint: S.plan.fingerprint,
			publish_token: S.plan.publish_token || ''
		}).then(function (d) {
			S.plan = null;
			S.published = !!d.ok;
			if (d.ok) {
				S.events = null;
			}
			var doneOutcome = d.outcome || outcome;
			// Keep local privacy / Go live in sync after a write so playlist retries work.
			if (d.wrote && doneOutcome.kind === 'live_now') {
				cur.privacyStatus = 'public';
				boot.publishAtLocal = null;
			} else if (d.wrote && (doneOutcome.kind === 'scheduled' || doneOutcome.kind === 'keep_scheduled')) {
				cur.privacyStatus = 'private';
			}
			if (d.playlist_id) {
				setRadio('tw-pl-mode', 'existing');
				el.plSelect.dataset.want = d.playlist_id;
				if (S.playlists) {
					var known = S.playlists.some(function (p) { return p.id === d.playlist_id; });
					if (!known) {
						S.playlists.push({
							id: d.playlist_id,
							title: d.playlist_title || 'New playlist',
							count: 0,
							privacy: el.plPrivacy ? el.plPrivacy.value : 'public'
						});
					}
					fillStepPlaylistSelect();
				}
				el.plSelect.value = d.playlist_id;
				togglePlaylist();
			}
			setRadio('tw-sched-mode', 'keep');
			try { toggleSchedule(); } catch (e) { /* step 5 not ready */ }
			$('tw-confirm').hidden = true;
			el.results.hidden = false;
			var back = boot.backUrl ? '<a class="button button-primary button-hero" href="' + esc(boot.backUrl) + '">Done — back to videos</a> ' : '';
			var retryPl = !d.ok && d.wrote
				? '<p class="tw-done-lead">Listing already landed. Set Go live to <strong>Leave as is</strong> (done automatically), keep your playlist choice, then run Review → Publish again to finish the playlist.</p>'
				: '';
			var doneLead = 'You\'re finished here. Head back to your videos, or open Studio for game title and end screen.';
			if (d.ok && (doneOutcome.kind === 'scheduled' || doneOutcome.kind === 'keep_scheduled')) {
				doneLead = 'Listing is on YouTube. The video is scheduled for ' + doneOutcome.label + ' and is not live yet.';
			} else if (d.ok && doneOutcome.kind === 'live_now') {
				doneLead = 'Listing is on YouTube and the video is public now.';
			}
			el.results.innerHTML = '<div class="tw-msg tw-msg-' + (d.ok ? 'success' : 'error') + '"><strong>' + esc(d.message) + '</strong>' +
				(d.ok ? '<p class="tw-done-lead">' + esc(doneLead) + '</p>' : retryPl) +
				'</div>' +
				'<ul class="tw-result-list">' + d.results.map(function (r) {
					return '<li class="' + (r.ok ? 'ok' : 'bad') + '">' + (r.ok ? '✔ ' : '✖ ') + esc(r.text) + '</li>';
				}).join('') + '</ul>' +
				'<p class="tw-done-actions">' + (d.ok ? back : '') +
				'<a class="button" href="' + esc(boot.studioUrl) + '" target="_blank" rel="noopener">Check it in Studio</a> ' +
				'<button type="button" class="button" data-restore="' + esc(d.backup) + '">Undo this publish</button></p>';
			renderHistory(d.history);
			updateNav();
			softReveal(el.results);
			if (d.ok && el.next && !el.next.hidden) {
				el.next.classList.add('tw-next-pulse');
			}
		});
	}

	function wirePublish(button) {
		if (!button) {
			return;
		}
		button.addEventListener('click', function () {
			var buttons = [el.publish, el.publishFooter].filter(Boolean);
			var outcome = planOutcome(S.plan);
			var busyLabel = outcome.kind === 'live_now'
				? 'Going live...'
				: (outcome.kind === 'scheduled' || outcome.kind === 'keep_scheduled' ? 'Publishing & scheduling...' : 'Publishing details...');
			var tipLabel = outcome.kind === 'live_now'
				? 'Publishing and making it public. Stay here.'
				: (outcome.kind === 'scheduled' || outcome.kind === 'keep_scheduled'
					? 'Publishing details. It stays scheduled — not live yet.'
					: 'Publishing details. Stay here.');
			buttons.forEach(function (b) { busy(b, true, busyLabel); });
			tipNear(button, tipLabel, 'working');
			Promise.resolve().then(runPublish).then(function () {
				var tip = document.getElementById('tw-action-tip');
				if (tip && tip.classList.contains('tw-action-tip--working')) {
					clearTip();
				}
			}).catch(function (e) {
				tipNear(button, e.message, 'error');
				say(e.message, 'error', null, true);
			}).finally(function () {
				buttons.forEach(function (b) { busy(b, false); });
				syncPublishButtons();
			});
		});
	}

	wirePublish(el.publish);
	wirePublish(el.publishFooter);

	/* ================================================================ history and undo */

	function renderHistory(list) {
		list = list || [];
		if (!list.length) {
			el.history.innerHTML = '<p class="description">No changes made by TubeWriter yet.</p>';
			return;
		}
		el.history.innerHTML = '<table class="widefat striped"><thead><tr><th>When</th><th>What happened</th><th>Backup holds</th><th></th></tr></thead><tbody>' +
			list.map(function (e) {
				return '<tr><td>' + esc(e.when) + '<br><span class="description">' + esc(e.action) + ', ' + esc(e.status) + '</span></td>' +
					'<td><ul class="tw-mini">' + e.changes.map(function (c) { return '<li>' + esc(c) + '</li>'; }).join('') + '</ul></td>' +
					'<td>Title: ' + esc(e.title) + '</td>' +
					'<td><button type="button" class="button" data-restore="' + esc(e.id) + '">Restore this version</button></td></tr>';
			}).join('') + '</tbody></table>';
	}

	root.addEventListener('click', function (e) {
		var b = e.target.closest('[data-restore]');
		if (!b) {
			return;
		}
		if (!window.confirm('Restore the title, description, tags, category, language and schedule from this backup?\n\nThe current details get backed up first, so you can undo this too. Playlists are not touched.')) {
			return;
		}
		busy(b, true, 'Restoring...');
		callWrite('restore', { entry: b.getAttribute('data-restore') }).then(function (d) {
			say(d.ok ? 'Restored. The details from before the restore were backed up.' : 'Restore failed.', d.ok ? 'success' : 'error', d.results.map(function (r) { return r.text; }));
			renderHistory(d.history);
			staleReview();
		}).catch(function (err) {
			say(err.message, 'error');
		}).finally(function () {
			busy(b, false);
		});
	});

	/* ================================================================ boot */

	el.transcript.value = saved.transcript || '';
	el.notes.value = saved.notes || '';
	el.seedTitle.value = typeof saved.seed_title === 'string' ? saved.seed_title : (cur.title || '');
	el.seedDesc.value = typeof saved.seed_desc === 'string' ? saved.seed_desc : (cur.description || '');
	if (el.thumbDesc) {
		el.thumbDesc.value = saved.thumb_description || '';
	}
	bootThumbStyle();
	if ($('tw-thumb-enhance') && saved.thumb_enhance_intensity) {
		$('tw-thumb-enhance').value = String(saved.thumb_enhance_intensity);
	}
	if (saved.thumb_url) {
		showThumbResult(saved.thumb_url);
	}
	refreshPullLabel();
	showSavedPullStatus();
	toggleGuide();
	fillOpts(saved.opts);
	var calendarPrefill = new URLSearchParams(window.location.search);
	if (/^\d{4}-\d{2}-\d{2}$/.test(calendarPrefill.get('schedule_date') || '') && /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(calendarPrefill.get('schedule_time') || '')) {
		el.schedDate.value = calendarPrefill.get('schedule_date');
		el.schedTime.value = calendarPrefill.get('schedule_time');
		setRadio('tw-sched-mode', 'set');
		toggleSchedule();
	}

	if (saved.pkg && (saved.pkg.title || saved.pkg.body)) {
		fillDetails(saved.pkg);
		S.plan = null;
	} else if ((cur.title || '').trim() || (cur.description || '').trim()) {
		fillDetails(youtubePkg());
		S.plan = null;
	}
	renderShots();
	renderHistory(boot.history);
	(function () {
		var start = calendarPrefill.has('schedule_date') ? 5 : recalledStep();
		if (start === 7 && !canGo(7)) {
			start = 6;
		}
		if (!canGo(start)) {
			start = S.hasDetails ? Math.min(start, 6) : 1;
			if (!canGo(start)) {
				start = 1;
			}
		}
		if (start > 1) {
			go(start, { stay: true });
		} else {
			rememberStep(1);
			updateNav();
		}
	})();
	(function () {
		var sel = $('tw-text-provider');
		if (!sel) {
			return;
		}
		try {
			var savedProvider = localStorage.getItem('twTextProvider');
			var preferred = (TW.preferredProvider === 'openai' || TW.preferredProvider === 'gemini') ? TW.preferredProvider : '';
			if (savedProvider === 'openai' || savedProvider === 'gemini') {
				sel.value = savedProvider;
			} else if (preferred) {
				sel.value = preferred;
			} else if (TW.hasOpenAI) {
				sel.value = 'openai';
			}
		} catch (e) {
			if (TW.preferredProvider === 'openai' || TW.preferredProvider === 'gemini') {
				sel.value = TW.preferredProvider;
			} else if (TW.hasOpenAI) {
				sel.value = 'openai';
			}
		}
		sel.addEventListener('change', function () {
			try {
				localStorage.setItem('twTextProvider', sel.value);
			} catch (err) {}
		});
	})();
})();

/* Local-only inspection of the selected finished thumbnail. */
(function(){
 'use strict';
 var preview=document.getElementById('tw-thumb-preview');
 if(!preview)return;
 var trigger=document.createElement('button');
 trigger.type='button';trigger.className='tw-thumb-enlarge';
 trigger.setAttribute('aria-label','View finished thumbnail larger');
 trigger.setAttribute('aria-haspopup','dialog');
 preview.parentNode.insertBefore(trigger,preview);trigger.appendChild(preview);
 var hint=document.createElement('span');hint.className='tw-thumb-enlarge-hint';hint.textContent='Click the thumbnail to view it larger';
 trigger.after(hint);
 var viewer=null;
 trigger.addEventListener('click',function(){
  var source=preview.currentSrc||preview.getAttribute('src');
  if(!source)return;
  if(!viewer){
   viewer=document.createElement('dialog');viewer.className='tw-thumb-enlarge-dialog';viewer.setAttribute('aria-label','Finished thumbnail preview');
   viewer.innerHTML='<div class="tw-thumb-enlarge-dialog-heading"><h2>Finished thumbnail</h2><button type="button" aria-label="Close thumbnail preview">Close ×</button></div><img alt="Finished thumbnail enlarged">';
   document.body.appendChild(viewer);
   viewer.querySelector('button').addEventListener('click',function(){viewer.close();});
   viewer.addEventListener('click',function(event){if(event.target===viewer)viewer.close();});
   viewer.addEventListener('close',function(){viewer.querySelector('img').removeAttribute('src');trigger.focus({preventScroll:true});});
  }
  viewer.querySelector('img').src=source;viewer.showModal();
 });
})();
