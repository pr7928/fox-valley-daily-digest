/* Fox Valley Word Search (/games/word/). The puzzle is generated in the browser from the Central-time date. */
(function (root) {
  "use strict";
  var SIZE = 12;
  var WORDS_PER_DAY = 10;
  var START = Date.UTC(2026, 11, 6); // puzzle #1
  var SHARE_URL = "foxvalleydailydigest.com/games/word/";
  var TZ = "America/Chicago";
  var BLOCK = ["ASS", "SEX", "TIT", "CUM", "FUCK", "SHIT", "PISS", "CUNT", "DICK", "COCK", "CRAP", "DAMN", "HELL",
    "BUTT", "FART", "POO", "PEE", "NUDE", "KILL", "DIE", "RAPE", "SLUT", "WHORE", "BITCH", "ANUS", "PORN", "NAZI",
    "KKK", "TRUMP", "BIDEN", "GUN"];
  var DIRS_FWD = [[0, 1], [1, 0], [1, 1], [-1, 1]];
  var DIRS_BACK = [[0, -1], [-1, 0], [-1, -1], [1, -1]];
  var ALL_DIRS = DIRS_FWD.concat(DIRS_BACK);

  /* ---------- deterministic engine (also used by the node tests) ---------- */
  function xmur3(str) {
    var h = 1779033703 ^ str.length;
    for (var i = 0; i < str.length; i++) {
      h = Math.imul(h ^ str.charCodeAt(i), 3432918353);
      h = (h << 13) | (h >>> 19);
    }
    return function () {
      h = Math.imul(h ^ (h >>> 16), 2246822507);
      h = Math.imul(h ^ (h >>> 13), 3266489909);
      return (h ^= h >>> 16) >>> 0;
    };
  }
  function mulberry32(a) {
    return function () {
      a |= 0; a = (a + 0x6D2B79F5) | 0;
      var t = Math.imul(a ^ (a >>> 15), 1 | a);
      t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
  }
  function rngFor(label) { return mulberry32(xmur3(label)()); }
  function shuffle(arr, rng) {
    var a = arr.slice();
    for (var i = a.length - 1; i > 0; i--) {
      var j = Math.floor(rng() * (i + 1));
      var t = a[i]; a[i] = a[j]; a[j] = t;
    }
    return a;
  }
  function mod(a, n) { return ((a % n) + n) % n; }

  function dayNumber(dateStr) {
    var p = dateStr.split("-").map(Number);
    return Math.round((Date.UTC(p[0], p[1] - 1, p[2]) - START) / 864e5) + 1;
  }

  // Rotating picks: every town cycles through its own shuffled list, so a word returns only after the whole list.
  function cyclePick(list, town, index) {
    var cycle = Math.floor(index / list.length);
    var order = shuffle(list, rngFor("fvdd-ws-" + town + "-" + cycle));
    return order[mod(index, list.length)];
  }
  function pickWords(bank, n, attempt) {
    var by = { B: [], G: [], S: [], A: [] };
    bank.forEach(function (e) { by[e.t].push(e); });
    var picks = [];
    var perTown = [["B", 3], ["G", 3], ["S", 3]];
    perTown.forEach(function (pt) {
      for (var k = 0; k < pt[1]; k++) picks.push(cyclePick(by[pt[0]], pt[0], n * pt[1] + k));
    });
    picks.push(cyclePick(by.A, "A", n));
    if (attempt > 0) { // rare retry: swap in different words, still 3 + 3 + 3 + 1
      var rng = rngFor("fvdd-ws-retry-" + n + "-" + attempt);
      picks = [];
      [["B", 3], ["G", 3], ["S", 3], ["A", 1]].forEach(function (pt) {
        shuffle(by[pt[0]], rng).slice(0, pt[1]).forEach(function (e) { picks.push(e); });
      });
    }
    return picks;
  }

  function lineStrings(grid) {
    var out = [];
    ALL_DIRS.forEach(function (d) {
      for (var r = 0; r < SIZE; r++) {
        for (var c = 0; c < SIZE; c++) {
          var pr = r - d[0], pc = c - d[1];
          if (pr >= 0 && pr < SIZE && pc >= 0 && pc < SIZE) continue; // not a line start
          var s = "", rr = r, cc = c;
          while (rr >= 0 && rr < SIZE && cc >= 0 && cc < SIZE) { s += grid[rr][cc]; rr += d[0]; cc += d[1]; }
          out.push(s);
        }
      }
    });
    return out;
  }
  function countOccurrences(lines, word) {
    var n = 0;
    lines.forEach(function (s) {
      var i = s.indexOf(word);
      while (i !== -1) { n++; i = s.indexOf(word, i + 1); }
    });
    return n;
  }

  function tryBuild(entries, rng) {
    var grid = [];
    for (var r = 0; r < SIZE; r++) { grid.push([]); for (var c = 0; c < SIZE; c++) grid[r].push(""); }
    var order = entries.slice().sort(function (a, b) { return b.w.length - a.w.length || (a.w < b.w ? -1 : 1); });
    var placed = [];
    var backs = 0;
    for (var i = 0; i < order.length; i++) {
      var word = order[i].w, ok = false;
      var back = backs < 2 && rng() < 0.25;
      var avail = (back ? DIRS_BACK : DIRS_FWD).slice();
      while (avail.length && !ok) {
        // pick a direction first (so diagonals are as common as straight lines), then any spot where the word fits
        var d = avail.splice(Math.floor(rng() * avail.length), 1)[0];
        var spots = [];
        for (var r0 = 0; r0 < SIZE; r0++) {
          for (var c0 = 0; c0 < SIZE; c0++) {
            var r1 = r0 + d[0] * (word.length - 1), c1 = c0 + d[1] * (word.length - 1);
            if (r1 < 0 || r1 >= SIZE || c1 < 0 || c1 >= SIZE) continue;
            var fits = true;
            for (var k = 0; k < word.length; k++) {
              var cur = grid[r0 + d[0] * k][c0 + d[1] * k];
              if (cur !== "" && cur !== word[k]) { fits = false; break; }
            }
            if (fits) spots.push([r0, c0]);
          }
        }
        if (!spots.length) continue;
        var sp = spots[Math.floor(rng() * spots.length)];
        var cells = [];
        for (var k2 = 0; k2 < word.length; k2++) {
          grid[sp[0] + d[0] * k2][sp[1] + d[1] * k2] = word[k2];
          cells.push([sp[0] + d[0] * k2, sp[1] + d[1] * k2]);
        }
        if (back) backs++;
        placed.push({ w: word, l: order[i].l, t: order[i].t, f: order[i].f, cells: cells, back: back });
        ok = true;
      }
      if (!ok) return null;
    }
    var pool = entries.map(function (e) { return e.w; }).join("");
    var ABC = "ABCDEFGHIJKLMNOPQRSTUVWXYZ";
    for (var pass = 0; pass < 300; pass++) {
      var g2 = grid.map(function (row) { return row.slice(); });
      for (var r2 = 0; r2 < SIZE; r2++) {
        for (var c2 = 0; c2 < SIZE; c2++) {
          if (g2[r2][c2] === "") g2[r2][c2] = rng() < 0.55 ? pool[Math.floor(rng() * pool.length)] : ABC[Math.floor(rng() * 26)];
        }
      }
      var lines = lineStrings(g2);
      var good = placed.every(function (p) { return countOccurrences(lines, p.w) === 1; });
      if (good) {
        var joined = lines.join("|");
        good = BLOCK.every(function (b) { return joined.indexOf(b) === -1; });
      }
      if (good) return { grid: g2, words: placed };
    }
    return null;
  }

  function generate(bank, dateStr) {
    var n = dayNumber(dateStr);
    for (var attempt = 0; attempt < 60; attempt++) {
      var entries = pickWords(bank, n, attempt);
      var rng = rngFor("fvdd-ws-grid-" + dateStr + "-" + attempt);
      var total = entries.reduce(function (s, e) { return s + e.w.length; }, 0);
      if (total > 104 && attempt < 40) continue; // keep the grid from getting crowded
      var res = tryBuild(entries, rng);
      if (res) {
        res.words = shuffle(res.words, rngFor("fvdd-ws-list-" + dateStr)).sort(function (a, b) {
          var ta = "BGSA".indexOf(a.t), tb = "BGSA".indexOf(b.t);
          return ta - tb || (a.w < b.w ? -1 : 1);
        });
        res.n = n; res.date = dateStr; res.attempt = attempt;
        return res;
      }
    }
    throw new Error("could not build a puzzle for " + dateStr);
  }

  var API = { generate: generate, dayNumber: dayNumber, lineStrings: lineStrings, countOccurrences: countOccurrences, SIZE: SIZE };
  if (typeof module !== "undefined" && module.exports) { module.exports = API; }
  if (typeof document === "undefined") { return; }
  root.FVDD_WS = API;

  /* ---------- page ---------- */
  var TOWN_NAME = { B: "Batavia", G: "Geneva", S: "St. Charles", A: "Fox Valley" };
  var STORE = "fvdd.ws.v1.";
  var STATS = "fvdd.ws.stats.v1";
  var puzzle = null, state = null, els = {};
  var cells = [];
  var anchor = null;       // {r,c} first tap or key press
  var drag = null;         // {r,c,end:{r,c},moved}
  var timerId = null, lastTick = 0, hintCell = null, focusRC = { r: 0, c: 0 };
  var reduceMotion = root.matchMedia && root.matchMedia("(prefers-reduced-motion: reduce)").matches;

  function $(id) { return document.getElementById(id); }
  function centralDate() {
    var q = /[?&]date=(\d{4}-\d{2}-\d{2})/.exec(root.location.search);
    if (q) return q[1];
    return new Date().toLocaleDateString("en-CA", { timeZone: TZ });
  }
  function centralSecondsIntoDay() {
    var parts = new Intl.DateTimeFormat("en-GB", { timeZone: TZ, hour: "2-digit", minute: "2-digit", second: "2-digit", hourCycle: "h23" }).formatToParts(new Date());
    var v = {};
    parts.forEach(function (p) { v[p.type] = parseInt(p.value, 10); });
    return v.hour * 3600 + v.minute * 60 + v.second;
  }
  function fmtTime(ms) {
    var s = Math.floor(ms / 1000), m = Math.floor(s / 60);
    return m + ":" + ("0" + (s % 60)).slice(-2);
  }
  function longDate(ds) {
    var p = ds.split("-").map(Number);
    return new Date(Date.UTC(p[0], p[1] - 1, p[2], 12)).toLocaleDateString("en-US", { timeZone: "UTC", weekday: "long", month: "long", day: "numeric", year: "numeric" });
  }

  function loadState(ds) {
    try {
      var raw = localStorage.getItem(STORE + ds);
      if (raw) {
        var s = JSON.parse(raw);
        if (s && s.d === ds) return { d: ds, found: s.found || [], ms: s.ms || 0, hints: s.hints || 0, done: !!s.done, started: !!s.started };
      }
    } catch (e) { /* storage blocked */ }
    return { d: ds, found: [], ms: 0, hints: 0, done: false, started: false };
  }
  function saveState() {
    try { localStorage.setItem(STORE + state.d, JSON.stringify(state)); } catch (e) { /* ignore */ }
  }
  function pruneOld(ds) {
    try {
      var cutoff = dayNumber(ds) - 30;
      for (var i = localStorage.length - 1; i >= 0; i--) {
        var k = localStorage.key(i);
        if (k && k.indexOf(STORE) === 0) {
          var d = k.slice(STORE.length);
          if (/^\d{4}-\d{2}-\d{2}$/.test(d) && dayNumber(d) < cutoff) localStorage.removeItem(k);
        }
      }
    } catch (e) { /* ignore */ }
  }
  function loadStats() {
    try { return Object.assign({ solved: 0, best: 0, streak: 0, last: "" }, JSON.parse(localStorage.getItem(STATS) || "{}")); }
    catch (e) { return { solved: 0, best: 0, streak: 0, last: "" }; }
  }

  function key(r, c) { return r + "," + c; }
  function setMsg(text, bad) { els.msg.textContent = text || ""; els.msg.className = "ws-msg" + (bad ? " is-error" : ""); }

  function buildGrid() {
    els.grid.textContent = "";
    cells = [];
    for (var r = 0; r < SIZE; r++) {
      var row = document.createElement("div");
      row.className = "ws-row"; row.setAttribute("role", "row");
      cells.push([]);
      for (var c = 0; c < SIZE; c++) {
        var cell = document.createElement("div");
        cell.className = "ws-cell"; cell.setAttribute("role", "gridcell");
        cell.setAttribute("tabindex", r === 0 && c === 0 ? "0" : "-1");
        cell.setAttribute("aria-label", "Row " + (r + 1) + ", column " + (c + 1) + ", " + puzzle.grid[r][c]);
        cell.dataset.r = r; cell.dataset.c = c;
        var span = document.createElement("span");
        span.textContent = puzzle.grid[r][c];
        span.setAttribute("aria-hidden", "true");
        cell.appendChild(span);
        row.appendChild(cell);
        cells[r].push(cell);
      }
      els.grid.appendChild(row);
    }
  }

  function buildList() {
    els.list.textContent = "";
    puzzle.words.forEach(function (w, i) {
      var li = document.createElement("li");
      var b = document.createElement("button");
      b.type = "button"; b.className = "ws-word"; b.dataset.i = i;
      b.setAttribute("aria-disabled", "true");
      b.innerHTML = '<span class="ws-word__name"></span><span class="ws-chip ws-chip--' + w.t + '"></span>';
      b.querySelector(".ws-word__name").textContent = w.l;
      b.querySelector(".ws-chip").textContent = TOWN_NAME[w.t];
      li.appendChild(b);
      els.list.appendChild(li);
    });
    els.total.textContent = String(puzzle.words.length);
  }

  function clearSel() {
    for (var r = 0; r < SIZE; r++) for (var c = 0; c < SIZE; c++) {
      cells[r][c].classList.remove("is-sel", "is-anchor");
    }
  }
  function lineCells(a, b) {
    // snap the end point to the nearest straight line from a; returns array of {r,c}
    var dr = b.r - a.r, dc = b.c - a.c;
    if (dr === 0 && dc === 0) return [{ r: a.r, c: a.c }];
    var ang = Math.atan2(dr, dc);
    var step = Math.round(ang / (Math.PI / 4));
    var sr = [0, 1, 1, 1, 0, -1, -1, -1][mod(step, 8)];
    var sc = [1, 1, 0, -1, -1, -1, 0, 1][mod(step, 8)];
    var len = Math.round((dr * sr + dc * sc) / (sr * sr + sc * sc));
    if (len < 0) len = 0;
    while (len > 0) {
      var er = a.r + sr * len, ec = a.c + sc * len;
      if (er >= 0 && er < SIZE && ec >= 0 && ec < SIZE) break;
      len--;
    }
    var out = [];
    for (var k = 0; k <= len; k++) out.push({ r: a.r + sr * k, c: a.c + sc * k });
    return out;
  }
  function exactLine(a, b) {
    var dr = b.r - a.r, dc = b.c - a.c;
    if (dr === 0 && dc === 0) return null;
    if (dr !== 0 && dc !== 0 && Math.abs(dr) !== Math.abs(dc)) return null;
    var n = Math.max(Math.abs(dr), Math.abs(dc)), out = [];
    for (var k = 0; k <= n; k++) out.push({ r: a.r + Math.sign(dr) * k, c: a.c + Math.sign(dc) * k });
    return out;
  }
  function paintSel(line) {
    clearSel();
    line.forEach(function (p) { cells[p.r][p.c].classList.add("is-sel"); });
  }
  function paintAnchor(a) {
    clearSel();
    if (a) cells[a.r][a.c].classList.add("is-sel", "is-anchor");
  }

  function wordIndexFor(line) {
    if (line.length < 2) return -1;
    var a = line[0], b = line[line.length - 1];
    for (var i = 0; i < puzzle.words.length; i++) {
      var cs = puzzle.words[i].cells, s = cs[0], e = cs[cs.length - 1];
      if (cs.length !== line.length) continue;
      if ((s[0] === a.r && s[1] === a.c && e[0] === b.r && e[1] === b.c) ||
          (s[0] === b.r && s[1] === b.c && e[0] === a.r && e[1] === a.c)) return i;
    }
    return -1;
  }

  function colorFor(i) { return i % 6; }
  function markFound(i, announce) {
    var w = puzzle.words[i];
    w.cells.forEach(function (p) {
      var el = cells[p[0]][p[1]];
      el.classList.add("is-found");
      for (var k = 0; k < 6; k++) el.classList.remove("f" + k);
      el.classList.add("f" + colorFor(i));
    });
    var btn = els.list.querySelectorAll(".ws-word")[i];
    btn.classList.add("is-found");
    btn.setAttribute("aria-disabled", "false");
    btn.setAttribute("aria-label", w.l + ", " + TOWN_NAME[w.t] + ", found. Press to read a fact.");
    btn.dataset.color = colorFor(i);
    els.found.textContent = String(state.found.length);
    if (announce) showFact(i);
  }
  function showFact(i) {
    var w = puzzle.words[i];
    els.fact.hidden = false;
    els.fact.innerHTML = '<p class="ws-fact__kicker"></p><p class="ws-fact__text"></p>';
    els.fact.querySelector(".ws-fact__kicker").textContent = w.l + " · " + TOWN_NAME[w.t];
    els.fact.querySelector(".ws-fact__text").textContent = w.f;
  }

  function ensureTimer() {
    if (state.done || timerId) return;
    state.started = true;
    lastTick = Date.now();
    timerId = root.setInterval(tick, 500);
  }
  function stopTimer() { if (timerId) { root.clearInterval(timerId); timerId = null; } }
  function tick() {
    var now = Date.now();
    if (!document.hidden) state.ms += now - lastTick;
    lastTick = now;
    els.timer.textContent = fmtTime(state.ms);
    if (Math.floor(state.ms / 1000) % 5 === 0) saveState();
    checkRollover();
  }

  function attempt(line) {
    clearSel();
    var i = wordIndexFor(line);
    if (i === -1) {
      setMsg("Not one of today’s words. Keep looking!", false);
      if (!reduceMotion) {
        line.forEach(function (p) { cells[p.r][p.c].classList.add("is-miss"); });
        root.setTimeout(function () { line.forEach(function (p) { cells[p.r][p.c].classList.remove("is-miss"); }); }, 350);
      }
      return;
    }
    if (state.found.indexOf(i) !== -1) { setMsg("You already found " + puzzle.words[i].l + ".", false); showFact(i); return; }
    ensureTimer();
    state.found.push(i);
    clearHint();
    markFound(i, true);
    setMsg("Found " + puzzle.words[i].l + "! " + (puzzle.words.length - state.found.length) + " to go.", false);
    saveState();
    if (state.found.length === puzzle.words.length) finish(true);
  }

  function finish(fresh) {
    stopTimer();
    var wasDone = state.done;
    state.done = true;
    saveState();
    els.timer.textContent = fmtTime(state.ms);
    if (fresh && !wasDone) {
      var st = loadStats();
      st.solved += 1;
      if (!st.best || state.ms < st.best) st.best = state.ms;
      var y = new Date(Date.UTC.apply(null, puzzle.date.split("-").map(function (v, i) { return i === 1 ? v - 1 : +v; })) - 864e5);
      var yd = y.getUTCFullYear() + "-" + ("0" + (y.getUTCMonth() + 1)).slice(-2) + "-" + ("0" + y.getUTCDate()).slice(-2);
      st.streak = st.last === yd ? st.streak + 1 : (st.last === puzzle.date ? st.streak : 1);
      st.last = puzzle.date;
      try { localStorage.setItem(STATS, JSON.stringify(st)); } catch (e) { /* ignore */ }
    }
    var stats = loadStats();
    els.result.hidden = false;
    els.resultline.textContent = "All " + puzzle.words.length + " words in " + fmtTime(state.ms) +
      (state.hints ? " (" + state.hints + (state.hints === 1 ? " hint" : " hints") + ")" : "") +
      ". Solved " + stats.solved + (stats.solved === 1 ? " puzzle" : " puzzles") + " on this device · best " + fmtTime(stats.best || state.ms) +
      " · streak " + stats.streak + (stats.streak === 1 ? " day" : " days") + ".";
    setMsg("You found them all!", false);
    if (fresh && !wasDone) { try { els.result.scrollIntoView({ block: "nearest", behavior: reduceMotion ? "auto" : "smooth" }); } catch (e) { /* ignore */ } }
    paintCountdown();
  }

  function clearHint() { if (hintCell) { hintCell.classList.remove("is-hint"); hintCell = null; } }
  function giveHint() {
    if (state.done) return;
    var left = [];
    puzzle.words.forEach(function (w, i) { if (state.found.indexOf(i) === -1) left.push(i); });
    if (!left.length) return;
    clearHint();
    var i = left[Math.floor(Math.random() * left.length)];
    var p = puzzle.words[i].cells[0];
    hintCell = cells[p[0]][p[1]];
    hintCell.classList.add("is-hint");
    state.hints += 1;
    ensureTimer();
    saveState();
    setMsg("Hint: " + puzzle.words[i].l + " starts at the ringed letter (row " + (p[0] + 1) + ", column " + (p[1] + 1) + ").", false);
  }

  function shareText() {
    return "Fox Valley Word Search #" + puzzle.n + " 🔎\nFound all " + puzzle.words.length + " words in " + fmtTime(state.ms) +
      (state.hints ? " (" + state.hints + (state.hints === 1 ? " hint" : " hints") + ")" : "") + "\n" + SHARE_URL;
  }
  function copyShare() {
    var text = shareText();
    function ok() { els.share.textContent = "Copied!"; root.setTimeout(function () { els.share.textContent = "Copy My Result"; }, 2000); }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(ok, fallback);
    } else { fallback(); }
    function fallback() {
      var ta = document.createElement("textarea");
      ta.value = text; ta.setAttribute("readonly", ""); ta.style.position = "fixed"; ta.style.opacity = "0";
      document.body.appendChild(ta); ta.select();
      try { document.execCommand("copy"); ok(); } catch (e) { setMsg(text, false); }
      document.body.removeChild(ta);
    }
  }

  function paintCountdown() {
    var left = 86400 - centralSecondsIntoDay();
    var h = Math.floor(left / 3600), m = Math.floor((left % 3600) / 60), s = left % 60;
    els.countdown.textContent = h + "h " + ("0" + m).slice(-2) + "m " + ("0" + s).slice(-2) + "s";
  }
  function checkRollover() {
    if (/[?&]date=/.test(root.location.search)) return;
    if (centralDate() !== puzzle.date) { stopTimer(); init(); }
  }

  /* ---------- input ---------- */
  function cellAt(ev) {
    var rect = els.grid.getBoundingClientRect();
    var x = (ev.clientX - rect.left) / rect.width, y = (ev.clientY - rect.top) / rect.height;
    var c = Math.floor(x * SIZE), r = Math.floor(y * SIZE);
    return { r: Math.max(0, Math.min(SIZE - 1, r)), c: Math.max(0, Math.min(SIZE - 1, c)) };
  }
  function onDown(ev) {
    if (state.done || (ev.pointerType === "mouse" && ev.button !== 0)) return;
    ev.preventDefault();
    var p = cellAt(ev);
    focusCell(p.r, p.c, false);
    if (anchor) { // second tap of tap-start / tap-end
      var line = lineCells(anchor, p);
      var a = anchor; anchor = null; clearSel();
      if (line.length > 1) { ensureTimer(); attempt(line); drag = null; return; }
      if (a.r === p.r && a.c === p.c) { setMsg(""); drag = null; return; }
    }
    try { els.grid.setPointerCapture(ev.pointerId); } catch (e) { /* ignore */ }
    drag = { r: p.r, c: p.c, end: p, moved: false, id: ev.pointerId };
    paintSel([p]);
    ensureTimer();
  }
  function onMove(ev) {
    if (!drag || ev.pointerId !== drag.id) return;
    var p = cellAt(ev);
    var line = lineCells({ r: drag.r, c: drag.c }, p);
    var last = line[line.length - 1];
    if (last.r !== drag.r || last.c !== drag.c) drag.moved = true;
    drag.end = last;
    paintSel(line);
  }
  function onUp(ev) {
    if (!drag || ev.pointerId !== drag.id) return;
    var d = drag; drag = null;
    try { els.grid.releasePointerCapture(ev.pointerId); } catch (e) { /* ignore */ }
    if (!d.moved) { // a plain tap: wait for the second tap
      anchor = { r: d.r, c: d.c };
      paintAnchor(anchor);
      setMsg("First letter chosen. Tap the last letter of the word.", false);
      return;
    }
    attempt(lineCells({ r: d.r, c: d.c }, d.end));
  }
  function onCancel() { drag = null; anchor = null; clearSel(); }

  function focusCell(r, c, doFocus) {
    var old = cells[focusRC.r][focusRC.c];
    old.setAttribute("tabindex", "-1");
    focusRC = { r: r, c: c };
    var el = cells[r][c];
    el.setAttribute("tabindex", "0");
    if (doFocus) el.focus({ preventScroll: false });
  }
  function onKey(ev) {
    var t = ev.target;
    if (!t || !t.classList || !t.classList.contains("ws-cell")) return;
    var r = +t.dataset.r, c = +t.dataset.c, nr = r, nc = c;
    switch (ev.key) {
      case "ArrowRight": nc = Math.min(SIZE - 1, c + 1); break;
      case "ArrowLeft": nc = Math.max(0, c - 1); break;
      case "ArrowDown": nr = Math.min(SIZE - 1, r + 1); break;
      case "ArrowUp": nr = Math.max(0, r - 1); break;
      case "Home": nc = 0; break;
      case "End": nc = SIZE - 1; break;
      case "Escape": anchor = null; clearSel(); setMsg("Selection cleared."); return;
      case "Enter": case " ":
        ev.preventDefault();
        if (state.done) return;
        if (!anchor) {
          anchor = { r: r, c: c }; paintAnchor(anchor); ensureTimer();
          setMsg("First letter chosen at row " + (r + 1) + ", column " + (c + 1) + ". Move to the last letter and press Enter.", false);
        } else if (anchor.r === r && anchor.c === c) {
          anchor = null; clearSel(); setMsg("Selection cleared.");
        } else {
          var line = exactLine(anchor, { r: r, c: c });
          anchor = null;
          if (!line) { clearSel(); setMsg("Those two letters are not in a straight line. Try again.", true); }
          else attempt(line);
        }
        return;
      default: return;
    }
    ev.preventDefault();
    focusCell(nr, nc, true);
    if (anchor) {
      var ln = exactLine(anchor, { r: nr, c: nc });
      if (ln) paintSel(ln); else paintAnchor(anchor);
    }
  }

  function init() {
    var bank = root.FVDD_WS_BANK;
    if (!bank || !bank.length) { setMsg("The puzzle could not load.", true); return; }
    var ds = centralDate();
    puzzle = generate(bank, ds);
    state = loadState(ds);
    pruneOld(ds);
    anchor = null; drag = null; hintCell = null;
    els.num.textContent = "Puzzle #" + puzzle.n;
    els.date.textContent = longDate(ds);
    buildGrid(); buildList();
    els.fact.hidden = true; els.result.hidden = true;
    els.found.textContent = "0";
    state.found.forEach(function (i) { if (puzzle.words[i]) markFound(i, false); });
    els.found.textContent = String(state.found.length);
    els.timer.textContent = fmtTime(state.ms);
    setMsg(state.found.length ? "Welcome back. " + (puzzle.words.length - state.found.length) + " words to go." : "");
    stopTimer();
    if (state.found.length === puzzle.words.length) finish(false);
    else if (state.started) { lastTick = Date.now(); timerId = root.setInterval(tick, 500); }
    els.hint.disabled = state.done;
  }

  function boot() {
    ["grid", "msg", "list", "found", "total", "timer", "fact", "result", "resultline", "countdown", "share", "hint", "num", "date"].forEach(function (id) { els[id] = $("ws-" + id); });
    els.how = $("ws-how"); els.howBtn = $("ws-how-btn");
    els.grid.addEventListener("pointerdown", onDown);
    els.grid.addEventListener("pointermove", onMove);
    els.grid.addEventListener("pointerup", onUp);
    els.grid.addEventListener("pointercancel", onCancel);
    els.grid.addEventListener("keydown", onKey);
    els.grid.addEventListener("contextmenu", function (e) { e.preventDefault(); });
    els.list.addEventListener("click", function (e) {
      var b = e.target.closest(".ws-word");
      if (b && b.classList.contains("is-found")) showFact(+b.dataset.i);
    });
    els.hint.addEventListener("click", function () { giveHint(); els.hint.disabled = state.done; });
    els.share.addEventListener("click", copyShare);
    els.howBtn.addEventListener("click", function () {
      els.how.scrollIntoView({ behavior: reduceMotion ? "auto" : "smooth", block: "start" });
      var h = $("ws-how-title"); h.setAttribute("tabindex", "-1"); h.focus({ preventScroll: true });
    });
    document.addEventListener("visibilitychange", function () { lastTick = Date.now(); if (!document.hidden) checkRollover(); });
    root.setInterval(function () { if (state && state.done) paintCountdown(); }, 1000);
    init();
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
})(typeof window !== "undefined" ? window : globalThis);
