/* Fox Valley Daily Digest: Photo of the Month voting (/photos/), three categories.
   Talks to /api/photo-contest.php for the visitor's votes and token, and to
   /api/photo-contest-status.php (cached, about once a minute) for live counts.
   One vote per device per category per month, up to 4 per household per category
   (enforced on the server). A vote in one category never blocks or replaces a vote
   in another. A tap always gets an inline reply, never silence. Plain ES5. */
(function () {
  "use strict";
  var section = document.getElementById("contest");
  var tileBtns = document.querySelectorAll(".gl-vote");
  if (!section && !tileBtns.length) { return; }

  var CATS = [["landscapes", "Landscapes & Places"], ["pets", "Pets"], ["people", "People & Community"]];
  var NAME = {}; CATS.forEach(function (c) { NAME[c[0]] = c[1]; });
  var ENDPOINT = "/api/photo-contest.php";
  var STATUS = section ? (section.getAttribute("data-status-url") || "/api/photo-contest-status.php") : "/api/photo-contest-status.php";
  var REFRESH_MS = section ? (parseInt(section.getAttribute("data-refresh-ms"), 10) || 60000) : 60000;
  var state = { counts: {}, total: 0, mine: {}, householdCount: {}, householdCap: 4, householdFull: {}, tk: "", tkAt: 0,
    month: section ? section.getAttribute("data-month") : "", ready: false, busy: false, lastBtn: null };
  var statusEl = section ? section.querySelector("[data-contest-status]") : null;
  var progressEl = section ? section.querySelector("[data-contest-progress]") : null;
  var hp = section ? section.querySelector("[data-contest-hp]") : null;
  var refreshTimer = null;

  function each(list, fn) { for (var i = 0; i < list.length; i++) { fn(list[i], i); } }
  function has(o, k) { return Object.prototype.hasOwnProperty.call(o, k); }

  function clientId() {
    var id = "";
    try { id = window.localStorage.getItem("fvdd_pc_client") || ""; } catch (e) { id = ""; }
    if (id.length < 12) {
      id = "";
      var chars = "abcdefghijklmnopqrstuvwxyz0123456789";
      var buf = null;
      try { buf = window.crypto.getRandomValues(new Uint8Array(24)); } catch (e) { buf = null; }
      for (var i = 0; i < 24; i++) { id += chars.charAt((buf ? buf[i] : Math.floor(Math.random() * 256)) % chars.length); }
      try { window.localStorage.setItem("fvdd_pc_client", id); } catch (e) { /* private mode: the cookie still works */ }
    }
    return id;
  }

  function post(body, done) {
    var xhr = new XMLHttpRequest();
    xhr.open("POST", ENDPOINT, true);
    xhr.setRequestHeader("Content-Type", "application/json");
    xhr.setRequestHeader("Accept", "application/json");
    xhr.timeout = 15000;
    xhr.onload = function () {
      var data = null;
      try { data = JSON.parse(xhr.responseText); } catch (e) { data = null; }
      done(data || { ok: false, error: "Voting is unavailable right now." });
    };
    xhr.onerror = xhr.ontimeout = function () { done({ ok: false, error: "We could not reach the server. Please try again." }); };
    xhr.send(JSON.stringify(body));
  }

  function say(msg, isError) {
    if (!statusEl) { return; }
    statusEl.textContent = msg || "";
    statusEl.className = "gl-cont__status" + (isError ? " is-error" : "");
  }

  function plural(n) { return n + " vote" + (n === 1 ? "" : "s"); }

  function catOf(btn) {
    var c = btn && btn.getAttribute("data-vote-category");
    return c && NAME[c] ? c : "landscapes";
  }
  function catOfKey(key) {
    var b = document.querySelector('[data-vote-photo="' + key + '"][data-vote-category]');
    return b ? catOf(b) : "landscapes";
  }
  /* Dec. 7, 2026: one reader-photos grid (no category tab panels). Count the votable tiles of a
     category in that grid; fall back to the old per-category contest grids if a page still has them. */
  function entriesIn(cat) {
    var grids = document.querySelectorAll('[data-cat-grid="' + cat + '"] [data-vote-photo]');
    if (grids.length) { return grids.length; }
    var scope = document.getElementById("gallery") || document;
    var seen = {}, n = 0;
    each(scope.querySelectorAll('.gl-item[data-category="' + cat + '"] .gl-vote[data-vote-photo]'), function (b) {
      var k = b.getAttribute("data-vote-photo");
      if (k && !has(seen, k)) { seen[k] = 1; n++; }
    });
    return n;
  }

  function applyCounts(data) {
    state.counts = {};
    if (data.counts) { for (var k in data.counts) { if (has(data.counts, k)) { state.counts[k] = +data.counts[k] || 0; } } }
    state.total = +data.total || 0;
    if (data.month) { state.month = data.month; }
    if (data.daysLeft && section) {
      var d = section.querySelector("[data-days-left]");
      if (d) { d.textContent = data.daysLeft === 1 ? "Last day to vote" : data.daysLeft + " days left"; }
    }
  }

  function objOf(v) { return v && typeof v === "object" ? v : {}; }

  function apply(data) {
    applyCounts(data);
    if (data.mine !== undefined) { state.mine = objOf(data.mine); }
    if (data.householdCount !== undefined) { state.householdCount = objOf(data.householdCount); }
    if (data.householdCap) { state.householdCap = +data.householdCap || 4; }
    if (data.householdFull !== undefined) { state.householdFull = objOf(data.householdFull); }
    if (data.tk) { state.tk = data.tk; state.tkAt = Date.now(); }
    state.ready = true;
    render();
  }

  function shortCaption(raw) {
    var s = String(raw || "").replace(/\s+/g, " ").trim();
    if (!s) { return ""; }
    return s.split(/\s+[\u2013\u2014-]\s+/)[0] || s;
  }

  function captionFor(key) {
    if (!key) { return ""; }
    var nodes = document.querySelectorAll('[data-vote-photo="' + key + '"], .gl-link[data-key="' + key + '"]');
    for (var i = 0; i < nodes.length; i++) {
      var n = nodes[i];
      var cap = n.getAttribute("data-caption") || "";
      if (!cap && n.querySelector) { var el = n.querySelector(".gl-cap"); cap = el ? (el.textContent || "") : ""; }
      cap = shortCaption(cap);
      if (cap) { return cap; }
    }
    return "";
  }

  function resetWhen() {
    var parts = (state.month || "").split("-");
    var y = parseInt(parts[0], 10), mo = parseInt(parts[1], 10);
    var names = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
    if (!y || !mo || mo < 1 || mo > 12) { return "when the next month starts"; }
    return names[mo === 12 ? 0 : mo] + " 1";
  }

  function openCats() {
    var out = [];
    CATS.forEach(function (c) { if (!state.mine[c[0]]) { out.push(c[0]); } });
    return out;
  }
  function nextCat(after) {
    var open = openCats().filter(function (c) { return c !== after; });
    for (var i = 0; i < open.length; i++) { if (entriesIn(open[i]) && !state.householdFull[open[i]]) { return open[i]; } }
    return open.length && !entriesIn(open[0]) ? open[0] : "";
  }

  function alreadyMsg(cat) {
    var cap = captionFor(state.mine[cat]);
    return "You've already voted in " + NAME[cat] + " this month" + (cap ? " (for " + cap + ")" : "") +
      ". Your votes in the other categories are separate. Voting resets " + resetWhen() + ".";
  }
  function householdMsg(cat) {
    return "This household has reached its 4 " + NAME[cat] + " votes this month. You can still vote in the other categories.";
  }

  function msgHost(btn) {
    if (!btn) { return null; }
    if (btn.classList.contains("gl-vote--lb")) { return btn.parentNode; }
    return btn.closest(".gl-item") || btn.parentNode;
  }

  /* text, plus an optional "Next: vote in X" jump link */
  function showInline(btn, text, isError, next) {
    var nextText = next ? (entriesIn(next) ? "Next: vote in " + NAME[next] : NAME[next] + " has no entries yet. Be the first") : "";
    say(text + (next ? " " + nextText + "." : ""), isError);
    var host = msgHost(btn || state.lastBtn);
    if (!host) { return; }
    var el = null;
    each(host.children, function (k) { if (!el && k.classList && k.classList.contains("gl-vote-msg")) { el = k; } });
    if (!el) {
      el = document.createElement("p");
      el.className = "gl-vote-msg";
      el.setAttribute("role", "status");
      host.appendChild(el);
    }
    el.textContent = text || "";
    if (next && section) {
      el.appendChild(document.createTextNode(" "));
      var a = document.createElement("a");
      a.href = "#contest-" + next;
      a.className = "gl-vote-next";
      a.textContent = nextText + " \u2192";
      el.appendChild(a);
    }
    el.className = "gl-vote-msg" + (text ? " is-on" : "") + (isError ? " is-error" : "");
    el.hidden = !text;
  }

  function paint(btn) {
    var iso = btn.getAttribute("data-vote-photo");
    var cat = catOf(btn);
    var n = state.counts[iso] || 0;
    var cnt = btn.querySelector("[data-vote-count]");
    if (cnt) { cnt.textContent = n; }
    var mine = state.mine[cat] || null;
    var mineHere = mine === iso;
    var locked = (!!mine && !mineHere) || (!mine && !!state.householdFull[cat]);
    btn.setAttribute("aria-pressed", mineHere ? "true" : "false");
    btn.setAttribute("aria-disabled", locked ? "true" : "false");
    if (btn.disabled) { btn.disabled = false; }
    var lab = btn.querySelector(".gl-vote__label");
    if (lab && !state.busy) { lab.textContent = mineHere ? "Your pick" : "Vote"; }
    var lead = mineHere ? "Your pick in " + NAME[cat] + ": " : (locked ? "Voting in " + NAME[cat] + " is not available for this photo: " : "Vote in " + NAME[cat] + " for this photo: ");
    btn.setAttribute("aria-label", lead + (btn.getAttribute("data-caption") || "") + ". " + plural(n));
  }

  function rankGrid(grid) {
    var items = Array.prototype.slice.call(grid.children);
    items.sort(function (a, b) {
      var ka = (a.querySelector("[data-vote-photo]") || a).getAttribute("data-vote-photo") || "";
      var kb = (b.querySelector("[data-vote-photo]") || b).getAttribute("data-vote-photo") || "";
      var d = (state.counts[kb] || 0) - (state.counts[ka] || 0);
      if (d) { return d; }
      return items.indexOf(a) - items.indexOf(b);
    });
    items.forEach(function (it) { grid.appendChild(it); });
  }

  function renderProgress() {
    if (!section) { return; }
    CATS.forEach(function (c) {
      var cat = c[0], mine = state.mine[cat];
      var pick = section.querySelector('[data-pick="' + cat + '"] [data-pick-name]');
      if (pick) { pick.textContent = mine ? (captionFor(mine) || "your photo") : "none yet"; }
      var line = section.querySelector('[data-pick="' + cat + '"]');
      if (line) { line.className = "glp-pick" + (mine ? " is-picked" : ""); }
      var done = section.querySelector('[data-cat-tab="' + cat + '"] [data-cat-done]');
      if (done) { done.hidden = !mine; }
    });
    if (!progressEl || !state.ready) { return; }
    var voted = CATS.length - openCats().length;
    progressEl.innerHTML = "";
    var strong = document.createElement("strong");
    strong.textContent = voted === CATS.length ? "You've voted in all 3 categories. Thanks!" : "You've voted in " + voted + " of 3 categories.";
    progressEl.appendChild(strong);
    var open = openCats();
    if (open.length && open.length < CATS.length + 1) {
      progressEl.appendChild(document.createTextNode(" Still open: "));
      open.forEach(function (cat, i) {
        if (i) { progressEl.appendChild(document.createTextNode(" \u00b7 ")); }
        var a = document.createElement("a");
        a.href = "#contest-" + cat;
        a.textContent = NAME[cat] + (entriesIn(cat) ? "" : " (no entries yet)");
        progressEl.appendChild(a);
      });
    }
    progressEl.hidden = false;
  }

  function render() {
    each(document.querySelectorAll(".gl-vote"), paint);
    if (section) { each(section.querySelectorAll("[data-cat-grid]"), rankGrid); }
    renderProgress();
  }

  function replyFor(data, caption, cat) {
    if (!data || !data.ok) { return { text: (data && data.error) || "Your vote could not be saved.", err: true }; }
    var c = data.category && NAME[data.category] ? data.category : cat;
    if (data.already) { return { text: alreadyMsg(c), err: true, cat: c }; }
    if (data.household_full) { return { text: householdMsg(c), err: true, cat: c }; }
    return { text: "Thanks for voting for \u201c" + caption + "\u201d in " + NAME[c] + "!", err: false, cat: c };
  }

  function vote(iso, caption, btn) {
    var cat = btn ? catOf(btn) : catOfKey(iso);
    state.lastBtn = btn || state.lastBtn;
    if (state.mine[cat]) { showInline(btn, alreadyMsg(cat), true, nextCat(cat)); return; }
    if (state.householdFull[cat]) { showInline(btn, householdMsg(cat), true, nextCat(cat)); return; }
    if (state.busy) { showInline(btn, "Voting\u2026", false); return; }
    state.busy = true;
    showInline(btn, "Voting\u2026", false);
    var lab = btn && btn.querySelector(".gl-vote__label");
    if (lab) { lab.textContent = "Voting\u2026"; }
    var tkAge = Date.now() - state.tkAt;
    var stale = !state.tk || tkAge > 5 * 3600 * 1000;
    var wait = stale ? 0 : Math.max(0, 2300 - tkAge);
    window.setTimeout(function () {
      function send() {
        post({ action: "vote", photo: iso, tk: state.tk, client: clientId(), website: hp ? hp.value : "" }, function (data) {
          state.busy = false;
          if (data && data.ok) {
            apply(data);
            var r = replyFor(data, caption, cat);
            showInline(btn, r.text, r.err, nextCat(r.cat || cat));
          } else {
            showInline(btn, (data && data.error) || "Your vote could not be saved.", true);
            tally();
          }
        });
      }
      function afterTally(d) {
        if (d && d.ok) {
          apply(d);
          if (state.mine[cat]) { state.busy = false; showInline(btn, alreadyMsg(cat), true, nextCat(cat)); return; }
          if (state.householdFull[cat]) { state.busy = false; showInline(btn, householdMsg(cat), true, nextCat(cat)); return; }
          window.setTimeout(send, 2300);
        } else {
          state.busy = false;
          showInline(btn, (d && d.error) || "Voting is unavailable right now.", true);
        }
      }
      if (state.tk && !stale) { send(); return; }
      post({ action: "tally", client: clientId() }, afterTally);
    }, wait);
  }

  function tally() {
    post({ action: "tally", client: clientId() }, function (d) {
      if (d && d.ok) { apply(d); } else { say((d && d.error) || "", true); }
    });
  }

  function fetchStatus() {
    if (!STATUS || document.hidden) { return; }
    var url = STATUS;
    if (state.month) { url += (STATUS.indexOf("?") >= 0 ? "&" : "?") + "month=" + encodeURIComponent(state.month); }
    var xhr = new XMLHttpRequest();
    xhr.open("GET", url, true);
    xhr.setRequestHeader("Accept", "application/json");
    xhr.timeout = 15000;
    xhr.onload = function () {
      var data = null;
      try { data = JSON.parse(xhr.responseText); } catch (e) { data = null; }
      if (data && data.ok) { applyCounts(data); render(); }
    };
    xhr.send();
  }

  function startRefresh() {
    if (refreshTimer || REFRESH_MS < 1000) { return; }
    refreshTimer = window.setInterval(function () { if (!document.hidden) { fetchStatus(); } }, REFRESH_MS);
    document.addEventListener("visibilitychange", function () { if (!document.hidden) { fetchStatus(); } });
  }

  function wire(btn, caption) {
    btn.setAttribute("data-caption", caption || "");
    btn.addEventListener("click", function (event) {
      if (event && event.preventDefault) { event.preventDefault(); }
      if (event && event.stopPropagation) { event.stopPropagation(); }
      vote(btn.getAttribute("data-vote-photo"), caption || "this photo", btn);
    });
  }

  /* Category tabs. selectTab(cat, jump): show that category; jump scrolls to it instantly.
     Panels keep the tab strip in view when anything jumps to #contest-CAT (CSS --glp-tabs-h). */
  var tabs = section ? Array.prototype.slice.call(section.querySelectorAll('[role="tab"][data-cat-tab]')) : [];
  function measureTabs() {
    var list = section && section.querySelector(".glp-tablist");
    if (list) { section.style.setProperty("--glp-tabs-h", list.offsetHeight + "px"); }
  }
  measureTabs();
  window.addEventListener("resize", measureTabs);
  function selectTab(cat, jump, focus) {
    var hit = null;
    tabs.forEach(function (t) {
      var on = t.getAttribute("data-cat-tab") === cat;
      if (on) { hit = t; }
      t.setAttribute("aria-selected", on ? "true" : "false");
      t.tabIndex = on ? 0 : -1;
      var panel = document.getElementById(t.getAttribute("aria-controls") || "");
      if (panel) { panel.hidden = !on; }
    });
    if (!hit) { return; }
    if (focus) { hit.focus(); }
    if (jump) {
      var target = document.getElementById(hit.getAttribute("aria-controls") || "") || hit.parentNode;
      measureTabs();
      try { target.scrollIntoView({ block: "start", behavior: "auto" }); } catch (e) { target.scrollIntoView(true); }
    }
  }
  tabs.forEach(function (t, i) {
    t.addEventListener("click", function () { selectTab(t.getAttribute("data-cat-tab"), false, false); });
    t.addEventListener("keydown", function (e) {
      var k = e.key, n = -1;
      if (k === "ArrowRight" || k === "ArrowDown") { n = (i + 1) % tabs.length; }
      else if (k === "ArrowLeft" || k === "ArrowUp") { n = (i - 1 + tabs.length) % tabs.length; }
      else if (k === "Home") { n = 0; } else if (k === "End") { n = tabs.length - 1; }
      if (n < 0) { return; }
      e.preventDefault();
      selectTab(tabs[n].getAttribute("data-cat-tab"), false, true);
    });
  });
  /* Any link to #contest-CAT (progress line, "Next" nudge) opens that tab and jumps there instantly.
     With the single reader-photos grid, it sets that grid's Category filter chip instead. */
  function filterChip(cat) {
    if (tabs.length) { return null; }
    var scope = document.getElementById("gallery") || document;
    return scope.querySelector('.glp-chip[data-gl-cat="' + cat + '"]');
  }
  function showCategory(cat, jump) {
    var chip = filterChip(cat);
    if (!chip) { selectTab(cat, jump, false); return; }
    if (chip.getAttribute("aria-pressed") !== "true") { chip.click(); }
    if (jump) {
      var target = document.getElementById("gallery") || chip;
      try { target.scrollIntoView({ block: "start", behavior: "auto" }); } catch (e) { target.scrollIntoView(true); }
    }
  }
  document.addEventListener("click", function (e) {
    var a = e.target && e.target.closest ? e.target.closest('a[href^="#contest-"]') : null;
    if (!a) { return; }
    var cat = (a.getAttribute("href") || "").slice(9);
    if (!NAME[cat]) { return; }
    e.preventDefault();
    if (document.querySelector(".gl-lb.is-open")) {
      var close = document.querySelector(".gl-lb__close");
      if (close) { close.click(); }
    }
    showCategory(cat, true);
    try { history.replaceState(null, "", location.pathname + location.search + "#contest-" + cat); } catch (err) { /* ignore */ }
  });
  (function initialHash() {
    var m = /^#contest-([a-z]+)$/.exec(location.hash || "");
    if (m && NAME[m[1]]) { showCategory(m[1], true); }
  })();

  // Lightbox hook (called by gallery.js on every slide).
  window.FVContest = {
    mount: function (key, host, eligible, caption) {
      host.innerHTML = "";
      if (!eligible || !document.documentElement.classList.contains("gl-vote-on")) { return; }
      var b = document.createElement("button");
      b.type = "button";
      b.className = "gl-vote gl-vote--lb";
      b.setAttribute("data-vote-photo", key);
      b.setAttribute("data-vote-category", catOfKey(key));
      b.innerHTML = '<svg class="gl-vote__icon" width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 21s-6.2-4.35-9.33-8.22C.74 10.5.5 7.4 2.4 5.6 4.1 3.97 6.7 4.15 8.28 5.72L12 9.44l3.72-3.72c1.58-1.57 4.18-1.75 5.88-.12 1.9 1.8 1.66 4.9-.27 7.18C18.2 16.65 12 21 12 21z"/></svg><span class="gl-vote__label">Vote</span><span class="gl-vote__n" data-vote-count>0</span>';
      host.appendChild(b);
      wire(b, caption);
      paint(b);
    },
    /* Used by local tests to simulate a live tally without voting. */
    applyCounts: function (counts, total) { applyCounts({ counts: counts || {}, total: total || 0 }); render(); },
    apply: apply
  };

  document.documentElement.className += " gl-vote-on";
  each(tileBtns, function (b) {
    var cap = (b.getAttribute("aria-label") || "").replace(/^Vote for this photo:\s*/, "");
    wire(b, cap);
  });
  tally();
  startRefresh();
})();
