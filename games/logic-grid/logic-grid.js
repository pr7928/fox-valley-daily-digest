/* Daily Logic Grid Pack — Fox Valley Daily Digest
   Guided Sudoku, Star Battle, and Hitori with teaching-style hints.
   Puzzle bank: puzzles.js (every puzzle verified to have exactly one solution). */
(function () {
  "use strict";

  var BANK = window.LG_PUZZLES || {};
  var STORE_KEY = "fvdd.logicGrid.v1";
  var EPOCH = "2026-12-23";
  var SITE_URL = "foxvalleydailydigest.com/games/logic-grid/";

  var VARIANTS = {
    sudoku6: { game: "sudoku", n: 6, label: "6 x 6 Warmup", short: "6 x 6", card: "Guided Sudoku 6x6" },
    sudoku9: { game: "sudoku", n: 9, label: "9 x 9 Classic", short: "9 x 9", card: "Guided Sudoku 9x9" },
    star6: { game: "star", n: 6, k: 1, label: "6 x 6, 1 Star", short: "6 x 6", card: "Star Battle 6x6 (1 star)" },
    star8: { game: "star", n: 8, k: 2, label: "8 x 8, 2 Stars", short: "8 x 8", card: "Star Battle 8x8 (2 stars)" },
    hitori5: { game: "hitori", n: 5, label: "5 x 5 Warmup", short: "5 x 5", card: "Hitori 5x5" },
    hitori7: { game: "hitori", n: 7, label: "7 x 7 Standard", short: "7 x 7", card: "Hitori 7x7" }
  };
  var GAME_VARIANTS = { sudoku: ["sudoku6", "sudoku9"], star: ["star6", "star8"], hitori: ["hitori5", "hitori7"] };
  var GAME_NAMES = { sudoku: "Guided Sudoku", star: "Star Battle", hitori: "Hitori" };

  /* ---------------- SVG marks ---------------- */
  var STAR_SVG = '<svg class="lg-star" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 2.6l2.83 5.94 6.52.84-4.79 4.49 1.22 6.46L12 17.16l-5.78 3.17 1.22-6.46-4.79-4.49 6.52-.84z"/></svg>';
  var CROSS_SVG = '<svg class="lg-cross" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6 6 18"/></svg>';

  /* ---------------- DOM ---------------- */
  var $ = function (id) { return document.getElementById(id); };
  var boardEl = $("lg-board");
  var statusEl = $("lg-status");
  var controlsEl = $("lg-controls");
  var sizesEl = $("lg-sizes");
  var hintEl = $("lg-hint");

  /* ---------------- Storage ---------------- */
  var store = loadStore();
  function loadStore() {
    var s = null;
    try { s = JSON.parse(localStorage.getItem(STORE_KEY) || "null"); } catch (e) { s = null; }
    if (!s || typeof s !== "object") s = {};
    s.sessions = s.sessions || {};
    s.streaks = s.streaks || {};
    s.practice = s.practice || {};
    s.prefs = s.prefs || {};
    s.lastVariant = s.lastVariant || {};
    if (typeof s.prefs.hideTimer !== "boolean") s.prefs.hideTimer = false;
    if (typeof s.prefs.conflicts !== "boolean") s.prefs.conflicts = true;
    if (typeof s.prefs.notes !== "boolean") s.prefs.notes = false;
    return s;
  }
  function saveStore() {
    try {
      var keys = Object.keys(store.sessions);
      if (keys.length > 80) {
        keys.sort(function (a, b) { return (store.sessions[a].t || 0) - (store.sessions[b].t || 0); });
        keys.slice(0, keys.length - 80).forEach(function (k) { delete store.sessions[k]; });
      }
      localStorage.setItem(STORE_KEY, JSON.stringify(store));
    } catch (e) { /* storage unavailable: play on without saving */ }
  }

  /* ---------------- Dates (America/Chicago) ---------------- */
  function chicagoToday() {
    try {
      var parts = new Intl.DateTimeFormat("en-US", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(new Date());
      var o = {};
      parts.forEach(function (p) { o[p.type] = p.value; });
      return o.year + "-" + o.month + "-" + o.day;
    } catch (e) {
      var d = new Date();
      return d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate());
    }
  }
  function pad(n) { return (n < 10 ? "0" : "") + n; }
  function dayNum(iso) { var p = iso.split("-").map(Number); return Math.round(Date.UTC(p[0], p[1] - 1, p[2]) / 86400000); }
  function prettyDate(iso) {
    var p = iso.split("-").map(Number);
    var d = new Date(Date.UTC(p[0], p[1] - 1, p[2], 12));
    try { return new Intl.DateTimeFormat("en-US", { weekday: "long", month: "long", day: "numeric", year: "numeric", timeZone: "UTC" }).format(d); }
    catch (e) { return iso; }
  }
  function hashStr(s) { var h = 2166136261; for (var i = 0; i < s.length; i++) { h ^= s.charCodeAt(i); h = Math.imul(h, 16777619); } return h >>> 0; }

  /* ---------------- App state ---------------- */
  var today = chicagoToday();
  var app = {
    game: "sudoku",
    variant: "sudoku6",
    mode: "daily",
    practiceIdx: {},
    session: null,
    key: "",
    puzzle: null,
    selected: 0,
    undo: [],
    redo: [],
    hint: null,
    starTool: "cycle",
    hitoriTool: "cycle",
    drag: null
  };

  /* ---------------- Puzzle selection ---------------- */
  function dailyIndex(variant, date) {
    var bank = BANK[variant] || [];
    if (!bank.length) return 0;
    var off = hashStr(variant) % bank.length;
    var d = dayNum(date) - dayNum(EPOCH);
    return ((d + off) % bank.length + bank.length) % bank.length;
  }
  function puzzleNumber(date) { return dayNum(date) - dayNum(EPOCH) + 1; }

  function sessionKey(variant, mode) {
    if (mode === "daily") return variant + "|daily|" + today;
    var idx = app.practiceIdx[variant] || 0;
    return variant + "|practice|" + idx;
  }

  function newSession(variant, mode, pIdx) {
    var V = VARIANTS[variant];
    var N = V.n * V.n;
    var s = { t: Date.now(), elapsed: 0, hints: 0, solved: false, solvedTime: null, pIdx: pIdx };
    if (V.game === "sudoku") {
      var p = BANK[variant][pIdx].p;
      s.values = []; s.notes = []; s.given = [];
      for (var i = 0; i < N; i++) { var v = +p[i]; s.values.push(v); s.given.push(v !== 0); s.notes.push(0); }
    } else {
      s.marks = [];
      for (var j = 0; j < N; j++) s.marks.push(0);
    }
    return s;
  }

  function loadCurrent() {
    today = chicagoToday();
    var variant = app.variant;
    var bank = BANK[variant] || [];
    var pIdx;
    if (app.mode === "daily") pIdx = dailyIndex(variant, today);
    else {
      if (typeof app.practiceIdx[variant] !== "number") app.practiceIdx[variant] = typeof store.practice[variant] === "number" ? store.practice[variant] : 0;
      pIdx = ((app.practiceIdx[variant] % bank.length) + bank.length) % bank.length;
    }
    app.key = sessionKey(variant, app.mode);
    var saved = store.sessions[app.key];
    if (saved && saved.pIdx === pIdx && validSession(saved, variant)) app.session = saved;
    else { app.session = newSession(variant, app.mode, pIdx); store.sessions[app.key] = app.session; }
    app.puzzle = bank[pIdx];
    app.selected = 0;
    app.undo = []; app.redo = [];
    clearHint();
    buildBoard();
    buildControls();
    renderAll();
  }
  function validSession(s, variant) {
    var N = VARIANTS[variant].n * VARIANTS[variant].n;
    if (VARIANTS[variant].game === "sudoku") return Array.isArray(s.values) && s.values.length === N && Array.isArray(s.notes) && s.notes.length === N;
    return Array.isArray(s.marks) && s.marks.length === N;
  }
  function persist() { app.session.t = Date.now(); store.sessions[app.key] = app.session; saveStore(); }

  /* ---------------- Geometry helpers ---------------- */
  function rc(i, n) { return [Math.floor(i / n), i % n]; }
  function cellName(i, n) { var p = rc(i, n); return "row " + (p[0] + 1) + ", column " + (p[1] + 1); }
  function CellName(i, n) { var s = cellName(i, n); return s.charAt(0).toUpperCase() + s.slice(1); }
  function neighbors4(i, n) {
    var r = Math.floor(i / n), c = i % n, out = [];
    if (r > 0) out.push(i - n); if (r < n - 1) out.push(i + n);
    if (c > 0) out.push(i - 1); if (c < n - 1) out.push(i + 1);
    return out;
  }
  function neighbors8(i, n) {
    var r = Math.floor(i / n), c = i % n, out = [];
    for (var dr = -1; dr <= 1; dr++) for (var dc = -1; dc <= 1; dc++) {
      if (!dr && !dc) continue;
      var rr = r + dr, cc = c + dc;
      if (rr >= 0 && rr < n && cc >= 0 && cc < n) out.push(rr * n + cc);
    }
    return out;
  }
  function listJoin(arr) {
    if (arr.length <= 1) return arr.join("");
    if (arr.length === 2) return arr[0] + " and " + arr[1];
    return arr.slice(0, -1).join(", ") + ", and " + arr[arr.length - 1];
  }
  function numberWord(k) { return ["zero", "one", "two", "three", "four", "five", "six", "seven", "eight", "nine"][k] || String(k); }

  /* ---------------- Undo ---------------- */
  function snapshot() {
    var s = app.session;
    return JSON.stringify({ values: s.values, notes: s.notes, marks: s.marks });
  }
  function restore(str) {
    var o = JSON.parse(str), s = app.session;
    if (o.values) s.values = o.values;
    if (o.notes) s.notes = o.notes;
    if (o.marks) s.marks = o.marks;
  }
  function pushUndo() { app.undo.push(snapshot()); if (app.undo.length > 200) app.undo.shift(); app.redo = []; }
  function undo() {
    if (!app.undo.length || app.session.solved) return;
    app.redo.push(snapshot()); restore(app.undo.pop()); clearHint(); persist(); renderAll();
  }
  function redo() {
    if (!app.redo.length || app.session.solved) return;
    app.undo.push(snapshot()); restore(app.redo.pop()); clearHint(); persist(); renderAll();
  }

  /* ======================= SUDOKU ======================= */
  function sudokuGeom(n) {
    var bh = n === 6 ? 2 : 3, bw = 3;
    var rows = [], cols = [], boxes = [];
    for (var r = 0; r < n; r++) { var u = []; for (var c = 0; c < n; c++) u.push(r * n + c); rows.push(u); }
    for (var c2 = 0; c2 < n; c2++) { var u2 = []; for (var r2 = 0; r2 < n; r2++) u2.push(r2 * n + c2); cols.push(u2); }
    for (var br = 0; br < n; br += bh) for (var bc = 0; bc < n; bc += bw) {
      var b = [];
      for (var i = 0; i < bh; i++) for (var j = 0; j < bw; j++) b.push((br + i) * n + bc + j);
      boxes.push(b);
    }
    return { rows: rows, cols: cols, boxes: boxes, bh: bh, bw: bw };
  }
  function boxIndex(i, n) {
    var g = sudokuGeom(n), p = rc(i, n);
    return Math.floor(p[0] / g.bh) * (n / g.bw) + Math.floor(p[1] / g.bw);
  }
  function sudokuPeers(i, n) {
    var g = sudokuGeom(n), p = rc(i, n), set = {};
    g.rows[p[0]].concat(g.cols[p[1]], g.boxes[boxIndex(i, n)]).forEach(function (x) { if (x !== i) set[x] = 1; });
    return Object.keys(set).map(Number);
  }
  function sudokuConflicts() {
    var n = VARIANTS[app.variant].n, v = app.session.values, bad = {};
    var g = sudokuGeom(n);
    g.rows.concat(g.cols, g.boxes).forEach(function (u) {
      for (var a = 0; a < u.length; a++) for (var b = a + 1; b < u.length; b++) {
        if (v[u[a]] && v[u[a]] === v[u[b]]) { bad[u[a]] = 1; bad[u[b]] = 1; }
      }
    });
    return bad;
  }
  function sudokuSolved() {
    var v = app.session.values;
    if (v.some(function (x) { return !x; })) return false;
    return Object.keys(sudokuConflicts()).length === 0;
  }
  function sudokuCandidates() {
    /* Candidates from the player's current entries. Returns null if any entry contradicts the solution. */
    var n = VARIANTS[app.variant].n, s = app.session, sol = app.puzzle.s;
    for (var i = 0; i < n * n; i++) if (s.values[i] && String(s.values[i]) !== sol[i]) return null;
    var full = (1 << n) - 1, cand = [];
    for (var j = 0; j < n * n; j++) {
      if (s.values[j]) { cand.push(0); continue; }
      var m = full;
      sudokuPeers(j, n).forEach(function (p) { if (s.values[p]) m &= ~(1 << (s.values[p] - 1)); });
      cand.push(m);
    }
    return cand;
  }
  function bits(m) { var out = []; for (var d = 1; d <= 9; d++) if (m & (1 << (d - 1))) out.push(d); return out; }

  function sudokuHint() {
    var n = VARIANTS[app.variant].n, s = app.session, sol = app.puzzle.s;
    for (var i = 0; i < n * n; i++) {
      if (s.values[i] && String(s.values[i]) !== sol[i]) {
        return { kind: "fix", title: "Check This Entry", target: [i], peers: sudokuPeers(i, n), elim: [],
          body: "The " + s.values[i] + " in " + cellName(i, n) + " cannot be right. Look along its row, column, and box: this entry rules out a digit that belongs there. Clear the cell, or undo, and try again.",
          apply: { type: "clear", cell: i }, applyLabel: "Clear Cell" };
      }
    }
    var cand = sudokuCandidates();
    var g = sudokuGeom(n);
    /* Naked single */
    for (var a = 0; a < n * n; a++) {
      if (!s.values[a] && bits(cand[a]).length === 1) {
        var d = bits(cand[a])[0];
        var peers = sudokuPeers(a, n);
        var seen = bits(peers.reduce(function (m, p) { return s.values[p] ? m | (1 << (s.values[p] - 1)) : m; }, 0));
        return { kind: "naked", title: "Naked Single", target: [a], peers: peers, elim: [],
          body: CellName(a, n) + " has only one possibility left: " + d + ". Every other number from 1 to " + n + " already appears in its row, column, or box" + (seen.length ? " (" + listJoin(seen.map(String)) + ")" : "") + ". The tinted squares are the ones that rule them out.",
          apply: { type: "value", cell: a, value: d }, applyLabel: "Place " + d };
      }
    }
    /* Hidden single */
    var groups = [["row", g.rows], ["column", g.cols], ["box", g.boxes]];
    for (var gi = 0; gi < groups.length; gi++) {
      var gname = groups[gi][0], units = groups[gi][1];
      for (var u = 0; u < units.length; u++) {
        for (var dd = 1; dd <= n; dd++) {
          var bit = 1 << (dd - 1);
          if (units[u].some(function (x) { return s.values[x] === dd; })) continue;
          var spots = units[u].filter(function (x) { return !s.values[x] && (cand[x] & bit); });
          if (spots.length === 1) {
            var t = spots[0];
            var others = units[u].filter(function (x) { return x !== t && !s.values[x]; });
            var label = gname === "box" ? "box" : gname + " " + (gname === "row" ? rc(t, n)[0] + 1 : rc(t, n)[1] + 1);
            var noun = gname === "box" ? "box" : gname;
            return { kind: "hidden", title: "Hidden Single in a " + (gname === "box" ? "Box" : gname === "row" ? "Row" : "Column"), target: [t], peers: units[u].filter(function (x) { return x !== t; }), elim: others,
              body: "In this " + label + ", the number " + dd + " can go in only one square: " + cellName(t, n) + ". Each of the other empty squares in the " + noun + " (marked with hatching) is blocked by a " + dd + " elsewhere in its row, column, or box. The tinted squares show the " + noun + " being examined.",
              apply: { type: "value", cell: t, value: dd }, applyLabel: "Place " + dd };
          }
        }
      }
    }
    /* Locked candidates: pointing */
    var lines = g.rows.map(function (u, idx) { return { name: "row " + (idx + 1), cells: u }; }).concat(g.cols.map(function (u, idx) { return { name: "column " + (idx + 1), cells: u }; }));
    for (var bx = 0; bx < g.boxes.length; bx++) {
      for (var d3 = 1; d3 <= n; d3++) {
        var b3 = 1 << (d3 - 1);
        var sp = g.boxes[bx].filter(function (x) { return !s.values[x] && (cand[x] & b3); });
        if (sp.length < 2) continue;
        for (var li = 0; li < lines.length; li++) {
          var ln = lines[li];
          if (!sp.every(function (x) { return ln.cells.indexOf(x) >= 0; })) continue;
          var rem = ln.cells.filter(function (x) { return g.boxes[bx].indexOf(x) < 0 && !s.values[x] && (cand[x] & b3); });
          if (rem.length) {
            return { kind: "locked", title: "Locked Candidates (Pointing)", target: sp, peers: g.boxes[bx].filter(function (x) { return sp.indexOf(x) < 0; }), elim: rem,
              body: "Inside this box, the number " + d3 + " can only go in " + listJoin(sp.map(function (x) { return cellName(x, n); })) + ", which all lie in " + ln.name + ". So " + d3 + " must be placed somewhere on that line inside the box, and it can be ruled out of " + ln.name + " outside the box (the hatched squares).",
              apply: { type: "notes", remove: rem.map(function (x) { return [x, d3]; }) }, applyLabel: "Cross Off Notes" };
          }
        }
      }
    }
    /* Locked candidates: claiming */
    for (var lj = 0; lj < lines.length; lj++) {
      for (var d4 = 1; d4 <= n; d4++) {
        var b4 = 1 << (d4 - 1);
        var sp2 = lines[lj].cells.filter(function (x) { return !s.values[x] && (cand[x] & b4); });
        if (sp2.length < 2) continue;
        for (var bk = 0; bk < g.boxes.length; bk++) {
          if (!sp2.every(function (x) { return g.boxes[bk].indexOf(x) >= 0; })) continue;
          var rem2 = g.boxes[bk].filter(function (x) { return lines[lj].cells.indexOf(x) < 0 && !s.values[x] && (cand[x] & b4); });
          if (rem2.length) {
            return { kind: "locked", title: "Locked Candidates (Claiming)", target: sp2, peers: lines[lj].cells.filter(function (x) { return sp2.indexOf(x) < 0; }), elim: rem2,
              body: "In " + lines[lj].name + ", the number " + d4 + " can only go in " + listJoin(sp2.map(function (x) { return cellName(x, n); })) + ", which all lie in the same box. So that box must hold its " + d4 + " on this line, and " + d4 + " can be ruled out of the rest of the box (the hatched squares).",
              apply: { type: "notes", remove: rem2.map(function (x) { return [x, d4]; }) }, applyLabel: "Cross Off Notes" };
          }
        }
      }
    }
    /* Fallback: reveal from the verified solution */
    for (var f = 0; f < n * n; f++) {
      if (!s.values[f]) {
        var dv = +sol[f];
        return { kind: "reveal", title: "A Deeper Pattern", target: [f], peers: sudokuPeers(f, n), elim: [],
          body: "This position needs a technique beyond singles and locked candidates. Working through the possibilities, " + cellName(f, n) + " must be " + dv + ". Try the other squares first if you would like to find it yourself.",
          apply: { type: "value", cell: f, value: dv }, applyLabel: "Place " + dv };
      }
    }
    return null;
  }

  function sudokuEnter(d) {
    var s = app.session, i = app.selected, n = VARIANTS[app.variant].n;
    if (s.solved || s.given[i]) return;
    if (d > n || d < 1) return;
    pushUndo();
    if (store.prefs.notes) {
      if (s.values[i]) s.values[i] = 0;
      s.notes[i] ^= (1 << (d - 1));
    } else {
      s.values[i] = s.values[i] === d ? 0 : d;
      s.notes[i] = 0;
      if (s.values[i]) {
        sudokuPeers(i, n).forEach(function (p) { s.notes[p] &= ~(1 << (d - 1)); });
      }
    }
    clearHint(); persist(); renderAll(); checkSolved();
  }
  function sudokuErase() {
    var s = app.session, i = app.selected;
    if (s.solved || s.given[i]) return;
    if (!s.values[i] && !s.notes[i]) return;
    pushUndo(); s.values[i] = 0; s.notes[i] = 0; clearHint(); persist(); renderAll();
  }

  /* ======================= STAR BATTLE ======================= */
  function starRegions() { return app.puzzle.r.split("").map(function (ch) { return ch.charCodeAt(0) - 65; }); }
  function starSolutionSet() { var set = {}; var n = VARIANTS[app.variant].n; app.puzzle.s.forEach(function (p) { set[p[0] * n + p[1]] = 1; }); return set; }
  function starUnits() {
    var n = VARIANTS[app.variant].n, reg = starRegions(), units = [];
    for (var r = 0; r < n; r++) { var u = []; for (var c = 0; c < n; c++) u.push(r * n + c); units.push({ type: "row", idx: r, cells: u }); }
    for (var c2 = 0; c2 < n; c2++) { var u2 = []; for (var r2 = 0; r2 < n; r2++) u2.push(r2 * n + c2); units.push({ type: "column", idx: c2, cells: u2 }); }
    for (var g = 0; g < n; g++) { units.push({ type: "region", idx: g, cells: reg.map(function (x, i) { return x === g ? i : -1; }).filter(function (i) { return i >= 0; }) }); }
    return units;
  }
  function unitName(u) { return u.type === "region" ? "outlined region" : u.type + " " + (u.idx + 1); }
  function starWrongMarks() {
    var s = app.session, sol = starSolutionSet(), out = [];
    s.marks.forEach(function (m, i) { if ((m === 2 && !sol[i]) || (m === 1 && sol[i])) out.push(i); });
    return out;
  }
  function starSolved() {
    var n = VARIANTS[app.variant].n, k = VARIANTS[app.variant].k, s = app.session;
    var stars = [];
    s.marks.forEach(function (m, i) { if (m === 2) stars.push(i); });
    if (stars.length !== n * k) return false;
    var ok = starUnits().every(function (u) { return u.cells.filter(function (i) { return s.marks[i] === 2; }).length === k; });
    if (!ok) return false;
    for (var a = 0; a < stars.length; a++) {
      var nb = neighbors8(stars[a], n);
      for (var b = 0; b < stars.length; b++) if (a !== b && nb.indexOf(stars[b]) >= 0) return false;
    }
    return true;
  }
  function starHint() {
    var n = VARIANTS[app.variant].n, k = VARIANTS[app.variant].k, s = app.session, m = s.marks;
    var wrong = starWrongMarks();
    if (wrong.length) {
      var w = wrong[0];
      return { kind: "fix", title: "Check This Mark", target: [w], peers: [], elim: [],
        body: m[w] === 2 ? "The star in " + cellName(w, n) + " cannot be part of the solution. Check the rows, columns, and regions around it, then change or clear this mark." : "The exclusion mark in " + cellName(w, n) + " is on a square that must hold a star. Clear it and look again.",
        apply: { type: "mark", cell: w, value: 0 }, applyLabel: "Clear Mark" };
    }
    var units = starUnits();
    var starsIn = function (u) { return u.cells.filter(function (i) { return m[i] === 2; }); };
    var openIn = function (u) { return u.cells.filter(function (i) { return m[i] === 0; }); };
    /* 1. adjacency elimination around placed stars */
    for (var i = 0; i < n * n; i++) {
      if (m[i] !== 2) continue;
      var near = neighbors8(i, n).filter(function (j) { return m[j] === 0; });
      if (near.length) {
        return { kind: "adjacent", title: "Stars Cannot Touch", target: near, peers: [i], elim: near,
          body: "A star sits in " + cellName(i, n) + ". Stars may not touch each other, even diagonally, so every square around it must be empty. Mark the " + numberWord(near.length) + " open neighboring square" + (near.length > 1 ? "s" : "") + " (hatched) with an exclusion mark.",
          apply: { type: "marks", cells: near, value: 1 }, applyLabel: "Mark Exclusions" };
      }
    }
    /* 2. completed units */
    for (var u = 0; u < units.length; u++) {
      var st = starsIn(units[u]), open = openIn(units[u]);
      if (st.length === k && open.length) {
        var tn = units[u].type === "region" ? "Region" : units[u].type === "row" ? "Row" : "Column";
        return { kind: "complete", title: "This " + tn + " Is Complete", target: open, peers: units[u].cells.filter(function (x) { return open.indexOf(x) < 0; }), elim: open,
          body: "This " + unitName(units[u]) + " already holds " + (k === 1 ? "its star" : "both of its stars") + ". No more stars can go here, so mark the remaining open square" + (open.length > 1 ? "s" : "") + " (hatched) with an exclusion mark.",
          apply: { type: "marks", cells: open, value: 1 }, applyLabel: "Mark Exclusions" };
      }
    }
    /* 3. forced stars: remaining candidates equal stars still needed */
    for (var u2 = 0; u2 < units.length; u2++) {
      var need = k - starsIn(units[u2]).length;
      var cand = units[u2].cells.filter(function (x) { return m[x] !== 1; });
      var openC = cand.filter(function (x) { return m[x] === 0; });
      if (need > 0 && cand.length === need && openC.length) {
        var tn2 = units[u2].type === "region" ? "region" : units[u2].type;
        return { kind: "forced", title: units[u2].type === "region" ? "Single Remaining Cells in a Region" : "Only Room for the Stars", target: openC, peers: units[u2].cells.filter(function (x) { return openC.indexOf(x) < 0; }), elim: [],
          body: "This " + unitName(units[u2]) + " still needs " + numberWord(need) + " star" + (need > 1 ? "s" : "") + ", and only " + numberWord(cand.length) + " square" + (cand.length > 1 ? "s" : "") + " remain" + (cand.length > 1 ? "" : "s") + " in the " + tn2 + " where a star could go. So " + (openC.length > 1 ? "each of those squares holds" : "that square holds") + " a star.",
          apply: { type: "marks", cells: openC, value: 2 }, applyLabel: openC.length > 1 ? "Place Stars" : "Place Star" };
      }
    }
    /* 4. confinement: region locked to a line, or line locked to a region */
    var reg = starRegions();
    for (var pass = 0; pass < 2; pass++) {
      for (var u3 = 0; u3 < units.length; u3++) {
        var U = units[u3];
        if (pass === 0 && U.type !== "region") continue;
        if (pass === 1 && U.type === "region") continue;
        if (k - starsIn(U).length <= 0) continue;
        var cands = U.cells.filter(function (x) { return m[x] !== 1; });
        if (!cands.length) continue;
        var sets = [];
        if (U.type === "region") {
          var rowsSet = {}, colsSet = {};
          cands.forEach(function (x) { rowsSet[Math.floor(x / n)] = 1; colsSet[x % n] = 1; });
          Object.keys(rowsSet).forEach(function (r) { sets.push(units[+r]); });
          Object.keys(colsSet).forEach(function (c) { sets.push(units[n + +c]); });
        } else {
          var regs = {};
          cands.forEach(function (x) { regs[reg[x]] = 1; });
          Object.keys(regs).forEach(function (gg) { sets.push(units[2 * n + +gg]); });
        }
        for (var si = 0; si < sets.length; si++) {
          var L = sets[si];
          if (!cands.every(function (x) { return L.cells.indexOf(x) >= 0; })) continue;
          if (k - starsIn(L).length <= 0) continue;
          var outside = L.cells.filter(function (x) { return U.cells.indexOf(x) < 0 && m[x] === 0; });
          if (!outside.length) continue;
          /* Only valid when the line can hold at most as many stars as the region still needs, i.e. k = 1,
             or when the region's remaining candidates fill the line's remaining star quota. Keep to safe k = 1 case
             plus the case where the line's remaining quota equals the number of candidates shared. */
          var shared = L.cells.filter(function (x) { return U.cells.indexOf(x) >= 0 && m[x] !== 1; }).length;
          var lineNeed = k - starsIn(L).length;
          if (k > 1 && shared < lineNeed) continue;
          var body;
          if (U.type === "region") {
            body = "Every square where this outlined region can still place " + (k === 1 ? "its star" : "a star") + " lies in " + unitName(L) + ". So " + unitName(L) + " must take " + (k === 1 ? "its star" : "stars") + " from this region, and the other open squares in that " + L.type + " (hatched) can be excluded.";
          } else {
            body = "Every square where " + unitName(U) + " can still place " + (k === 1 ? "its star" : "a star") + " lies inside one outlined region. So that region must take " + (k === 1 ? "its star" : "stars") + " from this " + U.type + ", and the region's other open squares (hatched) can be excluded.";
          }
          return { kind: "confined", title: "Locked Together", target: outside, peers: cands, elim: outside, body: body,
            apply: { type: "marks", cells: outside, value: 1 }, applyLabel: "Mark Exclusions" };
        }
      }
    }
    /* Fallback from the verified solution */
    var sol = starSolutionSet();
    for (var f = 0; f < n * n; f++) {
      if (m[f] === 0 && sol[f]) {
        return { kind: "reveal", title: "A Deeper Pattern", target: [f], peers: [], elim: [],
          body: "This position needs counting across several rows and regions. Following the logic through, " + cellName(f, n) + " holds a star.",
          apply: { type: "mark", cell: f, value: 2 }, applyLabel: "Place Star" };
      }
    }
    for (var f2 = 0; f2 < n * n; f2++) {
      if (m[f2] === 0 && !sol[f2]) {
        return { kind: "reveal", title: "A Deeper Pattern", target: [f2], peers: [], elim: [f2],
          body: "This position needs counting across several rows and regions. Following the logic through, " + cellName(f2, n) + " cannot hold a star.",
          apply: { type: "mark", cell: f2, value: 1 }, applyLabel: "Mark Exclusion" };
      }
    }
    return null;
  }
  function starSet(i, value) {
    var s = app.session;
    if (s.solved) return;
    if (s.marks[i] === value) return;
    pushUndo();
    s.marks[i] = value; clearHint(); persist(); renderAll(); checkSolved();
  }
  function starCycle(i) { var m = app.session.marks[i]; starSet(i, (m + 1) % 3); }

  /* ======================= HITORI ======================= */
  function hitoriGrid() { return app.puzzle.g.join("").split("").map(Number); }
  function hitoriConnectivity() {
    var n = VARIANTS[app.variant].n, m = app.session.marks, N = n * n;
    var open = [];
    for (var i = 0; i < N; i++) if (m[i] !== 1) open.push(i);
    if (!open.length) return { ok: true, split: [] };
    var seen = {}; seen[open[0]] = 1; var stack = [open[0]], cnt = 1;
    while (stack.length) {
      var x = stack.pop();
      neighbors4(x, n).forEach(function (j) { if (m[j] !== 1 && !seen[j]) { seen[j] = 1; cnt++; stack.push(j); } });
    }
    return { ok: cnt === open.length, split: open.filter(function (j) { return !seen[j]; }) };
  }
  function hitoriDuplicates() {
    var n = VARIANTS[app.variant].n, m = app.session.marks, g = hitoriGrid(), bad = {};
    var lines = [];
    for (var r = 0; r < n; r++) { var u = []; for (var c = 0; c < n; c++) u.push(r * n + c); lines.push(u); }
    for (var c2 = 0; c2 < n; c2++) { var u2 = []; for (var r2 = 0; r2 < n; r2++) u2.push(r2 * n + c2); lines.push(u2); }
    lines.forEach(function (u) {
      for (var a = 0; a < u.length; a++) for (var b = a + 1; b < u.length; b++) {
        if (m[u[a]] !== 1 && m[u[b]] !== 1 && g[u[a]] === g[u[b]]) { bad[u[a]] = 1; bad[u[b]] = 1; }
      }
    });
    return bad;
  }
  function hitoriSolved() {
    var n = VARIANTS[app.variant].n, m = app.session.marks;
    if (Object.keys(hitoriDuplicates()).length) return false;
    for (var i = 0; i < n * n; i++) if (m[i] === 1 && neighbors4(i, n).some(function (j) { return m[j] === 1; })) return false;
    return hitoriConnectivity().ok;
  }
  function hitoriHint() {
    var n = VARIANTS[app.variant].n, m = app.session.marks, g = hitoriGrid();
    var mask = app.puzzle.m; /* 1 = shaded in solution */
    var solShaded = function (i) { return mask[i] === "1"; };
    for (var i = 0; i < n * n; i++) {
      if ((m[i] === 1 && !solShaded(i)) || (m[i] === 2 && solShaded(i))) {
        return { kind: "fix", title: "Check This Mark", target: [i], peers: [], elim: [],
          body: m[i] === 1 ? "The shaded square at " + cellName(i, n) + " should stay unshaded in the solution. Clear it and look at the row and column again." : "The kept circle at " + cellName(i, n) + " is on a square that must be shaded. Clear it and look again.",
          apply: { type: "mark", cell: i, value: 0 }, applyLabel: "Clear Mark" };
      }
    }
    var rows = [], cols = [];
    for (var r = 0; r < n; r++) { var u = []; for (var c = 0; c < n; c++) u.push(r * n + c); rows.push(u); }
    for (var c2 = 0; c2 < n; c2++) { var u2 = []; for (var r2 = 0; r2 < n; r2++) u2.push(r2 * n + c2); cols.push(u2); }
    var lines = rows.map(function (u, idx) { return { type: "row", idx: idx, cells: u }; }).concat(cols.map(function (u, idx) { return { type: "column", idx: idx, cells: u }; }));
    /* 1. neighbors of shaded cells must stay */
    for (var s1 = 0; s1 < n * n; s1++) {
      if (m[s1] !== 1) continue;
      var nb = neighbors4(s1, n).filter(function (j) { return m[j] === 0 && !solShaded(j); });
      if (nb.length) {
        return { kind: "neighbor", title: "Shaded Squares Never Touch", target: nb, peers: [s1], elim: [],
          body: "The square at " + cellName(s1, n) + " is shaded. Shaded squares may not share a side, so each square beside it must stay unshaded. Circle " + (nb.length > 1 ? "them" : "it") + " to keep " + (nb.length > 1 ? "them" : "it") + ".",
          apply: { type: "marks", cells: nb, value: 2 }, applyLabel: "Mark as Kept" };
      }
    }
    /* 2. sandwich A B A */
    for (var l = 0; l < lines.length; l++) {
      var L = lines[l].cells;
      for (var p = 0; p + 2 < L.length; p++) {
        var a = L[p], b = L[p + 1], c = L[p + 2];
        if (g[a] === g[c] && g[a] !== g[b] && m[b] === 0 && !solShaded(b)) {
          return { kind: "sandwich", title: "Sandwich Rule", target: [b], peers: [a, c], elim: [],
            body: "In " + lines[l].type + " " + (lines[l].idx + 1) + ", a " + g[b] + " sits between two " + g[a] + "s. If the middle square were shaded, both " + g[a] + "s would stay unshaded and repeat in the same " + lines[l].type + ". So the middle square must stay unshaded.",
            apply: { type: "mark", cell: b, value: 2 }, applyLabel: "Mark as Kept" };
        }
      }
    }
    /* 3. adjacent pair A A: other copies of A in the line must be shaded */
    for (var l2 = 0; l2 < lines.length; l2++) {
      var L2 = lines[l2].cells;
      for (var q = 0; q + 1 < L2.length; q++) {
        var x = L2[q], y = L2[q + 1];
        if (g[x] !== g[y]) continue;
        var others = L2.filter(function (z) { return z !== x && z !== y && g[z] === g[x] && m[z] === 0 && solShaded(z); });
        if (others.length) {
          return { kind: "pair", title: "Adjacent Pair Rule", target: others, peers: [x, y], elim: [],
            body: "In " + lines[l2].type + " " + (lines[l2].idx + 1) + ", two " + g[x] + "s sit side by side. One of them must stay unshaded, because shaded squares cannot touch. Therefore every other " + g[x] + " in this " + lines[l2].type + " must be shaded.",
            apply: { type: "marks", cells: others, value: 1 }, applyLabel: "Shade" };
        }
      }
    }
    /* 4. a number that stays unshaded forces its duplicates in the row and column to be shaded */
    for (var k1 = 0; k1 < n * n; k1++) {
      if (m[k1] === 1 || solShaded(k1)) continue;
      var pr = rc(k1, n);
      var dups = rows[pr[0]].concat(cols[pr[1]]).filter(function (z) { return z !== k1 && g[z] === g[k1] && m[z] === 0 && solShaded(z); });
      if (dups.length) {
        var reason = m[k1] === 2 ? "is circled as kept" : "must stay unshaded";
        return { kind: "forced-shade", title: "No Duplicates Allowed", target: dups, peers: [k1], elim: [],
          body: "The " + g[k1] + " at " + cellName(k1, n) + " " + reason + ". Any other " + g[k1] + " in its row or column would repeat it, so " + (dups.length > 1 ? "those matching squares" : "the " + g[k1] + " at " + cellName(dups[0], n)) + " must be shaded.",
          apply: { type: "marks", cells: dups, value: 1 }, applyLabel: "Shade" };
      }
    }
    /* 5. connectivity */
    for (var c3 = 0; c3 < n * n; c3++) {
      if (m[c3] !== 0 || solShaded(c3)) continue;
      if (wouldSplit(c3)) {
        return { kind: "connect", title: "Keep the Board Connected", target: [c3], peers: neighbors4(c3, n), elim: [],
          body: "If the square at " + cellName(c3, n) + " were shaded, some unshaded squares would be cut off from the rest. All unshaded squares must connect through shared sides, so this square must stay unshaded.",
          apply: { type: "mark", cell: c3, value: 2 }, applyLabel: "Mark as Kept" };
      }
    }
    function wouldSplit(cell) {
      var N = n * n, open = [];
      for (var j = 0; j < N; j++) if (m[j] !== 1 && j !== cell) open.push(j);
      if (!open.length) return false;
      var seen = {}; seen[open[0]] = 1; var st = [open[0]], cnt = 1;
      while (st.length) { var xx = st.pop(); neighbors4(xx, n).forEach(function (j) { if (m[j] !== 1 && j !== cell && !seen[j]) { seen[j] = 1; cnt++; st.push(j); } }); }
      return cnt !== open.length;
    }
    /* Fallback from the verified solution */
    for (var f = 0; f < n * n; f++) {
      if (m[f] === 0) {
        var sh = solShaded(f);
        return { kind: "reveal", title: "A Deeper Pattern", target: [f], peers: [], elim: [],
          body: "This position needs a longer chain of reasoning. Following it through, " + cellName(f, n) + (sh ? " must be shaded." : " must stay unshaded."),
          apply: { type: "mark", cell: f, value: sh ? 1 : 2 }, applyLabel: sh ? "Shade" : "Mark as Kept" };
      }
    }
    return null;
  }
  function hitoriSet(i, value) {
    var s = app.session;
    if (s.solved || s.marks[i] === value) return;
    pushUndo(); s.marks[i] = value; clearHint(); persist(); renderAll(); checkSolved();
  }
  function hitoriCycle(i) { hitoriSet(i, (app.session.marks[i] + 1) % 3); }

  /* ======================= Board rendering ======================= */
  var cellEls = [];
  function buildBoard() {
    var V = VARIANTS[app.variant], n = V.n;
    boardEl.innerHTML = "";
    boardEl.className = "lg-board lg-board--" + V.game + (app.variant === "sudoku6" ? " lg-board--s6" : "");
    boardEl.style.setProperty("--n", n);
    boardEl.style.setProperty("--lg-size", "min(100%, " + (n <= 6 ? 32 : 35) + "rem)");
    boardEl.style.gridTemplateColumns = "repeat(" + n + ", minmax(0, 1fr))";
    boardEl.setAttribute("tabindex", "0");
    boardEl.setAttribute("aria-label", GAME_NAMES[V.game] + " " + V.short + " grid. Use the arrow keys to move between squares.");
    cellEls = [];
    var reg = V.game === "star" ? starRegions() : null;
    var g = V.game === "sudoku" ? sudokuGeom(n) : null;
    var hg = V.game === "hitori" ? hitoriGrid() : null;
    for (var r = 0; r < n; r++) {
      var row = document.createElement("div");
      row.className = "lg-row"; row.setAttribute("role", "row");
      for (var c = 0; c < n; c++) {
        var i = r * n + c;
        var cell = document.createElement("div");
        cell.className = "lg-cell";
        cell.setAttribute("role", "gridcell");
        cell.dataset.i = i;
        if (c === n - 1) cell.classList.add("is-edge-r");
        if (r === n - 1) cell.classList.add("is-edge-b");
        if (g) {
          if (c < n - 1 && (c + 1) % g.bw === 0) cell.classList.add("is-box-r");
          if (r < n - 1 && (r + 1) % g.bh === 0) cell.classList.add("is-box-b");
        }
        if (reg) {
          cell.classList.add("rg-" + (reg[i] % 8));
          if (c < n - 1 && reg[i] !== reg[i + 1]) cell.classList.add("rg-r");
          if (r < n - 1 && reg[i] !== reg[i + n]) cell.classList.add("rg-b");
        }
        if (hg) { var num = document.createElement("span"); num.className = "lg-num"; num.textContent = hg[i]; cell.appendChild(num); }
        row.appendChild(cell);
        cellEls.push(cell);
      }
      boardEl.appendChild(row);
    }
  }

  function renderAll() {
    renderToolbar();
    renderBoard();
    renderControls();
    renderStats();
    renderSolved();
    renderHint();
  }

  function renderToolbar() {
    var want = GAME_VARIANTS[app.game].map(function (k) { return '<button type="button" class="lg-seg__btn" data-variant="' + k + '" aria-pressed="' + (k === app.variant) + '">' + VARIANTS[k].label + "</button>"; }).join("");
    if (sizesEl.dataset.game !== app.game) { sizesEl.innerHTML = want; sizesEl.dataset.game = app.game; }
    else Array.prototype.forEach.call(sizesEl.children, function (b) { b.setAttribute("aria-pressed", String(b.dataset.variant === app.variant)); });
    $("lg-mode-daily").setAttribute("aria-pressed", String(app.mode === "daily"));
    $("lg-mode-practice").setAttribute("aria-pressed", String(app.mode === "practice"));
    $("lg-new-board").hidden = app.mode !== "practice";
    var label;
    if (app.mode === "daily") label = "Daily No. " + puzzleNumber(today) + "  |  " + prettyDate(today).replace(/^\w+, /, "");
    else label = "Practice Board " + (app.session.pIdx + 1) + " of " + (BANK[app.variant] || []).length;
    $("lg-puzzle-label").textContent = label;
    $("lg-hero-date").textContent = prettyDate(today);
    document.querySelectorAll(".lg-tab").forEach(function (t) {
      var on = t.dataset.game === app.game;
      t.setAttribute("aria-selected", String(on));
      t.tabIndex = on ? 0 : -1;
    });
    $("lg-panel").setAttribute("aria-labelledby", "lg-tab-" + app.game);
    var hide = store.prefs.hideTimer;
    $("lg-timer-toggle").setAttribute("aria-pressed", String(hide));
    $("lg-timer-toggle").setAttribute("aria-label", hide ? "Show timer" : "Hide timer");
    $("lg-timer-toggle").title = hide ? "Show timer" : "Hide timer";
    $("lg-timer-wrap").classList.toggle("is-hidden", hide);
    updateTimerDisplay();
  }

  function renderBoard() {
    var V = VARIANTS[app.variant], n = V.n, s = app.session;
    var conflicts = {}, dups = {}, split = [];
    if (V.game === "sudoku" && store.prefs.conflicts) conflicts = sudokuConflicts();
    if (V.game === "star" && store.prefs.conflicts) starWrongMarks().forEach(function (i) { conflicts[i] = 1; });
    if (V.game === "hitori") {
      if (store.prefs.conflicts) {
        dups = hitoriDuplicates();
        for (var q = 0; q < n * n; q++) if (s.marks[q] === 1 && neighbors4(q, n).some(function (j) { return s.marks[j] === 1; })) dups[q] = 1;
      }
      var conn = hitoriConnectivity();
      if (!conn.ok) split = conn.split;
    }
    var hint = app.hint;
    var selVal = V.game === "sudoku" ? s.values[app.selected] : 0;
    for (var i = 0; i < n * n; i++) {
      var el = cellEls[i];
      var cls = el.className.split(" ").filter(function (c) { return c.indexOf("is-") !== 0; });
      var label = CellName(i, n);
      if (i === app.selected) cls.push("is-sel");
      if (V.game === "sudoku") {
        var v = s.values[i];
        if (s.given[i]) cls.push("is-given"); else if (v) cls.push("is-entry");
        if (i !== app.selected) {
          var p = rc(i, n), sp = rc(app.selected, n);
          if (p[0] === sp[0] || p[1] === sp[1] || boxIndex(i, n) === boxIndex(app.selected, n)) cls.push("is-peer");
          if (selVal && v === selVal) cls.push("is-same");
        }
        if (conflicts[i]) cls.push("is-conflict");
        var html = "";
        if (v) html = '<span class="lg-num">' + v + "</span>";
        else if (s.notes[i]) {
          html = '<span class="lg-notes" aria-hidden="true">';
          for (var d = 1; d <= n; d++) html += "<span>" + ((s.notes[i] & (1 << (d - 1))) ? d : "") + "</span>";
          html += "</span>";
        }
        if (el.innerHTML !== html) el.innerHTML = html;
        label += v ? ", " + v + (s.given[i] ? ", given" : "") : (s.notes[i] ? ", notes " + bits(s.notes[i]).join(" ") : ", empty");
        if (conflicts[i]) label += ", conflict";
      } else if (V.game === "star") {
        var mk = s.marks[i];
        var h2 = mk === 2 ? STAR_SVG : mk === 1 ? CROSS_SVG : "";
        if (el.innerHTML !== h2) el.innerHTML = h2;
        if (conflicts[i]) cls.push("is-bad");
        label += mk === 2 ? ", star" : mk === 1 ? ", excluded" : ", empty";
      } else {
        var hm = s.marks[i];
        var keep = el.querySelector(".lg-keep");
        if (hm === 2 && !keep) { var kk = document.createElement("span"); kk.className = "lg-keep"; kk.setAttribute("aria-hidden", "true"); el.appendChild(kk); }
        if (hm !== 2 && keep) el.removeChild(keep);
        if (hm === 1) cls.push("is-shaded");
        if (dups[i]) cls.push("is-dup");
        if (split.indexOf(i) >= 0) cls.push("is-split");
        label += ", " + hg(i) + (hm === 1 ? ", shaded" : hm === 2 ? ", kept" : ", unmarked");
      }
      if (hint) {
        if (hint.target.indexOf(i) >= 0) cls.push("is-h-target");
        else if (hint.elim && hint.elim.indexOf(i) >= 0) { cls.push("is-h-peer"); cls.push("is-h-elim"); }
        else if (hint.peers && hint.peers.indexOf(i) >= 0) cls.push("is-h-peer");
      }
      el.className = cls.join(" ");
      el.setAttribute("aria-label", label);
      el.setAttribute("aria-selected", String(i === app.selected));
    }
    function hg(i) { return app.puzzle.g[Math.floor(i / n)][i % n]; }
    /* status line */
    var msg = "", warn = false;
    if (!s.solved) {
      if (V.game === "sudoku") {
        if (Object.keys(conflicts).length) { msg = "Some numbers repeat in a row, column, or box. The repeated numbers are underlined."; warn = true; }
      } else if (V.game === "star") {
        var placed = s.marks.filter(function (x) { return x === 2; }).length;
        msg = "Stars placed: " + placed + " of " + n * V.k + ".";
        if (Object.keys(conflicts).length) { msg += " A highlighted mark cannot be part of the solution."; warn = true; }
      } else {
        if (split.length) { msg = "The unshaded squares are split into separate groups, outlined in red. All unshaded squares must connect."; warn = true; }
        else if (Object.keys(dups).length) { msg = "Underlined numbers repeat in a row or column, or shaded squares touch."; warn = true; }
        else msg = "Tap a square to shade it, tap again to circle it as kept.";
      }
    }
    statusEl.textContent = msg;
    statusEl.classList.toggle("is-warn", warn);
  }

  /* ======================= Controls ======================= */
  var ICON_UNDO = '<svg class="lg-ico" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8.5 5.5 4.5 9.5l4 4"/><path d="M4.5 9.5H14a5.5 5.5 0 0 1 0 11h-3"/></svg>';
  var ICON_REDO = '<svg class="lg-ico" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m15.5 5.5 4 4-4 4"/><path d="M19.5 9.5H10a5.5 5.5 0 0 0 0 11h3"/></svg>';
  var ICON_HINT = '<svg class="lg-ico" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M9 18h6"/><path d="M10 21h4"/><path d="M12 3.5a5.5 5.5 0 0 0-3.2 10c.6.45.95 1.1.95 1.85V16h4.5v-.65c0-.75.35-1.4.95-1.85A5.5 5.5 0 0 0 12 3.5z"/></svg>';
  var ICON_CYCLE = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M4.5 12a7.5 7.5 0 0 1 12.8-5.3"/><path d="M17.6 3.6v3.4h-3.4"/><path d="M19.5 12a7.5 7.5 0 0 1-12.8 5.3"/><path d="M6.4 20.4V17H9.8"/></svg>';

  function buildControls() {
    var V = VARIANTS[app.variant], n = V.n, html = "";
    var tail = '<button type="button" class="lg-btn" id="lg-undo">' + ICON_UNDO + "<span>Undo</span></button>" +
      '<button type="button" class="lg-btn" id="lg-redo">' + ICON_REDO + "<span>Redo</span></button>" +
      '<button type="button" class="lg-btn lg-btn--primary lg-btn--wide" id="lg-hint-btn">' + ICON_HINT + "<span>Explain Next Step</span></button>";
    if (V.game === "sudoku") {
      html += '<div class="lg-pad lg-pad--' + n + '" role="group" aria-label="Number pad">';
      for (var d = 1; d <= n; d++) html += '<button type="button" class="lg-key" data-num="' + d + '" aria-label="Enter ' + d + '">' + d + "</button>";
      html += "</div>";
      html += '<div class="lg-actions">';
      html += '<button type="button" class="lg-btn" id="lg-notes" aria-pressed="false"><svg class="lg-ico" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4.5 19.5h4l10-10a2.1 2.1 0 0 0-3-3l-10 10z"/><path d="M13.8 8.2l3 3"/></svg><span>Notes</span></button>';
      html += '<button type="button" class="lg-btn" id="lg-erase"><svg class="lg-ico" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8.5 19.5H19"/><path d="M14.8 5.2 5.2 14.8a1.5 1.5 0 0 0 0 2.1l2.6 2.6h3.4l8-8a1.5 1.5 0 0 0 0-2.1l-2.3-2.3a1.5 1.5 0 0 0-2.1 0z"/><path d="m9.5 10.5 5 5"/></svg><span>Erase</span></button>';
      html += tail + "</div>";
      html += '<div class="lg-toggle-row"><span id="lg-conf-label">Highlight conflicts</span><button type="button" class="lg-switch" role="switch" id="lg-conf" aria-checked="true" aria-labelledby="lg-conf-label"></button></div>';
      html += '<p class="lg-legend">Use the arrow keys to move, <strong>1</strong> to <strong>' + n + '</strong> to enter a number, <strong>N</strong> for notes, and <strong>Backspace</strong> to erase.</p>';
    } else if (V.game === "star") {
      html += '<div class="lg-mark-row" role="group" aria-label="Marking tool">';
      html += '<button type="button" class="lg-mark" data-tool="cycle" aria-pressed="true">' + ICON_CYCLE + "<span>Cycle</span></button>";
      html += '<button type="button" class="lg-mark" data-tool="cross" aria-pressed="false">' + CROSS_SVG.replace('class="lg-cross"', 'fill="none"') + "<span>Exclude</span></button>";
      html += '<button type="button" class="lg-mark" data-tool="star" aria-pressed="false">' + STAR_SVG.replace('class="lg-star"', 'fill="none" stroke="currentColor" stroke-width="1.75"') + "<span>Star</span></button>";
      html += "</div>";
      html += '<div class="lg-actions">' + tail + "</div>";
      html += '<div class="lg-toggle-row"><span id="lg-conf-label">Highlight wrong marks</span><button type="button" class="lg-switch" role="switch" id="lg-conf" aria-checked="true" aria-labelledby="lg-conf-label"></button></div>';
      html += '<p class="lg-legend">Tap a square to cycle <strong>empty</strong>, <strong>excluded</strong>, <strong>star</strong>. Drag across squares, or right-click, to add exclusion marks. Place <strong>' + V.k + " star" + (V.k > 1 ? "s" : "") + "</strong> in every row, column, and outlined region.</p>";
    } else {
      html += '<div class="lg-mark-row" role="group" aria-label="Marking tool">';
      html += '<button type="button" class="lg-mark" data-tool="cycle" aria-pressed="true">' + ICON_CYCLE + "<span>Cycle</span></button>";
      html += '<button type="button" class="lg-mark" data-tool="shade" aria-pressed="false"><span class="lg-swatch lg-swatch--shaded" aria-hidden="true"></span><span>Shade</span></button>';
      html += '<button type="button" class="lg-mark" data-tool="keep" aria-pressed="false"><span class="lg-swatch lg-swatch--kept" aria-hidden="true"></span><span>Keep</span></button>';
      html += "</div>";
      html += '<div class="lg-actions">' + tail + "</div>";
      html += '<div class="lg-toggle-row"><span id="lg-conf-label">Highlight duplicates</span><button type="button" class="lg-switch" role="switch" id="lg-conf" aria-checked="true" aria-labelledby="lg-conf-label"></button></div>';
      html += '<p class="lg-legend">Tap a square to cycle <strong>unmarked</strong>, <strong>shaded</strong>, <strong>kept</strong>. Kept squares show a teal ring. Keyboard: <strong>S</strong> shades, <strong>K</strong> keeps, <strong>Backspace</strong> clears.</p>';
    }
    controlsEl.innerHTML = html;
    controlsEl.dataset.variant = app.variant;
  }

  function renderControls() {
    if (controlsEl.dataset.variant !== app.variant) buildControls();
    var s = app.session, V = VARIANTS[app.variant];
    var u = $("lg-undo"), r = $("lg-redo");
    if (u) u.disabled = !app.undo.length || s.solved;
    if (r) r.disabled = !app.redo.length || s.solved;
    var hb = $("lg-hint-btn"); if (hb) hb.disabled = s.solved;
    var nb = $("lg-notes"); if (nb) nb.setAttribute("aria-pressed", String(store.prefs.notes));
    var cf = $("lg-conf"); if (cf) cf.setAttribute("aria-checked", String(store.prefs.conflicts));
    if (V.game === "sudoku") {
      var n = V.n, counts = {};
      s.values.forEach(function (v) { if (v) counts[v] = (counts[v] || 0) + 1; });
      controlsEl.querySelectorAll(".lg-key").forEach(function (b) { b.classList.toggle("is-done", counts[+b.dataset.num] >= n); b.disabled = s.solved; });
      var er = $("lg-erase"); if (er) er.disabled = s.solved;
      if (nb) nb.disabled = s.solved;
    } else {
      var tool = V.game === "star" ? app.starTool : app.hitoriTool;
      controlsEl.querySelectorAll(".lg-mark").forEach(function (b) { b.setAttribute("aria-pressed", String(b.dataset.tool === tool)); });
    }
  }

  function streakFor(variant) { return store.streaks[variant] || { current: 0, best: 0, last: "" }; }
  function renderStats() {
    $("lg-stat-hints").textContent = app.session.hints;
    var st = streakFor(app.variant);
    var cur = st.current;
    if (st.last && st.last !== today && dayNum(today) - dayNum(st.last) > 1) cur = 0;
    $("lg-stat-streak").textContent = cur;
    $("lg-stat-best").textContent = st.best;
    $("lg-copy").disabled = !app.session.solved;
  }

  function fmtTime(sec) { sec = Math.max(0, Math.floor(sec)); var h = Math.floor(sec / 3600), m = Math.floor(sec / 60) % 60, s = sec % 60; return (h ? h + ":" + pad(m) : pad(m)) + ":" + pad(s); }
  function renderSolved() {
    var s = app.session, box = $("lg-solved");
    box.hidden = !s.solved;
    if (!s.solved) return;
    var V = VARIANTS[app.variant];
    $("lg-solved-title").textContent = GAME_NAMES[V.game] + " Solved";
    var parts = [];
    if (!store.prefs.hideTimer) parts.push("Time " + fmtTime(s.solvedTime != null ? s.solvedTime : s.elapsed));
    parts.push(s.hints + (s.hints === 1 ? " hint" : " hints"));
    parts.push(app.mode === "daily" ? "Daily No. " + puzzleNumber(today) : "Practice Board " + (s.pIdx + 1));
    $("lg-solved-detail").textContent = parts.join("  |  ");
  }

  /* ======================= Hints ======================= */
  function clearHint() { app.hint = null; if (hintEl) hintEl.hidden = true; }
  function showHint() {
    if (app.session.solved) return;
    var V = VARIANTS[app.variant];
    var h = V.game === "sudoku" ? sudokuHint() : V.game === "star" ? starHint() : hitoriHint();
    if (!h) { statusEl.textContent = "No hint is needed right now."; return; }
    app.hint = h;
    if (h.kind !== "fix") { app.session.hints++; persist(); }
    if (h.target && h.target.length) app.selected = h.target[0];
    renderAll();
    if (window.innerWidth <= 980) hintEl.scrollIntoView({ behavior: "smooth", block: "nearest" });
  }
  function renderHint() {
    var h = app.hint;
    if (!h) { hintEl.hidden = true; return; }
    hintEl.hidden = false;
    $("lg-hint-title").textContent = h.title;
    $("lg-hint-body").textContent = h.body;
    $("lg-hint-apply").textContent = h.applyLabel || "Apply Hint";
  }
  function applyHint() {
    var h = app.hint; if (!h || !h.apply) return;
    var s = app.session, a = h.apply, V = VARIANTS[app.variant];
    pushUndo();
    if (V.game === "sudoku") {
      if (a.type === "value") { s.values[a.cell] = a.value; s.notes[a.cell] = 0; var d = a.value; sudokuPeers(a.cell, V.n).forEach(function (p) { s.notes[p] &= ~(1 << (d - 1)); }); app.selected = a.cell; }
      else if (a.type === "clear") { s.values[a.cell] = 0; app.selected = a.cell; }
      else if (a.type === "notes") { a.remove.forEach(function (pr) { s.notes[pr[0]] &= ~(1 << (pr[1] - 1)); }); }
    } else {
      if (a.type === "mark") s.marks[a.cell] = a.value;
      else if (a.type === "marks") a.cells.forEach(function (c) { s.marks[c] = a.value; });
    }
    clearHint(); persist(); renderAll(); checkSolved();
    boardEl.focus({ preventScroll: true });
  }

  /* ======================= Completion ======================= */
  function checkSolved() {
    var s = app.session; if (s.solved) return;
    var V = VARIANTS[app.variant];
    var ok = V.game === "sudoku" ? sudokuSolved() : V.game === "star" ? starSolved() : hitoriSolved();
    if (!ok) return;
    s.solved = true; s.solvedTime = s.elapsed;
    if (app.mode === "daily") {
      var st = streakFor(app.variant);
      if (st.last !== today) {
        st.current = (st.last && dayNum(today) - dayNum(st.last) === 1) ? st.current + 1 : 1;
        st.last = today;
        st.best = Math.max(st.best || 0, st.current);
        store.streaks[app.variant] = st;
      }
    }
    persist(); renderAll();
    $("lg-solved").scrollIntoView({ behavior: "smooth", block: "nearest" });
  }

  function scoreCard() {
    var s = app.session, V = VARIANTS[app.variant];
    var id = app.mode === "daily" ? "#" + today : "Practice " + (s.pIdx + 1);
    var parts = ["Fox Valley Daily Digest", "Daily Logic Grid " + id, V.card];
    if (!store.prefs.hideTimer) parts.push(fmtTime(s.solvedTime != null ? s.solvedTime : s.elapsed));
    parts.push(s.hints + (s.hints === 1 ? " hint" : " hints"));
    parts.push(SITE_URL);
    return parts.join(" | ");
  }
  function copyScore() {
    var text = scoreCard();
    var done = function (ok) { $("lg-copy-note").textContent = ok ? "Score card copied." : "Copy this: " + text; };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(function () { done(true); }, function () { fallbackCopy(text, done); });
    } else fallbackCopy(text, done);
  }
  function fallbackCopy(text, done) {
    try {
      var ta = document.createElement("textarea");
      ta.value = text; ta.setAttribute("readonly", ""); ta.style.position = "fixed"; ta.style.opacity = "0";
      document.body.appendChild(ta); ta.select();
      var ok = document.execCommand("copy");
      document.body.removeChild(ta); done(ok);
    } catch (e) { done(false); }
  }

  /* ======================= Timer ======================= */
  var lastTick = Date.now();
  function updateTimerDisplay() {
    var s = app.session; if (!s) return;
    var t = s.solved && s.solvedTime != null ? s.solvedTime : s.elapsed;
    $("lg-timer").textContent = store.prefs.hideTimer ? "Hidden" : fmtTime(t);
  }
  setInterval(function () {
    var now = Date.now(), dt = (now - lastTick) / 1000; lastTick = now;
    var s = app.session;
    if (!s || s.solved || document.hidden || dt > 5) return;
    if (!hasProgress()) return;
    s.elapsed += dt;
    updateTimerDisplay();
    if (Math.floor(s.elapsed) % 10 === 0) persist();
  }, 1000);
  function hasProgress() {
    var s = app.session, V = VARIANTS[app.variant];
    if (s.elapsed > 0) return true;
    if (V.game === "sudoku") return s.values.some(function (v, i) { return v && !s.given[i]; }) || s.notes.some(function (x) { return x; });
    return s.marks.some(function (x) { return x; });
  }
  document.addEventListener("visibilitychange", function () { lastTick = Date.now(); if (document.hidden) persist(); });
  window.addEventListener("pagehide", persist);

  /* ======================= Input ======================= */
  function cellFromEvent(e) {
    var t = e.target.closest ? e.target.closest(".lg-cell") : null;
    return t ? +t.dataset.i : -1;
  }
  boardEl.addEventListener("pointerdown", function (e) {
    var i = cellFromEvent(e); if (i < 0) return;
    var V = VARIANTS[app.variant];
    app.selected = i;
    if (V.game === "sudoku") { renderBoard(); boardEl.focus({ preventScroll: true }); return; }
    if (app.session.solved) { renderBoard(); return; }
    if (V.game === "star") {
      e.preventDefault();
      var m = app.session.marks[i];
      if (e.button === 2) { starSet(i, m === 1 ? 0 : 1); app.drag = null; return; }
      if (app.starTool === "star") { starSet(i, m === 2 ? 0 : 2); app.drag = null; return; }
      if (app.starTool === "cross") {
        var nv = m === 1 ? 0 : 1; starSet(i, nv);
        app.drag = { value: nv, start: i, moved: false }; return;
      }
      var before = m;
      starCycle(i);
      app.drag = { value: before === 0 ? 1 : before === 1 ? 0 : -1, start: i, moved: false, cycled: true };
    } else {
      var hm = app.session.marks[i];
      if (e.button === 2) { hitoriSet(i, hm === 1 ? 0 : 1); return; }
      if (app.hitoriTool === "shade") hitoriSet(i, hm === 1 ? 0 : 1);
      else if (app.hitoriTool === "keep") hitoriSet(i, hm === 2 ? 0 : 2);
      else hitoriCycle(i);
    }
    boardEl.focus({ preventScroll: true });
  });
  boardEl.addEventListener("pointermove", function (e) {
    if (!app.drag || app.drag.value < 0 || VARIANTS[app.variant].game !== "star" || app.session.solved) return;
    if (e.buttons === 0 && e.pointerType === "mouse") return;
    var el = document.elementFromPoint(e.clientX, e.clientY);
    var cell = el && el.closest ? el.closest(".lg-cell") : null;
    if (!cell || !boardEl.contains(cell)) return;
    var i = +cell.dataset.i;
    if (i === app.drag.start && !app.drag.moved) return;
    app.drag.moved = true;
    app.selected = i;
    var cur = app.session.marks[i];
    if (app.drag.value === 1 && cur === 0) starSet(i, 1);
    else if (app.drag.value === 0 && cur === 1) starSet(i, 0);
    else renderBoard();
  });
  window.addEventListener("pointerup", function () { app.drag = null; });
  window.addEventListener("pointercancel", function () { app.drag = null; });
  boardEl.addEventListener("contextmenu", function (e) { if (VARIANTS[app.variant].game !== "sudoku") e.preventDefault(); });

  boardEl.addEventListener("keydown", function (e) {
    var V = VARIANTS[app.variant], n = V.n, i = app.selected, p = rc(i, n);
    var k = e.key;
    var moved = true;
    if (k === "ArrowUp") p[0] = Math.max(0, p[0] - 1);
    else if (k === "ArrowDown") p[0] = Math.min(n - 1, p[0] + 1);
    else if (k === "ArrowLeft") p[1] = Math.max(0, p[1] - 1);
    else if (k === "ArrowRight") p[1] = Math.min(n - 1, p[1] + 1);
    else moved = false;
    if (moved) { e.preventDefault(); app.selected = p[0] * n + p[1]; renderBoard(); return; }
    if ((e.ctrlKey || e.metaKey) && k.toLowerCase() === "z") { e.preventDefault(); if (e.shiftKey) redo(); else undo(); return; }
    if ((e.ctrlKey || e.metaKey) && k.toLowerCase() === "y") { e.preventDefault(); redo(); return; }
    if (V.game === "sudoku") {
      if (/^[1-9]$/.test(k)) { e.preventDefault(); sudokuEnter(+k); }
      else if (k === "Backspace" || k === "Delete" || k === "0") { e.preventDefault(); sudokuErase(); }
      else if (k.toLowerCase() === "n") { e.preventDefault(); store.prefs.notes = !store.prefs.notes; saveStore(); renderControls(); }
    } else if (V.game === "star") {
      if (k === " " || k === "Enter") { e.preventDefault(); starCycle(i); }
      else if (k.toLowerCase() === "x") { e.preventDefault(); starSet(i, app.session.marks[i] === 1 ? 0 : 1); }
      else if (k.toLowerCase() === "s") { e.preventDefault(); starSet(i, app.session.marks[i] === 2 ? 0 : 2); }
      else if (k === "Backspace" || k === "Delete") { e.preventDefault(); starSet(i, 0); }
    } else {
      if (k === " " || k === "Enter") { e.preventDefault(); hitoriCycle(i); }
      else if (k.toLowerCase() === "s") { e.preventDefault(); hitoriSet(i, app.session.marks[i] === 1 ? 0 : 1); }
      else if (k.toLowerCase() === "k") { e.preventDefault(); hitoriSet(i, app.session.marks[i] === 2 ? 0 : 2); }
      else if (k === "Backspace" || k === "Delete") { e.preventDefault(); hitoriSet(i, 0); }
    }
  });

  controlsEl.addEventListener("click", function (e) {
    var b = e.target.closest("button"); if (!b) return;
    if (b.dataset.num) { sudokuEnter(+b.dataset.num); return; }
    if (b.dataset.tool) {
      if (VARIANTS[app.variant].game === "star") app.starTool = b.dataset.tool; else app.hitoriTool = b.dataset.tool;
      renderControls(); return;
    }
    switch (b.id) {
      case "lg-notes": store.prefs.notes = !store.prefs.notes; saveStore(); renderControls(); break;
      case "lg-erase": sudokuErase(); break;
      case "lg-undo": undo(); break;
      case "lg-redo": redo(); break;
      case "lg-hint-btn": showHint(); break;
      case "lg-conf": store.prefs.conflicts = !store.prefs.conflicts; saveStore(); renderAll(); break;
    }
  });
  $("lg-hint-apply").addEventListener("click", applyHint);
  $("lg-hint-close").addEventListener("click", function () { clearHint(); renderBoard(); boardEl.focus({ preventScroll: true }); });

  sizesEl.addEventListener("click", function (e) {
    var b = e.target.closest("[data-variant]"); if (!b) return;
    app.variant = b.dataset.variant; store.lastVariant[app.game] = app.variant; saveStore();
    $("lg-copy-note").textContent = "";
    loadCurrent();
  });
  function selectGame(game) {
    app.game = game;
    var lv = store.lastVariant[game];
    app.variant = lv && VARIANTS[lv] && VARIANTS[lv].game === game ? lv : GAME_VARIANTS[game][0];
    $("lg-copy-note").textContent = "";
    loadCurrent();
  }
  var tabs = Array.prototype.slice.call(document.querySelectorAll(".lg-tab"));
  tabs.forEach(function (t, idx) {
    t.addEventListener("click", function () { selectGame(t.dataset.game); });
    t.addEventListener("keydown", function (e) {
      var j = -1;
      if (e.key === "ArrowRight") j = (idx + 1) % tabs.length;
      else if (e.key === "ArrowLeft") j = (idx - 1 + tabs.length) % tabs.length;
      else if (e.key === "Home") j = 0;
      else if (e.key === "End") j = tabs.length - 1;
      if (j >= 0) { e.preventDefault(); tabs[j].focus(); selectGame(tabs[j].dataset.game); }
    });
  });
  $("lg-mode-daily").addEventListener("click", function () { app.mode = "daily"; $("lg-copy-note").textContent = ""; loadCurrent(); });
  $("lg-mode-practice").addEventListener("click", function () { app.mode = "practice"; $("lg-copy-note").textContent = ""; loadCurrent(); });
  $("lg-new-board").addEventListener("click", function () {
    var v = app.variant, bank = BANK[v] || [];
    var cur = app.practiceIdx[v] || 0;
    var next = (cur + 1) % bank.length;
    if (next === dailyIndex(v, today)) next = (next + 1) % bank.length;
    app.practiceIdx[v] = next; store.practice[v] = next;
    $("lg-copy-note").textContent = "";
    loadCurrent();
  });
  $("lg-timer-toggle").addEventListener("click", function () { store.prefs.hideTimer = !store.prefs.hideTimer; saveStore(); renderToolbar(); renderSolved(); });
  $("lg-copy").addEventListener("click", copyScore);
  $("lg-solved-copy").addEventListener("click", copyScore);

  /* How to play */
  var HOW = {
    sudoku: "<h3>Guided Sudoku</h3><ul><li>Fill every square so that each row, each column, and each outlined box contains the numbers 1 to 6 (warmup) or 1 to 9 (classic) exactly once.</li><li>Dark numbers are given and cannot be changed. Select a square, then type or tap a number.</li><li>Use <strong>Notes</strong> to jot small pencil marks for possible numbers.</li><li><strong>Explain Next Step</strong> highlights a square and the squares that affect it, and explains the logic, such as a naked single or a hidden single. Read the reasoning first, then choose Apply Hint if you wish.</li></ul>",
    star: "<h3>Star Battle</h3><ul><li>Place stars so that each row, each column, and each outlined region contains exactly one star on the 6 by 6 board, or exactly two stars on the 8 by 8 board.</li><li>Stars may not touch each other, not even diagonally.</li><li>Tap a square to cycle from empty to an exclusion mark to a star. Drag across squares or right-click to add exclusion marks quickly.</li><li><strong>Explain Next Step</strong> shows the next logical deduction and why it works.</li></ul>",
    hitori: "<h3>Hitori</h3><ul><li>Shade squares so that no number appears more than once among the unshaded squares in any row or column.</li><li>Shaded squares may not touch side by side, though they may touch at a corner.</li><li>All unshaded squares must connect through shared sides.</li><li>Tap a square to cycle from unmarked to shaded to kept (a teal ring).</li><li><strong>Explain Next Step</strong> explains rules such as the sandwich rule and the adjacent pair rule.</li></ul>"
  };
  var howDlg = $("lg-how");
  $("lg-how-btn").addEventListener("click", function () {
    $("lg-how-body").innerHTML = HOW[app.game] + "<h3>Daily and Practice</h3><p>A new Daily puzzle arrives at midnight Central for everyone. Practice mode offers more boards from the verified collection. The timer is optional and can be hidden.</p>";
    if (typeof howDlg.showModal === "function") howDlg.showModal(); else howDlg.setAttribute("open", "");
  });
  $("lg-how-close").addEventListener("click", function () { if (typeof howDlg.close === "function") howDlg.close(); else howDlg.removeAttribute("open"); });
  howDlg.addEventListener("click", function (e) { if (e.target === howDlg && typeof howDlg.close === "function") howDlg.close(); });

  /* rollover at midnight Central */
  setInterval(function () { if (chicagoToday() !== today && app.mode === "daily") loadCurrent(); }, 30000);

  /* Testing hook for automated checks. */
  window.LogicGrid = {
    state: function () { return { game: app.game, variant: app.variant, mode: app.mode, key: app.key, pIdx: app.session.pIdx, session: JSON.parse(JSON.stringify(app.session)), puzzle: app.puzzle, today: today, hint: app.hint }; },
    scoreCard: scoreCard
  };

  if (location.hash) {
    var hh = location.hash.replace("#", "");
    if (VARIANTS[hh]) { app.game = VARIANTS[hh].game; app.variant = hh; }
    else if (GAME_VARIANTS[hh]) { app.game = hh; app.variant = GAME_VARIANTS[hh][0]; }
  }
  loadCurrent();
})();
