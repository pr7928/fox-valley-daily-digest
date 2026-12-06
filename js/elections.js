/* Local Election Guide (/elections/): live countdown, "in N days" chips, drop past dates at midnight Central,
   and the town filter. Everything is instant: no animation, no smooth scroll. Without JS the page still shows
   every town and the build-time day counts. */
(function () {
  'use strict';
  var TZ = 'America/Chicago';

  function centralToday() {
    var parts = new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
    return parts; // YYYY-MM-DD
  }
  function dayNum(iso) { var p = iso.split('-'); return Date.UTC(+p[0], +p[1] - 1, +p[2]) / 86400000; }
  function rel(iso, today) {
    var n = dayNum(iso) - dayNum(today);
    if (n === 0) return 'Today';
    if (n === 1) return 'Tomorrow';
    if (n < 0) return 'Closed';
    return 'In ' + n + ' days';
  }
  function pad(n) { return (n < 10 ? '0' : '') + n; }

  function refreshDates() {
    var today = centralToday();
    var rows = document.querySelectorAll('[data-el-date]');
    for (var i = 0; i < rows.length; i++) {
      var r = rows[i], d = r.getAttribute('data-el-date');
      var chip = r.querySelector('[data-el-rel]');
      if (chip) chip.textContent = rel(d, today);
      if (r.hasAttribute('data-el-hide-past')) r.hidden = dayNum(d) < dayNum(today);
    }
  }

  function countdown() {
    var el = document.querySelector('[data-el-countdown]');
    if (!el) return;
    var target = Date.parse(el.getAttribute('data-el-countdown'));
    if (isNaN(target)) return;
    var u = {};
    ['d', 'h', 'm', 's'].forEach(function (k) { u[k] = el.querySelector('[data-u="' + k + '"]'); });
    var done = el.querySelector('[data-el-count-done]');
    var tiles = el.querySelector('.el-count__tiles');
    var timer;
    el.classList.remove('is-static');
    function tick() {
      var left = Math.floor((target - Date.now()) / 1000);
      if (left <= 0) {
        if (tiles) tiles.hidden = true;
        if (done) done.hidden = false;
        var st = el.querySelector('[data-el-count-static]'); if (st) st.hidden = true;
        clearInterval(timer);
        return;
      }
      u.d.textContent = Math.floor(left / 86400);
      u.h.textContent = pad(Math.floor(left % 86400 / 3600));
      u.m.textContent = pad(Math.floor(left % 3600 / 60));
      u.s.textContent = pad(left % 60);
      var live = el.querySelector('.el-count__tiles'); if (live) live.setAttribute('data-ready', '1');
    }
    tick();
    timer = setInterval(tick, 1000);
  }

  function townFilter() {
    var bar = document.querySelector('[data-el-filter]');
    var wrap = document.querySelector('[data-el-towns]');
    if (!bar || !wrap) return;
    bar.hidden = false;
    var towns = wrap.querySelectorAll('[data-el-town]');
    bar.addEventListener('click', function (e) {
      var b = e.target.closest('button[data-town]');
      if (!b) return;
      var pick = b.getAttribute('data-town');
      var all = bar.querySelectorAll('button[data-town]');
      for (var i = 0; i < all.length; i++) all[i].setAttribute('aria-pressed', all[i] === b ? 'true' : 'false');
      for (var j = 0; j < towns.length; j++) towns[j].hidden = !(pick === 'all' || towns[j].getAttribute('data-el-town') === pick);
    });
  }

  function init() {
    refreshDates();
    countdown();
    townFilter();
    // Re-check once a minute so past dates drop at midnight Central without a reload.
    setInterval(refreshDates, 60000);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
