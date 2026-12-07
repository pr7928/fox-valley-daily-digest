/* Fox Valley Word of the Day. Answers come only from /api/word.php. */
(function () {
  "use strict";
  var API = "/api/word.php";
  var SHARE_URL = "foxvalleydailydigest.com/games/word/";
  var STORE = "fvdd-word-v1";
  var ROWS = 6;
  var COLS = 5;
  var KEYS = ["QWERTYUIOP", "ASDFGHJKL", "↵ZXCVBNM⌫"];

  var state = {
    date: "",
    n: 0,
    nextAt: "",
    guesses: [],
    tiles: [],
    status: "playing", // playing | won | lost
    current: "",
    hard: false,
    answer: "",
    title: "",
    blurb: "",
    url: "",
    msg: "",
    stats: null
  };
  var els = {};

  function chicagoToday() {
    return new Date().toLocaleDateString("en-CA", { timeZone: "America/Chicago" });
  }
  function $(id) { return document.getElementById(id); }

  function defaultStats() {
    return { played: 0, wins: 0, streak: 0, maxStreak: 0, dist: [0, 0, 0, 0, 0, 0], lastDate: "", lastN: 0 };
  }
  function loadStore() {
    try {
      var raw = localStorage.getItem(STORE);
      if (!raw) return { stats: defaultStats(), game: null, hard: false };
      var data = JSON.parse(raw);
      return {
        stats: Object.assign(defaultStats(), data.stats || {}),
        game: data.game || null,
        hard: !!data.hard
      };
    } catch (e) {
      return { stats: defaultStats(), game: null, hard: false };
    }
  }
  function saveStore() {
    var payload = {
      stats: state.stats,
      hard: state.hard,
      game: {
        date: state.date,
        n: state.n,
        guesses: state.guesses,
        tiles: state.tiles,
        status: state.status,
        answer: state.answer,
        title: state.title,
        blurb: state.blurb,
        url: state.url
      }
    };
    try { localStorage.setItem(STORE, JSON.stringify(payload)); } catch (e) {}
  }

  function setMsg(text, isError) {
    state.msg = text || "";
    if (!els.msg) return;
    els.msg.textContent = state.msg;
    els.msg.classList.toggle("is-error", !!isError);
  }

  function paintStats() {
    var s = state.stats || defaultStats();
    var played = s.played || 0;
    var winPct = played ? Math.round((s.wins / played) * 100) : 0;
    var map = { "wd-stat-played": played, "wd-stat-win": winPct, "wd-stat-streak": s.streak || 0, "wd-stat-best": s.maxStreak || 0 };
    Object.keys(map).forEach(function (id) {
      var nodes = document.querySelectorAll("#" + id + ", .js-copy-" + id.replace("wd-stat-", ""));
      for (var i = 0; i < nodes.length; i++) nodes[i].textContent = String(map[id]);
    });
  }

  function paintBoard() {
    var board = els.board;
    if (!board) return;
    var rows = board.querySelectorAll(".wd-row");
    for (var r = 0; r < ROWS; r++) {
      var guess = state.guesses[r] || (r === state.guesses.length && state.status === "playing" ? state.current : "");
      var tiles = state.tiles[r] || [];
      var cells = rows[r].querySelectorAll(".wd-tile");
      for (var c = 0; c < COLS; c++) {
        var ch = (guess.charAt(c) || "").toUpperCase();
        var kind = tiles[c] || "";
        cells[c].textContent = ch;
        cells[c].className = "wd-tile" + (ch && !kind ? " is-filled" : "") + (kind ? " is-" + kind : "");
        cells[c].setAttribute("aria-label", ch ? (ch + (kind ? ", " + kind : "")) : "empty");
      }
    }
  }

  function bestKeyColor(letter) {
    var rank = { correct: 3, present: 2, absent: 1 };
    var best = "";
    for (var i = 0; i < state.tiles.length; i++) {
      var g = state.guesses[i] || "";
      var t = state.tiles[i] || [];
      for (var c = 0; c < COLS; c++) {
        if (g.charAt(c) === letter && rank[t[c]] > (rank[best] || 0)) best = t[c];
      }
    }
    return best;
  }

  function paintKeys() {
    var keys = document.querySelectorAll(".wd-key[data-key]");
    for (var i = 0; i < keys.length; i++) {
      var letter = keys[i].getAttribute("data-key");
      var kind = bestKeyColor(letter);
      keys[i].className = "wd-key" + (keys[i].classList.contains("wd-key--wide") ? " wd-key--wide" : "") + (kind ? " is-" + kind : "");
    }
  }

  function paintResult() {
    if (!els.result) return;
    var done = state.status === "won" || state.status === "lost";
    els.result.hidden = !done;
    if (!done) return;
    if (els.verdict) els.verdict.textContent = state.status === "won" ? "You got it." : "Today’s word.";
    if (els.answer) {
      els.answer.innerHTML = "The word is <strong>" + escapeHtml(state.answer) + "</strong>" +
        (state.title ? " — " + escapeHtml(state.title) : "") + ".";
    }
    if (els.blurb) {
      var html = escapeHtml(state.blurb);
      if (state.url) {
        html += ' <a href="' + escapeHtml(state.url) + '">Learn more</a>';
      }
      els.blurb.innerHTML = html;
    }
  }

  function escapeHtml(s) {
    return String(s || "").replace(/[&<>"']/g, function (ch) {
      return ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[ch];
    });
  }

  function validSet() {
    return window.FVDD_WORD_GUESSES || null;
  }

  function isValidGuess(word) {
    var w = (word || "").toLowerCase();
    if (!/^[a-z]{5}$/.test(w)) return false;
    var set = validSet();
    if (set && typeof set.has === "function") return set.has(w);
    return true;
  }

  function hardModeError(guess) {
    if (!state.hard || !state.guesses.length) return "";
    var mustPos = [null, null, null, null, null];
    var mustHave = {};
    for (var i = 0; i < state.tiles.length; i++) {
      var g = state.guesses[i];
      var t = state.tiles[i];
      for (var c = 0; c < COLS; c++) {
        if (t[c] === "correct") mustPos[c] = g.charAt(c);
        if (t[c] === "present" || t[c] === "correct") mustHave[g.charAt(c)] = true;
      }
    }
    for (var p = 0; p < COLS; p++) {
      if (mustPos[p] && guess.charAt(p) !== mustPos[p]) {
        return "Hard mode: letter " + (p + 1) + " must be " + mustPos[p] + ".";
      }
    }
    for (var letter in mustHave) {
      if (Object.prototype.hasOwnProperty.call(mustHave, letter) && guess.indexOf(letter) === -1) {
        return "Hard mode: you have to use " + letter + ".";
      }
    }
    return "";
  }

  function finishGame(win, payload) {
    state.status = win ? "won" : "lost";
    if (payload) {
      state.answer = (payload.answer || "").toUpperCase();
      state.title = payload.title || "";
      state.blurb = payload.blurb || "";
      state.url = payload.url || "";
    }
    var s = state.stats;
    if (s.lastDate !== state.date) {
      s.played += 1;
      if (win) {
        s.wins += 1;
        s.streak = (s.lastDate && nextDay(s.lastDate) === state.date) ? s.streak + 1 : 1;
        if (s.streak > s.maxStreak) s.maxStreak = s.streak;
        var n = state.guesses.length;
        if (n >= 1 && n <= 6) s.dist[n - 1] += 1;
      } else {
        s.streak = 0;
      }
      s.lastDate = state.date;
      s.lastN = state.n;
    }
    paintStats();
    paintResult();
    paintBoard();
    paintKeys();
    saveStore();
  }

  function nextDay(iso) {
    var p = iso.split("-").map(Number);
    var d = new Date(Date.UTC(p[0], p[1] - 1, p[2] + 1));
    return d.toISOString().slice(0, 10);
  }

  function submitGuess() {
    if (state.status !== "playing") return;
    var guess = state.current.toUpperCase();
    if (guess.length < 5) { setMsg("Not enough letters.", true); return; }
    if (!isValidGuess(guess)) { setMsg("Not in the word list.", true); return; }
    var hardErr = hardModeError(guess);
    if (hardErr) { setMsg(hardErr, true); return; }
    setMsg("Checking…", false);
    fetch(API, {
      method: "POST",
      headers: { "Content-Type": "application/json", "Accept": "application/json" },
      body: JSON.stringify({ date: state.date, guess: guess, guesses: state.guesses })
    }).then(function (res) { return res.json().then(function (data) { return { res: res, data: data }; }); })
      .then(function (pack) {
        var data = pack.data || {};
        if (!data.ok && data.error) { setMsg(data.error, true); return; }
        if (data.valid === false) { setMsg(data.error || "Not in the word list.", true); return; }
        state.guesses.push(guess);
        state.tiles.push(data.tiles || []);
        state.current = "";
        setMsg("", false);
        paintBoard();
        paintKeys();
        if (data.win || data.done) finishGame(!!data.win, data);
        else saveStore();
      })
      .catch(function () { setMsg("Couldn’t reach the server. Please try again.", true); });
  }

  function addLetter(ch) {
    if (state.status !== "playing") return;
    if (state.current.length >= 5) return;
    state.current += ch;
    setMsg("", false);
    paintBoard();
  }
  function backspace() {
    if (state.status !== "playing") return;
    state.current = state.current.slice(0, -1);
    paintBoard();
  }

  function onKey(letter) {
    if (letter === "ENTER" || letter === "↵") submitGuess();
    else if (letter === "BACK" || letter === "⌫") backspace();
    else if (/^[A-Z]$/.test(letter)) addLetter(letter);
  }

  function buildKeyboard() {
    var root = els.kbd;
    if (!root) return;
    root.innerHTML = "";
    KEYS.forEach(function (row) {
      var div = document.createElement("div");
      div.className = "wd-kbd__row";
      for (var i = 0; i < row.length; i++) {
        var ch = row.charAt(i);
        var btn = document.createElement("button");
        btn.type = "button";
        btn.className = "wd-key" + (ch === "↵" || ch === "⌫" ? " wd-key--wide" : "");
        if (ch === "↵") { btn.textContent = "Enter"; btn.setAttribute("data-key", "ENTER"); }
        else if (ch === "⌫") { btn.textContent = "Back"; btn.setAttribute("data-key", "BACK"); }
        else { btn.textContent = ch; btn.setAttribute("data-key", ch); }
        btn.addEventListener("click", function (ev) {
          onKey(ev.currentTarget.getAttribute("data-key"));
        });
        div.appendChild(btn);
      }
      root.appendChild(div);
    });
  }

  function buildBoard() {
    var board = els.board;
    if (!board) return;
    board.innerHTML = "";
    for (var r = 0; r < ROWS; r++) {
      var row = document.createElement("div");
      row.className = "wd-row";
      row.setAttribute("aria-label", "Guess " + (r + 1));
      for (var c = 0; c < COLS; c++) {
        var tile = document.createElement("div");
        tile.className = "wd-tile";
        tile.setAttribute("role", "img");
        tile.setAttribute("aria-label", "empty");
        row.appendChild(tile);
      }
      board.appendChild(row);
    }
  }

  function shareText() {
    var n = state.status === "won" ? String(state.guesses.length) : "X";
    var hard = state.hard ? "*" : "";
    var lines = ["Fox Valley Word of the Day #" + state.n + " " + n + "/6" + hard, ""];
    var map = { correct: "🟩", present: "🟨", absent: "⬛" };
    for (var i = 0; i < state.tiles.length; i++) {
      lines.push((state.tiles[i] || []).map(function (t) { return map[t] || "⬛"; }).join(""));
    }
    lines.push("", SHARE_URL);
    return lines.join("\n");
  }

  function copyShare() {
    var text = shareText();
    function ok() { setMsg("Result copied.", false); }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(ok).catch(function () { fallbackCopy(text, ok); });
    } else fallbackCopy(text, ok);
  }
  function fallbackCopy(text, ok) {
    var ta = document.createElement("textarea");
    ta.value = text;
    ta.setAttribute("readonly", "");
    ta.style.position = "fixed";
    ta.style.left = "-9999px";
    document.body.appendChild(ta);
    ta.select();
    try { document.execCommand("copy"); ok(); } catch (e) { setMsg("Copy failed. You can select the text and copy it.", true); }
    document.body.removeChild(ta);
  }

  function pad(n) { return n < 10 ? "0" + n : String(n); }
  function tickCountdown() {
    if (!els.countdown) return;
    var target = state.nextAt ? Date.parse(state.nextAt) : 0;
    if (!target) { els.countdown.textContent = ""; return; }
    var ms = target - Date.now();
    if (ms <= 0) {
      els.countdown.textContent = "0:00:00";
      maybeRollover();
      return;
    }
    var s = Math.floor(ms / 1000);
    var h = Math.floor(s / 3600);
    var m = Math.floor((s % 3600) / 60);
    var sec = s % 60;
    els.countdown.textContent = h + ":" + pad(m) + ":" + pad(sec);
  }

  function maybeRollover() {
    var today = chicagoToday();
    if (state.date && today !== state.date) {
      window.location.reload();
    }
  }

  function openStats() {
    paintDist();
    if (els.modal) {
      els.modal.hidden = false;
      var close = $("wd-stats-close");
      if (close) close.focus();
    }
  }
  function closeStats() {
    if (els.modal) els.modal.hidden = true;
  }
  function paintDist() {
    var box = $("wd-dist");
    if (!box || !state.stats) return;
    var dist = state.stats.dist || [0, 0, 0, 0, 0, 0];
    var max = Math.max.apply(null, dist.concat([1]));
    var winRow = state.status === "won" ? state.guesses.length : -1;
    box.innerHTML = "";
    for (var i = 0; i < 6; i++) {
      var row = document.createElement("div");
      row.className = "wd-dist__row";
      var n = dist[i] || 0;
      var bar = document.createElement("div");
      bar.className = "wd-dist__bar" + (n === 0 ? " is-zero" : "") + (winRow === i + 1 ? " is-win" : "");
      bar.style.width = (n === 0 ? 8 : Math.max(12, Math.round((n / max) * 100))) + "%";
      bar.textContent = String(n);
      row.innerHTML = "<span>" + (i + 1) + "</span>";
      row.appendChild(bar);
      box.appendChild(row);
    }
  }

  function toggleHard() {
    if (state.guesses.length && state.status === "playing") {
      setMsg("Hard mode can be changed before your first guess.", true);
      if (els.hard) els.hard.setAttribute("aria-pressed", state.hard ? "true" : "false");
      return;
    }
    state.hard = !state.hard;
    if (els.hard) els.hard.setAttribute("aria-pressed", state.hard ? "true" : "false");
    saveStore();
    setMsg(state.hard ? "Hard mode is on." : "Hard mode is off.", false);
  }

  function bind() {
    document.addEventListener("keydown", function (ev) {
      if (ev.ctrlKey || ev.metaKey || ev.altKey) return;
      var tag = (ev.target && ev.target.tagName) || "";
      if (tag === "INPUT" || tag === "TEXTAREA" || tag === "SELECT") return;
      if (ev.key === "Enter") { ev.preventDefault(); onKey("ENTER"); }
      else if (ev.key === "Backspace") { ev.preventDefault(); onKey("BACK"); }
      else if (/^[a-zA-Z]$/.test(ev.key)) { ev.preventDefault(); onKey(ev.key.toUpperCase()); }
      else if (ev.key === "Escape") closeStats();
    });
    if (els.share) els.share.addEventListener("click", copyShare);
    if (els.statsBtn) els.statsBtn.addEventListener("click", openStats);
    if ($("wd-stats-close")) $("wd-stats-close").addEventListener("click", closeStats);
    if (els.modal) els.modal.addEventListener("click", function (ev) { if (ev.target === els.modal) closeStats(); });
    if (els.hard) els.hard.addEventListener("click", toggleHard);
    if ($("wd-how-btn")) $("wd-how-btn").addEventListener("click", function () {
      var how = $("wd-how");
      if (how) how.scrollIntoView({ behavior: "smooth", block: "start" });
    });
    document.addEventListener("visibilitychange", function () { if (!document.hidden) maybeRollover(); });
    setInterval(function () { tickCountdown(); }, 1000);
  }

  function applyGame(game) {
    state.guesses = game.guesses || [];
    state.tiles = game.tiles || [];
    state.status = game.status || "playing";
    state.answer = game.answer || "";
    state.title = game.title || "";
    state.blurb = game.blurb || "";
    state.url = game.url || "";
    state.current = "";
  }

  function start() {
    els.board = $("wd-board");
    els.kbd = $("wd-kbd");
    els.msg = $("wd-msg");
    els.result = $("wd-result");
    els.verdict = $("wd-verdict");
    els.answer = $("wd-answer");
    els.blurb = $("wd-blurb");
    els.share = $("wd-share");
    els.countdown = $("wd-countdown");
    els.statsBtn = $("wd-stats-btn");
    els.modal = $("wd-stats-modal");
    els.hard = $("wd-hard");
    buildBoard();
    buildKeyboard();
    bind();

    var stored = loadStore();
    state.stats = stored.stats;
    state.hard = stored.hard;
    if (els.hard) els.hard.setAttribute("aria-pressed", state.hard ? "true" : "false");
    paintStats();

    fetch(API, { headers: { "Accept": "application/json" } })
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (!data || !data.ok) { setMsg("The daily word isn’t available right now.", true); return; }
        state.date = data.date;
        state.n = data.n;
        state.nextAt = data.next_at || "";
        if ($("wd-num")) $("wd-num").textContent = "#" + data.n;
        if ($("wd-date")) $("wd-date").textContent = data.label || data.date;
        tickCountdown();
        if (stored.game && stored.game.date === state.date) applyGame(stored.game);
        else { state.guesses = []; state.tiles = []; state.status = "playing"; state.current = ""; }
        paintBoard();
        paintKeys();
        paintResult();
        saveStore();
      })
      .catch(function () { setMsg("Couldn’t load today’s word. Please refresh the page.", true); });
  }

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start);
  else start();
})();
