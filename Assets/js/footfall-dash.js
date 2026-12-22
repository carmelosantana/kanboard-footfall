/* Footfall analytics page: behaviour over the server-rendered page. Every control is already a link; this adds the
   chart readout (pointer and arrow keys, read from the chart's own table) and the realtime poll. */
(function () {
	'use strict';

	var root = document.getElementById('footfall');
	if (!root) return;

	var frame = 0;
	var esc = function (v) {
		return String(v).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	};

	// Chart readout

	function point(plot, i) {
		var data = JSON.parse(plot.dataset.chart), rows = plot.parentNode.querySelectorAll('.ff-alt tr');
		var cross = plot.querySelector('.ff-cross'), tip = plot.querySelector('.ff-tip');
		cross.hidden = tip.hidden = i < 0;
		plot.dataset.i = i;
		if (i < 0 || !rows[i + 1]) return;
		var n = data.y.length, x = n > 1 ? (i / (n - 1)) * 100 : 50, right = x > 55;
		var head = rows[0].cells, r = rows[i + 1].cells;
		cross.style.left = x + '%';
		cross.firstChild.style.bottom = data.y[i] + '%';
		cross.lastChild.hidden = !data.z;
		if (data.z) cross.lastChild.style.bottom = data.z[i] + '%';
		tip.style.left = right ? 'auto' : 'calc(' + x + '% + 14px)';
		tip.style.right = right ? 'calc(' + (100 - x) + '% + 14px)' : 'auto';
		tip.innerHTML = '<b>' + r[0].innerHTML + '</b><span><i class="ff-ln"></i>' + head[1].innerHTML + '<b>' + r[1].innerHTML + '</b></span>'
			+ (r[2] ? '<span><i class="ff-ln old"></i>' + head[2].innerHTML + '<b>' + r[2].innerHTML + '</b></span><span>' + head[3].innerHTML + '<b>' + r[3].innerHTML + '</b></span>' : '')
			+ (data.a && data.a[i] ? '<em>' + esc(data.a[i]) + '</em>' : '');
	}

	root.addEventListener('pointermove', function (ev) {
		var plot = ev.target.closest && ev.target.closest('.ff-plot');
		if (!plot) return;
		var box = plot.firstChild.getBoundingClientRect(), n = JSON.parse(plot.dataset.chart).y.length;
		var i = Math.round(Math.min(1, Math.max(0, (ev.clientX - box.left) / box.width)) * (n - 1));
		cancelAnimationFrame(frame);
		frame = requestAnimationFrame(function () { point(plot, i); });
	});

	function leave(ev) {
		if (!ev.target.classList || !ev.target.classList.contains('ff-plot')) return;
		cancelAnimationFrame(frame);
		point(ev.target, -1);
	}
	root.addEventListener('pointerleave', leave, true);
	root.addEventListener('blur', leave, true);

	root.addEventListener('keydown', function (ev) {
		var plot = ev.target.closest && ev.target.closest('.ff-plot');
		if (!plot) return;
		var last = JSON.parse(plot.dataset.chart).y.length - 1, i = plot.dataset.i >= 0 ? +plot.dataset.i : last + 1;
		var next = { ArrowLeft: i - 1, ArrowRight: i + 1, Home: 0, End: last, Escape: -1 }[ev.key];
		if (next === undefined) return;
		ev.preventDefault();
		point(plot, ev.key === 'Escape' ? -1 : Math.min(last, Math.max(0, next)));
	});

	// Realtime: poll every 15 seconds while the card is on screen and the tab is visible.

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
		var mins = rt.per_minute.map(function (v) { return '<i style="--h:' + Math.round((100 * v) / peak) + '%"></i>'; }).join('');
		var feed = rt.recent.slice(0, 6).map(function (h) {
			return '<li><span class="ff-k' + (h.kind === 'event' ? ' ev' : '') + '">' + (h.kind === 'event' ? esc(h.name) : 'view') + '</span>'
				+ '<span class="ff-lab">' + esc(h.path) + '</span><small>' + esc(h.country || '–') + ' · ' + esc(h.device) + ' · ' + ago(h.ago) + '</small></li>';
		}).join('');
		requestAnimationFrame(function () {
			now.querySelector('[data-live=active]').textContent = rt.active.toLocaleString();
			now.querySelector('[data-live=mins]').innerHTML = mins;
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
