/* Fox Valley Daily Digest — weekly poll: voting + live results.
   The vote form already works without this file (POST + redirect). With it:
   - the live Top 3 and every choice's percent load from /api/status.php,
   - they refresh every 5 minutes (no page reload), pause while the tab is hidden,
     catch up when the tab returns, and keep the last numbers if a fetch fails,
   - voting happens in place and the full choice list stays visible. */
(function () {
  "use strict";
  var REFRESH_MS = 300000;   // 5 minutes
  var STALE_MS = 60000;      // on tab return, refetch if older than this
  var FETCH_TIMEOUT_MS = 12000;

  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }

  function cookieValue(name) {
    var parts = document.cookie.split(";");
    for (var i = 0; i < parts.length; i++) {
      var p = parts[i].trim();
      if (p.indexOf(name + "=") === 0) return decodeURIComponent(p.slice(name.length + 1));
    }
    return "";
  }
  function cookieName(pollId) { return "fvdd_poll_" + pollId; }

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }

  var STOP = { the: 1, and: 1, of: 1, a: 1, an: 1, cafe: 1, "café": 1, coffee: 1, shop: 1, co: 1, company: 1, inc: 1, llc: 1 };
  function initials(label) {
    var words = String(label || "").match(/[A-Za-z0-9\u00C0-\u00FF]+/g) || [];
    var sig = [];
    for (var i = 0; i < words.length; i++) if (!STOP[words[i].toLowerCase()]) sig.push(words[i]);
    if (!sig.length) sig = words;
    if (!sig.length) return "?";
    if (sig.length === 1) return sig[0].slice(0, 2).toUpperCase();
    return (sig[0].charAt(0) + sig[1].charAt(0)).toUpperCase();
  }

  /* A saved icon that fails to load turns into the initials badge. */
  function badgeify(span) {
    var img = span.querySelector("img");
    if (img) span.removeChild(img);
    span.className = "poll-logo poll-logo--badge poll-logo--t" + (span.getAttribute("data-tone") || "0");
    span.textContent = span.getAttribute("data-initials") || "?";
  }
  function checkLogos(scope) {
    var imgs = (scope || document).querySelectorAll(".poll-logo img");
    for (var i = 0; i < imgs.length; i++) {
      if (imgs[i].complete && imgs[i].naturalWidth === 0) badgeify(imgs[i].parentNode);
    }
  }
  document.addEventListener("error", function (e) {
    var t = e.target;
    if (t && t.tagName === "IMG" && t.parentNode && t.parentNode.className.indexOf("poll-logo") !== -1) badgeify(t.parentNode);
  }, true);

  function optNode(id) {
    return document.querySelector('[data-opt-id="' + id + '"] .poll-logo');
  }
  function logoFor(id, label) {
    var src = optNode(id);
    if (src) return src.cloneNode(true);
    var b = el("span", "poll-logo poll-logo--badge poll-logo--t0", initials(label));
    b.setAttribute("aria-hidden", "true");
    return b;
  }

  function stamp(epoch) {
    var d = new Date(epoch * 1000), s;
    try {
      s = d.toLocaleTimeString("en-US", { hour: "numeric", minute: "2-digit", timeZone: "America/Chicago" });
      return "Updated " + s.replace(/[\u202f\u00a0]/g, " ") + " CT";
    } catch (e) {
      s = d.toLocaleTimeString("en-US", { hour: "numeric", minute: "2-digit" });
      return "Updated " + s.replace(/[\u202f\u00a0]/g, " ");
    }
  }

  /* ---------------------------------------------------------------- rendering */
  function renderTop3(root, results) {
    var list = root.querySelector("[data-poll-top3]");
    var msg = root.querySelector("[data-poll-msg]");
    if (!list) return;
    while (list.firstChild) list.removeChild(list.firstChild);
    var top = results.top3 || [];
    if (!results.total || !top.length) {
      if (msg) { msg.hidden = false; msg.textContent = "No votes yet. Be the first to vote!"; }
      return;
    }
    if (msg) msg.hidden = true;
    for (var i = 0; i < top.length; i++) {
      var t = top[i], pct = Math.max(0, Math.min(100, Number(t.percent) || 0));
      var li = el("li", "poll-top3__item poll-top3__item--" + t.rank);
      li.appendChild(el("span", "poll-rank", String(t.rank)));
      li.appendChild(logoFor(t.id, t.label));
      var main = el("span", "poll-top3__main");
      var row = el("span", "poll-top3__row");
      row.appendChild(el("span", "poll-top3__name", t.label));
      row.appendChild(el("span", "poll-top3__pct", Math.round(pct) + "%"));
      main.appendChild(row);
      var track = el("span", "poll-bar__track");
      track.setAttribute("aria-hidden", "true");
      var fill = el("span", "poll-bar__fill");
      fill.style.width = pct + "%";
      track.appendChild(fill);
      main.appendChild(track);
      li.appendChild(main);
      list.appendChild(li);
    }
  }

  function renderRoot(root, results) {
    var live = root.querySelector("[data-poll-live]");
    if (live) live.hidden = false;
    renderTop3(root, results);
    var total = Number(results.total) || 0;
    var totalEl = root.querySelector("[data-poll-total]");
    if (totalEl) totalEl.textContent = total + (total === 1 ? " vote" : " votes") + " ·";
    var updEl = root.querySelector("[data-poll-updated]");
    if (updEl && results.updated) updEl.textContent = stamp(results.updated) + " ·";
    var rank = {};
    var top = results.top3 || [];
    for (var r = 0; r < top.length; r++) rank[top[r].id] = top[r].rank;
    var opts = results.options || [];
    for (var i = 0; i < opts.length; i++) {
      var o = opts[i], pct = Math.max(0, Math.min(100, Number(o.percent) || 0));
      var rows = root.querySelectorAll('[data-opt-id="' + o.id + '"]');
      for (var k = 0; k < rows.length; k++) {
        var p = rows[k].querySelector("[data-opt-pct]");
        if (p) p.textContent = total ? Math.round(pct) + "%" : "";
        var f = rows[k].querySelector("[data-opt-fill]");
        if (f) f.style.width = (total ? pct : 0) + "%";
        if (rank[o.id]) rows[k].setAttribute("data-rank", String(rank[o.id]));
        else rows[k].removeAttribute("data-rank");
      }
    }
  }

  function setMsg(ctrl, text) {
    for (var i = 0; i < ctrl.roots.length; i++) {
      var live = ctrl.roots[i].querySelector("[data-poll-live]");
      var msg = ctrl.roots[i].querySelector("[data-poll-msg]");
      if (live) live.hidden = false;
      if (msg) { msg.hidden = false; msg.textContent = text; }
    }
  }

  /* ---------------------------------------------------------------- live refresh */
  function fetchStatus(ctrl) {
    if (ctrl.busy) return;
    ctrl.busy = true;
    var ac = typeof AbortController === "function" ? new AbortController() : null;
    var timer = setTimeout(function () { if (ac) ac.abort(); }, FETCH_TIMEOUT_MS);
    var opts = { credentials: "same-origin", cache: "no-store", headers: { Accept: "application/json" } };
    if (ac) opts.signal = ac.signal;
    fetch(ctrl.url, opts)
      .then(function (res) { if (!res.ok) throw new Error("status " + res.status); return res.json(); })
      .then(function (json) {
        var poll = json && json.ok && json.poll;
        if (!poll) throw new Error("bad payload");
        if (poll.status && poll.status !== "open") {
          stop(ctrl);
          setMsg(ctrl, "Voting has closed. Final results are published Sunday morning.");
          return;
        }
        if (poll.results) {
          ctrl.data = poll.results;
          ctrl.last = Date.now();
          for (var i = 0; i < ctrl.roots.length; i++) renderRoot(ctrl.roots[i], poll.results);
        } else if (!ctrl.data) {
          setMsg(ctrl, "Live results will appear here as votes come in.");
        }
      })
      .catch(function () {
        // Keep whatever numbers are already on screen; try again at the next tick.
        if (!ctrl.data) setMsg(ctrl, "Live results are not available right now. We will try again in 5 minutes.");
      })
      .then(function () { clearTimeout(timer); ctrl.busy = false; });
  }
  function start(ctrl) {
    if (ctrl.timer) return;
    ctrl.timer = setInterval(function () { if (!document.hidden) fetchStatus(ctrl); }, ctrl.ms);
  }
  function stop(ctrl) {
    if (ctrl.timer) { clearInterval(ctrl.timer); ctrl.timer = null; }
  }

  /* ---------------------------------------------------------------- voting */
  function labelFor(form, choice) {
    var buttons = form.querySelectorAll("button[name='choice']");
    for (var i = 0; i < buttons.length; i++) {
      if (buttons[i].value === choice) {
        var n = buttons[i].querySelector(".poll-opt__name");
        return (n || buttons[i]).textContent.trim();
      }
    }
    return "";
  }

  /* After a vote the whole list stays on screen with the live percents; your pick is marked. */
  function applyVoted(card, choice) {
    var form = card.querySelector(".poll-form");
    if (!form || card.getAttribute("data-poll-state") === "voted") return;
    var label = labelFor(form, choice);
    if (!label) return;
    var buttons = form.querySelectorAll("button[name='choice']");
    for (var i = 0; i < buttons.length; i++) {
      var b = buttons[i];
      b.disabled = true;
      b.setAttribute("aria-disabled", "true");
      b.tabIndex = -1;
      var li = b.parentNode;
      if (b.value === choice) {
        li.className = (li.className ? li.className + " " : "") + "is-yours";
        var yours = el("span", "poll-opt__yours", "Your pick");
        b.insertBefore(yours, b.querySelector("[data-opt-pct]"));
      }
    }
    var prompt = card.querySelector(".poll-card__prompt");
    var note = el("p", "poll-voted");
    note.setAttribute("role", "status");
    note.appendChild(document.createTextNode("Thanks for voting! You chose "));
    note.appendChild(el("strong", "", label));
    note.appendChild(document.createTextNode(". Results are live and update every 5 minutes."));
    if (prompt && prompt.parentNode) prompt.parentNode.replaceChild(note, prompt);
    var legal = card.querySelector(".legal-agree-note");
    if (legal) legal.hidden = true;
    var foot = card.querySelector(".poll-card__foot span");
    if (foot) foot.textContent = "One vote each · Final results Sunday morning";
    card.setAttribute("data-poll-state", "voted");
    card.classList.add("is-voted");
  }

  function enhanceForm(card, ctrl) {
    var pollId = card.getAttribute("data-poll-id");
    var form = card.querySelector(".poll-form");
    if (!form) return;
    var already = cookieValue(cookieName(pollId));
    if (already) applyVoted(card, already);
    var lastChoice = "";
    form.addEventListener("click", function (e) {
      var b = e.target;
      while (b && b !== form && !(b.tagName === "BUTTON" && b.name === "choice")) b = b.parentNode;
      lastChoice = b && b !== form ? b.value : "";
    });
    form.addEventListener("submit", function (event) {
      var choice = (event.submitter && event.submitter.name === "choice") ? event.submitter.value : lastChoice;
      if (!choice) return;
      event.preventDefault();
      var data = new FormData(form);
      data.set("choice", choice);
      var buttons = form.querySelectorAll("button");
      for (var i = 0; i < buttons.length; i++) buttons[i].disabled = true;
      fetch(form.getAttribute("action") || "/api/vote.php", {
        method: "POST",
        body: data,
        credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
      })
        .then(function (res) {
          return res.json().then(function (json) { return { ok: res.ok && json && json.ok, json: json }; });
        })
        .then(function (result) {
          if (result.ok) {
            for (var j = 0; j < buttons.length; j++) buttons[j].disabled = false;
            applyVoted(card, result.json.choice || choice);
            fetchStatus(ctrl);
            return;
          }
          for (var k = 0; k < buttons.length; k++) buttons[k].disabled = false;
          var note = card.querySelector(".poll-card__note") || form;
          var msg = document.createElement("p");
          msg.className = "poll-card__error";
          msg.setAttribute("role", "alert");
          msg.textContent = (result.json && result.json.message) || "The vote could not be saved. Please try again.";
          note.parentNode.insertBefore(msg, note);
        })
        .catch(function () { form.submit(); });
    });
  }

  /* ---------------------------------------------------------------- start up */
  var controllers = [];
  ready(function () {
    checkLogos(document);
    var roots = document.querySelectorAll("[data-poll-root][data-poll-id]");
    var byId = {};
    for (var r = 0; r < roots.length; r++) {
      var id = roots[r].getAttribute("data-poll-id");
      if (roots[r].getAttribute("data-poll-state") !== "open") continue;
      (byId[id] = byId[id] || []).push(roots[r]);
    }
    for (var pollId in byId) {
      if (!Object.prototype.hasOwnProperty.call(byId, pollId)) continue;
      var group = byId[pollId];
      var ctrl = {
        id: pollId, roots: group, busy: false, timer: null, last: 0, data: null,
        url: group[0].getAttribute("data-status-url") || ("/api/status.php?poll=" + encodeURIComponent(pollId)),
        ms: parseInt(group[0].getAttribute("data-refresh-ms"), 10) || REFRESH_MS
      };
      controllers.push(ctrl);
      for (var g = 0; g < group.length; g++) {
        var live = group[g].querySelector("[data-poll-live]");
        if (live) live.hidden = false;
        enhanceForm(group[g], ctrl);
      }
      fetchStatus(ctrl);
      if (!document.hidden) start(ctrl);
    }
  });

  document.addEventListener("visibilitychange", function () {
    for (var i = 0; i < controllers.length; i++) {
      var c = controllers[i];
      if (document.hidden) { stop(c); continue; }
      start(c);
      if (Date.now() - c.last >= STALE_MS) fetchStatus(c);
    }
  });
  window.addEventListener("pageshow", function (e) {
    if (!e.persisted) return;
    for (var i = 0; i < controllers.length; i++) fetchStatus(controllers[i]);
  });
})();
