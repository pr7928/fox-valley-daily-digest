/* Fox Valley School Sports: filters, game lists, live fan scores, share text. No social posting: Share only copies text or opens the device share sheet. */
(function () {
  'use strict';
  var me = document.currentScript;
  var DATA_URL = me && me.getAttribute('data-sp-data');
  var API = me && me.getAttribute('data-sp-api');
  var page, DATA, SCH = {}, GAMES = [], BYID = {}, REPORTS = {}, ALLREP = [], LASTID = 0, PK = '';
  var PAGE = 40, shown = { upcoming: PAGE, tournaments: PAGE, results: PAGE };
  var TOWN = { 'batavia': 'Batavia', 'geneva': 'Geneva', 'st-charles': 'St. Charles' };
  var state = { town: '', school: '', sport: '', level: '', kind: '', when: '', from: '', to: '', q: '' };

  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function ctDate(d) {
    d = d || new Date();
    function pad(n) { return ('0' + n).slice(-2); }
    try {
      var s = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Chicago', year: 'numeric', month: '2-digit', day: '2-digit' }).format(d);
      var m = String(s).match(/(\d{4})[-/](\d{1,2})[-/](\d{1,2})/);
      if (m) return m[1] + '-' + pad(m[2]) + '-' + pad(m[3]);
    } catch (err) {}
    try {
      var p = new Intl.DateTimeFormat('en-US', { timeZone: 'America/Chicago', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(d);
      var o = {}; p.forEach(function (x) { o[x.type] = x.value; });
      if (o.year && o.month && o.day) return o.year + '-' + pad(o.month) + '-' + pad(o.day);
    } catch (err2) {}
    if (DATA && DATA.today && /^\d{4}-\d{2}-\d{2}$/.test(DATA.today)) return DATA.today;
    return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
  }
  function byWhen(a, b) {
    if (a.d !== b.d) return a.d < b.d ? -1 : 1;
    var at = a.tm || '99:99', bt = b.tm || '99:99';
    return at < bt ? -1 : at > bt ? 1 : 0;
  }
  // 0 = Hudl livestream is live right now; 1 = in progress by the clock (started, no final, within LIVE_WINDOW_MIN);
  // 2 = later today (not started yet); 3 = finished (final score, Hudl stream ended, or started more than the window ago).
  // Groups 0-2: soonest start first. Group 3: most recently finished first.
  // Canceled / postponed games count as finished (bottom); canceled ones are already left out of Today.
  function todayGroup(g, nowM) {
    if (g.flag && (g.flag.k === 'canceled' || g.flag.k === 'postponed')) return 3;
    if (official(g) || (g.res && (g.res.us != null || g.res.txt || g.res.o))) return 3;
    var m = tmMinutes(g.tm);
    if (g.hbs === 'live' && !g.hba) return 0;
    if (m == null) return 2;
    if (m > nowM) return 2;
    if (g.hba) return 3; // Hudl says the livestream has ended
    return nowM < m + LIVE_WINDOW_MIN ? 1 : 3;
  }
  function byTodayOrder(a, b) {
    var n = ctMinutes(), ga = todayGroup(a, n), gb = todayGroup(b, n);
    if (ga !== gb) return ga - gb;
    var at = a.tm || (ga === 3 ? '00:00' : '99:99'), bt = b.tm || (gb === 3 ? '00:00' : '99:99');
    if (at === bt) return 0;
    if (ga === 3) return at < bt ? 1 : -1;
    return at < bt ? -1 : 1;
  }
  function addDays(iso, n) { var d = new Date(iso + 'T12:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); }
  function dow(iso) { return new Date(iso + 'T12:00:00Z').getUTCDay(); }
  var MON = ['Jan.', 'Feb.', 'March', 'April', 'May', 'June', 'July', 'Aug.', 'Sept.', 'Oct.', 'Nov.', 'Dec.'];
  var DAY = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  function dLabel(iso) { var d = new Date(iso + 'T12:00:00Z'); return DAY[d.getUTCDay()] + ', ' + MON[d.getUTCMonth()] + ' ' + d.getUTCDate(); }
  function tLabel(t) { if (!t) return 'Time TBA'; var h = +t.slice(0, 2), m = t.slice(3); return ((h % 12) || 12) + ':' + m + (h < 12 ? ' AM' : ' PM'); }
  function clock(iso) { var d = new Date(iso); return d.toLocaleTimeString('en-US', { timeZone: 'America/Chicago', hour: 'numeric', minute: '2-digit' }) + ' CT'; }
  function now() { return (typeof window !== 'undefined' && window.__spNow) ? window.__spNow() : new Date(); }
  function today() { return ctDate(now()); }
  // Minutes since midnight, Central time (America/Chicago), for start-time checks.
  function ctMinutes(d) {
    d = d || now();
    try {
      var parts = new Intl.DateTimeFormat('en-US', { timeZone: 'America/Chicago', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(d);
      var h = 0, m = 0;
      parts.forEach(function (x) { if (x.type === 'hour') h = +x.value % 24; if (x.type === 'minute') m = +x.value; });
      return h * 60 + m;
    } catch (e) { return d.getHours() * 60 + d.getMinutes(); }
  }
  function tmMinutes(tm) { if (!tm || !/^\d{2}:\d{2}/.test(tm)) return null; return +tm.slice(0, 2) * 60 + +tm.slice(3, 5); }
  var LIVE_WINDOW_MIN = 180; // a started game with no official final counts as in progress for 3 hours
  // started = today's game whose Central start time has arrived; over = official final, or past the in-progress window
  function gameStarted(g, now) { var m = tmMinutes(g.tm); return !!g && g.d === today() && !g.canc && !g.flag && m != null && now >= m; }
  // Postponed / Moved / Canceled (sports_extras.apply_flags): tagged on rows and in the live box, never LIVE
  var FLAGW = { postponed: 'Postponed', moved: 'Moved', canceled: 'Canceled' };
  function flagChip(g) { var f = g && g.flag; if (!f) return ''; return '<span class="sp-flagchip sp-flagchip--' + esc(f.k) + '">' + esc(FLAGW[f.k] || f.k) + '</span>'; }
  function gameOver(g, now) { var o = official(g); if (o && (o.h != null || o.txt)) return true; var m = tmMinutes(g.tm); return m != null && now >= m + LIVE_WINDOW_MIN; }
  // One rule for the sidebar count and the Today + Town filter: Central date, not canceled,
  // each level is one game/meet, and a cross-listed game counts for both towns.
  function isTodayGame(g, town) {
    return !!g && g.d === today() && !g.canc && (!town || (g.ts && g.ts.indexOf(town) >= 0));
  }
  function todayGamesForTown(town) { return GAMES.filter(function (g) { return isTodayGame(g, town); }); }

  function short(sid) { return SCH[sid] ? SCH[sid].short : sid; }
  var NOT_TEAM = /invit|invite|tournament|tourney|classic|showcase|relays|\bmeet\b|\bbowl\b|\btba\b|\btbd\b|conference|sectional|regional|festival|competition/i;
  function h2h(g) { if (g.kind === 'game' || g.also) return true; var team = !!g.opp && !NOT_TEAM.test(g.opp); if (g.kind === 'tournament') return team; return g.kind === 'meet' && team && !NOT_TEAM.test(g.ttl || ''); }
  function teams(g) { // [home, away] exactly as sports_hub.team_names()
    var meN = short(g.sid), opp = g.also ? short(g.also.sid) : (g.opp || 'Opponent');
    if (!h2h(g)) return [meN, g.ttl || g.opp || 'Field'];
    return g.place === 'A' ? [opp, meN] : [meN, opp];
  }
  function matchup(g) {
    var meN = short(g.sid);
    if (h2h(g)) { var t = teams(g), nm = g.also ? short(g.also.sid) : (g.opp || 'TBA'); return (g.place ? esc(t[1]) + ' <span class="sp-at">at</span> ' + esc(t[0]) : esc(meN) + ' <span class="sp-at">vs</span> ' + esc(nm)) + (g.kind !== 'game' && g.ttl ? ' <span class="sp-at">· ' + esc(g.ttl) + '</span>' : ''); }
    var also = g.also ? ' &amp; ' + esc(short(g.also.sid)) : '';
    return esc(meN) + also + ' <span class="sp-at">·</span> ' + esc(g.ttl || (g.opp ? 'at ' + g.opp : 'Meet'));
  }
  function official(g) { // {h, a, txt}
    var r = g.res; if (!r) return null;
    if (r.txt) return { txt: r.txt, src: r.src };
    if (r.us == null) return { txt: r.o === 'W' ? 'Won' : r.o === 'L' ? 'Lost' : 'Tied', src: r.src };
    var homeIsMe = !h2h(g) || g.place !== 'A';
    return { h: homeIsMe ? r.us : r.them, a: homeIsMe ? r.them : r.us, o: r.o, src: r.src, u: r.u };
  }
  function srcName(s) { return { school: 'school', Bound: 'Bound', MaxPreps: 'MaxPreps', ihsa: 'IHSA', Hudl: 'Hudl' }[s] || s; }
  function latestFan(id) { var l = REPORTS[id]; return l && l.length ? l[0] : null; }

  function matches(g) {
    var s = state;
    if (s.town && g.ts.indexOf(s.town) < 0) return false;
    if (s.school && g.ss.indexOf(s.school) < 0) return false;
    if (s.sport && g.sp !== s.sport) return false;
    if (s.level && g.cl !== s.level) return false;
    if (s.kind && g.kind !== s.kind && !(s.kind === 'tournament' && g.kind === 'postseason')) return false;
    var t = today();
    if (s.when === 'today' && !isTodayGame(g, s.town || '')) return false;
    if (s.when === 'week' && (g.d < t || g.d > addDays(t, 6))) return false;
    if (s.when === 'weekend') { var w = dow(t), fri = addDays(t, (5 - w + 7) % 7), sun = addDays(fri, 2); if (w === 6) { fri = addDays(t, -1); sun = addDays(t, 1); } if (w === 0) { fri = addDays(t, -2); sun = t; } if (g.d < fri || g.d > sun) return false; }
    if (s.when === 'range') { if (s.from && g.d < s.from) return false; if (s.to && g.d > s.to) return false; }
    if (s.q) { var hay = (g.sp + ' ' + g.lv + ' ' + g.opp + ' ' + (g.ttl || '') + ' ' + (g.loc || '') + ' ' + g.ss.map(short).join(' ')).toLowerCase(); if (hay.indexOf(s.q.toLowerCase()) < 0) return false; }
    return true;
  }

  function shareText(g) {
    var t = teams(g), o = official(g), f = latestFan(g.id), what = g.sp + ' (' + g.lv + ')', url = location.origin + location.pathname + '#g-' + g.id;
    var line;
    if (o && o.h != null) line = 'Final: ' + t[0] + ' ' + o.h + ', ' + t[1] + ' ' + o.a + ' · ' + what + ' · ' + dLabel(g.d);
    else if (f) line = (f.period === 'Final' ? 'Final (fan reported): ' : 'Live (fan reported, ' + f.period + '): ') + t[0] + ' ' + f.h + ', ' + t[1] + ' ' + f.a + ' · ' + what;
    else line = (g.d === today() ? 'Game day: ' : 'Coming up: ') + matchup(g).replace(/<[^>]+>/g, '').replace(/&amp;/g, '&') + ' · ' + what + ' · ' + dLabel(g.d) + ', ' + tLabel(g.tm) + (g.loc ? ' at ' + g.loc : '');
    return line + ' · Follow along on Fox Valley Daily Digest: ' + url;
  }

  function row(g) {
    var t = today(), o = official(g), f = latestFan(g.id), tags = [];
    var towns = g.ss.map(function (x) { return '<span class="sp-town sp-town--' + SCH[x].town + '">' + esc(short(x)) + '</span>'; }).join('');
    if (g.kind === 'tournament') tags.push('Tournament / Invite');
    if (g.kind === 'postseason') tags.push('IHSA Postseason');
    if (g.kind === 'meet') tags.push('Meet');
    if (g.conf) tags.push('DuKane opponent');
    if (g.place === 'H' && !g.also) tags.push('Home');
    if (g.place === 'A' && !g.also) tags.push('Away');
    if (g.canc && !g.flag) tags.push('Canceled');
    var res = '';
    if (o) res = '<p class="sp-res sp-res--official">' + (o.h != null ? '<strong>Final' + (o.o ? ' · ' + esc(short(g.sid)) + ' ' + ({ W: 'won', L: 'lost', T: 'tied' }[o.o] || '') : '') + ':</strong> ' + esc(teams(g)[0]) + ' ' + o.h + ', ' + esc(teams(g)[1]) + ' ' + o.a : '<strong>Result:</strong> ' + esc(o.txt)) + ' <span class="sp-src">Official (' + esc(srcName(o.src)) + ')</span></p>';
    if (f && !(o && o.h != null)) res += '<p class="sp-res sp-res--fan"><span class="sp-fan">Fan reported</span> <strong>' + esc(f.period) + ':</strong> ' + esc(f.hn || teams(g)[0]) + ' ' + f.h + ', ' + esc(f.an || teams(g)[1]) + ' ' + f.a + ' <span class="sp-src">' + esc(clock(f.at)) + (f.corrected ? ' · corrected' : '') + '</span></p>';
    var hist = REPORTS[g.id] || [];
    var histH = hist.length ? '<details class="sp-hist"><summary>' + hist.length + ' fan update' + (hist.length > 1 ? 's' : '') + (o && o.h != null ? ' during the game' : '') + '</summary><ul>' + hist.map(function (r) {
      return '<li><span class="sp-src">' + esc(clock(r.at)) + '</span> ' + esc(r.period) + ': ' + r.h + '–' + r.a + (r.note ? ' · ' + esc(r.note) : '') + ' <span class="sp-src">' + esc(r.name || 'a fan') + '</span></li>';
    }).join('') + '</ul></details>' : '';
    var flagH = g.flag ? '<p class="sp-flag sp-flag--' + esc(g.flag.k) + '">' + flagChip(g) + (g.flag.txt && g.flag.txt !== FLAGW[g.flag.k] ? ' <span>' + esc(g.flag.txt.replace(/^(Moved|Postponed|Canceled):?\s*/, '')) + '</span>' : '') + '</p>' : '';
    var canReport = !g.canc && !(g.flag && g.flag.k !== 'moved') && g.d <= t && g.d >= addDays(t, -3) && g.kind !== 'postseason';
    return '<article class="sp-game' + (g.canc ? ' is-canc' : '') + (g.flag ? ' is-flag is-flag--' + esc(g.flag.k) : '') + (f && !o && !g.flag ? ' is-live' : '') + '" id="g-' + g.id + '">' +
      '<div class="sp-when"><span class="sp-day">' + esc(dLabel(g.d)) + '</span><span class="sp-time">' + esc(tLabel(g.tm)) + '</span></div>' +
      '<div class="sp-body"><p class="sp-meta">' + towns + '<span class="sp-sport">' + esc(g.sp) + '</span><span class="sp-lv">' + esc(g.lv) + '</span></p>' +
      '<h3 class="sp-match">' + matchup(g) + '</h3>' +
      flagH + (g.loc ? '<p class="sp-loc">' + esc(g.loc) + '</p>' : '') +
      (tags.length ? '<p class="sp-tags">' + tags.map(function (x) { return '<span>' + esc(x) + '</span>'; }).join('') + '</p>' : '') + res + histH +
      '<p class="sp-actions">' + (g.hw && g.d === t && !g.canc && !(g.flag && g.flag.k !== 'moved') ? '<a class="sp-watch" href="' + esc(g.hw) + '" target="_blank" rel="noopener">Watch Live on Hudl</a>' : '') +
      (g.hl ? '<a class="sp-hl" href="' + esc(g.hl) + '" target="_blank" rel="noopener">Highlights on Hudl</a>' : '') + (canReport ? '<button type="button" class="sp-linkbtn" data-sp-report="' + g.id + '">Report score</button>' : '') +
      '<button type="button" class="sp-linkbtn" data-sp-share="' + g.id + '">Share</button>' +
      '<a href="' + esc(g.url) + '" target="_blank" rel="noopener">Source</a>' + (g.also ? '<a href="' + esc(g.also.url) + '" target="_blank" rel="noopener">' + esc(short(g.also.sid)) + ' listing</a>' : '') + '</p></div></article>';
  }

  function renderList(name, list, more) {
    var box = $('[data-sp-list="' + name + '"]'); if (!box) return;
    var lim = shown[name] || 1e9, html = '', lastD = '';
    function addRows(items, withDates, cap) {
      items.slice(0, cap).forEach(function (g) {
        if (withDates && g.d !== lastD) { html += '<h3 class="sp-date">' + esc(dLabel(g.d)) + '</h3>'; lastD = g.d; }
        html += row(g);
      });
    }
    if (name === 'today' && !list.length) {
      var filtered = !!(state.town || state.school || state.sport || state.level || state.kind || state.when || state.q);
      html = '<p class="sp-empty">' + (filtered ? 'No games today match these filters.' : 'No games today.') + '</p>';
      if (more && more.length) {
        html += '<p class="sp-sub">Next upcoming games, soonest first:</p>';
        lastD = '';
        addRows(more, true, PAGE);
      }
    } else {
      addRows(list, name !== 'today', lim);
    }
    box.innerHTML = html || '<p class="sp-empty">Nothing matches these filters.</p>';
    var btn = $('[data-sp-more="' + name + '"]');
    if (btn) { btn.hidden = list.length <= lim; btn.textContent = 'Show More (' + (list.length - lim) + ' More)'; }
  }

  function render() {
    var t = today(), f = GAMES.filter(matches);
    // Today (Paul, pt1162u): live / in-progress first, then later-today games, then finished games at the bottom.
    // Deliberate exception to soonest-first, only inside the Today section.
    var todayL = f.filter(function (g) { return g.d === t && !g.canc; }).slice().sort(byTodayOrder);
    var up = f.filter(function (g) { return g.d > t; }).slice().sort(byWhen);
    var tour = f.filter(function (g) { return g.d >= t && (g.kind === 'tournament' || g.kind === 'postseason'); }).slice().sort(byWhen);
    var res = f.filter(function (g) { return (g.d < t || (g.d === t && g.res)) && (g.res || REPORTS[g.id]); }).slice().sort(byWhen).reverse();
    var th = $('#sp-today-h'); if (th) th.textContent = 'Today — ' + dLabel(t);
    renderList('today', todayL, up); renderList('upcoming', up); renderList('tournaments', tour); renderList('results', res);
    var c = $('[data-sp-count]'); if (c) c.textContent = todayL.length + ' today · ' + up.length + ' upcoming · ' + res.length + ' results';
  }

  function readState() {
    var p = new URLSearchParams(location.search);
    Object.keys(state).forEach(function (k) { state[k] = p.get(k) || ''; });
  }
  function writeState() {
    var p = new URLSearchParams(location.search);
    Object.keys(state).forEach(function (k) { if (state[k]) p.set(k, state[k]); else p.delete(k); });
    var qs = p.toString(); history.replaceState(null, '', location.pathname + (qs ? '?' + qs : '') + location.hash);
  }
  function syncControls() {
    $$('[data-sp-town]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-sp-town') === state.town ? 'true' : 'false'); });
    $$('[data-sp-sidetown]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-sp-sidetown') === state.town ? 'true' : 'false'); });
    ['school', 'sport', 'level', 'kind', 'when', 'from', 'to', 'q'].forEach(function (k) { var el = $('[data-sp-' + k + ']'); if (el) el.value = state[k]; });
    $$('[data-sp-range]').forEach(function (el) { el.hidden = state.when !== 'range'; });
    $$('[data-sp-school] option').forEach(function (o) { var tw = o.getAttribute('data-town'); o.hidden = !!(state.town && tw && tw !== state.town); });
  }
  function setState(k, v) { state[k] = v; if (k === 'school' && v && SCH[v]) state.town = ''; if (k === 'town' && state.school && SCH[state.school] && SCH[state.school].town !== v && v) state.school = ''; shown.upcoming = shown.tournaments = shown.results = PAGE; syncControls(); writeState(); render(); }

  function schoolsHtml() {
    var html = '';
    Object.keys(TOWN).forEach(function (tw) {
      html += '<div class="sp-town-block sp-town-block--' + tw + '"><h3 class="sp-town-h">' + esc(TOWN[tw]) + '</h3>';
      DATA.schools.filter(function (s) { return s.town === tw; }).forEach(function (s) {
        var n = GAMES.filter(function (g) { return g.ss.indexOf(s.id) >= 0 && g.d >= today(); }).length;
        var teamsH = (s.teams || []).map(function (t) {
          var link = (t.links || []).filter(function (l) { return l.ok !== false && !/\.pdf|forms\.gle|docs\.google|drive\.google/i.test(l.url); })[0];
          return '<li><button type="button" class="sp-team" data-sp-team="' + esc(s.id) + '|' + esc(t.sp) + '">' + esc(t.sp) + '</button><span class="sp-team-lv">' + esc(t.levels.join(', ')) + '</span>' +
            (link ? ' <a class="sp-team-site" href="' + esc(link.url) + '" target="_blank" rel="noopener">Team site</a>' : '') + '</li>';
        }).join('');
        var tier = s.tier === 'hs' ? 'High school' : s.tier === 'ms' ? 'Middle school' : 'Private school, grades 5–8';
        html += '<details class="sp-school"' + (s.tier === 'hs' ? ' open' : '') + '><summary><span class="sp-school-n">' + esc(s.name) + '</span><span class="sp-school-m">' + esc([s.mascot, tier, s.conf].filter(Boolean).join(' · ')) + '</span>' +
          '<span class="sp-school-c">' + (s.tier === 'private' ? 'No public schedule' : n + ' upcoming') + '</span></summary>' +
          '<p class="sp-school-links">' + (s.site ? '<a href="' + esc(s.site) + '" target="_blank" rel="noopener">Official athletics site</a>' : '') +
          (s.school_site ? '<a href="' + esc(s.school_site) + '" target="_blank" rel="noopener">School athletics page</a>' : '') +
          (s.social && s.social.instagramUrl ? '<a href="' + esc(s.social.instagramUrl) + '" target="_blank" rel="noopener">Instagram</a>' : '') +
          (s.tier !== 'private' ? '<button type="button" class="sp-linkbtn" data-sp-team="' + esc(s.id) + '|">All ' + esc(s.short) + ' games</button>' : '') + '</p>' +
          (s.sports_note ? '<p class="sp-sub">' + esc(s.sports_note) + ' Fans can report these games with “A game that isn’t listed.”</p>' : '') +
          (teamsH ? '<ul class="sp-teams">' + teamsH + '</ul>' : '') + '</details>';
      });
      html += '</div>';
    });
    return html;
  }

  function headsHtml() {
    var h = DATA.headlines || [];
    if (!h.length) return '<li class="sp-sub">No recent headlines naming our schools.</li>';
    return h.map(function (x) { return '<li><a href="' + esc(x.url) + '" target="_blank" rel="noopener">' + esc(x.title) + '</a> <span class="sp-src">' + esc(x.src) + (x.d ? ' · ' + esc(dLabel(x.d)) : '') + '</span></li>'; }).join('');
  }

  function sidebar() {
    var t = today(), ul = $('[data-sp-sidetowns]');
    if (ul) ul.innerHTML = Object.keys(TOWN).map(function (tw) {
      var n = todayGamesForTown(tw).length;
      var unit = n === 1 ? 'game or meet today' : 'games and meets today';
      var pressed = state.town === tw ? 'true' : 'false';
      return '<li><button type="button" class="sp-town-chip sp-town-chip--' + tw + '" data-sp-sidetown="' + tw + '" aria-pressed="' + pressed + '">'
        + '<span class="sp-town-chip__name">' + esc(TOWN[tw]) + '</span>'
        + '<span class="sp-town-chip__meta"><strong class="sp-town-chip__n">' + n + '</strong> ' + unit + '</span>'
        + '</button></li>';
    }).join('');
    var live = $('[data-sp-sidelive]'), empty = $('[data-sp-sidelive-empty]'), cut = Date.now() - 2 * 3600e3, seen = {}, items = [];
    ALLREP.forEach(function (r) { if (new Date(r.at).getTime() >= cut && !seen[r.game_id]) { seen[r.game_id] = 1; items.push(r); } });
    if (live) live.innerHTML = items.slice(0, 6).map(function (r) {
      return '<li><a href="#g-' + esc(r.game_id) + '">' + esc((r.hn || '') + ' ' + r.h + ', ' + (r.an || '') + ' ' + r.a) + '</a><span>' + esc(r.period) + ' · ' + esc(clock(r.at)) + '</span></li>';
    }).join('');
    if (empty) empty.hidden = items.length > 0;
  }

  function sidFromOpp(name) {
    var n = (name || '').toLowerCase().replace(/\./g, '').replace(/\s+/g, ' ').trim();
    if (!n) return '';
    var exact = '', fuzzy = '', fl = 0;
    Object.keys(SCH).forEach(function (id) {
      var s = SCH[id];
      [s.short, s.name].forEach(function (x) {
        var k = (x || '').toLowerCase().replace(/\./g, '').replace(/\s+/g, ' ').trim();
        if (!k) return;
        if (n === k) exact = id;
        else if (!exact && (n.indexOf(k) >= 0 || k.indexOf(n) >= 0) && k.length > fl) { fuzzy = id; fl = k.length; }
      });
    });
    return exact || fuzzy;
  }
  function matchKey(g) {
    var other = (g.also && g.also.sid) || sidFromOpp(g.opp) || ('opp:' + (g.opp || g.ttl || '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim());
    var pair = [g.sid, other].sort().join('|');
    return (g.d || '') + '::' + (g.sp || '') + '::' + pair;
  }
  function lvRank(lv) {
    var s = (lv || '').toLowerCase();
    if (s.indexOf('var') >= 0) return 10;
    if (/\bjv\b/.test(s) || s === 'jv') return 20;
    if (s.indexOf('soph') >= 0) return 30 + (/b/.test(s) ? 1 : 0);
    if (s.indexOf('fresh') >= 0) return 40 + (/b/.test(s) ? 1 : 0);
    if (s.indexOf('8') >= 0) return 50;
    if (s.indexOf('7') >= 0) return 51;
    if (s.indexOf('6') >= 0) return 52;
    return 80;
  }
  function lvAbbrev(lv) {
    var s = lv || '';
    if (/varsit/i.test(s)) return 'Varsity';
    if (/\bjv\b/i.test(s) || /^jv$/i.test(s)) return 'JV';
    if (/soph/i.test(s)) return /b/i.test(s) ? 'So B' : 'So';
    if (/fresh/i.test(s)) return /b/i.test(s) ? 'Fr B' : 'Fr';
    return s.replace(/grade/ig, '').replace(/\s+/g, ' ').trim() || s;
  }
  function isHs(g) { return SCH[g.sid] && SCH[g.sid].tier === 'hs'; }
  function groupGames(list) {
    var map = {}, order = [];
    list.forEach(function (g) {
      var k = matchKey(g);
      if (!map[k]) { map[k] = []; order.push(k); }
      var dup = map[k].some(function (x) { return x.id === g.id || (x.lv === g.lv && (x.tm || '') === (g.tm || '')); });
      if (!dup) map[k].push(g);
    });
    return order.map(function (k) { return map[k]; });
  }
  function homeVsLabel(games) {
    var g = games.filter(function (x) { return x.also; })[0] || games.filter(function (x) { return x.place === 'H'; })[0] || games[0];
    if (g.also || g.place === 'A' || g.place === 'H') {
      if (g.place === 'A') return short(g.sid) + ' at ' + (g.also ? short(g.also.sid) : (g.opp || 'Opponent'));
      return short(g.sid) + ' vs. ' + (g.also ? short(g.also.sid) : (g.opp || 'Opponent'));
    }
    return short(g.sid) + ' vs. ' + (g.opp || 'Opponent');
  }
  function levelTimes(games) {
    var byT = {};
    games.slice().sort(function (a, b) {
      var at = a.tm || '99:99', bt = b.tm || '99:99';
      if (at !== bt) return at < bt ? -1 : 1;
      return lvRank(a.lv) - lvRank(b.lv);
    }).forEach(function (g) {
      var k = g.tm || '';
      (byT[k] = byT[k] || []).push(lvAbbrev(g.lv));
    });
    return Object.keys(byT).sort(function (a, b) { return (a || '99:99') < (b || '99:99') ? -1 : 1; }).map(function (tm) {
      return byT[tm].join('/') + (tm ? ' ' + tLabel(tm) : '');
    }).join(', ');
  }
  function bestGame(games) {
    return games.slice().sort(function (a, b) { return lvRank(a.lv) - lvRank(b.lv) || ((a.tm || '99') < (b.tm || '99') ? -1 : 1); })[0];
  }
  function ticker() {
    var el = $('[data-sp-ticker]'); if (!el) return;
    var t = today(), yest = addDays(t, -1), cap = 6, kindOrder = { fan: 0, final: 1, next: 2 };

    function makeCand(kind, games, report) {
      var g0 = bestGame(games), towns = [];
      games.forEach(function (g) { (g.ts || []).forEach(function (tw) { if (tw && towns.indexOf(tw) < 0) towns.push(tw); }); });
      var html, href = '#g-' + g0.id, label = homeVsLabel(games), sp = g0.sp || '';
      if (kind === 'fan' && report) {
        html = '<li><span class="sp-fan">Fan</span> <a href="' + href + '">' + esc((report.hn || '') + ' ' + report.h + ', ' + (report.an || '') + ' ' + report.a) + '</a> <span class="sp-src">' + esc(sp + (g0.lv ? ' · ' + lvAbbrev(g0.lv) : '') + ' · ' + report.period + ' · ' + clock(report.at)) + '</span></li>';
      } else if (kind === 'final') {
        var bits = games.slice().sort(function (a, b) { return lvRank(a.lv) - lvRank(b.lv); }).map(function (g) {
          var o = official(g);
          if (!o) return '';
          if (o.h != null) return lvAbbrev(g.lv) + ' ' + o.h + '\u2013' + o.a;
          return lvAbbrev(g.lv) + (o.txt ? ' ' + o.txt : '');
        }).filter(Boolean);
        html = '<li><span class="sp-off">Final</span> <a href="' + href + '">' + esc(label) + '</a> <span class="sp-src">' + esc(sp + (bits.length ? ' · ' + bits.join(', ') : '')) + '</span></li>';
      } else {
        var when = (g0.d !== t ? dLabel(g0.d) + ' · ' : '') + levelTimes(games);
        var nowM = ctMinutes(), going = games.some(function (g) { return gameStarted(g, nowM) && !gameOver(g, nowM); });
        var fl = games.filter(function (g) { return g.flag; })[0];
        var chip = fl ? flagChip(fl) : '<span class="sp-off">' + (going ? 'Underway' : 'Next') + '</span>';
        html = '<li' + (going && !fl ? ' class="is-started"' : (fl ? ' class="is-flag"' : '')) + '>' + chip + ' <a href="' + href + '">' + esc(label) + '</a> <span class="sp-src">' + esc(sp + (when ? ' · ' + when : '')) + '</span></li>';
      }
      return { key: kind + ':' + matchKey(g0) + (report ? ':' + report.id : ''), kind: kind, games: games, towns: towns, hs: games.some(isHs), varsity: games.some(function (g) { return lvRank(g.lv) === 10; }), d: g0.d, tm: g0.tm || '99:99', html: html };
    }

    var cands = [];
    var seenFan = {};
    ALLREP.forEach(function (r) {
      if (seenFan[r.game_id]) return;
      var g = BYID[r.game_id]; if (!g) return;
      seenFan[r.game_id] = 1;
      if (g.d !== t && g.d !== yest) return;
      if (g.d !== t && new Date(r.at).getTime() < Date.now() - 2 * 3600e3) return;
      cands.push(makeCand('fan', [g], r));
    });
    var finals = GAMES.filter(function (g) {
      if (g.canc || (g.d !== t && g.d !== yest)) return false;
      var o = official(g); return !!(o && (o.h != null || o.txt));
    });
    groupGames(finals).forEach(function (grp) { cands.push(makeCand('final', grp)); });
    var todayUp = GAMES.filter(function (g) {
      if ((g.canc && !g.flag) || g.d !== t) return false;
      var o = official(g); return !(o && o.h != null);
    });
    groupGames(todayUp).forEach(function (grp) { cands.push(makeCand('next', grp)); });
    Object.keys(TOWN).forEach(function (tw) {
      var covered = todayUp.some(function (g) { return (g.ts || []).indexOf(tw) >= 0; }) ||
        cands.some(function (c) { return c.kind !== 'next' && c.towns.indexOf(tw) >= 0 && c.d === t; });
      if (covered) return;
      var nxt = GAMES.filter(function (g) { return !g.canc && g.d >= t && (g.ts || []).indexOf(tw) >= 0; }).slice().sort(byWhen);
      if (!nxt.length) return;
      var day = nxt[0].d;
      var groups = groupGames(nxt.filter(function (g) { return g.d === day; }));
      groups.sort(function (a, b) { return (isHs(bestGame(b)) ? 1 : 0) - (isHs(bestGame(a)) ? 1 : 0) || lvRank(bestGame(a).lv) - lvRank(bestGame(b).lv); });
      cands.push(makeCand('next', groups[0]));
    });

    cands.sort(function (a, b) {
      if (kindOrder[a.kind] !== kindOrder[b.kind]) return kindOrder[a.kind] - kindOrder[b.kind];
      if (a.hs !== b.hs) return a.hs ? -1 : 1;
      if (a.varsity !== b.varsity) return a.varsity ? -1 : 1;
      if (a.d !== b.d) return a.d < b.d ? -1 : 1;
      if (a.tm !== b.tm) return a.tm < b.tm ? -1 : 1;
      return 0;
    });

    var picked = [], used = {};
    function add(c) { if (!c || used[c.key] || picked.length >= cap) return false; used[c.key] = 1; picked.push(c); return true; }
    cands.forEach(add);
    Object.keys(TOWN).forEach(function (tw) {
      if (picked.some(function (c) { return c.towns.indexOf(tw) >= 0; })) return;
      var cand = cands.filter(function (c) { return !used[c.key] && c.towns.indexOf(tw) >= 0; }).sort(function (a, b) {
        if (a.hs !== b.hs) return a.hs ? -1 : 1;
        if (a.varsity !== b.varsity) return a.varsity ? -1 : 1;
        return (a.d + a.tm) < (b.d + b.tm) ? -1 : 1;
      })[0];
      if (!cand) return;
      if (add(cand)) return;
      var evictAt = -1;
      for (var i = picked.length - 1; i >= 0; i--) {
        var p = picked[i];
        var sole = p.towns.filter(function (tw2) { return !picked.some(function (c, j) { return j !== i && c.towns.indexOf(tw2) >= 0; }); });
        if (!sole.length) { evictAt = i; break; }
      }
      if (evictAt < 0) {
        for (var j = picked.length - 1; j >= 0; j--) {
          if (!picked[j].hs && picked[j].kind === 'next') { evictAt = j; break; }
        }
      }
      if (evictAt >= 0) { used[picked[evictAt].key] = 0; picked.splice(evictAt, 1); add(cand); }
    });

    el.innerHTML = picked.map(function (c) { return c.html; }).join('') || '<li>No live updates yet today.</li>';
    tickerBadge(picked, t);
  }
  // Red LIVE only when a fan score is in the box, or a listed game today has reached its Central start time
  // and isn't over yet. Otherwise a neutral gold label: TODAY when today's games are listed, else UP NEXT.
  function tickerBadge(picked, t) {
    var b = $('.sp-ticker__label'); if (!b) return;
    var nowM = ctMinutes(), live = false, anyToday = false;
    picked.forEach(function (c) {
      if (c.kind === 'fan') {
        if (c.games.some(function (g) { var f = latestFan(g.id); return f && f.period !== 'Final' && !g.flag; })) live = true;
        return;
      }
      c.games.forEach(function (g) {
        if (g.d !== t) return;
        anyToday = true;
        if (c.kind === 'next' && gameStarted(g, nowM) && !gameOver(g, nowM)) live = true;
      });
    });
    var txt = live ? 'Live' : (anyToday ? 'Today' : 'Up Next');
    b.textContent = txt;
    b.classList.toggle('is-live', live);
    b.classList.toggle('is-neutral', !live);
    var box = b.closest('.sp-ticker'); if (box) box.setAttribute('aria-label', live ? 'Live updates' : (anyToday ? 'Today\u2019s games' : 'Coming up'));
  }

  // ---------------------------------------------------------------- fan feed
  function ingest(list, liveIds) {
    list.forEach(function (r) { if (!ALLREP.some(function (x) { return x.id === r.id; })) ALLREP.push(r); if (r.id > LASTID) LASTID = r.id; });
    if (liveIds) { var keep = {}; liveIds.forEach(function (i) { keep[i] = 1; }); ALLREP = ALLREP.filter(function (r) { return keep[r.id]; }); }
    ALLREP.sort(function (a, b) { return b.id - a.id; });
    REPORTS = {}; ALLREP.forEach(function (r) { (REPORTS[r.game_id] = REPORTS[r.game_id] || []).push(r); });
  }
  var busy = false;
  function poll(full) {
    if (!API || busy || document.hidden) return;
    busy = true;
    fetch(API + '?feed=1' + (PK ? '&pk=' + encodeURIComponent(PK) : '') + '&t=' + Date.now(), { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (d && d.ok) { ingest(d.reports || [], d.live_ids || []); render(); ticker(); sidebar(); } })
      .catch(function () { })
      .then(function () { busy = false; });
  }

  // ---------------------------------------------------------------- form
  function fillGameSelect() {
    var sel = $('[data-sp-fgame]'), ss = $('[data-sp-fschool]'); if (!sel) return;
    var t = today(), sid = ss ? ss.value : '';
    var list = GAMES.filter(function (g) { return !g.canc && g.kind !== 'postseason' && g.d <= t && g.d >= addDays(t, -2) && (!sid || g.ss.indexOf(sid) >= 0); }).reverse();
    var cur = sel.value;
    sel.innerHTML = '<option value="">Choose the game…</option>' + list.map(function (g) {
      return '<option value="' + g.id + '">' + esc((g.d === t ? 'Today ' : dLabel(g.d) + ' ') + tLabel(g.tm) + ' · ' + g.sp + ' (' + g.lv + ') · ' + matchup(g).replace(/<[^>]+>/g, '').replace(/&amp;/g, '&')) + '</option>';
    }).join('') + '<option value="other">A game that isn’t listed…</option>';
    if (cur && sel.querySelector('option[value="' + cur + '"]')) sel.value = cur;
    labels();
  }
  function labels() {
    var sel = $('[data-sp-fgame]'), g = sel && BYID[sel.value], o = $('[data-sp-other]');
    if (o) o.hidden = !(sel && sel.value === 'other');
    var tm = g ? teams(g) : ['Home', 'Away'];
    if (g && !g.place && h2h(g)) tm = [short(g.sid), g.also ? short(g.also.sid) : (g.opp || 'Opponent')];
    $('[data-sp-hl]').textContent = (g ? tm[0] : 'Home') + ' score';
    $('[data-sp-al]').textContent = (g ? tm[1] : 'Away') + ' score';
  }
  function bindForm() {
    var form = $('[data-sp-form]'); if (!form) return;
    PK = (form.querySelector('[name="pk"]') || {}).value || '';
    var started = $('[data-sp-started]'); if (started) started.value = String(Date.now());
    var ss = $('[data-sp-fschool]');
    if (ss) { ss.innerHTML = '<option value="">Any school</option>' + DATA.schools.filter(function (s) { return s.tier !== 'private'; }).map(function (s) { return '<option value="' + s.id + '">' + esc(s.short) + '</option>'; }).join(''); ss.addEventListener('change', fillGameSelect); }
    $('[data-sp-fgame]').addEventListener('change', labels);
    fillGameSelect();
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var msg = $('[data-sp-msg]'), btn = form.querySelector('button[type="submit"]');
      if (!form.game_id.value) { msg.textContent = 'Please pick the game.'; return; }
      if (!/^\d{1,3}$/.test(form.home_score.value) || !/^\d{1,3}$/.test(form.away_score.value)) { msg.textContent = 'Please enter both scores as numbers.'; return; }
      if (!form.period.value) { msg.textContent = 'Please choose the game status.'; return; }
      if (!form.agree.checked) { msg.textContent = 'Please check the box to confirm.'; return; }
      btn.disabled = true; msg.textContent = 'Posting…';
      fetch(API, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then(function (r) { return r.json().catch(function () { return { ok: false, message: 'Something went wrong. Please try again.' }; }); })
        .then(function (d) {
          msg.textContent = d.message || d.error || (d.ok ? 'Thanks!' : 'Please try again.');
          if (d.ok) { if (d.report) { ingest([d.report]); render(); ticker(); sidebar(); } form.home_score.value = ''; form.away_score.value = ''; form.note.value = ''; started.value = String(Date.now() - 3000); }
        })
        .catch(function () { msg.textContent = 'Could not reach the site. Please try again.'; })
        .then(function () { btn.disabled = false; });
    });
  }

  function copy(text, btn) {
    function done() { var o = btn.textContent; btn.textContent = 'Copied!'; setTimeout(function () { btn.textContent = o; }, 1600); }
    if (navigator.share && /Mobi|Android|iPhone|iPad/i.test(navigator.userAgent)) { navigator.share({ text: text }).catch(function () { }); return; }
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done, function () { prompt('Copy this:', text); }); return; }
    prompt('Copy this:', text);
  }

  function bind() {
    page.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      if (b.hasAttribute('data-sp-town')) return setState('town', b.getAttribute('data-sp-town'));
      if (b.hasAttribute('data-sp-more')) { var n = b.getAttribute('data-sp-more'); shown[n] += PAGE; render(); return; }
      if (b.hasAttribute('data-sp-reset')) { Object.keys(state).forEach(function (k) { state[k] = ''; }); syncControls(); writeState(); render(); return; }
      if (b.hasAttribute('data-sp-copylink')) return copy(location.href, b);
      if (b.hasAttribute('data-sp-share')) { var g = BYID[b.getAttribute('data-sp-share')]; if (g) copy(shareText(g), b); return; }
      if (b.hasAttribute('data-sp-team')) {
        var p = b.getAttribute('data-sp-team').split('|'); state.town = ''; state.school = p[0]; state.sport = p[1] || ''; state.level = state.kind = state.when = state.q = '';
        syncControls(); writeState(); render(); var u = $('#today'); if (u) u.scrollIntoView(); return;
      }
      if (b.hasAttribute('data-sp-report')) {
        var id = b.getAttribute('data-sp-report'), gg = BYID[id], ss = $('[data-sp-fschool]');
        if (ss) ss.value = gg ? gg.sid : ''; fillGameSelect(); $('[data-sp-fgame]').value = id; labels();
        $('#report-score').scrollIntoView(); var h = $('#sp-f-h'); if (h) h.focus({ preventScroll: true }); return;
      }
    });
    document.addEventListener('click', function (e) {
      var b = e.target.closest('[data-sp-sidetown]'); if (!b) return;
      Object.keys(state).forEach(function (k) { state[k] = ''; });
      state.town = b.getAttribute('data-sp-sidetown');
      state.when = 'today';
      syncControls(); writeState(); render();
      var u = $('#today'); if (u) u.scrollIntoView();
    });
    document.addEventListener('click', function (e) {
      var a = e.target.closest('a[href="#today"]'); if (!a || !page.contains(a)) return;
      if (state.when || state.from || state.to) { state.when = state.from = state.to = ''; syncControls(); writeState(); render(); }
      e.preventDefault();
      var u = $('#today'); if (u) { if (history.replaceState) history.replaceState(null, '', location.pathname + location.search + '#today'); u.scrollIntoView(); }
    });
    ['school', 'sport', 'level', 'kind', 'when', 'from', 'to'].forEach(function (k) { var el = $('[data-sp-' + k + ']'); if (el) el.addEventListener('change', function () { setState(k, el.value); }); });
    var q = $('[data-sp-q]'), tmr; if (q) q.addEventListener('input', function () { clearTimeout(tmr); tmr = setTimeout(function () { setState('q', q.value.trim()); }, 220); });
  }

  // ---------------------------------------------------------------- Follow a Team (webcal / Google / .ics)
  function followInit() {
    var box = $('[data-sp-follow]'); if (!box || !DATA.cals) return;
    var base = box.getAttribute('data-sp-cal-base') || '', out = $('[data-sp-follow-out]');
    var selT = $('[data-sp-f-town]'), selS = $('[data-sp-f-school]'), selP = $('[data-sp-f-sport]'), selL = $('[data-sp-f-level]');
    var CAL = DATA.cals.map(function (c) { return { k: c[0], s: c[1], sp: c[2], lv: c[3], n: c[4], up: c[5] }; });
    function opts(sel, list, ph) { sel.innerHTML = '<option value="">' + esc(ph) + '</option>' + list.map(function (x) { return '<option value="' + esc(x[0]) + '">' + esc(x[1]) + '</option>'; }).join(''); sel.disabled = !list.length; }
    function schools() {
      var tw = selT.value, have = {};
      CAL.forEach(function (c) { have[c.s] = 1; });
      opts(selS, DATA.schools.filter(function (s) { return have[s.id] && (!tw || s.town === tw); }).map(function (s) { return [s.id, s.short + (s.tier === 'ms' ? ' (middle school)' : '')]; }), 'Choose a school');
      sports();
    }
    function sports() {
      var sid = selS.value, seen = {}, l = [];
      CAL.forEach(function (c) { if (c.s === sid && !seen[c.sp]) { seen[c.sp] = 1; l.push([c.sp, c.sp]); } });
      l.sort(function (a, b) { return a[0] < b[0] ? -1 : 1; });
      opts(selP, l, sid ? 'Choose a sport' : 'Choose a school first'); levels();
    }
    function levels() {
      var l = CAL.filter(function (c) { return c.s === selS.value && c.sp === selP.value; }).sort(function (a, b) { return lvRank(a.lv) - lvRank(b.lv); });
      opts(selL, l.map(function (c) { return [c.k, c.lv]; }), selP.value ? 'Choose a level' : 'Choose a sport first');
      if (l.length === 1) selL.value = l[0].k;
      show();
    }
    function show() {
      var c = CAL.filter(function (x) { return x.k === selL.value; })[0];
      if (!c) { out.innerHTML = '<p class="sp-sub">Choose a school, sport and level to get its calendar.</p>'; return; }
      var https = (base + c.k + '.ics').replace(/^http:\/\//, 'https://');
      if (https.slice(0, 2) === '//') https = 'https:' + https;
      var webcal = https.replace(/^https:/, 'webcal:');
      var name = short(c.s) + ' ' + c.sp + ' (' + c.lv + ')';
      var gcal = 'https://calendar.google.com/calendar/render?cid=' + encodeURIComponent(https);
      var outlook = 'https://outlook.live.com/calendar/0/addfromweb?url=' + encodeURIComponent(https) + '&name=' + encodeURIComponent(name);
      out.innerHTML = '<p class="sp-follow-name"><strong>' + esc(name) + '</strong> <span class="sp-src">' + c.n + ' games and meets this school year, ' + c.up + ' still to come</span></p>' +
        '<p class="sp-follow-btns">' +
        '<a class="btn btn--gold" href="' + esc(webcal) + '">Subscribe (Apple or Outlook)</a>' +
        '<a class="btn btn--gold" href="' + esc(gcal) + '" target="_blank" rel="noopener">Add to Google Calendar</a>' +
        '<a class="btn btn--gold" href="' + esc(outlook) + '" target="_blank" rel="noopener">Add to Outlook.com</a>' +
        '<a class="btn btn--gold" href="' + esc(https) + '?dl=1" download="' + esc(c.k) + '.ics">Download .ics</a>' +
        '<button type="button" class="btn btn--gold" data-sp-copycal="' + esc(https) + '">Copy Link</button></p>' +
        '<p class="sp-follow-hint">If Subscribe doesn’t open an app (common in Chrome on Windows), copy the link and paste it into Outlook, Apple Calendar, or Google Calendar under “From URL.” A downloaded file is a one-time copy; a subscription stays up to date.</p>';
    }
    selT.addEventListener('change', schools); selS.addEventListener('change', sports); selP.addEventListener('change', levels); selL.addEventListener('change', show);
    out.addEventListener('click', function (e) {
      var b = e.target.closest && e.target.closest('[data-sp-copycal]'); if (!b) return;
      var u = b.getAttribute('data-sp-copycal');
      if (navigator.clipboard) navigator.clipboard.writeText(u).then(function () { b.textContent = 'Link copied'; }, function () { b.textContent = u; }); else b.textContent = u;
    });
    schools();
  }
  function standingsInit() {
    $$('[data-sp-stand-btn]').forEach(function (b) {
      b.addEventListener('click', function () {
        var id = b.getAttribute('data-sp-stand-btn');
        $$('[data-sp-stand-btn]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
        $$('[data-sp-stand]').forEach(function (p) { p.hidden = p.getAttribute('data-sp-stand') !== id; });
      });
    });
  }

  // Game anchors (#g-<id>): Weekly Recap "details" links and shared game links. A game can sit past the first
  // page of its list (Show More) or be hidden by the current filters, so it may not be in the page yet. Reveal it
  // (show every row of each list, then clear filters if still hidden) before scrolling to it. (link check Dec 19, 2026)
  function revealGame(hash) {
    var el = null;
    try { el = $(hash); } catch (e) { return; }
    if (!el) {
      var grew = false;
      ['upcoming', 'tournaments', 'results'].forEach(function (n) { if (shown[n] < 1e9) { shown[n] = 1e9; grew = true; } });
      if (grew) render();
      try { el = $(hash); } catch (e) { el = null; }
    }
    if (!el && BYID[hash.slice(3)]) {
      Object.keys(state).forEach(function (k) { state[k] = ''; });
      syncControls(); writeState(); render();
      try { el = $(hash); } catch (e) { el = null; }
    }
    if (el) el.scrollIntoView();
  }
  window.addEventListener('hashchange', function () {
    if (GAMES.length && location.hash && location.hash.indexOf('#g-') === 0) revealGame(location.hash);
  });

  function init() {
    page = $('[data-sp-page]'); if (!page || !DATA_URL) return;
    fetch(DATA_URL, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      DATA = d; d.schools.forEach(function (s) { SCH[s.id] = s; });
      GAMES = d.games.map(function (g) {
        g.ss = [g.sid].concat(g.also ? [g.also.sid] : []); g.ts = g.ss.map(function (x) { return SCH[x] ? SCH[x].town : ''; }).filter(function (v, i, a) { return a.indexOf(v) === i; });
        g.t = g.ts[0]; g.cl = g.cl || g.lv; g.kind = g.kind || 'game'; g.src = g.src || 'snap'; g.opp = g.opp || '';
        if (g.url && g.url.charAt(0) === '/') g.url = 'https://schools.snap.app' + g.url;
        if (g.also && g.also.url && g.also.url.charAt(0) === '/') g.also.url = 'https://schools.snap.app' + g.also.url;
        BYID[g.id] = g; return g; });
      readState(); syncControls();
      $('[data-sp-schools]').innerHTML = schoolsHtml(); $('[data-sp-heads]').innerHTML = headsHtml();
      bind(); bindForm(); render(); ticker(); sidebar(); followInit(); standingsInit();
      if (location.hash === '#today') { var tod = $('#today'); if (tod) tod.scrollIntoView(); }
      else if (location.hash && location.hash.indexOf('#g-') === 0) { revealGame(location.hash); }
      poll(true); setInterval(poll, 30000);
      setInterval(function () { if (!document.hidden) ticker(); }, 60000);
      setInterval(function () { if (!document.hidden && GAMES.length) render(); }, 120000); // re-sort Today as games start and finish
      try { window.__spRetick = ticker; } catch (e) {}
      document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });
    }).catch(function () { var c = $('[data-sp-count]'); if (c) c.textContent = 'The schedule could not load. Please refresh the page.'; });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
