/* Fox Valley Daily Digest: "New in Town" sidebar box. Rotates through EVERY current new business, one at a time,
   every 6 seconds. One steady setInterval, started once when the script runs and never reset (not by scrolling,
   visibility, hover or clicks). A tick is skipped only when the box is paused, the tab is hidden, or the box is fully
   off screen (checked from its rectangle, not an observer). Reduce Motion: it still rotates, the slides just swap
   instantly (CSS drops the fade). Businesses past their 90-day roll-off are hidden at the Central date change; approved
   reader tips are added from /data/new-in-town-community.json. With fewer than 2 businesses it shows without rotating.
   Text only, all escaped. ES5. */
(function () {
  "use strict";
  var INTERVAL = 6000, ROLL = 90;
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var TYPES = { food: "Restaurant & Food", shop: "Shop", service: "Service", health: "Health & Fitness", other: "Other" };
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  var box = document.querySelector("[data-nit-box]");
  if (!box || box.getAttribute("data-nit-ready")) return;
  box.setAttribute("data-nit-ready", "1");
  var ol = box.querySelector("[data-nit-slides]");
  var controls = box.querySelector("[data-nit-controls]");
  var status = box.querySelector("[data-nit-status]");
  var toggle = box.querySelector("[data-nit-toggle]");
  var idx = 0, paused = false, timer = null;

  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function centralToday() {
    try {
      var p = new Intl.DateTimeFormat("en-US", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(new Date());
      var o = {};
      p.forEach(function (x) { o[x.type] = x.value; });
      return o.year + "-" + o.month + "-" + o.day;
    } catch (e) {
      var d = new Date();
      return d.getFullYear() + "-" + ("0" + (d.getMonth() + 1)).slice(-2) + "-" + ("0" + d.getDate()).slice(-2);
    }
  }
  function addDays(iso, n) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || "");
    if (!m) return "";
    var d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3] + n));
    return d.getUTCFullYear() + "-" + ("0" + (d.getUTCMonth() + 1)).slice(-2) + "-" + ("0" + d.getUTCDate()).slice(-2);
  }
  function slides() { return Array.prototype.slice.call(ol.querySelectorAll("[data-nit-slide]")); }
  function line(s, n) {
    s = String(s || "");
    if (s.length <= n) return s;
    return s.slice(0, n).replace(/\s+\S*$/, "").replace(/[,;:\u2014\- ]+$/, "") + "\u2026";
  }

  function render() {
    var list = slides();
    if (idx >= list.length) idx = 0;
    list.forEach(function (s, i) {
      var on = i === idx;
      s.classList.toggle("is-active", on);
      s.setAttribute("aria-hidden", on ? "false" : "true");
    });
    if (status) status.textContent = (list.length ? idx + 1 : 0) + " of " + list.length;
    if (controls) controls.hidden = list.length < 2;
    if (list.length >= 2) box.setAttribute("data-nit-rotator", ""); else box.removeAttribute("data-nit-rotator");
    box.setAttribute("data-nit-count", String(list.length));
    if (!list.length) box.hidden = true;
  }
  function go(n) {
    var list = slides();
    if (list.length < 2) return;
    idx = (n + list.length) % list.length;
    render();
  }
  function dropExpired() {
    var today = centralToday(), list = slides(), cur = list[idx], changed = false;
    list.forEach(function (s) {
      var e = s.getAttribute("data-nit-expires") || "";
      if (e && e <= today) { s.parentNode.removeChild(s); changed = true; }
    });
    if (changed) {
      var after = slides();
      idx = cur && after.indexOf(cur) >= 0 ? after.indexOf(cur) : 0;
      render();
    }
  }
  function onScreen() {
    var r = box.getBoundingClientRect(), vh = window.innerHeight || document.documentElement.clientHeight;
    return r.bottom > 0 && r.top < vh && r.width > 0 && r.height > 0;
  }
  function tick() {
    if (paused || document.hidden || !onScreen()) return;
    dropExpired();
    go(idx + 1);
  }

  function addCommunity(items) {
    var have = {};
    slides().forEach(function (s) { have[s.getAttribute("data-nit-id")] = 1; });
    var today = centralToday(), add = [];
    items.forEach(function (it) {
      if (!it || !it.id || !it.name || !it.date || !CITIES[it.town] || have[it.id]) return;
      var d = String(it.date).slice(0, 10), exp = addDays(d, ROLL);
      if (!exp || exp <= today || d > today) return;
      add.push({ it: it, d: d, exp: exp });
    });
    if (!add.length) return;
    var existing = slides().map(function (s) { return String(s.getAttribute("data-nit-id")); });
    add.forEach(function (a) {
      var it = a.it, m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(a.d);
      var li = document.createElement("li");
      li.className = "nit-slide"; li.setAttribute("data-nit-slide", ""); li.setAttribute("data-nit-id", it.id);
      li.setAttribute("data-nit-expires", a.exp); li.setAttribute("aria-hidden", "true");
      li.innerHTML = '<a class="nit-slide__name" href="/new-in-town/#nit-' + esc(it.id) + '">' + esc(it.name) + '</a>' +
        '<p class="nit-slide__meta">' + esc(CITIES[it.town]) + ' \u00b7 ' + esc(TYPES[it.type] || TYPES.other) + '</p>' +
        '<p class="nit-slide__line">' + esc(line(it.what, 110)) + '</p>' +
        '<p class="nit-slide__when">Opened ' + esc(MONTHS[+m[2] - 1] + " " + (+m[3]) + ", " + m[1]) + '</p>';
      ol.appendChild(li);
    });
    render();
    startTimer();
  }

  function startTimer() {
    if (timer || slides().length < 2) return;
    timer = setInterval(tick, INTERVAL);
  }

  if (controls) {
    var prev = box.querySelector("[data-nit-prev]"), next = box.querySelector("[data-nit-next]");
    if (prev) prev.addEventListener("click", function () { go(idx - 1); });
    if (next) next.addEventListener("click", function () { go(idx + 1); });
    if (toggle) toggle.addEventListener("click", function () {
      paused = !paused;
      toggle.setAttribute("aria-pressed", paused ? "true" : "false");
      toggle.setAttribute("aria-label", paused ? "Resume rotation" : "Pause rotation");
      toggle.firstChild.textContent = paused ? "\u25b6" : "\u275a\u275a";
    });
  }
  dropExpired();
  render();
  startTimer();
  window.addEventListener("pageshow", startTimer);

  if (window.fetch) {
    fetch("/data/new-in-town-community.json?t=" + Date.now(), { cache: "no-store" })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) { if (d && d.items) addCommunity(d.items); })
      .catch(function () {});
  }
})();
