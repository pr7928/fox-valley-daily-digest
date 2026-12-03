/* Live standings on the Fox Valley Quiz Bowl card (/games/).
   Reads /api/quiz-bowl.php?action=board. Does not invent scores. */
(function () {
  'use strict';
  var card = document.querySelector('[data-qb-hub]');
  if (!card || !window.fetch) return;

  var API = card.getAttribute('data-qb-api') || '/api/quiz-bowl.php';
  var ORDER = ['batavia', 'geneva', 'stc-east', 'stc-north'];
  var REFRESH_MS = 5 * 60 * 1000;
  var timer = 0;

  function $(sel, root) { return (root || card).querySelector(sel); }

  function fmtPts(m, perQuiz) {
    if (!m || !m.plays) return '0 pts';
    var total = perQuiz || 10;
    if (m.avg == null) return '0 pts';
    var avg = Number(m.avg);
    var text = (Math.round(avg * 10) / 10).toFixed(1).replace(/\.0$/, '');
    return text + ' / ' + total;
  }

  function schoolMap(data) {
    var map = {};
    (data.schools || []).forEach(function (s) { if (s && s.code) map[s.code] = s; });
    return map;
  }

  function render(data) {
    if (!data || !data.ok) return;
    var current = data.current;
    var meta = $('[data-qb-meta]');
    var live = $('.qbhub-live');
    if (current) {
      if (meta) meta.textContent = 'Week ' + current.n + (current.title ? ' · ' + current.title : '');
      if (live) live.hidden = false;
    } else {
      if (live) live.hidden = true;
      if (meta && data.nextOpens) meta.textContent = 'Next Quiz ' + data.nextOpens;
    }

    var per = data.perQuiz || 10;
    var map = schoolMap(data);
    var rows = ORDER.map(function (code) { return map[code]; }).filter(Boolean);
    var anyPlays = rows.some(function (s) { return s.week && s.week.plays > 0; });
    var ranked = rows.slice();
    if (anyPlays) {
      ranked.sort(function (a, b) {
        var aw = a.week || {}, bw = b.week || {};
        if ((aw.plays > 0) !== (bw.plays > 0)) return aw.plays > 0 ? -1 : 1;
        return (bw.avg || 0) - (aw.avg || 0) || (bw.total || 0) - (aw.total || 0) || (bw.players || 0) - (aw.players || 0);
      });
    }

    var tbody = $('[data-qb-rows]');
    if (tbody) {
      ranked.forEach(function (s) {
        var tr = tbody.querySelector('tr[data-school="' + s.code + '"]');
        if (!tr) return;
        tbody.appendChild(tr);
        var rank = (s.week && s.week.rank) ? String(s.week.rank) : '—';
        var rh = tr.querySelector('.qbhub-board__rank');
        var pts = tr.querySelector('.qbhub-board__pts');
        if (rh) rh.textContent = anyPlays ? rank : '—';
        if (pts) pts.textContent = fmtPts(s.week, per);
      });
    }

    var note = $('[data-qb-note]');
    if (note) {
      if (!current && !anyPlays) note.textContent = 'Season starts soon.';
      else if (!anyPlays) note.textContent = 'No scores yet this week.';
      else note.textContent = '';
      note.hidden = anyPlays;
    }

    var playersEl = $('[data-qb-players]');
    if (playersEl) {
      var players = 0, schools = 0;
      rows.forEach(function (s) {
        var n = (s.week && s.week.players) || 0;
        players += n;
        if (n > 0) schools += 1;
      });
      if (players > 0 && schools > 0) {
        playersEl.hidden = false;
        playersEl.textContent = players + ' player' + (players === 1 ? '' : 's') +
          ' from ' + schools + ' school' + (schools === 1 ? '' : 's') + ' this week';
      } else {
        playersEl.hidden = true;
        playersEl.textContent = '';
      }
    }
  }

  function load() {
    if (document.hidden) return;
    var url = API + (API.indexOf('?') >= 0 ? '&' : '?') + 'action=board';
    fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) { if (data) render(data); })
      .catch(function () { /* keep the baked-in 0 pts state */ });
  }

  function tick() {
    if (timer) clearInterval(timer);
    timer = setInterval(load, REFRESH_MS);
  }

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      if (timer) { clearInterval(timer); timer = 0; }
    } else {
      load();
      tick();
    }
  });

  load();
  tick();
})();
