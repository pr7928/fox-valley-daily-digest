/* Fox Valley Daily Digest: Photo of the Month voting (/photos/).
   Talks to /api/photo-contest.php for the visitor's vote and token, and to
   /api/photo-contest-status.php (cached, about once a minute) for live Top 4 counts.
   One vote per device per month, up to 4 per household (enforced on the server).
   This script shows the four highest-voted photos. Readers vote for any eligible
   photo in the gallery below. A tap always gets an inline reply — never silence.
   Plain ES5 so it runs in every browser. */
(function () {
  "use strict";
  var section = document.getElementById("contest");
  var tileBtns = document.querySelectorAll(".gl-vote");
  if (!section && !tileBtns.length) { return; }

  var ENDPOINT = "/api/photo-contest.php";
  var STATUS = section ? (section.getAttribute("data-status-url") || "/api/photo-contest-status.php") : "/api/photo-contest-status.php";
  var REFRESH_MS = section ? (parseInt(section.getAttribute("data-refresh-ms"), 10) || 60000) : 60000;
  var TOP_N = section ? (parseInt(section.getAttribute("data-top-n"), 10) || 4) : 4;
  var state = { counts: {}, total: 0, mine: null, householdCount: 0, householdCap: 4, householdFull: false, tk: "", tkAt: 0, month: section ? section.getAttribute("data-month") : "", ready: false, busy: false, lastBtn: null };
  var statusEl = section ? section.querySelector("[data-contest-status]") : null;
  var hp = section ? section.querySelector("[data-contest-hp]") : null;
  var refreshTimer = null;

  function clientId() {
    var id = "";
    try { id = window.localStorage.getItem("fvdd_pc_client") || ""; } catch (e) { id = ""; }
    if (id.length < 12) {
      id = "";
      var chars = "abcdefghijklmnopqrstuvwxyz0123456789";
      var buf = null;
      try { buf = window.crypto.getRandomValues(new Uint8Array(24)); } catch (e) { buf = null; }
      for (var i = 0; i < 24; i++) {
        id += chars.charAt((buf ? buf[i] : Math.floor(Math.random() * 256)) % chars.length);
      }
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

  function applyCounts(data) {
    state.counts = {};
    if (data.counts) {
      for (var k in data.counts) {
        if (Object.prototype.hasOwnProperty.call(data.counts, k)) {
          state.counts[k] = +data.counts[k] || 0;
        }
      }
    }
    state.total = +data.total || 0;
    if (data.month) { state.month = data.month; }
    if (data.daysLeft && section) {
      var d = section.querySelector("[data-days-left]");
      if (d) { d.textContent = data.daysLeft === 1 ? "Last day to vote" : data.daysLeft + " days left"; }
    }
  }

  function apply(data) {
    applyCounts(data);
    if (data.mine !== undefined) { state.mine = data.mine || null; }
    if (data.householdCount !== undefined) { state.householdCount = +data.householdCount || 0; }
    if (data.householdCap) { state.householdCap = +data.householdCap || 4; }
    if (data.householdFull !== undefined) { state.householdFull = !!data.householdFull; }
    if (data.tk) { state.tk = data.tk; state.tkAt = Date.now(); }
    state.ready = true;
    render();
  }

  function shortCaption(raw) {
    var s = String(raw || "").replace(/\s+/g, " ").trim();
    if (!s) { return ""; }
    var parts = s.split(/\s+[\u2013\u2014-]\s+/);
    return parts[0] || s;
  }

  function captionFor(key) {
    if (!key) { return ""; }
    var nodes = document.querySelectorAll("[data-vote-photo=\"" + key + "\"], .gl-link[data-key=\"" + key + "\"], [data-contender=\"" + key + "\"]");
    var i, n, cap;
    for (i = 0; i < nodes.length; i++) {
      n = nodes[i];
      cap = n.getAttribute("data-caption") || "";
      if (!cap && n.querySelector) {
        var el = n.querySelector(".gl-cont__cap, .gl-cap");
        cap = el ? (el.textContent || "") : "";
      }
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

  function alreadyMsg() {
    var cap = captionFor(state.mine);
    if (cap) { return "You've already voted this month (for " + cap + "). Voting resets " + resetWhen() + "."; }
    return "You've already voted this month. Voting resets " + resetWhen() + ".";
  }

  function householdMsg() {
    return "This household has reached its 4 votes this month";
  }

  function msgHost(btn) {
    if (!btn) { return null; }
    if (btn.classList.contains("gl-vote--lb")) { return btn.parentNode; }
    return btn.closest(".gl-item") || btn.closest(".gl-cont__row") || btn.parentNode;
  }

  function showInline(btn, text, isError) {
    say(text, isError);
    var host = msgHost(btn || state.lastBtn);
    if (!host) { return; }
    var el = null;
    var kids = host.children;
    var i;
    for (i = 0; i < kids.length; i++) {
      if (kids[i].classList && kids[i].classList.contains("gl-vote-msg")) { el = kids[i]; break; }
    }
    if (!el) {
      el = document.createElement("p");
      el.className = "gl-vote-msg";
      el.setAttribute("role", "status");
      host.appendChild(el);
    }
    el.textContent = text || "";
    el.className = "gl-vote-msg" + (text ? " is-on" : "") + (isError ? " is-error" : "");
    el.hidden = !text;
  }

  function paint(btn) {
    var iso = btn.getAttribute("data-vote-photo");
    var n = state.counts[iso] || 0;
    var cnt = btn.querySelector("[data-vote-count]");
    if (cnt) { cnt.textContent = n; }
    var mineHere = state.mine === iso;
    var locked = (!!state.mine && !mineHere) || (!state.mine && state.householdFull);
    btn.setAttribute("aria-pressed", mineHere ? "true" : "false");
    btn.setAttribute("aria-disabled", locked ? "true" : "false");
    if (btn.disabled) { btn.disabled = false; }
    var lab = btn.querySelector(".gl-vote__label");
    if (lab && !state.busy) { lab.textContent = mineHere ? "Voted" : "Vote"; }
    var lead = mineHere ? "You voted for this photo: " : (locked ? "Voting is not available for this photo: " : "Vote for this photo: ");
    btn.setAttribute("aria-label", lead + (btn.getAttribute("data-caption") || "") + ". " + plural(n));
  }

  /* Most votes first; ties go to earlier data-at, then lower data-id, then the key.
     items: [{key, at, id}]  counts: {key: number}  returns keys in rank order. */
  function rankKeys(items, counts) {
    var copy = items.slice();
    copy.sort(function (a, b) {
      var diff = (counts[b.key] || 0) - (counts[a.key] || 0);
      if (diff) { return diff; }
      var atA = a.at || "", atB = b.at || "";
      if (atA !== atB) { return atA < atB ? -1 : 1; }
      var idA = +a.id || 0, idB = +b.id || 0;
      if (idA !== idB) { return idA - idB; }
      var ka = a.key || "", kb = b.key || "";
      return ka < kb ? -1 : (ka > kb ? 1 : 0);
    });
    return copy.map(function (x) { return x.key; });
  }

  function contestRows() {
    if (!section) { return []; }
    var rows = Array.prototype.slice.call(section.querySelectorAll("[data-contenders] [data-contender]"));
    var poolEl = section.querySelector("[data-contest-pool]");
    if (poolEl && poolEl.content) {
      rows = rows.concat(Array.prototype.slice.call(poolEl.content.querySelectorAll("[data-contender]")));
    }
    return rows;
  }

  function placeRows() {
    if (!section) { return; }
    var list = section.querySelector("[data-contenders]");
    var poolEl = section.querySelector("[data-contest-pool]");
    var pool = poolEl && poolEl.content ? poolEl.content : null;
    if (!list) { return; }
    var n = parseInt(list.getAttribute("data-top-n"), 10) || TOP_N;
    var rows = contestRows();
    var items = rows.map(function (r) {
      return { key: r.getAttribute("data-contender") || "", at: r.getAttribute("data-at") || "", id: r.getAttribute("data-id") || "0", el: r };
    });
    var order = rankKeys(items, state.counts);
    var byKey = {};
    items.forEach(function (it) { byKey[it.key] = it.el; });
    var i;
    for (i = 0; i < order.length; i++) {
      var row = byKey[order[i]];
      if (!row) { continue; }
      var place = row.querySelector("[data-contest-place]");
      if (i < n) {
        if (place) { place.textContent = String(i + 1); place.hidden = false; }
        list.appendChild(row);
      } else {
        if (place) { place.textContent = ""; place.hidden = true; }
        if (pool) { pool.appendChild(row); }
        else { row.hidden = true; list.appendChild(row); }
      }
    }
  }

  function render() {
    var all = document.querySelectorAll(".gl-vote");
    var i;
    for (i = 0; i < all.length; i++) { paint(all[i]); }
    if (!section) { return; }
    placeRows();
    var rows = contestRows();
    for (i = 0; i < rows.length; i++) {
      var iso = rows[i].getAttribute("data-contender");
      var n = state.counts[iso] || 0;
      var pct = state.total ? Math.round(100 * n / state.total) : 0;
      var st = rows[i].querySelector("[data-vote-stats]");
      if (st) { st.textContent = plural(n) + " \u00b7 " + pct + "%"; }
      var fill = rows[i].querySelector("[data-vote-fill]");
      if (fill) { fill.style.width = pct + "%"; }
    }
    var none = section.querySelector("[data-no-votes]");
    if (none) { none.className = "gl-cont__empty" + (state.total ? "" : " is-on"); }
  }

  function replyFor(data, caption) {
    if (!data || !data.ok) { return { text: (data && data.error) || "Your vote could not be saved.", err: true }; }
    if (data.already) { return { text: alreadyMsg(), err: true }; }
    if (data.household_full || data.householdFull) { return { text: householdMsg(), err: true }; }
    return { text: "Thanks for voting for \u201c" + caption + "\u201d!", err: false };
  }

  function vote(iso, caption, btn) {
    state.lastBtn = btn || state.lastBtn;
    if (state.mine) { showInline(btn, alreadyMsg(), true); return; }
    if (state.householdFull) { showInline(btn, householdMsg(), true); return; }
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
            var r = replyFor(data, caption);
            showInline(btn, r.text, r.err);
          } else {
            showInline(btn, (data && data.error) || "Your vote could not be saved.", true);
            tally();
          }
        });
      }
      function afterTally(d) {
        if (d && d.ok) {
          apply(d);
          if (state.mine) { state.busy = false; showInline(btn, alreadyMsg(), true); return; }
          if (state.householdFull) { state.busy = false; showInline(btn, householdMsg(), true); return; }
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
    if (state.month) {
      url += (STATUS.indexOf("?") >= 0 ? "&" : "?") + "month=" + encodeURIComponent(state.month);
    }
    var xhr = new XMLHttpRequest();
    xhr.open("GET", url, true);
    xhr.setRequestHeader("Accept", "application/json");
    xhr.timeout = 15000;
    xhr.onload = function () {
      var data = null;
      try { data = JSON.parse(xhr.responseText); } catch (e) { data = null; }
      if (data && data.ok) {
        applyCounts(data);
        render();
      }
    };
    xhr.send();
  }

  function startRefresh() {
    if (refreshTimer || REFRESH_MS < 1000) { return; }
    refreshTimer = window.setInterval(function () { if (!document.hidden) { fetchStatus(); } }, REFRESH_MS);
    document.addEventListener("visibilitychange", function () {
      if (!document.hidden) { fetchStatus(); }
    });
  }

  function wire(btn, caption) {
    btn.setAttribute("data-caption", caption || "");
    btn.addEventListener("click", function (event) {
      if (event && event.preventDefault) { event.preventDefault(); }
      if (event && event.stopPropagation) { event.stopPropagation(); }
      vote(btn.getAttribute("data-vote-photo"), caption || "this photo", btn);
    });
  }

  // Lightbox hook (called by gallery.js on every slide).
  window.FVContest = {
    mount: function (key, host, eligible, caption) {
      host.innerHTML = "";
      if (!eligible || !document.documentElement.classList.contains("gl-vote-on")) { return; }
      var b = document.createElement("button");
      b.type = "button";
      b.className = "gl-vote gl-vote--lb";
      b.setAttribute("data-vote-photo", key);
      b.innerHTML = '<svg class="gl-vote__icon" width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 21s-6.2-4.35-9.33-8.22C.74 10.5.5 7.4 2.4 5.6 4.1 3.97 6.7 4.15 8.28 5.72L12 9.44l3.72-3.72c1.58-1.57 4.18-1.75 5.88-.12 1.9 1.8 1.66 4.9-.27 7.18C18.2 16.65 12 21 12 21z"/></svg><span class="gl-vote__label">Vote</span><span class="gl-vote__n" data-vote-count>0</span>';
      host.appendChild(b);
      wire(b, caption);
      paint(b);
    },
    rankKeys: rankKeys,
    /* Used by local tests to simulate a live tally without voting. */
    applyCounts: function (counts, total) {
      applyCounts({ counts: counts || {}, total: total || 0 });
      render();
    }
  };

  document.documentElement.className += " gl-vote-on";
  for (var i = 0; i < tileBtns.length; i++) {
    var cap = tileBtns[i].getAttribute("aria-label") || "";
    cap = cap.replace(/^Vote for this photo:\s*/, "");
    wire(tileBtns[i], cap);
  }
  tally();
  startRefresh();
})();
