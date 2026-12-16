/**
 * VOACAP path-forecast heatmap for [band_conditions show="paths"].
 *
 * Fetches cached monthly-median forecasts from the plugin REST
 * endpoint (bandcond/v1/voacap/path, fed server-side by the DXtron
 * public VOACAP API; endpoint, presets and bands are localised by
 * the plugin) and renders a band x UTC-hour REL grid. REL is
 * circuit reliability at the stated required SNR - a monthly
 * median planning value, not a live probability.
 */
(function () {
	'use strict';

	var cfg = window.bandcondVoacap || {};
	var PRESETS = cfg.presets || [];
	var BANDS = cfg.bands || [];
	var REST_URL = cfg.restUrl || '';
	var STATION = cfg.stationLabel || '';
	var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
	var currentSlug = null;

	function el(id) { return document.getElementById(id); }
	function pad(n) { return (n < 10 ? '0' : '') + n; }
	function fmtDay(d) { return d.getUTCDate() + ' ' + MONTHS[d.getUTCMonth()]; }
	function fmtNum(n) {
		var v = parseFloat(n);
		if (!isFinite(v)) { return String(n); }
		return String(Math.round(v * 10) / 10);
	}

	function relColor(rel) {
		var hue = 8 + 122 * rel;
		var light = 88 - 38 * rel;
		return 'hsl(' + hue.toFixed(0) + ' 65% ' + light.toFixed(0) + '%)';
	}

	function renderButtons() {
		var wrap = el('voacap-path-btns');
		if (!wrap) { return; }
		wrap.innerHTML = '';
		PRESETS.forEach(function (p) {
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'voacap-path-btn';
			b.textContent = (STATION ? STATION + ' → ' : '') + p.label;
			b.setAttribute('aria-pressed', p.slug === currentSlug ? 'true' : 'false');
			b.setAttribute('data-slug', p.slug);
			b.addEventListener('click', function () { loadPath(p.slug); });
			wrap.appendChild(b);
		});
	}

	function dayLabel(offset) {
		if (offset === 0) { return 'today'; }
		var d = new Date(Date.now() + offset * 86400000);
		return offset < 2 ? 'tomorrow' : fmtDay(d);
	}

	function render(data) {
		var verdictEl = el('voacap-verdict');
		var metaEl = el('voacap-meta');
		var table = el('voacap-heatmap');
		if (!table || !data || !data.hours) { return; }
		var nowH = new Date().getUTCHours();

		// Verdict: best band(s) now (ties disclosed) + next hour reaching 50% REL.
		var bestRel = -1;
		BANDS.forEach(function (b) {
			var cell = data.hours[String(nowH)] && data.hours[String(nowH)][b];
			if (cell && typeof cell.rel === 'number' && cell.rel > bestRel) {
				bestRel = cell.rel;
			}
		});
		var tiedBands = BANDS.filter(function (b) {
			var cell = data.hours[String(nowH)] && data.hours[String(nowH)][b];
			return cell && typeof cell.rel === 'number' && cell.rel === bestRel;
		});
		var sentences = [];
		if (tiedBands.length) {
			sentences.push((tiedBands.length > 1 ? 'Best bands' : 'Best band') + ' now (' + pad(nowH) + ':00 UTC): ' + tiedBands.join(' and ') + ' at ' + Math.round(bestRel * 100) + '% reliability' + (tiedBands.length > 1 ? ' (tied)' : '') + '.');
		}
		var opening = null;
		for (var off = 1; off < 48 && !opening; off++) {
			var h = (nowH + off) % 24;
			var dayOffset = Math.floor((nowH + off) / 24);
			var bands50 = BANDS.filter(function (b) {
				var c = data.hours[String(h)] && data.hours[String(h)][b];
				return c && typeof c.rel === 'number' && c.rel >= 0.5;
			});
			if (bands50.length) {
				opening = {
					day: dayOffset,
					hour: h,
					bands: bands50.map(function (b) {
						return { band: b, rel: data.hours[String(h)][b].rel };
					})
				};
			}
		}
		if (opening) {
			sentences.push('Next hour reaching 50% reliability: ' + dayLabel(opening.day) + ' ' + pad(opening.hour) + ':00 UTC (' + opening.bands.map(function (x) { return x.band + ' ' + Math.round(x.rel * 100) + '%'; }).join(' / ') + ').');
		} else {
			sentences.push('No hour reaches 50% reliability in this median month — the peaks below are the best windows to try.');
		}
		if (verdictEl) { verdictEl.textContent = sentences.join(' '); }

		// Heatmap table.
		var html = '<thead><tr><th>Band</th>';
		for (var hh = 0; hh < 24; hh++) {
			html += '<th' + (hh === nowH ? ' class="voacap-now-col"' : '') + '>' + (hh % 3 === 0 ? pad(hh) : '') + '</th>';
		}
		html += '</tr></thead><tbody>';
		BANDS.forEach(function (b) {
			html += '<tr><th>' + b + '</th>';
			for (var h2 = 0; h2 < 24; h2++) {
				var cell2 = data.hours[String(h2)] && data.hours[String(h2)][b];
				var rel = cell2 && typeof cell2.rel === 'number' ? cell2.rel : 0;
				var title = b + ' ' + pad(h2) + ':00 UTC - REL ' + Math.round(rel * 100) + '%';
				if (cell2) {
					if (typeof cell2.snr === 'number') { title += ' · SNR ' + Math.round(cell2.snr) + ' dB'; }
					if (typeof cell2.muf === 'number') { title += ' · MUFday ' + cell2.muf.toFixed(2); }
					if (typeof cell2.freq === 'number') { title += ' · ' + cell2.freq.toFixed(1) + ' MHz'; }
				}
				html += '<td class="' + (h2 === nowH ? 'voacap-now-col' : '') + '" title="' + title.replace(/"/g, '&quot;') + '" style="background:' + relColor(rel) + '">' + (rel >= 0.005 ? Math.round(rel * 100) : '·') + '</td>';
			}
			html += '</tr>';
		});
		html += '</tbody>';
		table.innerHTML = html;

		// Bring the current hour into view when the table is wider than its wrapper.
		var wrapEl = table.closest ? table.closest('.voacap-tablewrap') : null;
		var firstRow = table.querySelector('tbody tr');
		var nowCell = firstRow ? firstRow.querySelectorAll('td')[nowH] : null;
		if (wrapEl && nowCell) {
			var wr = wrapEl.getBoundingClientRect();
			var xr = nowCell.getBoundingClientRect();
			wrapEl.scrollLeft += (xr.left - wr.left) - (wrapEl.clientWidth - xr.width) / 2;
		}

		if (metaEl) {
			var txt = 'VOACAP monthly median for ' + (data.month_label || '') +
				' · sunspot number ' + fmtNum(data.ssn) + ' (NOAA SWPC observed, ' + (data.ssn_month || '') + ')' +
				' · ' + fmtNum(data.power_w || 100) + ' W' +
				' · required SNR ' + fmtNum(data.required_snr || 67) + ' dB (SSB)' +
				' · ' + (data.tx_antenna || 'Isotropic') + ' TX / ' + (data.rx_antenna || 'Whip') + ' RX' +
				' · generated ' + (data.generated_utc || '') + ' UTC' +
				' · via the DXtron public VOACAP API · paths generated independently at the same monthly SSN';
			if (data.stale) { txt += ' · last good run — refresh pending'; }
			metaEl.textContent = txt;
		}
	}

	function loadPath(slug) {
		currentSlug = slug;
		renderButtons();
		var verdictEl = el('voacap-verdict');
		if (verdictEl) { verdictEl.textContent = 'Loading path forecasts…'; }
		fetch(REST_URL + '?path=' + encodeURIComponent(slug))
			.then(function (r) {
				if (!r.ok) { throw new Error('HTTP ' + r.status); }
				return r.json();
			})
			.then(render)
			.catch(function () {
				if (verdictEl) {
					verdictEl.textContent = 'Path forecasts are unavailable right now. The last good run appears automatically once the model responds again.';
				}
			});
	}

	function init() {
		if (!el('voacap-heatmap')) { return; }
		var initial = cfg.defaultPath || (PRESETS.length ? PRESETS[0].slug : null);
		if (initial) { loadPath(initial); }
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
