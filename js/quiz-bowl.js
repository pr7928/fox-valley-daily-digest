/* Fox Valley Quiz Bowl (/quiz-bowl/). All scoring happens in /api/quiz-bowl.php; this file only shows
   questions, sends answers, and draws the leaderboard. Nothing here knows an answer. ES5 on purpose
   so older iPhones and tablets work. Names and numbers from the server go in with textContent. */
(function () {
  'use strict';
  var cfgEl = document.getElementById('qb-config');
  if (!cfgEl) return;
  var cfg;
  try { cfg = JSON.parse(cfgEl.textContent); } catch (e) { return; }
  var API = cfg.api;
  var TEAMS = cfg.teams;
  function $(id) { return document.getElementById(id); }
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined && text !== null) n.textContent = text;
    return n;
  }
  function clear(n) { while (n.firstChild) n.removeChild(n.firstChild); }
  function show(n, on) { if (n) n.hidden = !on; }
  function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }

  function request(url, opts) {
    return fetch(url, opts).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'Bad response.' }; }).then(function (j) {
        j.__status = r.status;
        return j;
      });
    });
  }
  function getJSON(qs) { return request(API + qs, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } }); }

  var state = { board: null, quiz: null, scope: 'week', myTeam: '', answers: [], qi: 0, busy: false };

  /* ------------------------------------------------------------------ leaderboard */
  function fmtAvg(m) { return m && m.avg !== null && m.avg !== undefined ? String(m.avg.toFixed ? m.avg.toFixed(1) : m.avg) : '\u2014'; }
  function fmtTime(s) { var m = Math.floor(s / 60), r = s % 60; return m + ':' + (r < 10 ? '0' : '') + r; }

  function renderHero(b) {
    var name = $('qb-week-name'), closes = $('qb-week-closes');
    var cta = document.querySelector('.qb-hero__actions .btn--gold');
    if (cta) {
      cta.textContent = b.current ? 'Play This Week\u2019s Quiz' : 'See the Answers';
      cta.setAttribute('href', b.current ? '#play' : '#answers');
    }
    if (b.current) {
      name.textContent = 'Week ' + b.current.n + ' \u00b7 ' + b.current.label;
      closes.textContent = 'Closes ' + b.current.closesLabel;
      $('qb-kicker').textContent = 'Week ' + b.current.n + (b.current.title ? ' \u00b7 ' + b.current.title : '') + ' \u00b7 Three Schools';
    } else {
      name.textContent = 'Between Quizzes';
      closes.textContent = b.nextOpens ? 'Next quiz opens ' + b.nextOpens + '.' : 'A new quiz is on the way.';
    }
  }

  function renderTeams(b) {
    var scopeKey = state.scope === 'week' ? 'week' : 'season';
    var box = $('qb-teams');
    clear(box);
    var per = b.perQuiz || 10;
    var sorted = b.teams.slice();
    var order = { batavia: 0, geneva: 1, stcharles: 2 };
    sorted.sort(function (x, y) { return order[x.key] - order[y.key]; });
    sorted.forEach(function (t) {
      var m = t[scopeKey];
      var card = el('article', 'qb-team qb-team--' + t.key);
      if (m.rank === 1 && m.plays > 0) card.className += ' is-lead';
      if (state.myTeam === t.key) card.className += ' is-mine';
      var top = el('div', 'qb-team__top');
      top.appendChild(el('h3', 'qb-team__name', t.name));
      var rank = el('span', 'qb-team__rank' + (m.rank ? '' : ' is-none'), m.rank ? '#' + m.rank : '\u2014');
      rank.setAttribute('aria-label', m.rank ? 'Rank ' + m.rank : 'Not ranked yet');
      top.appendChild(rank);
      card.appendChild(top);
      if (m.rank === 1 && m.plays > 0) {
        card.appendChild(el('span', 'qb-team__tag', state.scope === 'week' && b.current ? 'In the Lead' : 'Top School'));
      }
      var avg = el('p', 'qb-team__avg');
      avg.appendChild(el('span', 'qb-team__avg-num', fmtAvg(m)));
      avg.appendChild(el('span', 'qb-team__avg-of', 'avg. score out of ' + per));
      card.appendChild(avg);
      var bar = el('div', 'qb-team__bar');
      bar.setAttribute('aria-hidden', 'true');
      var fill = el('span');
      fill.style.width = (m.avg ? Math.max(2, Math.min(100, Math.round(m.avg / per * 100))) : 0) + '%';
      bar.appendChild(fill);
      card.appendChild(bar);
      if (m.plays > 0) {
        var dl = el('dl', 'qb-team__stats');
        [['Players', m.players], ['Total Points', m.total], ['Best Score', m.best]].forEach(function (p) {
          var d = el('div');
          d.appendChild(el('dt', null, p[0]));
          d.appendChild(el('dd', null, String(p[1])));
          dl.appendChild(d);
        });
        card.appendChild(dl);
        if (t.key === 'stcharles' && t.sub) {
          var e = t.sub['stc-east'], n = t.sub['stc-north'];
          var key = scopeKey;
          card.appendChild(el('p', 'qb-team__sub', 'East: ' + plural(e[key], 'player', 'players') + ' \u00b7 North: ' + plural(n[key], 'player', 'players')));
        }
      } else {
        card.appendChild(el('p', 'qb-team__empty', 'No scores yet.'));
      }
      box.appendChild(card);
    });
  }

  function renderWeeks(b) {
    var body = $('qb-weeks-body');
    clear(body);
    var has = b.weeks && b.weeks.length && b.totals.plays > 0;
    show($('qb-weeks-empty'), !has);
    show($('qb-weeks-wrap'), has);
    if (!has) return;
    b.weeks.forEach(function (w) {
      var tr = el('tr');
      var th = el('th', null, 'Week ' + w.n);
      th.setAttribute('scope', 'row');
      th.appendChild(el('small', null, w.label));
      tr.appendChild(th);
      ['batavia', 'geneva', 'stcharles'].forEach(function (k) {
        var m = w.teams[k];
        var win = (w.winner === k) || (w.leader === k);
        var td = el('td', 'qb-cell qb-team--' + k + (win ? ' is-win' : ''));
        td.setAttribute('data-label', TEAMS[k]);
        td.appendChild(document.createTextNode(m.plays > 0 ? fmtAvg(m) : '\u2014'));
        td.appendChild(el('small', null, m.plays > 0 ? plural(m.players, 'player', 'players') : 'no players'));
        tr.appendChild(td);
      });
      var res = el('td');
      res.setAttribute('data-label', 'Result');
      var w2 = w.winner || w.leader;
      var tag;
      if (!w2) { tag = el('span', 'qb-result-tag is-tie', 'No Scores'); }
      else if (w2 === 'tie') { tag = el('span', 'qb-result-tag is-tie', 'Tie'); }
      else if (w.status === 'open') { tag = el('span', 'qb-result-tag is-live', 'Live: ' + TEAMS[w2] + ' Leads'); }
      else { tag = el('span', 'qb-result-tag qb-team--' + w2, TEAMS[w2] + ' Won'); }
      res.appendChild(tag);
      tr.appendChild(res);
      body.appendChild(tr);
    });
  }

  function renderTop(b) {
    var list = state.scope === 'week' ? b.top.week : b.top.season;
    var ol = $('qb-top');
    clear(ol);
    var has = list && list.length;
    show($('qb-top-empty'), !has);
    show(ol, has);
    $('qb-top-note').textContent = state.scope === 'week'
      ? 'First names and nicknames only. Ties go to the faster quiz.'
      : 'Season points add up every quiz a player has taken. First names and nicknames only.';
    if (!has) return;
    list.forEach(function (p) {
      var li = el('li', 'qb-team--' + p.team);
      var who = el('div', 'qb-top__who');
      who.appendChild(el('span', 'qb-top__name', p.nickname));
      who.appendChild(el('span', 'qb-top__school', p.school));
      li.appendChild(who);
      var sc = el('div', 'qb-top__score');
      if (state.scope === 'week') {
        sc.appendChild(document.createTextNode(p.score + '/' + p.total));
        sc.appendChild(el('small', null, fmtTime(p.seconds)));
      } else {
        sc.appendChild(document.createTextNode(p.points + ' pts'));
        sc.appendChild(el('small', null, plural(p.weeks, 'quiz', 'quizzes')));
      }
      li.appendChild(sc);
      ol.appendChild(li);
    });
  }

  function renderAnswersMenu(b) {
    var closed = (b.weeks || []).filter(function (w) { return w.status === 'closed'; });
    var sel = $('qb-ans-select');
    var have = {};
    for (var i = 0; i < sel.options.length; i++) have[sel.options[i].value] = true;
    closed.forEach(function (w) {
      if (!have[w.n]) {
        var o = document.createElement('option');
        o.value = String(w.n);
        o.textContent = 'Week ' + w.n + ' \u00b7 ' + w.label;
        sel.appendChild(o);
      }
    });
    if (closed.length) {
      show($('qb-ans-pick'), true);
      if (!state.ansLoaded) { sel.value = String(closed[0].n); loadAnswers(closed[0].n); state.ansLoaded = true; }
    }
  }

  function loadAnswers(n) {
    getJSON('?action=answers&week=' + encodeURIComponent(n)).then(function (j) {
      var list = $('qb-ans-list');
      clear(list);
      if (!j.ok) { $('qb-ans-msg').textContent = j.error || 'Answers are not available yet.'; show(list, false); return; }
      $('qb-ans-msg').textContent = 'Answers for week ' + j.week + ', ' + j.label + '. Every question links to its public source.';
      j.answers.forEach(function (a) {
        var li = el('li');
        li.appendChild(el('p', 'qb-ans-q', a.q));
        li.appendChild(el('p', 'qb-ans-a', 'Answer: ' + a.answer));
        var f = el('p', 'qb-ans-f', a.fact + ' ');
        var link = el('a', null, 'Source');
        link.href = a.source;
        link.target = '_blank';
        link.rel = 'noopener';
        f.appendChild(link);
        li.appendChild(f);
        list.appendChild(li);
      });
      show(list, true);
    }).catch(function () { $('qb-ans-msg').textContent = 'Answers could not load right now.'; });
  }

  function renderBoard(b) {
    state.board = b;
    var scopeBtn = document.querySelector('.qb-toggle__btn[data-scope="week"]');
    if (scopeBtn) scopeBtn.textContent = b.current ? 'This Week' : 'Last Week';
    renderHero(b);
    var msg = $('qb-board-msg');
    msg.className = 'qb-board-msg';
    if (b.totals.plays === 0) {
      msg.textContent = b.current ? 'No scores yet. Be the first to put your school on the board!' : 'No scores yet. The first quiz opens soon.';
      show(msg, true);
    } else {
      show(msg, false);
    }
    show($('qb-teams'), true);
    renderTeams(b);
    renderWeeks(b);
    renderTop(b);
    renderAnswersMenu(b);
  }

  function loadBoard() {
    return getJSON('?action=board').then(function (b) {
      if (!b.ok) throw new Error(b.error || 'x');
      renderBoard(b);
    }).catch(function () {
      if (!state.board) {
        var msg = $('qb-board-msg');
        msg.textContent = 'The leaderboard can\u2019t load right now. Please check back in a few minutes.';
        msg.className = 'qb-board-msg is-error';
        show(msg, true);
      }
    });
  }

  var toggles = document.querySelectorAll('.qb-toggle__btn');
  Array.prototype.forEach.call(toggles, function (btn) {
    btn.addEventListener('click', function () {
      state.scope = btn.getAttribute('data-scope');
      Array.prototype.forEach.call(toggles, function (o) { o.setAttribute('aria-pressed', o === btn ? 'true' : 'false'); });
      if (state.board) { renderTeams(state.board); renderTop(state.board); }
    });
  });
  $('qb-ans-select').addEventListener('change', function (e) { loadAnswers(e.target.value); });

  /* ------------------------------------------------------------------ play */
  var form = $('qb-form');
  var statusEl = $('qb-status');
  function setStatus(t, err) { statusEl.textContent = t || ''; statusEl.className = 'qb-play__status' + (err ? ' is-error' : ''); }
  function setErr(id, t) { var n = $(id); n.textContent = t || ''; n.hidden = !t; }

  function teamOf(code) { return code === 'batavia' ? 'batavia' : code === 'geneva' ? 'geneva' : 'stcharles'; }

  function showResult(played, results, opts) {
    opts = opts || {};
    show(form, false);
    show($('qb-result'), true);
    setStatus('');
    state.myTeam = played.team || '';
    $('qb-result-kicker').textContent = opts.already ? 'You Already Played This Week' : 'Your Score';
    $('qb-result-score').textContent = played.score + ' of ' + played.total;
    $('qb-result-who').textContent = played.nickname + ' just scored for ' + played.school + '.';
    if (opts.already) $('qb-result-who').textContent = played.nickname + ' scored for ' + played.school + '. Your first score stands.';
    var list = $('qb-result-list');
    clear(list);
    if (results && results.length) {
      results.forEach(function (ok, i) {
        var li = el('li', ok ? '' : 'is-wrong');
        li.appendChild(el('span', null, 'Q' + (i + 1)));
        var mark = el('span', null, ok ? '\u2713' : '\u2717');
        mark.setAttribute('aria-hidden', 'true');
        li.appendChild(mark);
        li.appendChild(el('span', 'visually-hidden', ok ? 'correct' : 'not correct'));
        list.appendChild(li);
      });
      show(list, true);
    } else { show(list, false); }
    var next = state.quiz && state.quiz.week ? state.quiz.week.nextLabel : '';
    $('qb-result-note').textContent = 'Answers and fun facts post when the week closes' + (next ? ' on ' + next : '') + ', so nobody can peek while the quiz is open. A new quiz opens every Sunday at 4 AM.';
    if (state.board) renderTeams(state.board);
    loadBoard();
    if (!opts.quiet) { try { $('qb-result').focus(); } catch (e) {} }
  }

  function loadQuiz() {
    return getJSON('?action=quiz').then(function (q) {
      if (!q.ok) throw new Error(q.error || 'x');
      state.quiz = q;
      if (!q.open) {
        setStatus(q.nextOpens ? 'There\u2019s no quiz open right now. The next one opens ' + q.nextOpens + '.' : 'There\u2019s no quiz open right now. A new one is on the way.');
        return;
      }
      if (q.played) { showResult(q.played, null, { already: true, quiet: true }); return; }
      $('qb-f-week').value = q.week.n;
      $('qb-f-start').value = q.start;
      $('qb-f-sig').value = q.sig;
      setStatus('Week ' + q.week.n + ' is open until ' + q.week.closesLabel + '. You get one try, so take your time.');
      show(form, true);
    }).catch(function (e) {
      setStatus('Quiz Bowl is taking a short break. Please try again in a few minutes.', true);
    });
  }

  function chosenSchool() {
    var r = form.querySelector('input[name="school"]:checked');
    return r ? r.value : '';
  }

  $('qb-nick').addEventListener('input', function () { setErr('qb-nick-err', ''); $('qb-nick').parentNode.className = 'field qb-field'; });
  $('qb-start-btn').addEventListener('click', function () {
    if (state.busy || !state.quiz || !state.quiz.questions) return;
    var nick = $('qb-nick').value.replace(/^\s+|\s+$/g, '');
    var legal = form.querySelector('.legal-agree__input');
    var bad = false;
    setErr('qb-nick-err', ''); setErr('qb-school-err', ''); setErr('qb-who-err', '');
    $('qb-nick').parentNode.className = 'field qb-field';
    if (!nick) { setErr('qb-nick-err', 'Please enter a first name or nickname.'); bad = true; }
    if (!chosenSchool()) { setErr('qb-school-err', 'Please pick your school.'); bad = true; }
    if (legal && !legal.checked) {
      var wrap = form.querySelector('.legal-agree');
      if (wrap) wrap.className = 'legal-agree is-error';
      var le = form.querySelector('.legal-agree__error');
      if (le) le.hidden = false;
      bad = true;
    }
    if (bad) {
      var first = form.querySelector('#qb-nick-err:not([hidden])') ? $('qb-nick') : (form.querySelector('#qb-school-err:not([hidden])') ? form.querySelector('input[name="school"]') : legal);
      if (first) { try { first.focus(); } catch (e) {} }
      return;
    }
    state.busy = true;
    $('qb-start-btn').disabled = true;
    getJSON('?action=name&nickname=' + encodeURIComponent(nick)).then(function (j) {
      if (!j.ok) {
        setErr('qb-nick-err', j.error || 'Please pick a different name.');
        $('qb-nick').parentNode.className = 'field qb-field is-invalid';
        $('qb-nick').focus();
        return;
      }
      $('qb-nick').value = j.nickname;
      state.answers = [];
      state.qi = 0;
      show($('qb-step-who'), false);
      show($('qb-step-quiz'), true);
      renderQuestion();
    }).catch(function () {
      setErr('qb-who-err', 'We couldn\u2019t check your name just now. Please try again.');
    }).then(function () { state.busy = false; $('qb-start-btn').disabled = false; });
  });

  function renderQuestion() {
    var qs = state.quiz.questions, i = state.qi, n = qs.length, q = qs[i];
    $('qb-qnum').textContent = 'Question ' + (i + 1) + ' of ' + n;
    $('qb-fill').style.width = Math.round(i / n * 100) + '%';
    $('qb-q-subject').textContent = q.subject;
    $('qb-q-text').textContent = q.q;
    var box = $('qb-opts');
    clear(box);
    q.options.forEach(function (text, j) {
      var lab = el('label', 'qb-opt');
      var inp = document.createElement('input');
      inp.type = 'radio'; inp.name = 'q'; inp.value = String(j);
      if (state.answers[i] === j) inp.checked = true;
      inp.addEventListener('change', function () { state.answers[i] = j; syncNav(); });
      var boxEl = el('span', 'qb-opt__box');
      var key = el('span', 'qb-opt__key', 'ABCD'.charAt(j));
      key.setAttribute('aria-hidden', 'true');
      boxEl.appendChild(key);
      boxEl.appendChild(el('span', 'qb-opt__label', text));
      lab.appendChild(inp);
      lab.appendChild(boxEl);
      box.appendChild(lab);
    });
    setErr('qb-quiz-err', '');
    syncNav();
    var fs = $('qb-q');
    fs.setAttribute('tabindex', '-1');
    try { fs.focus(); } catch (e) {}
  }
  function syncNav() {
    var n = state.quiz.questions.length, i = state.qi;
    var answered = typeof state.answers[i] === 'number';
    $('qb-prev').hidden = i === 0;
    $('qb-next').hidden = i === n - 1;
    $('qb-next').disabled = !answered;
    $('qb-submit').hidden = i !== n - 1;
    $('qb-submit').disabled = !answered;
  }
  $('qb-prev').addEventListener('click', function () { if (state.qi > 0) { state.qi--; renderQuestion(); } });
  $('qb-next').addEventListener('click', function () {
    if (typeof state.answers[state.qi] !== 'number') return;
    if (state.qi < state.quiz.questions.length - 1) { state.qi++; renderQuestion(); }
  });

  function encodeForm() {
    var parts = [];
    function add(k, v) { parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(v)); }
    var els = form.elements;
    for (var i = 0; i < els.length; i++) {
      var f = els[i];
      if (!f.name || f.name === 'q' || f.disabled) continue;
      if ((f.type === 'radio' || f.type === 'checkbox') && !f.checked) continue;
      if (f.name === 'answers') continue;
      add(f.name, f.value);
    }
    add('answers', state.answers.join(','));
    return parts.join('&');
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    if (state.busy) return;
    var n = state.quiz.questions.length;
    for (var i = 0; i < n; i++) {
      if (typeof state.answers[i] !== 'number') { setErr('qb-quiz-err', 'Please answer every question.'); state.qi = i; renderQuestion(); return; }
    }
    state.busy = true;
    $('qb-submit').disabled = true;
    setErr('qb-quiz-err', '');
    request(API, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
      body: encodeForm()
    }).then(function (j) {
      if (j.ok) { showResult(j.played, j.results, {}); return; }
      if (j.__status === 409 && j.played) { showResult(j.played, null, { already: true }); return; }
      if (j.field === 'nickname') {
        show($('qb-step-quiz'), false); show($('qb-step-who'), true);
        setErr('qb-nick-err', j.error); $('qb-nick').parentNode.className = 'field qb-field is-invalid'; $('qb-nick').focus();
        return;
      }
      setErr('qb-quiz-err', j.error || 'Something went wrong. Please try again.');
      $('qb-submit').disabled = false;
    }).catch(function () {
      setErr('qb-quiz-err', 'We couldn\u2019t send your answers. Please check your connection and try again.');
      $('qb-submit').disabled = false;
    }).then(function () { state.busy = false; });
  });

  /* ------------------------------------------------------------------ go */
  loadBoard();
  loadQuiz();
  var timer = null;
  function tick() { if (!document.hidden) loadBoard(); }
  timer = window.setInterval(tick, 60000);
})();
