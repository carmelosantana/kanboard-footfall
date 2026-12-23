/* Footfall analytics page: the realtime poll. Every control is already a link, and Harbor's dash kit reads out the chart. */
(function () {
	'use strict';

	var root = document.getElementById('footfall');
	if (!root) return;

	var ENT = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
	var esc = function (v) {
		return String(v).replace(/[&<>"']/g, function (c) { return ENT[c]; });
	};

	// Realtime: poll every 15 seconds while the card is on screen and the tab is visible.

	var nowCard = document.getElementById('ff-now');
	if (!nowCard || !root.dataset.live) return;

	var paused = false, busy = false;
	root.addEventListener('click', function (ev) {
		var b = ev.target.closest && ev.target.closest('[data-act=live]');
		if (!b) return;
		paused = !paused;
		b.setAttribute('aria-pressed', String(paused));
		b.textContent = paused ? b.dataset.resume : b.dataset.pause;
	});

	function ago(sec) {
		var units = [[86400, 'd'], [3600, 'h'], [60, 'm']];
		for (var k = 0; k < units.length; k++) if (sec >= units[k][0]) return Math.floor(sec / units[k][0]) + units[k][1] + ' ago';
		return Math.max(0, sec) + 's ago';
	}

	function draw(rt) {
		var now = document.getElementById('ff-now');
		if (!now) return;
		var peak = Math.max.apply(null, [1].concat(rt.per_minute));
		var heights = rt.per_minute.map(function (v) { return Math.round((100 * v) / peak) + '%'; });
		var feed = rt.recent.slice(0, 6).map(function (h) {
			return '<li><span class="kd-k' + (h.kind === 'event' ? ' ev' : '') + '">' + (h.kind === 'event' ? esc(h.name) : 'view') + '</span>'
				+ '<span class="kd-lab">' + esc(h.path) + '</span><small>' + esc(h.country || '–') + ' · ' + esc(h.device) + ' · ' + ago(h.ago) + '</small></li>';
		}).join('');
		requestAnimationFrame(function () {
			now.querySelector('[data-live=active]').textContent = rt.active.toLocaleString();
			var minsEl = now.querySelector('[data-live=mins]');
			if (minsEl.children && minsEl.children.length === heights.length) {
				for (var j = 0; j < heights.length; j++) minsEl.children[j].style.setProperty('--h', heights[j]);
			} else {
				minsEl.innerHTML = heights.map(function (h) { return '<i style="--h:' + h + '"></i>'; }).join('');
			}
			now.querySelector('[data-live=feed]').innerHTML = feed;
		});
	}

	setInterval(function () {
		if (paused || busy || document.hidden || !document.getElementById('ff-now') || !root.dataset.live) return;
		busy = true;
		fetch(root.dataset.live, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
			.then(function (r) { return r.ok ? r.json() : null; })
			.then(function (rt) { if (rt && rt.per_minute) draw(rt); })
			.catch(function () {})
			.then(function () { busy = false; });
	}, 15000);
})();
