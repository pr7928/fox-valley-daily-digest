/* Falling Factors — Fox Valley Daily Digest
   Middle School: prime factorization. High School: factoring quadratics.
   No dependencies. Works offline once loaded. */
(function () {
  "use strict";

  /* ======================= Pure math & generators ======================= */
  var PRIMES = [2, 3, 5, 7, 11, 13];
  var SUP = { 2: "\u00B2", 3: "\u00B3", 4: "\u2074", 5: "\u2075", 6: "\u2076", 7: "\u2077", 8: "\u2078", 9: "\u2079" };
  var MINUS = "\u2212", TIMES = "\u00D7", CDOT = "\u00B7";

  function isPrime(n) {
    if (n < 2) return false;
    for (var i = 2; i * i <= n; i++) if (n % i === 0) return false;
    return true;
  }
  function primeFactors(n) {
    var out = [], m = n;
    for (var p = 2; p * p <= m; p++) while (m % p === 0) { out.push(p); m /= p; }
    if (m > 1) out.push(m);
    return out;
  }
  function groupFactors(list) {
    var map = [], order = [];
    list.forEach(function (p) {
      var f = map.find(function (x) { return x.p === p; });
      if (f) f.e++; else { f = { p: p, e: 1 }; map.push(f); order.push(f); }
    });
    return order.sort(function (a, b) { return a.p - b.p; });
  }
  function factText(list) {
    return groupFactors(list).map(function (f) { return f.e > 1 ? f.p + (SUP[f.e] || "^" + f.e) : String(f.p); }).join(" " + TIMES + " ");
  }
  function factHTML(list) {
    return groupFactors(list).map(function (f) { return f.e > 1 ? f.p + "<sup>" + f.e + "</sup>" : String(f.p); }).join(" " + TIMES + " ");
  }

  /* Middle school pools, tiered by omega (prime factors counted with multiplicity). */
  function buildMSPools() {
    var all = [];
    for (var n = 4; n <= 1000; n++) {
      var f = primeFactors(n);
      if (f.length < 2) continue;
      if (f.some(function (p) { return PRIMES.indexOf(p) < 0; })) continue;
      all.push({ n: n, omega: f.length, maxp: Math.max.apply(null, f) });
    }
    return {
      1: all.filter(function (x) { return x.omega === 2 && x.n <= 40; }),
      2: all.filter(function (x) { return x.omega === 2 && x.n > 40 && x.n <= 170; }),
      3: all.filter(function (x) { return x.omega === 3 && x.n <= 130; }),
      4: all.filter(function (x) { return x.omega === 3 && x.n > 130 && x.n <= 400 || (x.omega === 4 && x.n <= 150); }),
      5: all.filter(function (x) { return (x.omega === 4 && x.n > 150 && x.n <= 700) || (x.omega === 3 && x.n > 400 && x.maxp >= 7); }),
      6: all.filter(function (x) { return x.omega >= 5 || (x.omega === 4 && x.n > 700) || (x.omega >= 4 && x.maxp >= 11 && x.n > 300); })
    };
  }
  var MS_POOLS = buildMSPools();
  function msTier(level) { return Math.min(6, Math.max(1, level)); }

  /* ---------- Quadratics ---------- */
  function gcd(a, b) { a = Math.abs(a); b = Math.abs(b); while (b) { var t = a % b; a = b; b = t; } return a; }
  function expand(f) {
    // f: {k, m, p, n, q} => k(mx + p)(nx + q)
    return { a: f.k * f.m * f.n, b: f.k * (f.m * f.q + f.n * f.p), c: f.k * f.p * f.q };
  }
  function signed(v, first) {
    if (first) return v < 0 ? MINUS + Math.abs(v) : String(v);
    return (v < 0 ? " " + MINUS + " " : " + ") + Math.abs(v);
  }
  function polyText(a, b, c) {
    var s = (a === 1 ? "" : a === -1 ? MINUS : signed(a, true)) + "x\u00B2";
    if (b !== 0) s += (b < 0 ? " " + MINUS + " " : " + ") + (Math.abs(b) === 1 ? "" : Math.abs(b)) + "x";
    if (c !== 0) s += signed(c, false);
    return s;
  }
  function polyHTML(a, b, c) {
    var s = (a === 1 ? "" : a === -1 ? MINUS : signed(a, true)) + "x<sup>2</sup>";
    if (b !== 0) s += (b < 0 ? " " + MINUS + " " : " + ") + (Math.abs(b) === 1 ? "" : Math.abs(b)) + "x";
    if (c !== 0) s += signed(c, false);
    return s;
  }
  function linText(m, p, fixedX) {
    // m x + p ; fixedX for GCF inner binomials where m is always 1
    var s = "(";
    if (!fixedX || m !== 1) s += (m === 1 ? "" : m === -1 ? MINUS : String(m).replace("-", MINUS)) + "x";
    else s += "x";
    if (p !== 0) s += (p < 0 ? " " + MINUS + " " : " + ") + Math.abs(p);
    return s + ")";
  }
  function linHTML(m, p) { return linText(m, p, false); }

  function hsKindFor(diff, level) {
    if (diff === "honors") {
      if (level <= 1) return "nonmonic";
      if (level === 2) return level % 2 ? "nonmonic" : "hard";
      return "hard";
    }
    if (level <= 2) return "monic";
    if (level <= 4) return "core";
    return "coreplus";
  }

  function makeHS(rng, kind) {
    var p, q, k, m, n, f, tries = 0;
    function nz(lo, hi) { var v = 0; while (v === 0) v = randInt(rng, lo, hi); return v; }
    do {
      tries++;
      if (kind === "monic") {
        p = nz(-9, 9); q = nz(-9, 9);
        f = { k: 1, m: 1, p: p, n: 1, q: q };
      } else if (kind === "gcf") {
        k = randInt(rng, 2, 5); p = nz(-8, 8); q = nz(-8, 8);
        if (gcd(p, q) !== 1 && k > 1 && gcd(gcd(p, q), 1) !== 1) { /* k extracted fully below */ }
        f = { k: k, m: 1, p: p, n: 1, q: q };
      } else if (kind === "nonmonic") {
        m = randInt(rng, 2, 3); n = 1; p = nz(-5, 5); q = nz(-6, 6);
        f = { k: 1, m: m, p: p, n: n, q: q };
      } else { // hard
        m = randInt(rng, 2, 5); n = randInt(rng, 1, 3); p = nz(-7, 7); q = nz(-9, 9);
        f = { k: 1, m: m, p: p, n: n, q: q };
      }
    } while (!validHS(f, kind) && tries < 400);
    var e = expand(f);
    var gcf = kind === "gcf";
    return {
      type: "hs", kind: gcf ? "gcf" : (e.a === 1 ? "monic" : "nonmonic"),
      a: e.a, b: e.b, c: e.c, f: f,
      label: polyText(e.a, e.b, e.c)
    };
  }
  function validHS(f, kind) {
    var e = expand(f);
    if (e.a <= 0) return false;
    if (f.p === 0 || f.q === 0) return false;
    if (kind === "gcf") {
      if (gcd(gcd(e.a, e.b), e.c) !== f.k) return false; // k is the full content
      if (f.p === f.q && false) return false;
    } else {
      if (gcd(gcd(e.a, e.b), e.c) !== 1) return false;
      if (gcd(f.m, f.p) !== 1 || gcd(f.n, f.q) !== 1) return false;
    }
    if (kind === "nonmonic" || kind === "hard") {
      if (e.a === 1) return false;
      // exclude perfect-square / difference patterns that reduce trivially? keep variety
    }
    if (kind === "hard") {
      if (f.m * f.n < 4 && Math.abs(f.p * f.q) < 6) return false;
    }
    if (Math.abs(e.b) > 40 || Math.abs(e.c) > 90) return false;
    return true;
  }

  function hsAnswerText(pr) {
    var f = pr.f;
    if (pr.kind === "gcf") return f.k + linText(1, f.p, true) + linText(1, f.q, true);
    var A = { m: f.m, p: f.p }, B = { m: f.n, p: f.q };
    // order: larger leading coefficient first, then larger constant
    if (B.m > A.m || (B.m === A.m && B.p > A.p)) { var t = A; A = B; B = t; }
    return linText(A.m, A.p) + linText(B.m, B.p);
  }
  function hsSteps(pr) {
    var f = pr.f, steps = [];
    if (pr.kind === "monic") {
      var sum = f.p + f.q, prod = f.p * f.q;
      steps.push("Find two numbers that multiply to " + signed(prod, true) + " and add to " + signed(sum, true) + ".");
      steps.push(signed(f.p, true) + " " + TIMES + " " + signed(f.q, true) + " = " + signed(prod, true) + " and " + signed(f.p, true) + " + " + signed(f.q, true) + " = " + signed(sum, true) + ".");
      steps.push(pr.label + " = " + hsAnswerText(pr));
    } else if (pr.kind === "gcf") {
      steps.push("The greatest common factor of " + f.k + ", " + Math.abs(pr.b) + ", and " + Math.abs(pr.c) + " is " + f.k + ".");
      var ia = pr.a / f.k, ib = pr.b / f.k, ic = pr.c / f.k;
      steps.push("Factor it out: " + pr.label + " = " + f.k + "(" + polyText(ia, ib, ic) + ")");
      steps.push("Two numbers that multiply to " + signed(f.p * f.q, true) + " and add to " + signed(f.p + f.q, true) + ": " + signed(f.p, true) + " and " + signed(f.q, true) + ".");
      steps.push(pr.label + " = " + hsAnswerText(pr));
    } else {
      steps.push("Multiply a " + TIMES + " c = " + pr.a + " " + TIMES + " (" + signed(pr.c, true) + ") = " + signed(pr.a * pr.c, true) + ".");
      var s1 = f.m * f.q, s2 = f.n * f.p;
      steps.push("Find two numbers that multiply to " + signed(pr.a * pr.c, true) + " and add to " + signed(pr.b, true) + ": " + signed(s1, true) + " and " + signed(s2, true) + ".");
      steps.push("Split the middle term: " + (pr.a === 1 ? "" : pr.a) + "x\u00B2" + signedTerm(s1) + "x" + signedTerm(s2) + "x" + (pr.c !== 0 ? signed(pr.c, false) : ""));
      steps.push(pr.label + " = " + hsAnswerText(pr));
    }
    return steps;
  }
  function signedTerm(v) { return (v < 0 ? " " + MINUS + " " : " + ") + (Math.abs(v) === 1 ? "" : Math.abs(v)); }

  /* Check a submitted factorization. ans depends on kind. */
  function checkHS(pr, ans) {
    if (pr.kind === "monic") {
      if (ans.p == null || ans.q == null) return { ok: false, reason: "incomplete" };
      var e = expand({ k: 1, m: 1, p: ans.p, n: 1, q: ans.q });
      return { ok: e.a === pr.a && e.b === pr.b && e.c === pr.c, got: e };
    }
    if (pr.kind === "gcf") {
      if (ans.k == null || ans.p == null || ans.q == null) return { ok: false, reason: "incomplete" };
      if (ans.k === 0) return { ok: false, reason: "zero" };
      var e2 = expand({ k: ans.k, m: 1, p: ans.p, n: 1, q: ans.q });
      if (!(e2.a === pr.a && e2.b === pr.b && e2.c === pr.c)) return { ok: false, got: e2 };
      if (Math.abs(ans.k) !== pr.f.k) return { ok: false, partial: true, got: e2 };
      return { ok: true, got: e2 };
    }
    var s = ans.s;
    if (!s || s.m == null || s.p == null || s.n == null || s.q == null) return { ok: false, reason: "incomplete" };
    if (s.m === 0 || s.n === 0) return { ok: false, reason: "zero" };
    var e3 = expand({ k: 1, m: s.m, p: s.p, n: s.n, q: s.q });
    return { ok: e3.a === pr.a && e3.b === pr.b && e3.c === pr.c, got: e3 };
  }

  /* ---------- RNG ---------- */
  function hashStr(str) {
    var h = 2166136261 >>> 0;
    for (var i = 0; i < str.length; i++) { h ^= str.charCodeAt(i); h = Math.imul(h, 16777619) >>> 0; }
    return h >>> 0;
  }
  function mulberry32(a) {
    return function () {
      a |= 0; a = (a + 0x6D2B79F5) | 0;
      var t = Math.imul(a ^ (a >>> 15), 1 | a);
      t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
  }
  function randInt(rng, lo, hi) { return lo + Math.floor(rng() * (hi - lo + 1)); }
  function chicagoDateKey(d) {
    var parts = new Intl.DateTimeFormat("en-CA", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(d || new Date());
    var o = {}; parts.forEach(function (p) { o[p.type] = p.value; });
    return o.year + "-" + o.month + "-" + o.day;
  }
  function prettyDate(key) {
    var p = key.split("-").map(Number);
    var d = new Date(Date.UTC(p[0], p[1] - 1, p[2], 12));
    return new Intl.DateTimeFormat("en-US", { timeZone: "UTC", month: "long", day: "numeric", year: "numeric" }).format(d);
  }

  /* Daily wave: deterministic list for a date + mode + difficulty. Level rises along the list. */
  function dailyLevel(i) { return i < 4 ? 1 : i < 10 ? 2 : i < 18 ? 3 : i < 28 ? 4 : i < 40 ? 5 : 6; }
  function hsDailyKind(diff, i) {
    if (diff === "honors") return i < 6 ? "nonmonic" : (i % 4 === 3 ? "nonmonic" : "hard");
    if (i < 8) return "monic";
    var cyc = ["monic", "gcf", "monic", "nonmonic", "gcf"];
    return cyc[i % cyc.length];
  }
  function endlessHSKind(diff, level, rng) {
    if (diff === "honors") return level <= 1 ? "nonmonic" : (rng() < 0.3 ? "nonmonic" : "hard");
    if (level <= 2) return "monic";
    var r = rng();
    if (level <= 4) return r < 0.45 ? "monic" : r < 0.75 ? "gcf" : "nonmonic";
    return r < 0.3 ? "monic" : r < 0.55 ? "gcf" : "nonmonic";
  }

  function makeMS(rng, level) {
    var pool = MS_POOLS[msTier(level)];
    if (!pool.length) pool = MS_POOLS[3];
    var x = pool[Math.floor(rng() * pool.length)];
    return { type: "ms", n: x.n, label: String(x.n) };
  }

  function buildWave(seedKey, mode, diff, count) {
    var rng = mulberry32(hashStr(seedKey));
    var list = [], seen = {}, i = 0, guard = 0;
    while (list.length < count && guard++ < count * 60) {
      var lvl = dailyLevel(i);
      var pr = mode === "ms" ? makeMS(rng, lvl) : makeHS(rng, hsDailyKind(diff, i));
      var key = pr.type === "ms" ? "n" + pr.n : pr.a + "," + pr.b + "," + pr.c;
      // avoid immediate repeats and duplicates within a short window
      var dup = seen[key] !== undefined && seen[key] >= i - 12;
      if (dup) continue;
      seen[key] = i;
      pr.level = lvl;
      list.push(pr); i++;
    }
    return list;
  }

  /* Expose pure logic for automated verification. */
  window.FF_MATH = {
    PRIMES: PRIMES, MS_POOLS: MS_POOLS, primeFactors: primeFactors, isPrime: isPrime,
    expand: expand, polyText: polyText, makeHS: makeHS, makeMS: makeMS, buildWave: buildWave,
    checkHS: checkHS, hsAnswerText: hsAnswerText, hsSteps: hsSteps, hashStr: hashStr, mulberry32: mulberry32,
    chicagoDateKey: chicagoDateKey, factText: factText, hsDailyKind: hsDailyKind, endlessHSKind: endlessHSKind
  };

  /* ======================= DOM ======================= */
  if (typeof document === "undefined") return; // math-only load (verify_math.py)
  var $ = function (id) { return document.getElementById(id); };
  var app = $("ff-app");
  if (!app) return;
  var field = $("ff-field"), tilesEl = $("ff-tiles");
  var ui = {
    kicker: $("ff-hud-kicker"), score: $("ff-score"), streak: $("ff-streak"), time: $("ff-time"), timeLabel: $("ff-time-label"),
    statTime: $("ff-stat-time"), statShields: $("ff-stat-shields"), shields: $("ff-shields"), level: $("ff-level"),
    pause: $("ff-pause"), pauseLabel: $("ff-pause-label"), mute: $("ff-mute"), muteLabel: $("ff-mute-label"), quit: $("ff-quit"),
    status: $("ff-status"), banner: $("ff-banner"), bannerTitle: $("ff-banner-title"), bannerText: $("ff-banner-text"), resume: $("ff-resume"),
    dockMS: $("ff-dock-ms"), dockHS: $("ff-dock-hs"), blades: $("ff-blades"), chips: $("ff-chips"), msTarget: $("ff-ms-target"), hint: $("ff-hint"),
    hsKind: $("ff-hs-kind"), hsTarget: $("ff-hs-target"), guide: $("ff-guide"), hsHint: $("ff-hs-hint"), guidePanel: $("ff-guide-panel"),
    expr: $("ff-expr"), pair: $("ff-pair"), tray: $("ff-tray"), slots: $("ff-slots"), slotrow: $("ff-slotrow"), pad: $("ff-pad"),
    check: $("ff-check"), clear: $("ff-clear"), menu: $("ff-menu"), start: $("ff-start"), best: $("ff-best"), dailyNote: $("ff-daily-note"),
    hsDiff: $("ff-hs-diff"), diffNote: $("ff-diff-note"), summary: $("ff-summary"), again: $("ff-again"), menuBtn: $("ff-menu-btn"),
    copy: $("ff-copy"), shareText: $("ff-share-text"), copyStatus: $("ff-copy-status")
  };

  var SVG_SHIELD = '<svg viewBox="0 0 24 26" aria-hidden="true"><path d="M12 1.8 21 5v7.2c0 5.6-3.7 9.9-9 12-5.3-2.1-9-6.4-9-12V5z" fill="rgba(46,150,164,0.55)" stroke="#E0C45A" stroke-width="1.75" stroke-linejoin="round"/><path d="M12 5.2v15.4" stroke="rgba(255,255,255,0.45)" stroke-width="1.2"/></svg>';

  /* ======================= Storage ======================= */
  var store = {
    get: function (k, d) { try { var v = localStorage.getItem(k); return v == null ? d : JSON.parse(v); } catch (e) { return d; } },
    set: function (k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* private mode */ } }
  };

  /* ======================= Audio ======================= */
  var audio = { ctx: null, muted: store.get("ff.muted", false) };
  function ac() {
    if (!audio.ctx) { var C = window.AudioContext || window.webkitAudioContext; if (C) audio.ctx = new C(); }
    if (audio.ctx && audio.ctx.state === "suspended") audio.ctx.resume().catch(function () {});
    return audio.ctx;
  }
  function tone(freq, dur, type, gain, delay) {
    if (audio.muted) return;
    var c = ac(); if (!c) return;
    var t0 = c.currentTime + (delay || 0);
    var o = c.createOscillator(), g = c.createGain();
    o.type = type || "sine"; o.frequency.setValueAtTime(freq, t0);
    g.gain.setValueAtTime(0.0001, t0);
    g.gain.exponentialRampToValueAtTime(gain || 0.12, t0 + 0.012);
    g.gain.exponentialRampToValueAtTime(0.0001, t0 + dur);
    o.connect(g); g.connect(c.destination); o.start(t0); o.stop(t0 + dur + 0.05);
  }
  var sfx = {
    split: function () { tone(880, 0.16, "triangle", 0.10); tone(1318, 0.18, "sine", 0.05, 0.03); },
    done: function (combo) { var base = 660 + Math.min(combo || 0, 6) * 40; tone(base, 0.22, "sine", 0.11); tone(base * 1.25, 0.24, "sine", 0.09, 0.08); tone(base * 1.5, 0.34, "sine", 0.08, 0.16); },
    wrong: function () { tone(220, 0.16, "sine", 0.07); },
    escape: function () { tone(196, 0.3, "triangle", 0.07); tone(147, 0.35, "sine", 0.05, 0.1); },
    tick: function () { tone(1200, 0.05, "sine", 0.03); },
    end: function () { [523, 659, 784, 1046].forEach(function (f, i) { tone(f, 0.4, "sine", 0.08, i * 0.11); }); }
  };
  function renderMute() {
    ui.mute.setAttribute("aria-pressed", audio.muted ? "true" : "false");
    ui.mute.setAttribute("aria-label", audio.muted ? "Sound off. Turn sound on" : "Sound on. Turn sound off");
    ui.muteLabel.textContent = audio.muted ? "Muted" : "Sound";
  }

  /* ======================= State ======================= */
  var S = null;
  var settings = { mode: "ms", diff: "core", pacing: "daily" };
  var nextId = 1;

  function setStatus(msg, cls) {
    ui.status.textContent = msg;
    ui.status.classList.toggle("is-warn", cls === "warn");
    ui.status.classList.toggle("is-good", cls === "good");
  }

  function modeLabel() {
    if (settings.mode === "ms") return "Middle School · Prime Factors";
    return "High School · " + (settings.diff === "honors" ? "Honors Non-Monic" : "Core Algebra");
  }
  function pacingLabel(p) { return p === "daily" ? "Daily Sprint" : p === "endless" ? "Endless Arcade" : "Calm Study"; }
  function bestKey() { return "ff.best." + settings.mode + (settings.mode === "hs" ? "." + settings.diff : "") + "." + settings.pacing; }

  function renderBest() {
    var b = store.get(bestKey(), null);
    var txt = b ? "Best " + pacingLabel(settings.pacing) + ": " + b.score + " points, best streak " + b.streak : "No best score yet for this combination on this device.";
    ui.best.textContent = txt;
    var key = chicagoDateKey();
    ui.dailyNote.textContent = "Today’s Daily Sprint: " + prettyDate(key) + " (Central Time). Every player gets the same blocks today.";
  }

  function syncMenu() {
    var m = document.querySelector('input[name="ff-mode"]:checked');
    var p = document.querySelector('input[name="ff-pacing"]:checked');
    var d = document.querySelector('input[name="ff-diff"]:checked');
    settings.mode = m ? m.value : "ms"; settings.pacing = p ? p.value : "daily"; settings.diff = d ? d.value : "core";
    ui.hsDiff.hidden = settings.mode !== "hs";
    ui.diffNote.textContent = settings.diff === "honors"
      ? "Honors: non-monic quadratics such as 2x\u00B2 + 5x + 2, then harder leading coefficients such as 6x\u00B2 + 7x + 2."
      : "Core: monic quadratics, difference of squares, perfect squares, and a common factor first.";
    renderBest();
  }

  /* ======================= Round setup ======================= */
  function startRound() {
    syncMenu();
    ac();
    var pacing = settings.pacing;
    S = {
      mode: settings.mode, diff: settings.diff, pacing: pacing,
      score: 0, streak: 0, bestStreak: 0, level: 1,
      solved: 0, escaped: 0, attempts: 0, correctAttempts: 0, wrongAttempts: 0,
      solveTimes: [], shields: 3, tiles: [], activeId: null,
      elapsed: 0, remaining: 120, lastTs: null, spawnTimer: 0, running: true, paused: false, over: false,
      recap: [], solvedList: [], wave: null, waveIdx: 0, calmCount: 0,
      dateKey: chicagoDateKey(), rng: null, input: freshInput(), digitBuf: "", digitTimer: null, hintsUsed: 0
    };
    if (pacing === "daily") {
      S.wave = buildWave("FF|" + S.dateKey + "|" + S.mode + "|" + (S.mode === "hs" ? S.diff : "ms"), S.mode, S.diff, 90);
      S.rng = mulberry32(hashStr("lanes|" + S.dateKey));
    } else {
      S.rng = mulberry32((Date.now() ^ Math.floor(Math.random() * 1e9)) >>> 0);
    }
    tilesEl.innerHTML = "";
    app.dataset.state = "playing"; app.dataset.mode = S.mode; app.dataset.pacing = pacing;
    ui.menu.hidden = true; ui.summary.hidden = true; ui.banner.hidden = true;
    ui.dockMS.hidden = S.mode !== "ms"; ui.dockHS.hidden = S.mode !== "hs";
    ui.kicker.textContent = modeLabel() + " · " + pacingLabel(pacing);
    ui.statShields.hidden = pacing !== "endless";
    ui.timeLabel.textContent = pacing === "daily" ? "Time Left" : pacing === "endless" ? "Time" : "Blocks";
    ui.hint.hidden = !(S.mode === "ms" && pacing === "calm");
    ui.hsHint.hidden = !(S.mode === "hs" && pacing === "calm");
    ui.pause.disabled = false; ui.pause.setAttribute("aria-pressed", "false"); ui.pauseLabel.textContent = "Pause";
    clearHint();
    renderShields();
    updateHUD();
    if (S.mode === "hs") resetHSBuilder();
    // initial spawns
    var first = pacing === "calm" ? 1 : 2;
    for (var i = 0; i < first; i++) spawnTile(i === 0 ? 0.02 : 0.0, i);
    setStatus(S.mode === "ms" ? "Choose a prime blade that divides the active block evenly." : "Factor the active quadratic, then press Check Factors.");
    S.lastTs = null;
    var hudTop = ui.kicker.getBoundingClientRect().top + window.scrollY - headerOffset();
    window.scrollTo(0, Math.max(0, hudTop));
    requestAnimationFrame(loop);
    if (S.mode === "hs") focusBuilder(false);
  }

  function freshInput() { return { picks: [], k: null, kSign: 1, s: { m: null, p: null, n: null, q: null }, pSign: 1, qSign: 1, current: 0, typed: "" }; }

  function levelFor() {
    if (S.pacing === "daily") return null;
    return Math.min(6, 1 + Math.floor(S.solved / 4));
  }

  function nextProblem() {
    var pr;
    if (S.pacing === "daily") {
      if (S.waveIdx >= S.wave.length) {
        S.wave = S.wave.concat(buildWave("FF|" + S.dateKey + "|" + S.mode + "|" + S.diff + "|x" + S.wave.length, S.mode, S.diff, 60));
      }
      pr = JSON.parse(JSON.stringify(S.wave[S.waveIdx++]));
      S.level = Math.max(S.level, pr.level || 1);
    } else {
      var lvl = levelFor(); S.level = lvl;
      if (S.mode === "ms") pr = makeMS(S.rng, lvl);
      else {
        var kind, tries = 0;
        do { kind = endlessHSKind(S.diff, lvl, S.rng); pr = makeHS(S.rng, kind); tries++; }
        while (tries < 20 && S.tiles.some(function (t) { return t.pr.type === "hs" && t.pr.label === pr.label; }));
      }
    }
    return pr;
  }

  function laneCount() {
    var w = field.clientWidth;
    if (S && S.mode === "hs") return w < 560 ? 2 : w < 900 ? 3 : 4;
    return w < 480 ? 3 : w < 760 ? 4 : 5;
  }

  function spawnTile(yFrac, forceLane) {
    if (!S || S.over) return;
    if (S.pacing === "calm" && S.tiles.length >= 1) return;
    var maxTiles = S.pacing === "calm" ? 1 : Math.min(laneCount() + 1, 3 + Math.floor(S.level / 2));
    if (S.tiles.length >= maxTiles) return;
    var lanes = laneCount();
    var lane, tries = 0, laneTop = [];
    for (var l = 0; l < lanes; l++) laneTop[l] = 1;
    S.tiles.forEach(function (t) { if (t.y < laneTop[t.lane]) laneTop[t.lane] = t.y; });
    if (forceLane != null && forceLane < lanes && laneTop[forceLane] > 0.2) lane = forceLane;
    else {
      var free = [];
      for (var q = 0; q < lanes; q++) if (laneTop[q] > 0.22) free.push(q);
      if (!free.length) return;
      lane = free[Math.floor(S.rng() * free.length)];
    }
    var pr = nextProblem();
    var t = { id: nextId++, pr: pr, lane: lane, lanes: lanes, y: yFrac || 0, value: pr.n, factors: [], mistakes: 0, born: S.elapsed, el: null, done: false };
    var el = document.createElement("button");
    el.type = "button";
    el.className = "ff-tile" + (S.mode === "hs" ? " ff-tile--hs" : "") + (t.id % 2 ? "" : " ff-tile--alt");
    el.dataset.id = String(t.id);
    el.innerHTML = '<span class="ff-tile__val"></span><span class="ff-tile__steps" aria-hidden="true"></span>';
    t.el = el;
    tilesEl.appendChild(el);
    S.tiles.push(t);
    renderTile(t);
    positionTile(t);
    if (S.activeId == null) setActive(t.id);
    else updateActiveStyles();
  }

  function renderTile(t) {
    var v = t.el.querySelector(".ff-tile__val");
    if (t.pr.type === "ms") {
      v.textContent = String(t.value);
      var steps = t.el.querySelector(".ff-tile__steps");
      steps.innerHTML = t.factors.map(function () { return "<i></i>"; }).join("");
      t.el.setAttribute("aria-label", "Block " + t.value + (t.factors.length ? ", factors so far " + t.factors.join(", ") : ""));
    } else {
      v.innerHTML = polyHTML(t.pr.a, t.pr.b, t.pr.c);
      t.el.setAttribute("aria-label", "Block " + t.pr.label.replace(MINUS, "minus ").replace("\u00B2", " squared"));
    }
  }

  function positionTile(t) {
    var W = tilesEl.clientWidth;
    var lanes = laneCount();
    var laneW = W / lanes;
    var lane = Math.min(t.lane, lanes - 1);
    var tw = t.el.offsetWidth || 92, th = t.el.offsetHeight || 64;
    var x = laneW * lane + (laneW - tw) / 2;
    x = Math.max(4, Math.min(W - tw - 4, x));
    var H = tilesEl.clientHeight;
    var y = S.pacing === "calm" ? Math.min(0.28, t.y) : t.y;
    var py = Math.max(0, Math.min(1, y)) * Math.max(0, H - th - 6) + 4;
    var tr = "translate3d(" + x.toFixed(1) + "px," + py.toFixed(1) + "px,0)";
    t.el.style.setProperty("--ff-pos", tr);
    t.el.style.transform = tr;
  }

  function activeTile() { return S ? S.tiles.find(function (t) { return t.id === S.activeId && !t.done; }) : null; }
  function lowestTile() {
    var best = null;
    S.tiles.forEach(function (t) { if (!t.done && (!best || t.y > best.y)) best = t; });
    return best;
  }
  function setActive(id, manual) {
    S.activeId = id; S.manualPick = !!manual;
    updateActiveStyles();
    if (S.mode === "ms") renderChips(); else resetHSBuilder();
  }
  function updateActiveStyles() {
    S.tiles.forEach(function (t) { t.el.classList.toggle("is-active", t.id === S.activeId && !t.done); });
    var a = activeTile();
    var label = a ? (a.pr.type === "ms" ? "Active block: " + a.value + (a.value !== a.pr.n ? " (from " + a.pr.n + ")" : "") : "Active block: " + a.pr.label) : "Active block: none";
    ui.msTarget.textContent = label; ui.hsTarget.textContent = label;
  }
  function retarget() {
    var a = activeTile();
    if (a && S.manualPick) {
      // keep manual selection unless another tile is clearly about to land
      var low = lowestTile();
      if (low && low !== a && low.y > 0.86 && S.pacing !== "calm") { setActive(low.id); return; }
      updateActiveStyles(); return;
    }
    var l = lowestTile();
    if (l && l.id !== S.activeId) setActive(l.id);
    else if (!l) { S.activeId = null; updateActiveStyles(); }
    else updateActiveStyles();
  }

  /* ======================= Loop ======================= */
  function speedFor() {
    // fraction of field height per second
    if (S.pacing === "calm") return 0;
    if (S.pacing === "daily") return 0.034 + Math.min(S.elapsed, 120) * 0.00022 + (S.level - 1) * 0.002;
    return 0.03 + Math.min(S.elapsed, 300) * 0.00016 + (S.level - 1) * 0.004;
  }
  function spawnInterval() {
    if (S.pacing === "calm") return 0.6;
    if (S.pacing === "daily") return Math.max(3.2, 6.2 - S.elapsed * 0.02);
    return Math.max(2.8, 6.0 - S.elapsed * 0.018 - S.level * 0.2);
  }

  function loop(ts) {
    if (!S || S.over) return;
    if (S.lastTs == null) S.lastTs = ts;
    var dt = Math.min(0.1, (ts - S.lastTs) / 1000);
    S.lastTs = ts;
    if (!S.paused && S.running) step(dt);
    requestAnimationFrame(loop);
  }

  function step(dt) {
    S.elapsed += dt;
    if (S.pacing === "daily") {
      S.remaining -= dt;
      if (S.remaining <= 0) { S.remaining = 0; endRound("time"); return; }
    }
    var v = speedFor();
    var toEscape = [];
    S.tiles.forEach(function (t) {
      if (t.done) return;
      if (S.pacing !== "calm") {
        t.y += v * dt;
        if (t.y >= 1) toEscape.push(t);
      }
      positionTile(t);
    });
    toEscape.forEach(escapeTile);
    S.spawnTimer += dt;
    if (S.spawnTimer >= spawnInterval()) { S.spawnTimer = 0; spawnTile(0); }
    if (!S.tiles.filter(function (t) { return !t.done; }).length) spawnTile(0);
    retarget();
    updateHUD();
  }

  function fmtTime(sec) {
    sec = Math.max(0, Math.ceil(sec));
    var m = Math.floor(sec / 60), s = sec % 60;
    return m + ":" + (s < 10 ? "0" : "") + s;
  }
  function renderShields() {
    var h = "";
    for (var i = 0; i < 3; i++) h += '<span class="ff-shield' + (i < S.shields ? "" : " is-lost") + '">' + SVG_SHIELD + "</span>";
    ui.shields.innerHTML = h;
    ui.shields.setAttribute("aria-label", S.shields + " of 3 shields");
  }
  function updateHUD() {
    if (!S) return;
    ui.score.textContent = String(S.score);
    ui.streak.textContent = String(S.streak);
    ui.level.textContent = String(S.level);
    if (S.pacing === "daily") { ui.time.textContent = fmtTime(S.remaining); ui.statTime.classList.toggle("is-urgent", S.remaining <= 15); }
    else if (S.pacing === "endless") { ui.time.textContent = fmtTime(S.elapsed); ui.statTime.classList.remove("is-urgent"); }
    else ui.time.textContent = String(S.solved);
    if (S.pacing === "endless") renderShields();
  }

  /* ======================= Effects ======================= */
  function tileCenter(t) {
    var r = t.el.getBoundingClientRect(), f = tilesEl.getBoundingClientRect();
    return { x: r.left - f.left + r.width / 2, y: r.top - f.top + r.height / 2, top: r.top - f.top };
  }
  function shard(t, text, dir) {
    var c = tileCenter(t);
    var s = document.createElement("span");
    s.className = "ff-shard"; s.innerHTML = text;
    var half = (t.el.offsetWidth || 92) / 2;
    s.style.left = (c.x + (dir || 1) * (half + 14)) + "px"; s.style.top = (c.y - 18) + "px"; s.style.setProperty("--dx", (dir || 1) * 40 + "px");
    tilesEl.appendChild(s);
    setTimeout(function () { s.remove(); }, 800);
  }
  function pop(t, text) {
    var c = tileCenter(t);
    var s = document.createElement("span");
    s.className = "ff-pop"; s.textContent = text;
    s.style.left = c.x + "px"; s.style.top = Math.max(18, c.top - 4) + "px";
    tilesEl.appendChild(s);
    setTimeout(function () { s.remove(); }, 1200);
  }
  function doneLabel(t, html) {
    var c = tileCenter(t);
    var s = document.createElement("span");
    s.className = "ff-done-label"; s.innerHTML = html;
    s.style.left = Math.max(90, Math.min(tilesEl.clientWidth - 90, c.x)) + "px"; s.style.top = Math.max(20, c.top - 18) + "px";
    tilesEl.appendChild(s);
    setTimeout(function () { s.remove(); }, 1400);
  }
  function flashWrong(t) {
    t.el.classList.remove("is-wrong"); void t.el.offsetWidth; t.el.classList.add("is-wrong");
    setTimeout(function () { t.el.classList.remove("is-wrong"); }, 500);
  }

  function removeTile(t, cls) {
    t.done = true;
    t.el.classList.add(cls);
    S.tiles = S.tiles.filter(function (x) { return x !== t; });
    setTimeout(function () { t.el.remove(); }, 750);
    if (S.activeId === t.id) { S.activeId = null; S.manualPick = false; }
  }

  /* ======================= Scoring ======================= */
  function streakBonus() { return Math.min(50, Math.floor(S.streak / 3) * 10); }
  function recordAttempt(ok) { S.attempts++; if (ok) S.correctAttempts++; else S.wrongAttempts++; }

  function solveTile(t, points, labelHTML, recapItem) {
    var secs = S.elapsed - t.born;
    S.solved++; S.solveTimes.push(secs);
    S.streak++; S.bestStreak = Math.max(S.bestStreak, S.streak);
    var bonus = streakBonus();
    var clean = t.mistakes === 0;
    var total = points + bonus + (clean ? 10 : 0);
    S.score += total;
    recapItem.points = total; recapItem.clean = clean; recapItem.secs = secs;
    S.solvedList.push(recapItem);
    pop(t, "+" + total + (bonus ? " streak" : ""));
    doneLabel(t, labelHTML);
    sfx.done(S.streak);
    removeTile(t, "is-done");
    S.manualPick = false;
    updateHUD();
    setTimeout(function () { if (S && !S.over && S.tiles.filter(function (x) { return !x.done; }).length < (S.pacing === "calm" ? 1 : 2)) { spawnTile(0); retarget(); } }, 350);
  }

  function escapeTile(t) {
    S.escaped++; S.streak = 0;
    var item;
    if (t.pr.type === "ms") {
      var full = primeFactors(t.pr.n);
      item = { type: "ms", label: String(t.pr.n), html: String(t.pr.n), steps: msSteps(t.pr.n), answer: t.pr.n + " = " + factText(full), partial: t.factors.slice(), remaining: t.value };
    } else {
      item = { type: "hs", label: t.pr.label, html: polyHTML(t.pr.a, t.pr.b, t.pr.c), steps: hsSteps(t.pr), answer: t.pr.label + " = " + hsAnswerText(t.pr) };
    }
    item.reason = "reached";
    S.recap.push(item);
    sfx.escape();
    removeTile(t, "is-escaped");
    if (S.pacing === "endless") {
      S.shields--;
      renderShields();
      setStatus("A block reached the dam line. Shields left: " + S.shields + ".", "warn");
      if (S.shields <= 0) { endRound("shields"); return; }
    } else {
      setStatus("A block reached the dam line. Its full factorization is in the round summary.", "warn");
    }
    updateHUD();
  }

  function msSteps(n) {
    var steps = [], m = n, f = primeFactors(n), found = [];
    f.forEach(function (p, i) {
      var q = m / p;
      found.push(p);
      if (i < f.length - 1) steps.push(m + " \u00F7 " + p + " = " + q + (isPrime(q) ? ", and " + q + " is prime" : ""));
      m = q;
    });
    steps.push(n + " = " + factText(f));
    return steps;
  }

  /* ======================= Middle school input ======================= */
  function renderChips() {
    var a = activeTile();
    if (!a || a.pr.type !== "ms") { ui.chips.innerHTML = ""; return; }
    if (!a.factors.length) { ui.chips.innerHTML = '<span class="ff-chips__label">Factors found appear here</span>'; return; }
    var h = '<span class="ff-chips__label">' + a.pr.n + " =</span>";
    groupFactors(a.factors).forEach(function (f, i) {
      if (i) h += '<span class="ff-chip ff-chip--sep">' + TIMES + "</span>";
      h += '<span class="ff-chip">' + f.p + (f.e > 1 ? "<sup>" + f.e + "</sup>" : "") + "</span>";
    });
    if (!isPrime(a.value)) h += '<span class="ff-chip ff-chip--sep">' + TIMES + '</span><span class="ff-chip" style="opacity:.75">' + a.value + "</span>";
    ui.chips.innerHTML = h;
  }

  function buildBlades() {
    ui.blades.innerHTML = PRIMES.map(function (p, i) {
      return '<button class="ff-blade" type="button" data-prime="' + p + '" aria-label="Divide by ' + p + '">' + p + "</button>";
    }).join("");
  }

  function applyPrime(p) {
    if (!S || S.over || S.paused || S.mode !== "ms") return;
    var t = activeTile();
    if (!t) { var l = lowestTile(); if (!l) return; setActive(l.id); t = l; }
    clearHint();
    if (t.value % p !== 0) {
      recordAttempt(false); t.mistakes++; S.streak = 0;
      flashWrong(t); sfx.wrong();
      setStatus(p + " does not divide " + t.value + " evenly. " + divisibilityTip(p, t.value), "warn");
      updateHUD();
      return;
    }
    recordAttempt(true);
    var q = t.value / p;
    t.factors.push(p);
    shard(t, String(p), t.factors.length % 2 ? 1 : -1);
    if (isPrime(q)) {
      t.factors.push(q);
      var full = t.factors.slice();
      var pts = 20 + 10 * (full.length - 2) + (t.mistakes === 0 ? 0 : 0);
      t.value = q;
      renderTile(t);
      solveTile(t, pts, t.pr.n + " = " + factHTML(full), { type: "ms", label: String(t.pr.n), html: String(t.pr.n), answer: t.pr.n + " = " + factText(full), steps: msSteps(t.pr.n) });
      setStatus(t.pr.n + " = " + factText(full) + ". Clean factorization.", "good");
      renderChips();
    } else {
      t.value = q;
      S.score += 5;
      renderTile(t);
      t.el.classList.remove("is-split"); void t.el.offsetWidth; t.el.classList.add("is-split");
      sfx.split();
      setStatus(q * p + " \u00F7 " + p + " = " + q + ". Keep going.", "good");
      renderChips(); updateActiveStyles(); updateHUD();
    }
  }
  function divisibilityTip(p, v) {
    if (p === 2) return "Even numbers end in 0, 2, 4, 6, or 8.";
    if (p === 5) return "Multiples of 5 end in 0 or 5.";
    if (p === 3) { var s = String(v).split("").reduce(function (a, d) { return a + Number(d); }, 0); return "The digits of " + v + " add to " + s + ", which is not a multiple of 3."; }
    return "Try another prime blade.";
  }

  function clearHint() {
    document.querySelectorAll(".is-hint").forEach(function (e) { e.classList.remove("is-hint"); });
  }
  function showHintMS() {
    if (!S || S.paused) return;
    var t = activeTile(); if (!t) return;
    S.hintsUsed++;
    clearHint();
    var p = primeFactors(t.value)[0];
    var b = ui.blades.querySelector('[data-prime="' + p + '"]');
    if (b) b.classList.add("is-hint");
    setStatus("Hint: " + p + " divides " + t.value + " evenly, because " + t.value + " \u00F7 " + p + " = " + (t.value / p) + ".");
  }

  /* ======================= High school input ======================= */
  var guideOn = store.get("ff.guide", true);
  function headerOffset() {
    var h = document.querySelector(".site-header");
    var hh = h ? h.getBoundingClientRect().height : 68;
    return Math.round(hh + 14);
  }
  function ensureFieldVisible() {
    var r = field.getBoundingClientRect();
    if (r.bottom < 120 || r.top > window.innerHeight - 80) {
      var hudTop = ui.kicker.getBoundingClientRect().top + window.scrollY - headerOffset();
      window.scrollTo(0, Math.max(0, hudTop));
    }
  }
  function resetHSBuilder() {
    if (!S) return;
    S.input = freshInput();
    renderHSBuilder();
  }
  function renderHSBuilder() {
    var t = activeTile();
    ui.guide.setAttribute("aria-pressed", guideOn ? "true" : "false");
    if (!t || t.pr.type !== "hs") {
      ui.expr.innerHTML = '<span class="ff-expr__src">Waiting for the next block</span>';
      ui.pair.hidden = true; ui.slots.hidden = true; ui.guidePanel.innerHTML = "";
      return;
    }
    var pr = t.pr, inp = S.input;
    ui.hsKind.textContent = pr.kind === "monic" ? "Monic quadratic · find p and q" : pr.kind === "gcf" ? "Common factor first" : "Non-monic quadratic";
    if (pr.kind === "monic") {
      ui.pair.hidden = false; ui.slots.hidden = true;
      var p = inp.picks[0], q = inp.picks[1];
      ui.expr.innerHTML = '<span class="ff-expr__src">' + polyHTML(pr.a, pr.b, pr.c) + '</span><span class="ff-expr__arrow" aria-hidden="true">factors as</span>' +
        '<span class="ff-expr__eq">(x ' + signSlot(p) + " " + numSlot(p) + ")(x " + signSlot(q) + " " + numSlot(q) + ")</span>";
      // tray
      var vals = trayValues(pr);
      ui.tray.innerHTML = vals.map(function (v) {
        var cnt = inp.picks.filter(function (x) { return x === v; }).length;
        return '<button type="button" class="ff-num' + (cnt ? " is-picked" : "") + (cnt > 1 ? " is-picked-2" : "") + '" data-val="' + v + '" aria-pressed="' + (cnt ? "true" : "false") + '">' + (v < 0 ? MINUS : "") + Math.abs(v) + "</button>";
      }).join("");
      renderGuide(pr);
    } else {
      ui.pair.hidden = true; ui.slots.hidden = false;
      renderSlots(pr);
      renderGuide(pr);
    }
  }
  function signSlot(v) { return v == null ? "\u00B1" : v < 0 ? MINUS : "+"; }
  function numSlot(v) { return v == null ? '<span class="ff-slot__ph">?</span>' : String(Math.abs(v)); }

  function trayValues(pr) {
    var c = Math.abs(pr.c), out = [];
    for (var d = 1; d <= c; d++) if (c % d === 0) { out.push(MINUS_NEG(d)); }
    var pos = out.map(function (v) { return Math.abs(v); });
    var neg = pos.map(function (v) { return -v; }).reverse();
    return neg.concat(pos);
  }
  function MINUS_NEG(d) { return d; }

  function slotBtn(key, content, current, filled, sign) {
    return '<button type="button" class="ff-slot' + (current ? " is-current" : "") + (filled ? " is-filled" : "") + (sign ? " is-sign" : "") + '" data-slot="' + key + '">' + content + "</button>";
  }
  function renderSlots(pr) {
    var inp = S.input, h = "";
    if (pr.kind === "gcf") {
      var kv = inp.k;
      ui.expr.innerHTML = '<span class="ff-expr__src">' + polyHTML(pr.a, pr.b, pr.c) + '</span><span class="ff-expr__arrow" aria-hidden="true">factors as</span><span class="ff-expr__eq">' +
        slotBtn("k", kv == null ? '<span class="ff-slot__ph">k</span>' : String(kv), inp.current === 0, kv != null) +
        "(x " + slotBtn("ps", inp.pSign < 0 ? MINUS : "+", inp.current === 1, true, true) + " " + slotBtn("p", inp.s.p == null ? '<span class="ff-slot__ph">?</span>' : String(inp.s.p), inp.current === 2, inp.s.p != null) + ")" +
        "(x " + slotBtn("qs", inp.qSign < 0 ? MINUS : "+", inp.current === 3, true, true) + " " + slotBtn("q", inp.s.q == null ? '<span class="ff-slot__ph">?</span>' : String(inp.s.q), inp.current === 4, inp.s.q != null) + ")" +
        "</span>";
      h = '<span class="ff-slotrow__name">Common factor k, then two binomials</span>';
    } else {
      var s = inp.s;
      ui.expr.innerHTML = '<span class="ff-expr__src">' + polyHTML(pr.a, pr.b, pr.c) + '</span><span class="ff-expr__arrow" aria-hidden="true">factors as</span><span class="ff-expr__eq">' +
        "(" + slotBtn("m", s.m == null ? '<span class="ff-slot__ph">m</span>' : String(s.m), inp.current === 0, s.m != null) + '<span class="ff-fixed">x</span> ' +
        slotBtn("ps", inp.pSign < 0 ? MINUS : "+", inp.current === 1, true, true) + " " + slotBtn("p", s.p == null ? '<span class="ff-slot__ph">p</span>' : String(s.p), inp.current === 2, s.p != null) + ")" +
        "(" + slotBtn("n", s.n == null ? '<span class="ff-slot__ph">n</span>' : String(s.n), inp.current === 3, s.n != null) + '<span class="ff-fixed">x</span> ' +
        slotBtn("qs", inp.qSign < 0 ? MINUS : "+", inp.current === 4, true, true) + " " + slotBtn("q", s.q == null ? '<span class="ff-slot__ph">q</span>' : String(s.q), inp.current === 5, s.q != null) + ")" +
        "</span>";
      h = '<span class="ff-slotrow__name">Tap a slot, then a number. Tap a sign to flip it.</span>';
    }
    ui.slotrow.innerHTML = h;
    var pad = "";
    var maxN = pr.kind === "gcf" ? 9 : 12;
    for (var i = 1; i <= maxN; i++) pad += '<button type="button" class="ff-num" data-pad="' + i + '">' + i + "</button>";
    pad += '<button type="button" class="ff-num ff-num--sign" data-pad="+" aria-label="Positive sign">+</button><button type="button" class="ff-num ff-num--sign" data-pad="-" aria-label="Negative sign">' + MINUS + "</button>";
    ui.pad.innerHTML = pad;
  }

  function slotCount(pr) { return pr.kind === "gcf" ? 5 : 6; }

  function renderGuide(pr) {
    ui.guidePanel.hidden = !guideOn;
    if (!guideOn) return;
    var inp = S.input, h = "";
    if (pr.kind === "monic") {
      var p = inp.picks[0], q = inp.picks[1];
      var have = p != null && q != null;
      h += guideItem("Product", "p " + CDOT + " q", have ? p * q : null, pr.c);
      h += guideItem("Sum", "p + q", have ? p + q : null, pr.b);
    } else if (pr.kind === "gcf") {
      h += '<span class="ff-guide__item"><span class="ff-guide__tag">Guide</span> Look for the greatest common factor first. Then find two numbers that multiply to the last term and add to the middle term inside the parentheses.</span>';
    } else {
      var s = inp.s;
      var filled = s.m != null && s.p != null && s.n != null && s.q != null;
      var e = filled ? expand({ k: 1, m: s.m, p: inp.pSign * s.p, n: s.n, q: inp.qSign * s.q }) : null;
      h += guideItem("x\u00B2 term", "m " + CDOT + " n", e ? e.a : null, pr.a);
      h += guideItem("x term", "m " + CDOT + " q + n " + CDOT + " p", e ? e.b : null, pr.b);
      h += guideItem("Constant", "p " + CDOT + " q", e ? e.c : null, pr.c);
    }
    ui.guidePanel.innerHTML = h;
  }
  function guideItem(tag, formula, got, want) {
    var match = got != null && got === want;
    return '<span class="ff-guide__item' + (match ? " is-match" : "") + '"><span class="ff-guide__tag">' + tag + "</span> " + formula + " = <strong>" + (got == null ? "?" : signed(got, true)) + "</strong> <span>needs " + signed(want, true) + "</span></span>";
  }

  function pickTray(v) {
    if (!S || S.paused) return;
    var inp = S.input;
    var idx = inp.picks.indexOf(v);
    if (inp.picks.length >= 2) {
      // if value already picked once and not twice, allow second copy for perfect squares
      if (idx >= 0 && inp.picks[0] !== inp.picks[1]) { inp.picks = [v, v]; }
      else inp.picks = [v];
    } else if (idx >= 0 && inp.picks.length === 1) {
      inp.picks.push(v); // perfect square: same chip twice
    } else inp.picks.push(v);
    sfx.tick();
    renderHSBuilder();
  }

  function setSlotValue(val) {
    var t = activeTile(); if (!t) return;
    var pr = t.pr, inp = S.input;
    var c = inp.current;
    if (pr.kind === "gcf") {
      if (c === 0) inp.k = val;
      else if (c === 1) { inp.pSign = 1; c = 2; inp.s.p = val; inp.lastConst = "p"; }
      else if (c === 2) { inp.s.p = val; inp.lastConst = "p"; }
      else if (c === 3) { inp.qSign = 1; c = 4; inp.s.q = val; inp.lastConst = "q"; }
      else { inp.s.q = val; inp.lastConst = "q"; }
    } else {
      if (c === 0) inp.s.m = val;
      else if (c === 1) { inp.pSign = 1; c = 2; inp.s.p = val; inp.lastConst = "p"; }
      else if (c === 2) { inp.s.p = val; inp.lastConst = "p"; }
      else if (c === 3) inp.s.n = val;
      else if (c === 4) { inp.qSign = 1; c = 5; inp.s.q = val; inp.lastConst = "q"; }
      else { inp.s.q = val; inp.lastConst = "q"; }
    }
    inp.current = Math.min(slotCount(pr) - 1, c + 1);
    sfx.tick();
    renderHSBuilder();
  }
  function setSlotSign(sign) {
    var t = activeTile(); if (!t) return;
    var pr = t.pr, inp = S.input, c = inp.current;
    // The pad's + and - apply to the constant most recently entered; sign slots in the preview can also be tapped directly.
    if (inp.lastConst === "p") inp.pSign = sign;
    else if (inp.lastConst === "q") inp.qSign = sign;
    else if (c === 1 || c === 2) inp.pSign = sign;
    else if (pr.kind === "gcf" ? (c === 3 || c === 4) : (c === 4 || c === 5)) inp.qSign = sign;
    else return;
    renderHSBuilder();
  }
  function toggleSignSlot(key) {
    var inp = S.input;
    if (key === "ps") inp.pSign = -inp.pSign; else if (key === "qs") inp.qSign = -inp.qSign;
    renderHSBuilder();
  }

  function hsAnswerFromInput(pr) {
    var inp = S.input;
    if (pr.kind === "monic") return { p: inp.picks[0], q: inp.picks.length > 1 ? inp.picks[1] : null };
    if (pr.kind === "gcf") return { k: inp.k, p: inp.s.p == null ? null : inp.pSign * inp.s.p, q: inp.s.q == null ? null : inp.qSign * inp.s.q };
    return { s: { m: inp.s.m, p: inp.s.p == null ? null : inp.pSign * inp.s.p, n: inp.s.n, q: inp.s.q == null ? null : inp.qSign * inp.s.q } };
  }

  function checkHSInput() {
    if (!S || S.over || S.paused || S.mode !== "hs") return;
    var t = activeTile(); if (!t) return;
    var pr = t.pr;
    var ans = hsAnswerFromInput(pr);
    var r = checkHS(pr, ans);
    clearHint();
    if (r.reason === "incomplete") { setStatus("Fill in every part of the factors before checking.", "warn"); return; }
    if (r.ok) {
      recordAttempt(true);
      var pts = pr.kind === "monic" ? 40 : pr.kind === "gcf" ? 50 : 60;
      var ansText = pr.label + " = " + hsAnswerText(pr);
      solveTile(t, pts, polyHTML(pr.a, pr.b, pr.c) + " = " + hsAnswerText(pr), { type: "hs", label: pr.label, html: polyHTML(pr.a, pr.b, pr.c), answer: ansText, steps: hsSteps(pr) });
      setStatus(ansText + ". Correct.", "good");
      return;
    }
    recordAttempt(false); t.mistakes++; S.streak = 0;
    flashWrong(t); sfx.wrong();
    var g = r.got;
    if (r.partial) setStatus("Those binomials expand correctly, but " + Math.abs(hsAnswerFromInput(pr).k) + " is not the greatest common factor. Look for the largest factor shared by every term.", "warn");
    else if (g) setStatus("Not quite. Your factors expand to " + polyText(g.a, g.b, g.c) + ". The block shows " + pr.label + ".", "warn");
    else setStatus("Not quite. Check your factors and try again.", "warn");
    updateHUD();
  }

  function showHintHS() {
    if (!S || S.paused) return;
    var t = activeTile(); if (!t) return;
    var pr = t.pr;
    S.hintsUsed++;
    clearHint();
    var steps = hsSteps(pr);
    if (pr.kind === "monic") {
      var f = pr.f;
      ui.tray.querySelectorAll(".ff-num").forEach(function (b) { var v = Number(b.dataset.val); if (v === f.p || v === f.q) b.classList.add("is-hint"); });
    }
    setStatus("Hint: " + steps[0] + (steps[1] && pr.kind !== "monic" ? " " + steps[1] : ""));
  }

  function focusBuilder(force) {
    if (S && S.mode === "hs" && window.matchMedia("(pointer: fine)").matches) { /* keep focus where it is */ }
  }

  /* ======================= Pause / end ======================= */
  function setPaused(p) {
    if (!S || S.over || app.dataset.state !== "playing") return;
    S.paused = p;
    ui.pause.setAttribute("aria-pressed", p ? "true" : "false");
    ui.pauseLabel.textContent = p ? "Resume" : "Pause";
    ui.banner.hidden = !p;
    if (p) { ui.bannerTitle.textContent = "Paused"; ui.bannerText.textContent = "Press Space or P to resume."; ui.resume.focus(); }
    else { S.lastTs = null; }
  }

  function endRound(reason) {
    if (!S || S.over) return;
    S.over = true; S.running = false;
    // unfinished tiles at time-up are listed as unfinished (not missed) with full recap
    if (reason === "time" || reason === "quit") {
      S.tiles.forEach(function (t) {
        if (t.done) return;
        var item;
        if (t.pr.type === "ms") item = { type: "ms", label: String(t.pr.n), html: String(t.pr.n), steps: msSteps(t.pr.n), answer: t.pr.n + " = " + factText(primeFactors(t.pr.n)) };
        else item = { type: "hs", label: t.pr.label, html: polyHTML(t.pr.a, t.pr.b, t.pr.c), steps: hsSteps(t.pr), answer: t.pr.label + " = " + hsAnswerText(t.pr) };
        item.reason = "unfinished";
        if (reason === "time") S.recap.push(item);
      });
    }
    tilesEl.innerHTML = "";
    ui.banner.hidden = true;
    sfx.end();
    showSummary(reason);
  }

  function accuracy() { return S.attempts ? Math.round((S.correctAttempts / S.attempts) * 100) : 100; }
  function avgSpeed() { return S.solveTimes.length ? S.solveTimes.reduce(function (a, b) { return a + b; }, 0) / S.solveTimes.length : 0; }

  function showSummary(reason) {
    app.dataset.state = "over";
    var key = bestKey();
    var prev = store.get(key, null);
    var isBest = !prev || S.score > prev.score;
    store.set(key, { score: Math.max(S.score, prev ? prev.score : 0), streak: Math.max(S.bestStreak, prev ? prev.streak : 0) });
    var title = reason === "time" ? "Time Is Up" : reason === "shields" ? "All Three Shields Used" : "Round Ended";
    $("ff-sum-kicker").textContent = modeLabel() + " · " + pacingLabel(S.pacing);
    $("ff-sum-title").textContent = title;
    $("ff-sum-meta").textContent = (S.pacing === "daily" ? "Daily Sprint for " + prettyDate(S.dateKey) + " (Central Time). " : "") + "Solved " + S.solved + " block" + (S.solved === 1 ? "" : "s") + ".";
    var avg = avgSpeed();
    $("ff-sum-grid").innerHTML =
      sumCell("Score", S.score) + sumCell("Accuracy", accuracy() + "%") + sumCell("Best Streak", S.bestStreak) + sumCell("Average Speed", avg ? avg.toFixed(1) + " s" : "n/a");
    $("ff-sum-best").textContent = isBest ? "New personal best for this mode on this device." : "Personal best for this mode: " + Math.max(prev.score, S.score) + " points, best streak " + Math.max(prev.streak, S.bestStreak) + ".";

    var missed = S.recap;
    var html = "";
    if (!missed.length) {
      html = '<p class="ff-recap__none">Every block was factored before it reached the dam line. Well done.</p>';
      if (S.solvedList.length) {
        html += '<ul class="ff-recap__list" style="margin-top:8px">' + S.solvedList.slice(-6).map(recapLI.bind(null, true)).join("") + "</ul>";
      }
    } else {
      html = '<ul class="ff-recap__list">' + missed.map(recapLI.bind(null, false)).join("") + "</ul>";
    }
    $("ff-recap").innerHTML = html;
    ui.shareText.value = shareCard();
    ui.copyStatus.textContent = "";
    ui.summary.hidden = false;
    ui.again.focus();
  }
  function sumCell(k, v) { return "<div><dt>" + k + "</dt><dd>" + v + "</dd></div>"; }
  function recapLI(solved, it) {
    var tag = solved ? '<span class="ff-recap__tag ff-recap__tag--ok">Solved</span>' : '<span class="ff-recap__tag ff-recap__tag--miss">' + (it.reason === "unfinished" ? "Unfinished" : "Reached the Line") + "</span>";
    var partial = !solved && it.partial && it.partial.length ? '<p class="ff-recap__steps" style="padding:0">You had found: ' + it.partial.join(" " + TIMES + " ") + ", with " + it.remaining + " left.</p>" : "";
    return '<li class="ff-recap__item"><div class="ff-recap__head"><span>' + it.html + "</span>" + tag + "</div>" + partial +
      '<ol class="ff-recap__steps">' + it.steps.map(function (s) { return "<li>" + supHTML(s) + "</li>"; }).join("") + "</ol></li>";
  }
  function supHTML(s) {
    return s.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/([\u00B2\u00B3\u2074-\u2079])/g, function (ch) {
      var map = { "\u00B2": 2, "\u00B3": 3, "\u2074": 4, "\u2075": 5, "\u2076": 6, "\u2077": 7, "\u2078": 8, "\u2079": 9 };
      return "<sup>" + map[ch] + "</sup>";
    });
  }

  function shareCard() {
    var lines = [];
    lines.push("Falling Factors | Fox Valley Daily Digest");
    lines.push(modeLabel().replace(" · ", " - ") + " | " + pacingLabel(S.pacing) + (S.pacing === "daily" ? " | " + prettyDate(S.dateKey) : ""));
    lines.push("Score: " + S.score + "   Solved: " + S.solved + "   Accuracy: " + accuracy() + "%");
    lines.push("Best streak: " + S.bestStreak + "   Average speed: " + (avgSpeed() ? avgSpeed().toFixed(1) + " s per block" : "n/a"));
    lines.push("Play: foxvalleydailydigest.com/games/falling-factors/");
    return lines.join("\n");
  }

  function copyShare() {
    var text = ui.shareText.value;
    function done() { ui.copyStatus.textContent = "Score card copied."; }
    function fallback() {
      ui.shareText.focus(); ui.shareText.select();
      var ok = false;
      try { ok = document.execCommand("copy"); } catch (e) { ok = false; }
      ui.copyStatus.textContent = ok ? "Score card copied." : "Select the score card text and copy it.";
    }
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, fallback);
    else fallback();
  }

  function showMenu() {
    if (S) { S.over = true; S.running = false; }
    tilesEl.innerHTML = "";
    ui.summary.hidden = true; ui.banner.hidden = true; ui.menu.hidden = false;
    app.dataset.state = "menu";
    renderBest();
    setStatus("Choose a level and a pace, then press Start Round.");
  }

  /* ======================= Keyboard ======================= */
  function inField(e) {
    var el = e.target;
    return el && (el.tagName === "TEXTAREA" || (el.tagName === "INPUT" && el.type !== "radio"));
  }
  document.addEventListener("keydown", function (e) {
    if (inField(e)) return;
    var playing = S && !S.over && app.dataset.state === "playing";
    if (e.key === " " || e.key === "Spacebar" || e.key === "p" || e.key === "P") {
      if (playing) {
        if (e.key === " " && e.target && e.target.tagName === "BUTTON" && e.target.id !== "ff-pause" && e.target.id !== "ff-resume" && S.paused === false && false) return;
        e.preventDefault(); setPaused(!S.paused); return;
      }
    }
    if (!playing || S.paused) return;
    if (e.key === "Escape") { setPaused(true); return; }
    if (e.key === "Tab" && !e.shiftKey && S.tiles.length > 1 && !(e.target && e.target.closest && e.target.closest(".ff-dock--hs"))) {
      e.preventDefault();
      var live = S.tiles.filter(function (t) { return !t.done; }).sort(function (a, b) { return b.y - a.y; });
      var i = live.findIndex(function (t) { return t.id === S.activeId; });
      var nx = live[(i + 1) % live.length];
      setActive(nx.id, true);
      return;
    }
    if (e.key === "m" || e.key === "M") { toggleMute(); return; }
    if (S.mode === "ms") handleMSKey(e);
    else handleHSKey(e);
  });

  function handleMSKey(e) {
    if (/^[0-9]$/.test(e.key)) {
      e.preventDefault();
      var d = e.key;
      clearTimeout(S.digitTimer);
      if (S.digitBuf === "1") {
        var two = Number("1" + d);
        S.digitBuf = "";
        if (two === 11 || two === 13) applyPrime(two);
        else if (PRIMES.indexOf(Number(d)) >= 0) applyPrime(Number(d));
        return;
      }
      if (d === "1") {
        S.digitBuf = "1";
        ui.blades.querySelector('[data-prime="11"]').classList.add("is-pending");
        ui.blades.querySelector('[data-prime="13"]').classList.add("is-pending");
        S.digitTimer = setTimeout(function () {
          S.digitBuf = "";
          ui.blades.querySelectorAll(".is-pending").forEach(function (b) { b.classList.remove("is-pending"); });
        }, 900);
        return;
      }
      if (PRIMES.indexOf(Number(d)) >= 0) { applyPrime(Number(d)); return; }
      // positional shortcuts: 4 -> 7, 6 -> 13
      var pos = { "4": 7, "6": 13 }[d];
      if (pos) applyPrime(pos);
      return;
    }
    if (e.key === "h" || e.key === "H") { if (S.pacing === "calm") showHintMS(); }
  }

  function handleHSKey(e) {
    var t = activeTile(); if (!t) return;
    var pr = t.pr, inp = S.input;
    if (e.key === "Enter") {
      if (e.target && e.target.tagName === "BUTTON" && !e.target.classList.contains("ff-slot") && !e.target.classList.contains("ff-num") && !e.target.classList.contains("ff-tile")) return;
      e.preventDefault(); checkHSInput(); return;
    }
    if (e.key === "Backspace" || e.key === "Delete") { e.preventDefault(); S.input = freshInput(); renderHSBuilder(); return; }
    if (pr.kind === "monic") {
      if (/^[0-9]$/.test(e.key)) {
        e.preventDefault();
        inp.typed = (inp.typed + e.key).slice(-2);
        var v = Number(inp.typed) * (inp.typedSign || 1);
        if (inp.picks.length >= 2) inp.picks = [];
        if (inp.typingIndex == null || inp.picks.length === 0) { inp.picks = [v]; inp.typingIndex = 0; }
        else { inp.picks[inp.typingIndex] = v; }
        renderHSBuilder();
        return;
      }
      if (e.key === "-" || e.key === "_" || e.key === "\u2212") {
        e.preventDefault();
        inp.typedSign = (inp.typedSign || 1) * -1;
        if (inp.typingIndex != null && inp.picks[inp.typingIndex] != null) inp.picks[inp.typingIndex] = -inp.picks[inp.typingIndex];
        renderHSBuilder(); return;
      }
      if (e.key === " " || e.key === "," || e.key === "ArrowRight") {
        e.preventDefault(); inp.typed = ""; inp.typedSign = 1; inp.typingIndex = Math.min(1, inp.picks.length); if (inp.typingIndex === 1 && inp.picks.length === 1) inp.picks.push(null);
        if (inp.picks[1] === null) inp.picks.pop();
        inp.typingIndex = inp.picks.length;
        return;
      }
    } else {
      var n = slotCount(pr);
      if (e.key === "ArrowRight" || e.key === "ArrowLeft") {
        e.preventDefault();
        inp.current = (inp.current + (e.key === "ArrowRight" ? 1 : n - 1)) % n; inp.typed = "";
        renderHSBuilder(); return;
      }
      if (e.key === "-" || e.key === "\u2212") { e.preventDefault(); setSlotSign(-1); return; }
      if (e.key === "+" || e.key === "=") { e.preventDefault(); setSlotSign(1); return; }
      if (/^[0-9]$/.test(e.key)) {
        e.preventDefault();
        inp.typed = (inp.typed || "") + e.key;
        var num = Number(inp.typed.slice(-2));
        if (num === 0) { inp.typed = ""; return; }
        // write without advancing automatically when the number could be two digits
        var c = inp.current;
        writeSlotNoAdvance(num);
        if (inp.typed.length >= 2 || num * 10 > 12) { inp.typed = ""; inp.current = Math.min(n - 1, nextSlot(pr, c)); }
        renderHSBuilder();
        return;
      }
    }
    if (e.key === "h" || e.key === "H") { if (S.pacing === "calm") showHintHS(); }
  }
  function nextSlot(pr, c) {
    // skip sign slots when advancing
    var nx = c + 1;
    if (pr.kind === "gcf") { if (nx === 1) nx = 2; if (nx === 3) nx = 4; }
    else { if (nx === 1) nx = 2; if (nx === 4) nx = 5; }
    return nx;
  }
  function writeSlotNoAdvance(val) {
    var t = activeTile(); var pr = t.pr, inp = S.input, c = inp.current;
    if (pr.kind === "gcf") { if (c === 0) inp.k = val; else if (c <= 2) { inp.s.p = val; inp.lastConst = "p"; } else { inp.s.q = val; inp.lastConst = "q"; } }
    else { if (c === 0) inp.s.m = val; else if (c <= 2) { inp.s.p = val; inp.lastConst = "p"; } else if (c === 3) inp.s.n = val; else { inp.s.q = val; inp.lastConst = "q"; } }
  }

  function toggleMute() {
    audio.muted = !audio.muted; store.set("ff.muted", audio.muted); renderMute();
    if (!audio.muted) sfx.tick();
  }

  /* ======================= Events ======================= */
  buildBlades();
  renderMute();
  document.querySelectorAll('input[name="ff-mode"], input[name="ff-pacing"], input[name="ff-diff"]').forEach(function (r) { r.addEventListener("change", syncMenu); });
  syncMenu();

  ui.start.addEventListener("click", startRound);
  ui.pause.addEventListener("click", function () { if (S) setPaused(!S.paused); });
  ui.resume.addEventListener("click", function () { setPaused(false); });
  ui.mute.addEventListener("click", toggleMute);
  ui.quit.addEventListener("click", function () { if (S && !S.over && app.dataset.state === "playing") endRound("quit"); else showMenu(); });
  ui.again.addEventListener("click", startRound);
  ui.menuBtn.addEventListener("click", showMenu);
  ui.copy.addEventListener("click", copyShare);
  ui.hint.addEventListener("click", showHintMS);
  ui.hsHint.addEventListener("click", showHintHS);
  ui.guide.addEventListener("click", function () { guideOn = !guideOn; store.set("ff.guide", guideOn); renderHSBuilder(); });
  ui.check.addEventListener("click", checkHSInput);
  ui.clear.addEventListener("click", function () { if (S) { S.input = freshInput(); renderHSBuilder(); } });

  ui.blades.addEventListener("click", function (e) {
    var b = e.target.closest(".ff-blade"); if (!b) return;
    applyPrime(Number(b.dataset.prime));
  });
  tilesEl.addEventListener("click", function (e) {
    var el = e.target.closest(".ff-tile"); if (!el || !S || S.paused) return;
    var id = Number(el.dataset.id);
    if (S.tiles.some(function (t) { return t.id === id && !t.done; })) setActive(id, true);
  });
  ui.tray.addEventListener("click", function (e) {
    var b = e.target.closest(".ff-num"); if (!b || !S || S.paused) return;
    S.input.typed = ""; S.input.typedSign = 1;
    pickTray(Number(b.dataset.val));
  });
  ui.expr.addEventListener("click", function (e) {
    var b = e.target.closest(".ff-slot"); if (!b || !S || S.paused) return;
    var t = activeTile(); if (!t) return;
    var key = b.dataset.slot, pr = t.pr, inp = S.input;
    if (key === "ps" || key === "qs") { toggleSignSlot(key); return; }
    var map = pr.kind === "gcf" ? { k: 0, p: 2, q: 4 } : { m: 0, p: 2, n: 3, q: 5 };
    inp.current = map[key]; inp.typed = "";
    renderHSBuilder();
  });
  ui.pad.addEventListener("click", function (e) {
    var b = e.target.closest(".ff-num"); if (!b || !S || S.paused) return;
    var v = b.dataset.pad;
    S.input.typed = "";
    if (v === "+") setSlotSign(1);
    else if (v === "-") setSlotSign(-1);
    else setSlotValue(Number(v));
  });

  window.addEventListener("resize", function () { if (S && !S.over) S.tiles.forEach(positionTile); });
  document.addEventListener("visibilitychange", function () { if (document.hidden && S && !S.over && app.dataset.state === "playing" && !S.paused) setPaused(true); });

  // Test hooks (read-only inspection plus deterministic controls for automated checks)
  window.FF_GAME = {
    state: function () { return S; },
    start: startRound, end: endRound, applyPrime: applyPrime, check: checkHSInput,
    active: activeTile
  };
})();
