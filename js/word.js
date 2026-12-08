/* Fox Valley Word Search (/games/word/). The puzzle is generated in the browser from the Central-time date. */
(function (root) {
  "use strict";
  var SIZE = 13;          // 13x13 fits 15 words in all 8 directions (checked for a year of puzzles)
  var WORDS_PER_DAY = 15; // 5 Batavia + 5 Geneva + 4 St. Charles + 1 shared Fox Valley
  var START = Date.UTC(2026, 11, 6); // puzzle #1
  var SHARE_URL = "foxvalleydailydigest.com/games/word/";
  var TZ = "America/Chicago";
  var BLOCK = ["ASS", "SEX", "TIT", "CUM", "FUCK", "SHIT", "PISS", "CUNT", "DICK", "COCK", "CRAP", "DAMN", "HELL",
    "BUTT", "FART", "POO", "PEE", "NUDE", "KILL", "DIE", "RAPE", "SLUT", "WHORE", "BITCH", "ANUS", "PORN", "NAZI",
    "KKK", "TRUMP", "BIDEN", "GUN"];
  // All 8 directions, like a regular word search: across (both ways), down, up, and all four diagonals.
  var ALL_DIRS = [[0, 1], [0, -1], [1, 0], [-1, 0], [1, 1], [-1, -1], [1, -1], [-1, 1]];
  function dirKey(d) { return d[0] + "," + d[1]; }
  // Balanced direction plan: every direction is used at least once; the extras are spread by a seeded shuffle.
  function dirPlan(count, rng) {
    var base = Math.floor(count / ALL_DIRS.length), extra = count - base * ALL_DIRS.length;
    var order = shuffle(ALL_DIRS, rng), plan = [];
    order.forEach(function (d, i) { for (var k = 0; k < base + (i < extra ? 1 : 0); k++) plan.push(d); });
    return shuffle(plan, rng);
  }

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
  var PER_TOWN = [["B", 5], ["G", 5], ["S", 4], ["A", 1]]; // 15 words a day
  function pickWords(bank, n, attempt) {
    var by = { B: [], G: [], S: [], A: [] };
    bank.forEach(function (e) { by[e.t].push(e); });
    var picks = [];
    if (attempt > 0) { // rare retry: swap in different words, still 5 + 5 + 4 + 1
      var rng = rngFor("fvdd-ws-retry-" + n + "-" + attempt);
      PER_TOWN.forEach(function (pt) {
        shuffle(by[pt[0]], rng).slice(0, pt[1]).forEach(function (e) { picks.push(e); });
      });
    } else {
      PER_TOWN.forEach(function (pt) {
        for (var k = 0; k < pt[1]; k++) picks.push(cyclePick(by[pt[0]], pt[0], n * pt[1] + k));
      });
    }
    return dedupePicks(picks, by, n, attempt);
  }
  function rev(w) { return w.split("").reverse().join(""); }
  function overlaps(a, b) { return b.indexOf(a) !== -1 || rev(b).indexOf(a) !== -1 || a.indexOf(b) !== -1 || rev(a).indexOf(b) !== -1; }
  // Cycle boundaries can repeat a word (two independent shuffles), and one word can sit inside another
  // (FABYAN in FABYANVILLA). Swap such picks for unused words so each puzzle has 15 distinct words.
  function dedupePicks(picks, by, n, attempt) {
    var rng = rngFor("fvdd-ws-dedupe-" + n + "-" + attempt);
    var all = by.B.concat(by.G, by.S, by.A);
    var kept = [];
    function bad(e) { return kept.some(function (k) { return overlaps(k.w, e.w); }); }
    picks.forEach(function (e) {
      if (!bad(e)) { kept.push(e); return; }
      var cands = shuffle(all, rng).filter(function (x) { return !bad(x); });
      var same = cands.filter(function (x) { return x.t === e.t; });
      kept.push(same.length ? same[0] : cands[0]);
    });
    return kept;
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
    var plan = dirPlan(order.length, rng);
    var used = {};
    for (var i = 0; i < order.length; i++) {
      var word = order[i].w, ok = false;
      var planned = plan[i];
      var rest = shuffle(ALL_DIRS, rng).filter(function (d) { return d !== planned; })
        .sort(function (a, b) { return (used[dirKey(a)] || 0) - (used[dirKey(b)] || 0); });
      var avail = [planned].concat(rest);
      for (var ai = 0; ai < avail.length && !ok; ai++) {
        var d = avail[ai];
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
        used[dirKey(d)] = (used[dirKey(d)] || 0) + 1;
        var back = d[0] < 0 || (d[0] === 0 && d[1] < 0);
        placed.push({ w: word, l: order[i].l, t: order[i].t, f: order[i].f, cells: cells, back: back, dir: dirKey(d) });
        ok = true;
      }
      if (!ok) return null;
    }
    var pool = entries.map(function (e) { return e.w; }).join("");
    var ABC = "ABCDEFGHIJKLMNOPQRSTUVWXYZ";
    for (var pass = 0; pass < 400; pass++) {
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
      if (good) { // every puzzle uses all 8 directions
        var dirs = {};
        placed.forEach(function (p) { dirs[p.dir] = 1; });
        if (Object.keys(dirs).length < ALL_DIRS.length) good = false;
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
      if (total > 150 && attempt < 40) continue; // keep the grid from getting crowded (15 words)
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
  // v3 (Dec 7, 2026): Paul reset the Word Search to zero for everyone. Older progress keys are cleared, never read.
  var STORE = "fvdd.ws.v3.";
  var DEFAULT_LIMIT = 5 * 60 * 1000;
  var STATS = "fvdd.ws.stats.v3";
  var OLD_KEYS = /^(fvdd\.ws\.v[12]\.|fvdd\.ws\.stats\.v[12]$|fvdd-word-v1$)/;
  var puzzle = null, state = null, els = {};
  var cells = [];
  var anchor = null;       // {r,c} first tap or key press
  var drag = null;         // {r,c,end:{r,c},moved}
  var timerId = null, lastTick = 0, focusRC = { r: 0, c: 0 };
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
    var s = Math.max(0, Math.floor(ms / 1000)), m = Math.floor(s / 60);
    return m + ":" + ("0" + (s % 60)).slice(-2);
  }
  function limitMs() {
    if (typeof root.FVDD_WS_LIMIT === "number" && root.FVDD_WS_LIMIT > 0) return root.FVDD_WS_LIMIT;
    return DEFAULT_LIMIT;
  }
  function scoreOf() { return state.locked ? state.lockedFound : state.found.length; }
  function remainingMs() {
    if (!state.startedAt) return limitMs();
    var end = state.lockedAt || Date.now();
    return Math.max(0, limitMs() - (end - state.startedAt));
  }
  function usedMs() {
    if (!state.startedAt) return 0;
    var end = state.lockedAt || Date.now();
    return Math.min(limitMs(), Math.max(0, end - state.startedAt));
  }
  function longDate(ds) {
    var p = ds.split("-").map(Number);
    return new Date(Date.UTC(p[0], p[1] - 1, p[2], 12)).toLocaleDateString("en-US", { timeZone: "UTC", weekday: "long", month: "long", day: "numeric", year: "numeric" });
  }

  function normalizeState(s, ds) {
    var st = {
      d: ds,
      found: s.found || [],
      started: !!s.started,
      locked: !!(s.locked || s.done),
      done: !!(s.locked || s.done),
      revealed: !!s.revealed,
      timedOut: !!s.timedOut,
      fun: !!s.fun,
      scored: !!s.scored,
      startedAt: s.startedAt || 0,
      lockedAt: s.lockedAt || 0,
      lockedFound: (s.lockedFound != null) ? s.lockedFound : ((s.locked || s.done) ? (s.found || []).length : null)
    };
    if (!st.startedAt && s.ms && st.started) st.startedAt = Date.now() - s.ms;
    return st;
  }
  function resetOldProgress() {
    try {
      var kill = [];
      for (var i = 0; i < localStorage.length; i++) {
        var k = localStorage.key(i);
        if (k && OLD_KEYS.test(k)) kill.push(k);
      }
      kill.forEach(function (k) { localStorage.removeItem(k); });
    } catch (e) { /* storage blocked */ }
  }
  function loadState(ds) {
    try {
      var raw = localStorage.getItem(STORE + ds);
      if (raw) {
        var s = JSON.parse(raw);
        if (s && s.d === ds) return normalizeState(s, ds);
      }
    } catch (e) { /* storage blocked */ }
    return normalizeState({ d: ds }, ds);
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
  function defaultStats() { return { played: 0, foundTotal: 0, best: 0, streak: 0, last: "" }; }
  function loadStats() {
    try { return Object.assign(defaultStats(), JSON.parse(localStorage.getItem(STATS) || "{}")); }
    catch (e) { return defaultStats(); }
  }
  function avgFound(st) {
    if (!st.played) return "0";
    var a = st.foundTotal / st.played;
    return (Math.round(a * 10) / 10).toString();
  }
  function yesterdayOf(ds) {
    var y = new Date(Date.UTC.apply(null, ds.split("-").map(function (v, i) { return i === 1 ? v - 1 : +v; })) - 864e5);
    return y.getUTCFullYear() + "-" + ("0" + (y.getUTCMonth() + 1)).slice(-2) + "-" + ("0" + y.getUTCDate()).slice(-2);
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

  function lettersOf(s) { return String(s || "").replace(/[^A-Za-z]/g, "").toUpperCase(); }

  // Self-check: read the letters actually drawn on the page and confirm every listed word is hidden in them once.
  function domGrid() {
    var rows = els.grid.querySelectorAll(".ws-row"), g = [];
    for (var r = 0; r < rows.length; r++) {
      var cs = rows[r].querySelectorAll(".ws-cell"), row = [];
      for (var c = 0; c < cs.length; c++) row.push((cs[c].textContent || "").trim().toUpperCase());
      g.push(row);
    }
    return g;
  }
  function domOccurrences(g, word) {
    var S = g.length, n = 0;
    ALL_DIRS.forEach(function (d) {
      for (var r = 0; r < S; r++) {
        for (var c = 0; c < S; c++) {
          var ok = true;
          for (var k = 0; k < word.length; k++) {
            var rr = r + d[0] * k, cc = c + d[1] * k;
            if (rr < 0 || cc < 0 || rr >= S || cc >= (g[rr] || []).length || g[rr][cc] !== word[k]) { ok = false; break; }
          }
          if (ok) n++;
        }
      }
    });
    return n;
  }
  function selfCheck() {
    var g = domGrid();
    if (g.length !== SIZE || g.some(function (row) { return row.length !== SIZE; })) return false;
    var listed = els.list.querySelectorAll(".ws-word");
    if (listed.length !== puzzle.words.length) return false;
    for (var i = 0; i < puzzle.words.length; i++) {
      var w = puzzle.words[i];
      var sameData = puzzle.grid[w.cells[0][0]] !== undefined &&
        w.cells.map(function (p) { return puzzle.grid[p[0]][p[1]]; }).join("") === w.w;
      if (!sameData) return false;
      if (domOccurrences(g, w.w) !== 1) return false;
      if (listed[i].dataset.grid !== w.w) return false;
      var nameEl = listed[i].querySelector(".ws-word__name");
      if (!nameEl || nameEl.textContent !== w.w) return false;
    }
    return true;
  }
  function repairIfMismatch() {
    if (selfCheck()) return true;
    // Redraw both the grid and the list from the same puzzle object, then check again.
    buildGrid();
    buildList();
    state.found.forEach(function (i) { if (puzzle.words[i]) markFound(i, false); });
    if (state.revealed) showMissedWords();
    if (selfCheck()) return true;
    // Still wrong: this page is running a stale or mixed copy of the game files. Reload once with a fresh asset tag.
    try {
      if (!/[?&]fvr=/.test(root.location.search) && !root.sessionStorage.getItem("fvdd.ws.reloaded")) {
        root.sessionStorage.setItem("fvdd.ws.reloaded", "1");
        var u = new URL(root.location.href);
        u.searchParams.set("fvr", String(Date.now()));
        root.location.replace(u.toString());
      }
    } catch (e) { /* ignore */ }
    return false;
  }

  // Word list visible from the start, as when the Word Search first launched (Dec 7, 2026, 8:07 AM CT).
  function buildList() {
    els.list.textContent = "";
    puzzle.words.forEach(function (w, i) {
      var li = document.createElement("li");
      var b = document.createElement("button");
      b.type = "button"; b.className = "ws-word"; b.dataset.i = i;
      b.setAttribute("aria-disabled", "true");
      b.innerHTML = '<span class="ws-word__name"></span><span class="ws-word__meta"><span class="ws-chip ws-chip--' + w.t + '"></span></span>';
      // Show the letters exactly as they are hidden in the grid (w.w); the friendly name goes underneath when it differs.
      b.querySelector(".ws-word__name").textContent = w.w;
      var meta = b.querySelector(".ws-word__meta");
      if (lettersOf(w.l) !== w.w) {
        var aka = document.createElement("span");
        aka.className = "ws-word__aka";
        aka.textContent = w.l;
        meta.insertBefore(aka, meta.firstChild);
      }
      b.querySelector(".ws-chip").textContent = TOWN_NAME[w.t];
      b.dataset.grid = w.w;
      b.setAttribute("aria-label", w.w + (lettersOf(w.l) !== w.w ? " (" + w.l + ")" : "") + ", " + TOWN_NAME[w.t]);
      li.appendChild(b);
      els.list.appendChild(li);
    });
  }

  function updateCount() {
    var n = puzzle.words.length, score = scoreOf();
    if (els.found) els.found.textContent = String(score);
    if (els.total) els.total.textContent = String(n);
    if (els.reveal) els.reveal.hidden = !!state.locked;
  }
  function wordButton(i, kind) {
    var b = els.list.querySelector('.ws-word[data-i="' + i + '"]');
    if (!b) return null;
    var w = puzzle.words[i];
    b.classList.remove("is-found", "is-missed");
    b.classList.add("is-" + kind);
    b.setAttribute("aria-disabled", "false");
    var meta = b.querySelector(".ws-word__meta");
    var oldStatus = meta.querySelector(".ws-word__status");
    if (oldStatus) oldStatus.remove();
    if (kind === "missed") {
      var miss = document.createElement("span");
      miss.className = "ws-word__status";
      miss.textContent = "Missed";
      meta.appendChild(miss);
    }
    var label = w.l + ", " + TOWN_NAME[w.t] + ", " + (kind === "missed" ? "missed" : "found") + ". Press to read a fact.";
    b.setAttribute("aria-label", label);
    if (kind === "found") b.dataset.color = colorFor(i);
    return b;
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
      el.classList.remove("is-missed");
      for (var k = 0; k < 6; k++) el.classList.remove("f" + k);
      el.classList.add("f" + colorFor(i));
    });
    var btn = wordButton(i, "found");
    if (btn) btn.dataset.color = colorFor(i);
    updateCount();
    if (announce) showFact(i);
  }
  function markMissed(i) {
    var w = puzzle.words[i];
    w.cells.forEach(function (p) {
      var el = cells[p[0]][p[1]];
      if (!el.classList.contains("is-found")) el.classList.add("is-missed");
    });
    wordButton(i, "missed");
    updateCount();
  }
  function showFact(i) {
    var w = puzzle.words[i];
    els.fact.hidden = false;
    els.fact.innerHTML = '<p class="ws-fact__kicker"></p><p class="ws-fact__text"></p>';
    els.fact.querySelector(".ws-fact__kicker").textContent = w.l + " · " + TOWN_NAME[w.t];
    els.fact.querySelector(".ws-fact__text").textContent = w.f;
  }

  function ensureTimer() {
    if (state.locked && !state.fun) return;
    if (!state.startedAt && !state.locked) {
      state.startedAt = Date.now();
      state.started = true;
      saveState();
    }
    if (!timerId && !state.locked) timerId = root.setInterval(tick, 250);
    paintTimer();
  }
  function stopTimer() { if (timerId) { root.clearInterval(timerId); timerId = null; } }
  function paintTimer() {
    var left = remainingMs();
    var wrap = els.timerWrap;
    var warn = state.started && !state.fun && !state.timedOut && left > 0 && left <= 30000;
    var up = !!state.timedOut || (state.locked && !state.fun && state.started && left === 0 && scoreOf() < puzzle.words.length);
    if (els.timer) {
      if (state.locked && scoreOf() === puzzle.words.length && !state.timedOut) els.timer.textContent = fmtTime(usedMs());
      else els.timer.textContent = fmtTime(state.fun ? 0 : left);
    }
    if (els.timerLabel) {
      els.timerLabel.textContent = (state.locked && scoreOf() === puzzle.words.length && !state.timedOut) ? "Finished in" : (state.fun || up ? "Time left" : "Time left");
      if (state.locked && scoreOf() === puzzle.words.length && !state.timedOut) els.timerLabel.textContent = "Finished in";
    }
    if (wrap) {
      wrap.classList.toggle("is-warn", warn);
      wrap.classList.toggle("is-up", up);
      var label = "Time left, " + fmtTime(left);
      if (warn) label = "30 seconds left, " + fmtTime(left) + " remaining";
      if (up) label = "Time’s up";
      if (state.locked && scoreOf() === puzzle.words.length && !state.timedOut) label = "Finished in " + fmtTime(usedMs());
      if (state.fun) label = "Just for fun. Today’s score is locked.";
      wrap.setAttribute("aria-label", label);
    }
    if (els.timerNote) {
      if (state.fun) els.timerNote.textContent = "Just for fun";
      else if (up) els.timerNote.textContent = "Time’s up";
      else if (warn) els.timerNote.textContent = "30 seconds left";
      else els.timerNote.textContent = "";
    }
  }
  function tick() {
    paintTimer();
    if (remainingMs() <= 0 && !state.locked) timeUp();
    if (Math.floor(Date.now() / 1000) % 5 === 0) saveState();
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
    if (state.locked && !state.fun) return;
    ensureTimer();
    state.found.push(i);
    markFound(i, true);
    var left = puzzle.words.length - state.found.length;
    if (state.fun) {
      setMsg("Found " + puzzle.words[i].l + " — just for fun. Today’s score stays " + state.lockedFound + " of " + puzzle.words.length + ".", false);
      saveState();
      return;
    }
    setMsg("Found " + puzzle.words[i].l + "! " + left + (left === 1 ? " left to find." : " left to find."), false);
    saveState();
    if (left === 0) lockScore(true, "complete");
  }

  function recordStats() {
    if (state.scored) return;
    state.scored = true;
    var n = puzzle.words.length, f = scoreOf();
    var st = loadStats();
    st.played += 1;
    st.foundTotal += f;
    var yd = yesterdayOf(puzzle.date);
    if (f === n) {
      var used = usedMs();
      if (!st.best || used < st.best) st.best = used;
      st.streak = st.last === yd ? st.streak + 1 : (st.last === puzzle.date ? st.streak : 1);
    } else {
      st.streak = 0;
    }
    st.last = puzzle.date;
    try { localStorage.setItem(STATS, JSON.stringify(st)); } catch (e) { /* ignore */ }
  }
  function paintResult(reason, fresh) {
    var n = puzzle.words.length, f = scoreOf();
    var stats = loadStats();
    els.result.hidden = false;
    if (state.timedOut && f < n) {
      els.verdict.textContent = "Time’s up! You found " + f + " of " + n;
    } else if (f === n) {
      els.verdict.textContent = "You found them all!";
    } else {
      els.verdict.textContent = "Found " + f + " of " + n;
    }
    var line = "Found " + f + " of " + n;
    if (f === n && !state.timedOut) line += " in " + fmtTime(usedMs());
    else line += " (5-minute challenge)";
    line += ". Played " + stats.played + (stats.played === 1 ? " puzzle" : " puzzles") +
      " · average " + avgFound(stats) + " of " + n +
      " · all-15 streak " + stats.streak + (stats.streak === 1 ? " day" : " days");
    if (stats.best) line += " · best " + fmtTime(stats.best);
    els.resultline.textContent = line + ".";
    var showChoices = reason === "timeout" && !state.revealed && f < n && !state.fun;
    if (els.choices) {
      els.choices.hidden = !showChoices && !(state.fun && !state.revealed && f < n);
      if (els.showMissed) els.showMissed.hidden = !!(state.revealed || f === n);
      if (els.funBtn) els.funBtn.hidden = !!(!showChoices || state.fun);
      if (state.fun && !state.revealed && f < n) {
        els.choices.hidden = false;
        if (els.showMissed) els.showMissed.hidden = false;
        if (els.funBtn) els.funBtn.hidden = true;
      }
    }
    if (reason === "timeout" && !state.revealed) setMsg("Time’s up! You found " + f + " of " + n + ".", false);
    else if (f === n) setMsg("You found them all!", false);
    else if (state.revealed) setMsg("Found " + f + " of " + n + ".", false);
    paintTimer();
    paintCountdown();
    if (fresh) { try { els.result.scrollIntoView({ block: "nearest", behavior: reduceMotion ? "auto" : "smooth" }); } catch (e) { /* ignore */ } }
  }
  function lockScore(fresh, reason) {
    var n = puzzle.words.length;
    var was = state.locked;
    if (!state.locked) {
      if (state.startedAt) state.lockedAt = Math.min(Date.now(), state.startedAt + limitMs());
      else { state.startedAt = Date.now(); state.lockedAt = state.startedAt; }
      state.locked = true;
      state.done = true;
      state.lockedFound = state.found.length;
      if (reason === "timeout") state.timedOut = true;
    }
    if ((reason === "giveup" || reason === "complete") && !state.fun) {
      if (reason === "giveup") showMissedWords();
    }
    if (reason === "complete") state.revealed = true;
    stopTimer();
    if (fresh && !was) recordStats();
    updateCount();
    paintResult(reason, fresh && !was);
    saveState();
  }
  function timeUp() { if (!state.locked) lockScore(true, "timeout"); }
  function showMissedWords() {
    state.revealed = true;
    puzzle.words.forEach(function (w, i) { if (state.found.indexOf(i) === -1) markMissed(i); });
    updateCount();
    paintResult(state.timedOut ? "timeout" : "giveup", false);
    saveState();
  }
  function keepSearching() {
    state.fun = true;
    updateCount();
    paintResult("timeout", false);
    setMsg("Keep looking — it won’t change today’s score.", false);
    saveState();
  }
  function reveal() {
    if (state.locked) {
      if (!state.revealed) showMissedWords();
      return;
    }
    var left = puzzle.words.length - state.found.length;
    if (left && !root.confirm("End today’s five-minute challenge and reveal the remaining " + left + (left === 1 ? " word" : " words") + "?")) return;
    if (!state.startedAt) { state.startedAt = Date.now(); state.started = true; }
    lockScore(true, left === 0 ? "complete" : "giveup");
  }



  function shareText() {
    var n = puzzle.words.length, f = scoreOf();
    var line = "Fox Valley Word Search #" + puzzle.n + " 🔎\nFound " + f + " of " + n;
    if (f === n && !state.timedOut) line += " in " + fmtTime(usedMs());
    else line += " (5-minute challenge)";
    return line + "\n" + SHARE_URL;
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
    if ((state.locked && !state.fun) || (ev.pointerType === "mouse" && ev.button !== 0)) return;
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
        if (state.locked && !state.fun) return;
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
    resetOldProgress();
    pruneOld(ds);
    anchor = null; drag = null;
    els.num.textContent = "Puzzle #" + puzzle.n;
    els.date.textContent = longDate(ds);
    buildGrid();
    buildList();
    els.fact.hidden = true; els.result.hidden = true;
    if (els.choices) els.choices.hidden = true;
    updateCount();
    state.found.forEach(function (i) { if (puzzle.words[i]) markFound(i, false); });
    if (state.revealed) showMissedWords();
    paintTimer();
    var left = puzzle.words.length - scoreOf();
    stopTimer();
    if (state.locked) {
      var reason = (scoreOf() === puzzle.words.length && !state.timedOut) ? "complete" : (state.timedOut ? "timeout" : "giveup");
      paintResult(reason, false);
      if (state.fun) setMsg("Keep looking — it won’t change today’s score.", false);
    } else if (state.startedAt) {
      if (remainingMs() <= 0) timeUp();
      else {
        timerId = root.setInterval(tick, 250);
        setMsg(state.found.length ? "Welcome back. " + left + (left === 1 ? " word left to find." : " words left to find.") : "Welcome back. Your five minutes are still running.");
      }
    }
    updateCount();
    paintTimer();
    repairIfMismatch();
  }

  function boot() {
    ["grid", "msg", "list", "found", "total", "timer", "fact", "result", "resultline", "verdict", "countdown", "share", "reveal", "num", "date", "choices"].forEach(function (id) { els[id] = $("ws-" + id); });
    els.timerWrap = $("ws-timer-wrap"); els.timerLabel = document.querySelector(".ws-timer__label"); els.timerNote = $("ws-timer-note"); els.showMissed = $("ws-show-missed"); els.funBtn = $("ws-fun");
    els.how = $("ws-how"); els.howBtn = $("ws-how-btn");
    els.grid.addEventListener("pointerdown", onDown);
    els.grid.addEventListener("pointermove", onMove);
    els.grid.addEventListener("pointerup", onUp);
    els.grid.addEventListener("pointercancel", onCancel);
    els.grid.addEventListener("keydown", onKey);
    els.grid.addEventListener("contextmenu", function (e) { e.preventDefault(); });
    els.list.addEventListener("click", function (e) {
      var b = e.target.closest(".ws-word");
      if (b && (b.classList.contains("is-found") || b.classList.contains("is-missed"))) showFact(+b.dataset.i);
    });
    if (els.reveal) els.reveal.addEventListener("click", reveal);
    if (els.showMissed) els.showMissed.addEventListener("click", showMissedWords);
    if (els.funBtn) els.funBtn.addEventListener("click", keepSearching);
    els.share.addEventListener("click", copyShare);
    els.howBtn.addEventListener("click", function () {
      els.how.scrollIntoView({ behavior: reduceMotion ? "auto" : "smooth", block: "start" });
      var h = $("ws-how-title"); h.setAttribute("tabindex", "-1"); h.focus({ preventScroll: true });
    });
    document.addEventListener("visibilitychange", function () { if (!document.hidden) { checkRollover(); if (state && state.startedAt && !state.locked && remainingMs() <= 0) timeUp(); paintTimer(); } });
    root.setInterval(function () { if (state && state.locked) paintCountdown(); }, 1000);
    init();
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
})(typeof window !== "undefined" ? window : globalThis);
