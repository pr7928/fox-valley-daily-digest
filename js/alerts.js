/* Local emergency ALERT banner. Loads data/alerts.json (refreshed every ~15 min
   on the server), shows only active, unexpired alerts, and renders nothing at
   all when there are none. Dismissals last for this browser tab (sessionStorage). */
(function () {
  "use strict";
  var box = document.getElementById("fv-alerts");
  if (!box) return;
  var KEY = "fvAlertsDismissed";
  var SRC = box.getAttribute("data-src") || "../data/alerts.json";
  var LIVE = /foxvalleydailydigest\.com$/.test(location.hostname);
  var lastSig = null;

  function dismissed() {
    try { return JSON.parse(sessionStorage.getItem(KEY) || "[]"); } catch (e) { return []; }
  }
  function dismiss(id) {
    var d = dismissed();
    if (d.indexOf(id) < 0) d.push(id);
    try { sessionStorage.setItem(KEY, JSON.stringify(d.slice(-50))); } catch (e) {}
  }
  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function safeUrl(u) { return /^https:\/\//i.test(u || "") ? u : ""; }
  function active(a, now, gone) {
    var exp = Date.parse(a.expires);
    if (!a.id || !safeUrl(a.url) || !(exp > now) || gone.indexOf(a.id) >= 0) return false;
    if (LIVE && /^test-/.test(a.id)) return false;
    return true;
  }
  function timeLabel(iso) {
    var d = new Date(iso);
    if (isNaN(d)) return "";
    var o = { timeZone: "America/Chicago" };
    var t = d.toLocaleTimeString("en-US", { timeZone: o.timeZone, hour: "numeric", minute: "2-digit" })
      .replace("AM", "a.m.").replace("PM", "p.m.");
    var day = d.toLocaleDateString("en-US", { timeZone: o.timeZone, month: "short", day: "numeric" })
      .replace(/^(\w{3})/, "$1.").replace("May.", "May");
    return t + ", " + day;
  }
  var ICON = '<svg class="fv-alert__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' +
    '<path d="M12 3 2 20h20L12 3z" fill="currentColor"/><path d="M12 9v5" stroke="#fff" stroke-width="2.2" stroke-linecap="round"/>' +
    '<circle cx="12" cy="17" r="1.25" fill="#fff"/></svg>';

  function item(a) {
    var lvl = a.level === "red" ? "red" : "amber";
    return '<li class="fv-alert fv-alert--' + lvl + '" data-id="' + esc(a.id) + '" data-expires="' + esc(a.expires) + '">' +
      ICON + '<div class="fv-alert__body"><p class="fv-alert__top"><span class="fv-alert__label">Alert</span>' +
      '<span class="fv-alert__city">' + esc(a.city) + '</span>' +
      '<time class="fv-alert__time" datetime="' + esc(a.posted) + '">' + esc(timeLabel(a.posted)) + '</time></p>' +
      '<p class="fv-alert__head">' + esc(a.headline) + '</p>' +
      (a.detail ? '<p class="fv-alert__detail">' + esc(a.detail) + '</p>' : '') +
      '<p class="fv-alert__src">Source: ' + esc(a.source) + ' · <a href="' + esc(safeUrl(a.url)) +
      '" target="_blank" rel="noopener noreferrer">Details<span class="visually-hidden"> (opens in a new tab)</span></a></p>' +
      '</div><button type="button" class="fv-alert__x" aria-label="Dismiss this alert"><span aria-hidden="true">×</span></button></li>';
  }

  function render(list) {
    var now = Date.now(), gone = dismissed();
    var keep = (list || []).filter(function (a) { return active(a, now, gone); });
    var sig = keep.map(function (a) { return a.id + "|" + a.headline + "|" + a.expires; }).join("\n");
    if (sig === lastSig) return;
    lastSig = sig;
    box.innerHTML = keep.length
      ? '<h3 class="visually-hidden">Local emergency alerts</h3><ul class="fv-alerts__list" role="alert">' +
        keep.map(item).join("") + "</ul>"
      : "";
  }

  // Server-rendered baseline: drop anything expired or already dismissed.
  function prune() {
    var now = Date.now(), gone = dismissed();
    Array.prototype.forEach.call(box.querySelectorAll(".fv-alert"), function (li) {
      var exp = Date.parse(li.getAttribute("data-expires"));
      if (!(exp > now) || gone.indexOf(li.getAttribute("data-id")) >= 0) li.parentNode.removeChild(li);
    });
    if (!box.querySelector(".fv-alert")) box.innerHTML = "";
  }

  box.addEventListener("click", function (e) {
    var btn = e.target.closest ? e.target.closest(".fv-alert__x") : null;
    if (!btn) return;
    var li = btn.closest(".fv-alert");
    var next = li.nextElementSibling || li.previousElementSibling;
    dismiss(li.getAttribute("data-id"));
    li.parentNode.removeChild(li);
    if (!box.querySelector(".fv-alert")) { box.innerHTML = ""; lastSig = ""; }
    else if (next) { var b = next.querySelector(".fv-alert__x"); if (b) b.focus(); }
  });

  function load() {
    if (!window.fetch) return prune();
    fetch(SRC + (SRC.indexOf("?") < 0 ? "?" : "&") + "t=" + Date.now(), { cache: "no-store" })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function (d) { render(d && d.alerts); })
      .catch(prune);
  }

  prune();
  load();
  setInterval(function () { if (!document.hidden) load(); }, 5 * 60 * 1000);
  document.addEventListener("visibilitychange", function () { if (!document.hidden) load(); });
})();
