/* Public Safety: keep the Active Alerts strip current from the site-wide alerts feed (/data/alerts.json,
   written by the existing alerts pipeline). Only weather warnings show here (road closures were removed, Paul pt1242u); every alert
   is removed once its expiry passes. No smooth scrolling anywhere. */
(function () {
  'use strict';
  var list = document.querySelector('[data-ps-alerts]');
  var empty = document.querySelector('[data-ps-alerts-empty]');
  if (!list) return;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }
  function label(iso) {
    var d = new Date(iso);
    if (isNaN(d)) return '';
    try { return d.toLocaleString('en-US', {timeZone: 'America/Chicago', hour: 'numeric', minute: '2-digit', month: 'short', day: 'numeric'}); } catch (e) { return ''; }
  }
  var ICON = list.querySelector('.ps-alert__icon');
  var iconHtml = ICON ? ICON.outerHTML : '';
  function prune() {
    var now = Date.now();
    Array.prototype.forEach.call(list.querySelectorAll('[data-expires]'), function (li) {
      var t = Date.parse(li.getAttribute('data-expires'));
      if (!isNaN(t) && t <= now) li.remove();
    });
    if (empty) empty.hidden = list.children.length > 0;
  }
  function render(alerts) {
    var now = Date.now();
    var html = '';
    alerts.forEach(function (a) {
      if (!a || a.kind !== 'weather') return;
      if (String(a.id || '').indexOf('test-') === 0) return;
      if (Date.parse(a.expires) <= now) return;
      var lvl = a.level === 'red' ? 'red' : 'amber';
      html += '<li class="ps-alert ps-alert--' + lvl + '" data-expires="' + esc(a.expires) + '">' + iconHtml + '<div>' +
        '<p class="ps-alert__top"><span class="ps-alert__kind">' + 'Weather' + '</span> ' +
        '<span class="ps-alert__city">' + esc(a.city) + '</span> <time datetime="' + esc(a.posted) + '">' + esc(label(a.posted)) + '</time></p>' +
        '<p class="ps-alert__head">' + esc(a.headline) + '</p>' +
        (a.detail ? '<p class="ps-alert__detail">' + esc(a.detail) + '</p>' : '') +
        '<p class="ps-alert__src">Source: ' + esc(a.source) + ' \u00b7 <a href="' + esc(a.url) + '" target="_blank" rel="noopener">Details<span class="visually-hidden"> (opens in a new tab)</span></a></p>' +
        '</div></li>';
    });
    list.innerHTML = html;
    prune();
  }
  function load() {
    if (!window.fetch) { prune(); return; }
    fetch(list.getAttribute('data-src') + '?t=' + Date.now(), {cache: 'no-store'})
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function (d) { if (d && Array.isArray(d.alerts)) render(d.alerts); else prune(); })
      .catch(function () { prune(); });
  }
  prune();
  load();
  setInterval(function () { if (!document.hidden) load(); }, 300000);
})();
