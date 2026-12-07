/* Friday Fox Valley Trivia (/trivia/). Answers come from /api/trivia.php one at a
   time; nothing in this file or the page knows them in advance. One play per issue,
   saved in localStorage. A single 90-second countdown covers all five questions. */
(function () {
  'use strict';
  var cfgEl = document.getElementById('trivia-config');
  if (!cfgEl) return;
  var cfg;
  try { cfg = JSON.parse(cfgEl.textContent); } catch (e) { return; }
  var KEY = 'fvdd-trivia-v1';
  var PER = 5;
  var DEFAULT_LIMIT = 90;
  function $(id) { return document.getElementById(id); }

  function load() {
    try { var s = JSON.parse(localStorage.getItem(KEY) || '{}'); return s && typeof s === 'object' ? s : {}; } catch (e) { return {}; }
  }
  function save(s) { try { localStorage.setItem(KEY, JSON.stringify(s)); } catch (e) { /* private mode: play still works */ } }
  var store = load();
  if (!store.plays) store.plays = {};

  var byN = {};
  cfg.issues.forEach(function (i) { byN[i.n] = i; });
  var n = cfg.current;
  var m = /[?&]n=(\d+)/.exec(location.search);
  if (m && byN[+m[1]]) n = +m[1];
  var issue = byN[n];
  var play = store.plays[n] || { picks: [], right: [], ans: [], done: false };
  store.plays[n] = play;
  var qi = play.picks.length;
  var busy = false;
  var pendingTimeout = false;
  var timerId = null;
  var lastAnnounced = null;
  var SOUND_KEY = 'fvdd-trivia-sound';
  var audioCtx = null;
  var soundTimers = [];
  var activeSources = [];
  var soundOn = true;
  try {
    var savedSound = localStorage.getItem(SOUND_KEY);
    if (savedSound === 'off') soundOn = false;
  } catch (e) { /* private mode: default on */ }

  // Shorter limits are for verification only and never extend the 90-second clock.
  function testLimit() {
    var tm = /[?&]tvsec=(\d+)/.exec(location.search);
    if (!tm) return 0;
    var sec = +tm[1];
    return (sec >= 1 && sec < DEFAULT_LIMIT) ? sec : 0;
  }
  function limit() {
    if (play.limit && play.limit > 0) return play.limit;
    return DEFAULT_LIMIT;
  }

  function setMsg(t, err) { var el = $('tv-msg'); el.textContent = t || ''; el.className = 'wg-msg' + (err ? ' is-error' : ''); }

  function post(body) {
    return fetch(cfg.api, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'Bad response.' }; }).then(function (j) {
        if (!r.ok || !j.ok) throw new Error(j.error || 'Something went wrong.');
        return j;
      });
    });
  }

  function dots() {
    var ds = document.querySelectorAll('.tv-dot');
    for (var i = 0; i < ds.length; i++) {
      ds[i].className = 'tv-dot' + (i < play.right.length ? (play.right[i] ? ' is-right' : ' is-wrong') : (i === qi && !play.done ? ' is-now' : ''));
    }
  }

  function remainingMs() {
    if (!play.t0) return limit() * 1000;
    return Math.max(0, play.t0 + limit() * 1000 - Date.now());
  }


  function soundLog(kind, sec, played, reason) {
    var ev = { kind: kind, sec: sec, played: !!played, reason: reason || '', at: Date.now() };
    if (!window.__tvSoundLog) window.__tvSoundLog = [];
    window.__tvSoundLog.push(ev);
    if (typeof window.__tvOnSound === 'function') window.__tvOnSound(ev);
  }

  function tabHidden() {
    return typeof document.hidden === 'boolean' && document.hidden;
  }

  function canPlaySound() {
    if (!soundOn) return 'muted';
    if (tabHidden()) return 'hidden';
    if (play.done && !play.timedOut) return 'finished';
    return '';
  }

  function unlockAudio() {
    var AC = window.AudioContext || window.webkitAudioContext;
    if (!AC) return null;
    if (!audioCtx) {
      try { audioCtx = new AC(); } catch (e) { return null; }
    }
    if (audioCtx.state === 'suspended') {
      try { audioCtx.resume(); } catch (e) { /* needs a user gesture */ }
    }
    return audioCtx;
  }

  function rememberSource(src) {
    activeSources.push(src);
    src.onended = function () {
      var i = activeSources.indexOf(src);
      if (i >= 0) activeSources.splice(i, 1);
    };
  }

  function stopSources() {
    var list = activeSources.slice();
    activeSources = [];
    for (var i = 0; i < list.length; i++) {
      try { list[i].stop(); } catch (e) {}
      try { list[i].disconnect(); } catch (e) {}
    }
  }

  function clearSoundTimers() {
    for (var i = 0; i < soundTimers.length; i++) clearTimeout(soundTimers[i]);
    soundTimers = [];
  }

  function stopSounds() {
    clearSoundTimers();
    stopSources();
  }

  function playTick(sec) {
    var blocked = canPlaySound();
    if (blocked) { soundLog('tick', sec, false, blocked); return; }
    var ctx = unlockAudio();
    if (!ctx || ctx.state === 'suspended') { soundLog('tick', sec, false, 'no-audio'); return; }
    var step = sec <= 3 ? (4 - sec) : 0;
    var freq = 880 + step * 140;
    var peak = 0.08 + step * 0.013;
    var t0 = ctx.currentTime;
    var dur = 0.06;
    try {
      var osc = ctx.createOscillator();
      osc.type = 'triangle';
      osc.frequency.setValueAtTime(freq, t0);
      var og = ctx.createGain();
      og.gain.setValueAtTime(peak * 0.85, t0);
      og.gain.exponentialRampToValueAtTime(0.0001, t0 + 0.07);
      osc.connect(og);
      og.connect(ctx.destination);
      osc.start(t0);
      osc.stop(t0 + 0.08);
      rememberSource(osc);

      var len = Math.max(1, Math.floor(ctx.sampleRate * dur));
      var buf = ctx.createBuffer(1, len, ctx.sampleRate);
      var data = buf.getChannelData(0);
      for (var i = 0; i < len; i++) data[i] = Math.random() * 2 - 1;
      var noise = ctx.createBufferSource();
      noise.buffer = buf;
      var bp = ctx.createBiquadFilter();
      bp.type = 'bandpass';
      bp.frequency.setValueAtTime(freq, t0);
      bp.Q.setValueAtTime(8, t0);
      var ng = ctx.createGain();
      ng.gain.setValueAtTime(peak * 0.55, t0);
      ng.gain.exponentialRampToValueAtTime(0.0001, t0 + dur);
      noise.connect(bp);
      bp.connect(ng);
      ng.connect(ctx.destination);
      noise.start(t0);
      noise.stop(t0 + dur);
      rememberSource(noise);
    } catch (e) { soundLog('tick', sec, false, 'error'); return; }
    soundLog('tick', sec, true, '');
  }

  function playTone(ctx, freq, start, dur, peak) {
    var osc = ctx.createOscillator();
    osc.type = 'sine';
    osc.frequency.setValueAtTime(freq, start);
    var g = ctx.createGain();
    g.gain.setValueAtTime(0.0001, start);
    g.gain.exponentialRampToValueAtTime(peak, start + 0.03);
    g.gain.exponentialRampToValueAtTime(0.0001, start + dur);
    osc.connect(g);
    g.connect(ctx.destination);
    osc.start(start);
    osc.stop(start + dur + 0.02);
    rememberSource(osc);
  }

  function playChime() {
    var blocked = canPlaySound();
    if (blocked && blocked !== 'finished') { soundLog('chime', 0, false, blocked); return; }
    if (blocked === 'finished') { soundLog('chime', 0, false, 'finished'); return; }
    var ctx = unlockAudio();
    if (!ctx || ctx.state === 'suspended') { soundLog('chime', 0, false, 'no-audio'); return; }
    try {
      var t0 = ctx.currentTime;
      playTone(ctx, 659.25, t0, 0.38, 0.11);
      playTone(ctx, 523.25, t0 + 0.28, 0.45, 0.105);
    } catch (e) { soundLog('chime', 0, false, 'error'); return; }
    soundLog('chime', 0, true, '');
  }

  function scheduleSounds() {
    clearSoundTimers();
    if (!play.t0 || play.done) return;
    var deadline = play.t0 + limit() * 1000;
    var now = Date.now();
    for (var s = 10; s >= 1; s--) {
      var wait = deadline - s * 1000 - now;
      if (wait < -40) continue;
      (function (sec, delay) {
        soundTimers.push(setTimeout(function () { playTick(sec); }, delay));
      })(s, Math.max(0, wait));
    }
  }

  function syncMuteButton() {
    var btn = $('tv-timer-mute');
    if (!btn) return;
    btn.classList.toggle('is-muted', !soundOn);
    btn.setAttribute('aria-pressed', soundOn ? 'false' : 'true');
    btn.setAttribute('aria-label', soundOn ? 'Mute timer sound' : 'Unmute timer sound');
  }

  function setSoundOn(on) {
    soundOn = !!on;
    try { localStorage.setItem(SOUND_KEY, soundOn ? 'on' : 'off'); } catch (e) {}
    syncMuteButton();
    if (!soundOn) stopSources();
  }

  function reducedMotion() {
    return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  }

  function announce(sec) {
    var live = $('tv-timer-live');
    if (!live) return;
    if (sec === 0) live.textContent = 'Time’s up!';
    else if (sec === 20 || sec === 10) live.textContent = sec + ' seconds left';
  }

  function paintTimer() {
    var wrap = $('tv-timer');
    var bar = $('tv-timer-bar');
    var secsEl = $('tv-timer-secs');
    if (!wrap || !bar || !secsEl) return;
    var ms = remainingMs();
    var sec = ms <= 0 ? 0 : Math.ceil(ms / 1000);
    var max = limit();
    secsEl.textContent = Math.floor(sec / 60) + ':' + ('0' + (sec % 60)).slice(-2);
    bar.style.width = ((ms / (max * 1000)) * 100) + '%';
    bar.setAttribute('aria-valuenow', String(sec));
    bar.setAttribute('aria-valuemax', String(max));
    bar.setAttribute('aria-valuetext', sec === 1 ? '1 second left' : sec + ' seconds left');
    wrap.classList.toggle('is-warn', sec <= 20 && sec > 10);
    wrap.classList.toggle('is-urgent', sec <= 10);
    if (sec === 20 || sec === 10 || sec === 0) {
      if (lastAnnounced !== sec) { lastAnnounced = sec; announce(sec); }
    }
  }

  function stopClock() {
    if (timerId) { clearInterval(timerId); timerId = null; }
    clearSoundTimers();
  }

  function startClock() {
    var wrap = $('tv-timer');
    if (wrap) wrap.hidden = false;
    paintTimer();
    stopClock();
    if (remainingMs() <= 0) { timeUp(); return; }
    scheduleSounds();
    timerId = setInterval(function () {
      paintTimer();
      if (remainingMs() <= 0) timeUp();
    }, reducedMotion() ? 1000 : 200);
  }

  function showPlay() {
    var quiz = $('tv-quiz');
    if (quiz) quiz.classList.add('is-on');
  }

  function fillMissed() {
    while (play.picks.length < PER) {
      play.picks.push(null);
      play.right.push(false);
      play.ans.push({});
    }
  }

  function finalizeTimeout() {
    if (play.picks.length >= PER) {
      play.done = true;
      if (!play.t1) play.t1 = Date.now();
      save(store);
      stopClock();
      showScore(true);
      return;
    }
    play.timedOut = true;
    play.done = true;
    play.t1 = play.t0 ? play.t0 + limit() * 1000 : Date.now();
    fillMissed();
    qi = PER;
    save(store);
    stopClock();
    playChime();
    paintTimer();
    var opts = $('tv-opts');
    if (opts) {
      var btns = opts.querySelectorAll('.tv-opt');
      for (var i = 0; i < btns.length; i++) btns[i].disabled = true;
    }
    showScore(true);
  }

  function timeUp() {
    if (play.done) { stopClock(); return; }
    if (busy) { pendingTimeout = true; stopClock(); paintTimer(); return; }
    finalizeTimeout();
  }

  function beginQuiz() {
    unlockAudio();
    if (play.done || play.t0) return;
    hideMissed();
    var test = testLimit();
    play.limit = test || DEFAULT_LIMIT;
    play.t0 = Date.now();
    save(store);
    showPlay();
    startClock();
    qi = play.picks.length;
    renderQuestion();
    var first = $('tv-opts') && $('tv-opts').querySelector('.tv-opt');
    if (first) first.focus({ preventScroll: true });
  }

  function renderQuestion() {
    var q = issue.questions[qi];
    $('tv-qnum').textContent = 'Question ' + (qi + 1) + ' of ' + PER;
    $('tv-town').textContent = q.town || '';
    $('tv-q').textContent = q.q;
    var box = $('tv-opts');
    box.innerHTML = '';
    q.options.forEach(function (o, i) {
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'wg-opt tv-opt'; b.setAttribute('data-choice', i);
      var k = document.createElement('span'); k.className = 'wg-opt__key'; k.setAttribute('aria-hidden', 'true'); k.textContent = 'ABCD'.charAt(i);
      var l = document.createElement('span'); l.className = 'wg-opt__label'; l.textContent = o;
      b.appendChild(k); b.appendChild(l);
      box.appendChild(b);
    });
    $('tv-feedback').hidden = true;
    setMsg('');
    dots();
  }

  function showFeedback(i, res) {
    var btns = $('tv-opts').querySelectorAll('.tv-opt');
    for (var k = 0; k < btns.length; k++) {
      btns[k].disabled = true;
      if (k === res.answer.index) btns[k].className += ' is-right';
      else if (k === i) btns[k].className += ' is-wrong';
    }
    var v = $('tv-verdict');
    v.textContent = res.correct ? 'Correct!' : 'Not quite. It’s ' + res.answer.text + '.';
    v.className = 'tv-verdict ' + (res.correct ? 'is-right' : 'is-wrong');
    var f = $('tv-fact');
    f.textContent = res.answer.fact + ' ';
    if (res.answer.source) {
      var a = document.createElement('a');
      a.href = res.answer.source; a.target = '_blank'; a.rel = 'noopener noreferrer'; a.textContent = 'Source';
      f.appendChild(a);
    }
    $('tv-nextq').textContent = qi >= PER - 1 || play.picks.length >= PER ? 'See My Score' : 'Next Question';
    $('tv-feedback').hidden = false;
    $('tv-nextq').focus({ preventScroll: true });
  }

  var startBtn = $('tv-start-btn');
  if (startBtn) startBtn.addEventListener('click', beginQuiz);

  syncMuteButton();
  var muteBtn = $('tv-timer-mute');
  if (muteBtn) {
    muteBtn.addEventListener('click', function () {
      unlockAudio();
      setSoundOn(!soundOn);
    });
  }
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) unlockAudio();
  });

  $('tv-opts').addEventListener('click', function (ev) {
    var b = ev.target.closest ? ev.target.closest('.tv-opt') : null;
    if (!b || b.disabled || busy || play.done || play.picks.length > qi) return;
    if (play.t0 && remainingMs() <= 0) { timeUp(); return; }
    var choice = +b.getAttribute('data-choice');
    busy = true;
    unlockAudio();
    if (!play.t0) {
      play.limit = testLimit() || DEFAULT_LIMIT;
      play.t0 = Date.now();
      save(store);
      startClock();
    }
    b.className += ' is-picked';
    setMsg('Checking…');
    post({ action: 'check', issue: n, q: qi, choice: choice }).then(function (res) {
      busy = false;
      setMsg('');
      play.picks.push(choice); play.right.push(!!res.correct);
      play.ans.push({ i: res.answer.index, t: res.answer.text, f: res.answer.fact, s: res.answer.source });
      if (play.picks.length >= PER) { play.done = true; play.t1 = Date.now(); stopClock(); }
      save(store);
      dots();
      showFeedback(choice, res);
      if (pendingTimeout || (!play.done && remainingMs() <= 0)) finalizeTimeout();
    }, function (err) {
      busy = false;
      b.className = b.className.replace(' is-picked', '');
      setMsg((err && err.message ? err.message : 'Could not check that answer.') + ' Please try again.', true);
      if (pendingTimeout || remainingMs() <= 0) timeUp();
    });
  });

  $('tv-nextq').addEventListener('click', function () {
    if (play.done) { showScore(true); return; }
    if (remainingMs() <= 0) { timeUp(); return; }
    qi = play.picks.length;
    renderQuestion();
    var first = $('tv-opts').querySelector('.tv-opt');
    var top = $('tv-quiz').getBoundingClientRect().top;
    if (top < 0) $('tv-quiz').scrollIntoView({ block: 'start' });
    if (first) first.focus({ preventScroll: true });
  });

  function score() { return play.right.filter(Boolean).length; }
  function row() { return play.right.map(function (r) { return r ? '🟢' : '🔴'; }).join(''); }
  function shareText() {
    var s = score();
    return 'Fox Valley Daily Digest — Friday Trivia #' + n + '\n' + row() + ' (' + s + '/' + PER + ')\nRank: ' +
      cfg.ranks[s] + '\nBeat my score: ' + cfg.share;
  }

  function copy(text) {
    if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
    return new Promise(function (resolve, reject) {
      var ta = document.createElement('textarea');
      ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.top = '-1000px';
      document.body.appendChild(ta); ta.select();
      var ok = false;
      try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
      document.body.removeChild(ta);
      if (ok) resolve(); else reject(new Error('copy failed'));
    });
  }
  function useNativeShare() {
    if (!navigator.share) return false;
    var coarse = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
    return coarse;
  }

  function fmtTime(ms) {
    var s = Math.max(1, Math.round(ms / 1000));
    return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
  }

  // "Learn more" links for missed questions. Fetched only here, after the game is over
  // (never during play, never in the page), then added to the review under each missed question.
  function addLearn(li, link) {
    if (!li || !link || !/^https?:\/\//i.test(link.url || '') || li.querySelector('.tv-learn')) return;
    var p = document.createElement('p'); p.className = 'tv-recap__learn';
    var a = document.createElement('a'); a.className = 'tv-learn'; a.href = link.url;
    a.target = '_blank'; a.rel = 'noopener noreferrer';
    a.setAttribute('aria-label', 'Learn more: ' + (link.label || 'read about this topic') + ' (opens in a new tab)');
    var go = document.createElement('span'); go.className = 'tv-learn__go'; go.textContent = 'Learn more \u2192';
    var lb = document.createElement('span'); lb.className = 'tv-learn__label'; lb.textContent = link.label || '';
    a.appendChild(go); if (link.label) a.appendChild(lb);
    p.appendChild(a); li.appendChild(p);
  }

  function loadLearn(missedLi) {
    var idx = Object.keys(missedLi).map(Number);
    if (!idx.length) return;
    var cache = play.learn || {};
    var need = idx.filter(function (i) { return cache[i] === undefined; });
    idx.forEach(function (i) { if (cache[i]) addLearn(missedLi[i], cache[i]); });
    if (!need.length) return;
    post({ action: 'learn', issue: n, qs: need }).then(function (j) {
      var links = (j && j.links) || {};
      play.learn = play.learn || {};
      need.forEach(function (i) { play.learn[i] = links[i] || ''; });
      save(store);
      need.forEach(function (i) { if (links[i]) addLearn(missedLi[i], links[i]); });
    }, function () { /* links are optional; try again next visit */ });
  }

  function missedBits() {
    var bits = '';
    for (var i = 0; i < PER; i++) bits += play.right[i] ? '1' : '0';
    return bits;
  }

  function hideMissed() {
    var box = $('tv-missed');
    if (box) box.hidden = true;
  }

  function canShowMissed() {
    if (play.done) return true;
    if (n !== cfg.current && !play.t0 && !(play.picks && play.picks.length)) return true;
    return false;
  }

  function renderMissed(data) {
    var box = $('tv-missed');
    var lead = $('tv-missed-lead');
    var list = $('tv-missed-list');
    if (!box || !lead || !list) return;
    if (!data || !data.allowed || !canShowMissed()) { box.hidden = true; return; }
    list.innerHTML = '';
    if (!data.ready) {
      if (data.closed && !data.plays) {
        lead.textContent = 'Question-by-question results weren’t recorded for this quiz, so a Most Missed list isn’t available.';
      } else {
        lead.textContent = 'Not enough plays yet to show a Most Missed list. Check back after more people have finished.';
      }
      box.hidden = false;
      return;
    }
    var items = data.items || [];
    if (!items.length) {
      lead.textContent = 'No question is standing out as most missed yet.';
      box.hidden = false;
      return;
    }
    lead.textContent = 'Which questions stumped the most players on Trivia #' + n + '.';
    items.forEach(function (it) {
      var q = issue.questions[it.q];
      if (!q) return;
      var li = document.createElement('li');
      li.className = 'tv-missed__item';
      var h = document.createElement('p'); h.className = 'tv-missed__q'; h.textContent = q.q;
      var st = document.createElement('p'); st.className = 'tv-missed__stat';
      var plays = it.plays;
      st.textContent = it.missed_pct + '% missed · ' + it.missed_n + ' of ' + plays + ' player' + (plays === 1 ? '' : 's');
      li.appendChild(h); li.appendChild(st);
      if (it.link) addLearn(li, it.link);
      list.appendChild(li);
    });
    box.hidden = false;
  }

  function loadMissed() {
    if (!canShowMissed()) { hideMissed(); return; }
    post({ action: 'missed', issue: n }).then(renderMissed, function () { hideMissed(); });
  }

  function showScore(fresh) {
    stopClock();
    if (!play.timedOut) stopSources();
    var s = score();
    $('tv-quiz').hidden = true;
    var box = $('tv-score');
    box.hidden = false;
    box.className = 'tv-card tv-score tv-score--' + s;
    var timesup = $('tv-score-timesup');
    if (timesup) timesup.hidden = !play.timedOut;
    $('tv-score-kicker').textContent = 'Trivia #' + n + ' · Your Score';
    $('tv-score-num').textContent = s + '/' + PER;
    $('tv-score-row').textContent = row();
    $('tv-score-rank').textContent = cfg.ranks[s];
    var meta = [];
    if (play.timedOut) {
      meta.push('Unanswered questions count as missed.');
    } else if (play.t0 && play.t1) {
      meta.push('Finished in ' + fmtTime(play.t1 - play.t0));
      var left = Math.max(0, Math.round((play.t0 + limit() * 1000 - play.t1) / 1000));
      if (left > 0) meta.push(left + (left === 1 ? ' second left' : ' seconds left'));
    }
    meta.push(n === cfg.current ? 'Next trivia posts ' + cfg.nextLabel + '.' : 'This is a past quiz. This week’s is Trivia #' + cfg.current + '.');
    $('tv-score-meta').textContent = meta.join(' · ');
    var list = $('tv-recap');
    list.innerHTML = '';
    var missedLi = {};
    issue.questions.forEach(function (q, i) {
      var a = play.ans[i] || {};
      var answered = play.picks[i] !== null && play.picks[i] !== undefined;
      var li = document.createElement('li');
      li.className = play.right[i] ? 'is-right' : 'is-wrong';
      var h = document.createElement('p'); h.className = 'tv-recap__q'; h.textContent = q.q;
      var p = document.createElement('p'); p.className = 'tv-recap__a';
      if (!answered) {
        p.textContent = 'Time ran out — this one wasn’t answered.';
      } else {
        p.textContent = (play.right[i] ? '🟢 ' : '🔴 You picked ' + (q.options[play.picks[i]] || '—') + '. ') + 'Answer: ' + (a.t || '') + '.';
      }
      var f = document.createElement('p'); f.className = 'tv-recap__f'; f.textContent = (a.f || '') + ' ';
      if (a.s) { var l = document.createElement('a'); l.href = a.s; l.target = '_blank'; l.rel = 'noopener noreferrer'; l.textContent = 'Source'; f.appendChild(l); }
      li.appendChild(h); li.appendChild(p); if (a.f || a.s) li.appendChild(f);
      list.appendChild(li);
      if (!play.right[i]) { missedLi[i] = li; }
    });
    loadLearn(missedLi);
    var body = fresh && !play.sent ? { action: 'score', issue: n, score: s, missed: missedBits() } : { action: 'stats', issue: n };
    post(body).then(function (j) {
      if (body.action === 'score') { play.sent = true; save(store); }
      var st = j.stats;
      if (st && st.plays >= 3 && st.avg !== null) {
        $('tv-crowd').textContent = 'Average score: ' + st.avg.toFixed(1) + '/5 from ' + st.plays + ' players.';
      }
    }, function () { /* the average is optional */ });
    loadMissed();
    if (fresh) box.scrollIntoView({ block: 'start' });
    pastScores();
  }

  $('tv-share').addEventListener('click', function () {
    var text = shareText();
    var note = $('tv-share-note');
    var btn = $('tv-share');
    function copied() {
      btn.textContent = 'Copied!';
      note.textContent = 'Your score is copied. Paste it in a text or a Facebook post.';
      setTimeout(function () { btn.textContent = 'Share Your Score'; }, 2500);
    }
    function manual() {
      var ta = $('tv-share-text');
      ta.hidden = false; ta.value = text; ta.focus(); ta.select();
      note.textContent = 'Copy this text to share your score.';
    }
    if (useNativeShare()) {
      navigator.share({ text: text }).then(function () { note.textContent = 'Thanks for sharing!'; }, function (e) {
        if (e && e.name === 'AbortError') return;
        copy(text).then(copied, manual);
      });
      return;
    }
    copy(text).then(copied, manual);
  });

  function pastScores() {
    var els = document.querySelectorAll('[data-past-score]');
    for (var i = 0; i < els.length; i++) {
      var p = store.plays[els[i].getAttribute('data-past-score')];
      if (p && p.done) {
        var s = p.right.filter(Boolean).length;
        els[i].textContent = 'You Scored ' + s + '/' + PER;
        els[i].parentNode.className += ' is-played';
      }
    }
  }

  function countdown() {
    var el = $('tv-next-count');
    var t = Date.parse(cfg.nextAt);
    function tick() {
      var ms = t - Date.now();
      if (isNaN(ms)) { el.textContent = ''; return; }
      if (ms <= 0) { el.textContent = 'New trivia is out. Refresh to play.'; return; }
      var mins = Math.floor(ms / 60000), d = Math.floor(mins / 1440), h = Math.floor((mins % 1440) / 60), mm = mins % 60;
      el.textContent = (d ? d + 'd ' : '') + h + 'h ' + mm + 'm';
      setTimeout(tick, 30000);
    }
    tick();
  }

  // Past issue: relabel the header.
  if (n !== cfg.current) {
    $('tv-kicker').textContent = 'Past Trivia #' + n + ' · ' + issue.label;
  }
  countdown();
  pastScores();
  if (!play.done) loadMissed();
  if (play.done) {
    qi = PER;
    showScore(false);
  } else if (play.t0 || play.picks.length) {
    // Resume mid-quiz. The original 90-second window is kept (refresh does not reset it).
    // Plays that started before the timer existed get a fresh 90 seconds from now.
    if (!play.t0) {
      play.limit = DEFAULT_LIMIT;
      play.t0 = Date.now();
      save(store);
    }
    showPlay();
    startClock();
    if (play.picks.length) {
      qi = play.picks.length;
      renderQuestion();
      setMsg('Welcome back. Pick up where you left off.');
    } else {
      renderQuestion();
    }
  } else {
    dots();
  }
})();
