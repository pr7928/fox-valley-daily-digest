/* Fox Valley Daily Digest — weekly poll: voting + live results.
   The vote form already works without this file (POST + redirect). With it:
   - the live Top 3 and every choice's vote count load from /api/status.php,
   - the Live Top 3 leading count (ties included) pulses slowly in red,
     and the choice list below stays still; Reduce Motion turns the pulse off,
   - they refresh every 5 minutes (no page reload), pause while the tab is hidden,
     catch up when the tab returns, and keep the last numbers if a fetch fails,
   - voting happens in place and the full choice list stays visible,
   - a baked teaser flips to an open vote form at the poll's open time (Chicago)
     without waiting for a rebuild, and a closed poll stops taking votes. */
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


  /* ---------------------------------------------------------------- open/close window (America/Chicago) */
  function chicagoOffsetMinutes(ms) {
    try {
      var parts = new Intl.DateTimeFormat("en-US", {
        timeZone: "America/Chicago", timeZoneName: "shortOffset",
        hour: "2-digit", minute: "2-digit", hourCycle: "h23"
      }).formatToParts(new Date(ms));
      var tz = "";
      for (var i = 0; i < parts.length; i++) if (parts[i].type === "timeZoneName") tz = parts[i].value;
      var m = tz.match(/GMT([+-])(\d{1,2})(?::?(\d{2}))?/i);
      if (!m) return -6 * 60;
      var sign = m[1] === "-" ? -1 : 1;
      return sign * (parseInt(m[2], 10) * 60 + parseInt(m[3] || "0", 10));
    } catch (e) {
      return -6 * 60;
    }
  }
  function parseChicago(raw) {
    var s = String(raw || "").trim();
    if (!s) return null;
    if (/Z$|[+-]\d{2}:\d{2}$/.test(s)) {
      var d0 = new Date(s);
      return isNaN(d0.getTime()) ? null : d0;
    }
    var m = s.match(/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?)?/);
    if (!m) return null;
    var y = +m[1], mo = +m[2], d = +m[3], h = +(m[4] || 0), mi = +(m[5] || 0), se = +(m[6] || 0);
    var utcGuess = Date.UTC(y, mo - 1, d, h, mi, se);
    var off = chicagoOffsetMinutes(utcGuess);
    var instant = utcGuess - off * 60000;
    var off2 = chicagoOffsetMinutes(instant);
    if (off2 !== off) instant = utcGuess - off2 * 60000;
    return new Date(instant);
  }
  function windowStatus(opens, closes, now) {
    now = now != null ? now : Date.now();
    var o = parseChicago(opens), c = parseChicago(closes);
    if (o && now < o.getTime()) return "teaser";
    if (c && now < c.getTime()) return "open";
    if (o && !c && now >= o.getTime()) return "open";
    if (o || c) return "closed";
    return "";
  }

  function flipRootToOpen(root) {
    if (!root) return;
    root.setAttribute("data-poll-state", "open");
    var vote = root.querySelector("[data-poll-vote]");
    if (vote) vote.hidden = false;
    var teaser = root.querySelectorAll("[data-poll-teaser]");
    for (var i = 0; i < teaser.length; i++) teaser[i].hidden = true;
    var live = root.querySelector("[data-poll-live]");
    if (live) live.hidden = false;
    if (root.classList.contains("poll-week--upcoming")) {
      root.classList.remove("poll-week--upcoming");
      var title = root.querySelector(".section__title, .poll-week__q");
      // Keep the question; the "Up Next" heading sits outside this section.
    }
  }

  function flipRootToClosed(root, text) {
    if (!root) return;
    root.setAttribute("data-poll-state", "closed");
    var buttons = root.querySelectorAll("form.poll-form button");
    for (var i = 0; i < buttons.length; i++) {
      buttons[i].disabled = true;
      buttons[i].setAttribute("aria-disabled", "true");
    }
    var msg = text || "Voting has closed. Final results are published Sunday morning.";
    var live = root.querySelector("[data-poll-live]");
    var m = root.querySelector("[data-poll-msg]");
    if (live) live.hidden = false;
    if (m) { m.hidden = false; m.textContent = msg; }
    var prompt = root.querySelector(".poll-card__prompt");
    if (prompt) prompt.textContent = "Voting closed · Results Sunday morning";
  }

  function applyTemplate(root, tpl, pollId) {
    var prefix = root.getAttribute("data-prefix") || "";
    var attrs = ["data-poll-id", "data-opens", "data-closes", "data-status-url", "data-vote-url", "data-prefix", "data-refresh-ms"];
    for (var i = 0; i < attrs.length; i++) {
      var v = tpl.getAttribute(attrs[i]);
      if (v != null && v !== "") root.setAttribute(attrs[i], v);
    }
    if (pollId) root.setAttribute("data-poll-id", pollId);
    root.setAttribute("data-poll-state", "open");
    var body = root.querySelector(".poll-card__body") || root;
    var qEl = tpl.content ? tpl.content.querySelector(".poll-next-q") : tpl.querySelector(".poll-next-q");
    var q = qEl ? qEl.textContent : "";
    var headQ = root.querySelector("#poll-title, .poll-card__head h2, .poll-week__q");
    if (headQ && q) headQ.textContent = q;
    var html = tpl.innerHTML || (tpl.content ? tpl.innerHTML : "");
    // template.innerHTML includes the vote block; drop the hidden question helper
    var hold = document.createElement("div");
    hold.innerHTML = html;
    var drop = hold.querySelector(".poll-next-q");
    if (drop && drop.parentNode) drop.parentNode.removeChild(drop);
    // Replace body contents but keep the root.
    if (root.querySelector(".poll-card__body")) {
      body.innerHTML = hold.innerHTML;
    } else {
      // week section: keep the heading, replace the rest after the title
      var voteWrap = document.createElement("div");
      voteWrap.innerHTML = hold.innerHTML;
      var oldForm = root.querySelector("form.poll-form");
      var oldLive = root.querySelector("[data-poll-live]");
      var oldPrompt = root.querySelector(".poll-card__prompt");
      // For week upcoming, unhide data-poll-vote instead if present after swap
      var teaser = root.querySelector("[data-poll-teaser]");
      if (teaser) teaser.hidden = true;
      var existing = root.querySelector("[data-poll-vote]");
      if (existing) {
        existing.hidden = false;
      }
    }
  }

  function swapInNext(root) {
    var tpl = root.querySelector("template[data-poll-next]");
    if (!tpl) return false;
    var newId = tpl.getAttribute("data-poll-id");
    var prefix = tpl.getAttribute("data-prefix") || root.getAttribute("data-prefix") || "";
    var attrs = ["data-poll-id", "data-opens", "data-closes", "data-status-url", "data-vote-url", "data-prefix", "data-refresh-ms"];
    for (var i = 0; i < attrs.length; i++) {
      var v = tpl.getAttribute(attrs[i]);
      if (v != null && v !== "") root.setAttribute(attrs[i], v);
    }
    root.setAttribute("data-poll-state", "open");
    var qEl = tpl.content.querySelector(".poll-next-q");
    var q = qEl ? qEl.textContent : "";
    var headQ = root.querySelector("#poll-title, .poll-card__head h2, .poll-week__q");
    if (headQ && q) headQ.textContent = q;
    var body = root.querySelector(".poll-card__body");
    if (body) {
      var html = "";
      var nodes = tpl.content.childNodes;
      for (var n = 0; n < nodes.length; n++) {
        if (nodes[n].classList && nodes[n].classList.contains("poll-next-q")) continue;
        html += nodes[n].outerHTML || (nodes[n].nodeType === 3 ? nodes[n].textContent : "");
      }
      body.innerHTML = html;
    }
    return true;
  }


  /* ---------------------------------------------------------------- rendering */
  function optionVotes(o, total) {
    if (o && o.count != null && isFinite(Number(o.count))) {
      return Math.max(0, Math.round(Number(o.count)));
    }
    var pct = Number(o && o.percent) || 0;
    return total ? Math.max(0, Math.round((pct / 100) * total)) : 0;
  }

  function voteLabel(n) {
    return n + (n === 1 ? " vote" : " votes");
  }

  function leadingVoteCount(results) {
    var total = Number(results.total) || 0;
    var opts = results.options || [];
    var max = 0;
    for (var i = 0; i < opts.length; i++) {
      var c = optionVotes(opts[i], total);
      if (c > max) max = c;
    }
    return max;
  }

  function optionById(results, id) {
    var opts = (results && results.options) || [];
    for (var i = 0; i < opts.length; i++) if (opts[i].id === id) return opts[i];
    return null;
  }

  function renderTop3(root, results) {
    var list = root.querySelector("[data-poll-top3]");
    var msg = root.querySelector("[data-poll-msg]");
    if (!list) return;
    while (list.firstChild) list.removeChild(list.firstChild);
    var top = results.top3 || [];
    var total = Number(results.total) || 0;
    var lead = leadingVoteCount(results);
    if (!total || !top.length) {
      if (msg) { msg.hidden = false; msg.textContent = "No votes yet. Be the first to vote!"; }
      return;
    }
    if (msg) msg.hidden = true;
    for (var i = 0; i < top.length; i++) {
      var t = top[i], pct = Math.max(0, Math.min(100, Number(t.percent) || 0));
      var votes = optionVotes(optionById(results, t.id) || t, total);
      var isLead = lead > 0 && votes === lead;
      var li = el("li", "poll-top3__item poll-top3__item--" + t.rank + (isLead ? " is-leader" : ""));
      li.appendChild(el("span", "poll-rank", String(t.rank)));
      li.appendChild(logoFor(t.id, t.label));
      var main = el("span", "poll-top3__main");
      var row = el("span", "poll-top3__row");
      row.appendChild(el("span", "poll-top3__name", t.label));
      var countEl = el("span", "poll-top3__pct" + (isLead ? " poll-opt__votes--lead" : ""), voteLabel(votes));
      row.appendChild(countEl);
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
    var lead = leadingVoteCount(results);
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
      var votes = optionVotes(o, total);
      var isLead = lead > 0 && votes === lead;
      var rows = root.querySelectorAll('[data-opt-id="' + o.id + '"]');
      for (var k = 0; k < rows.length; k++) {
        var p = rows[k].querySelector("[data-opt-pct]");
        if (p) {
          p.textContent = total ? voteLabel(votes) : "";
          /* Pulse lives only on the Live Top 3 leader row, not on these choices. */
          p.classList.remove("poll-opt__votes--lead");
        }
        var f = rows[k].querySelector("[data-opt-fill]");
        if (f) f.style.width = (total ? pct : 0) + "%";
        if (isLead) rows[k].classList.add("is-leader");
        else rows[k].classList.remove("is-leader");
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
        if (poll.status === "teaser") {
          return;
        }
        if (poll.status && poll.status !== "open") {
          stop(ctrl);
          for (var c = 0; c < ctrl.roots.length; c++) flipRootToClosed(ctrl.roots[c]);
          setMsg(ctrl, "Voting has closed. Final results are published Sunday morning.");
          adoptNextPoll(ctrl);
          return;
        }
        // API says this poll is open: reveal a baked teaser form if the page is still stale.
        for (var r = 0; r < ctrl.roots.length; r++) {
          if (ctrl.roots[r].getAttribute("data-poll-state") !== "open" && ctrl.roots[r].getAttribute("data-poll-state") !== "voted") flipRootToOpen(ctrl.roots[r]);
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
    var prompt = card.querySelector(".poll-card__prompt") || card.querySelector(".poll-week__sub");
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

  function startController(pollId, group) {
    if (!pollId || !group || !group.length) return null;
    for (var i = 0; i < controllers.length; i++) {
      if (controllers[i].id === pollId) return controllers[i];
    }
    var ctrl = {
      id: pollId, roots: group, busy: false, timer: null, last: 0, data: null,
      url: group[0].getAttribute("data-status-url") || ("/api/status.php?poll=" + encodeURIComponent(pollId)),
      ms: parseInt(group[0].getAttribute("data-refresh-ms"), 10) || REFRESH_MS
    };
    controllers.push(ctrl);
    for (var g = 0; g < group.length; g++) {
      var live = group[g].querySelector("[data-poll-live]");
      if (live && group[g].getAttribute("data-poll-state") === "open") live.hidden = false;
      enhanceForm(group[g], ctrl);
    }
    fetchStatus(ctrl);
    if (!document.hidden) start(ctrl);
    return ctrl;
  }

  function adoptNextPoll(oldCtrl) {
    // 1) A baked next poll on this page (Up Next section, or a <template> on the card).
    var swapped = [];
    if (oldCtrl) {
      for (var i = 0; i < oldCtrl.roots.length; i++) {
        if (swapInNext(oldCtrl.roots[i])) swapped.push(oldCtrl.roots[i]);
      }
    }
    var teasers = document.querySelectorAll("[data-poll-root][data-poll-state='teaser']");
    var byId = {};
    for (var t = 0; t < teasers.length; t++) {
      var st = windowStatus(teasers[t].getAttribute("data-opens"), teasers[t].getAttribute("data-closes"));
      if (st !== "open") continue;
      flipRootToOpen(teasers[t]);
      var id = teasers[t].getAttribute("data-poll-id");
      (byId[id] = byId[id] || []).push(teasers[t]);
    }
    for (var s = 0; s < swapped.length; s++) {
      var sid = swapped[s].getAttribute("data-poll-id");
      (byId[sid] = byId[sid] || []).push(swapped[s]);
    }
    for (var pollId in byId) {
      if (Object.prototype.hasOwnProperty.call(byId, pollId)) startController(pollId, byId[pollId]);
    }
    if (Object.keys(byId).length) return;
    // 2) Ask the API which poll is open now and swap a stale card if we have a template.
    var probe = (oldCtrl && oldCtrl.roots[0]) || document.querySelector("[data-poll-root]");
    if (!probe) return;
    var prefix = probe.getAttribute("data-prefix") || "";
    fetch(prefix + "api/status.php", { credentials: "same-origin", cache: "no-store", headers: { Accept: "application/json" } })
      .then(function (res) { return res.ok ? res.json() : null; })
      .then(function (json) {
        var poll = json && json.ok && json.poll;
        if (!poll || poll.status !== "open") return;
        if (oldCtrl && poll.id === oldCtrl.id) return;
        var ready = document.querySelectorAll("[data-poll-root][data-poll-id='" + poll.id + "']");
        if (ready.length) {
          var group = [];
          for (var r = 0; r < ready.length; r++) {
            flipRootToOpen(ready[r]);
            group.push(ready[r]);
          }
          startController(poll.id, group);
        }
      })
      .catch(function () { /* keep the closed state; the next rebuild will catch up */ });
  }

  function scheduleWindow(root) {
    var opens = parseChicago(root.getAttribute("data-opens"));
    var closes = parseChicago(root.getAttribute("data-closes"));
    var now = Date.now();
    function later(at, fn) {
      var wait = at - Date.now();
      if (wait <= 0) { fn(); return; }
      if (wait > 2147483647) wait = 2147483647; // setTimeout cap
      setTimeout(fn, wait + 50);
    }
    var baked = root.getAttribute("data-poll-state");
    if (opens && now < opens.getTime()) {
      later(opens.getTime(), function () {
        if (windowStatus(root.getAttribute("data-opens"), root.getAttribute("data-closes")) !== "open") return;
        flipRootToOpen(root);
        startController(root.getAttribute("data-poll-id"), [root]);
      });
    } else if (baked !== "open" && windowStatus(root.getAttribute("data-opens"), root.getAttribute("data-closes")) === "open") {
      flipRootToOpen(root);
    }
    if (closes && now < closes.getTime()) {
      later(closes.getTime(), function () {
        if (windowStatus(root.getAttribute("data-opens"), root.getAttribute("data-closes")) !== "closed") return;
        flipRootToClosed(root);
        adoptNextPoll({ id: root.getAttribute("data-poll-id"), roots: [root] });
      });
    }
  }

  ready(function () {
    checkLogos(document);
    var roots = document.querySelectorAll("[data-poll-root][data-poll-id]");
    var byId = {};
    for (var r = 0; r < roots.length; r++) {
      scheduleWindow(roots[r]);
      var computed = windowStatus(roots[r].getAttribute("data-opens"), roots[r].getAttribute("data-closes"));
      if (computed === "open") flipRootToOpen(roots[r]);
      if (computed === "closed") { flipRootToClosed(roots[r]); continue; }
      if (computed !== "open" && roots[r].getAttribute("data-poll-state") !== "open") continue;
      var id = roots[r].getAttribute("data-poll-id");
      (byId[id] = byId[id] || []).push(roots[r]);
    }
    for (var pollId in byId) {
      if (Object.prototype.hasOwnProperty.call(byId, pollId)) startController(pollId, byId[pollId]);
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
