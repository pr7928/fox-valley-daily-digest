/* Fox Valley Daily Digest: "Live Music Tonight" sidebar box. The page ships with the list as of the last build; this
   script re-checks it against the Central date (so a cached page never shows yesterday's shows), merges readers' approved
   shows from /data/live-music-community.json, and falls back to the next date that has a show. Text only, all escaped.
   ES5 for older iOS Safari. */
(function () {
  "use strict";
  var MAX = 4, SHOW_NEXT = 2;
  var DAYS = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
  var LONG = ["Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var box = document.querySelector("[data-lm-box]");
  if (!box) return;
  var list = box.querySelector("[data-lm-box-list]"), lead = box.querySelector("[data-lm-lead]"), more = box.querySelector("[data-lm-more]");
  var shows = null;

  function esc(s) { return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; }); }
  function centralToday() {
    try {
      var p = new Intl.DateTimeFormat("en-CA", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(new Date());
      var o = {}; p.forEach(function (x) { o[x.type] = x.value; });
      return o.year + "-" + o.month + "-" + o.day;
    } catch (e) {
      var d = new Date();
      return d.getFullYear() + "-" + ("0" + (d.getMonth() + 1)).slice(-2) + "-" + ("0" + d.getDate()).slice(-2);
    }
  }
  function parts(iso) { var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || ""); return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])) : null; }
  function longDay(iso) { var d = parts(iso); return d ? LONG[d.getUTCDay()] + ", " + MONTHS[d.getUTCMonth()] + " " + d.getUTCDate() : ""; }
  function clock(t) {
    var m = /^(\d{1,2}):(\d{2})/.exec(t || ""); if (!m) return "";
    var h = +m[1]; return ((h % 12) || 12) + ":" + m[2] + " " + (h < 12 ? "AM" : "PM");
  }
  function cmp(a, b) { return a.date < b.date ? -1 : a.date > b.date ? 1 : a.start < b.start ? -1 : a.start > b.start ? 1 : 0; }

  function render() {
    if (!shows) return;
    var today = centralToday();
    var up = shows.filter(function (s) { return s.date >= today; }).sort(cmp);
    var tonight = up.filter(function (s) { return s.date === today; }), picked, leadTxt = "", moreTxt = "";
    if (tonight.length) {
      picked = tonight.slice(0, MAX);
      if (tonight.length > MAX) moreTxt = "+" + (tonight.length - MAX) + " more tonight";
    } else {
      var later = up.filter(function (s) { return s.date > today; });
      if (!later.length) { box.hidden = true; return; }
      var d0 = later[0].date, same = later.filter(function (s) { return s.date === d0; });
      picked = same.slice(0, SHOW_NEXT);
      leadTxt = "Nothing tonight. Next up " + longDay(d0) + ":";
      if (same.length > SHOW_NEXT) moreTxt = "+" + (same.length - SHOW_NEXT) + " more that night";
    }
    box.hidden = false;
    list.innerHTML = picked.map(function (s) {
      return '<li class="lm-box__item" data-lm-box-item data-lm-date="' + esc(s.date) + '"><span class="lm-box__time">' + esc(clock(s.start)) + '</span>' +
        '<a class="lm-box__act" href="/live-music/#lm-' + esc(s.id) + '">' + esc(s.act) + '</a>' +
        '<span class="lm-box__meta">' + esc(s.venue) + " \u00b7 " + esc(CITIES[s.town] || "") + "</span></li>";
    }).join("");
    if (lead) { lead.textContent = leadTxt; lead.hidden = !leadTxt; }
    if (more) { more.textContent = moreTxt; more.hidden = !moreTxt; }
  }

  function load() {
    if (!window.fetch) return;
    var feed = fetch("/data/live-music.json", { cache: "no-cache" }).then(function (r) { return r.ok ? r.json() : null; }).catch(function () { return null; });
    var comm = fetch("/data/live-music-community.json?t=" + Date.now(), { cache: "no-store" }).then(function (r) { return r.ok ? r.json() : null; }).catch(function () { return null; });
    Promise.all([feed, comm]).then(function (res) {
      var base = res[0] && res[0].shows ? res[0].shows : null;
      if (!base) return;
      var out = base.slice();
      var seen = {};
      out.forEach(function (s) { seen[s.venue + "|" + s.date + "|" + s.start] = 1; });
      ((res[1] && res[1].items) || []).forEach(function (c) {
        if (!c || !c.id || !c.act || !c.date) return;
        var key = (c.venue || "") + "|" + c.date + "|" + (c.start || "");
        if (seen[key]) return;
        seen[key] = 1;
        out.push({ id: String(c.id), date: c.date, start: c.start || "", act: c.act, venue: c.venue || "", town: c.town });
      });
      shows = out;
      render();
    });
  }

  // Until the feed arrives, hide server-rendered rows whose date has passed (a cached page must never show a stale show).
  function pruneStatic() {
    var today = centralToday(), left = 0;
    [].slice.call(list.querySelectorAll("[data-lm-box-item]")).forEach(function (li) {
      var old = (li.getAttribute("data-lm-date") || "") < today;
      li.hidden = old; if (!old) left++;
    });
    if (!left && !shows) box.hidden = true;
  }
  pruneStatic();
  load();
  var last = centralToday();
  setInterval(function () { var t = centralToday(); if (t !== last) { last = t; load(); } else if (shows) render(); else pruneStatic(); }, 30000);
})();
