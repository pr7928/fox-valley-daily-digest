/* Nearby Towns: drop an event once its end date has passed (America/Chicago),
   the way the This Weekend box hides past days between builds. Instant, no animation. */
(function () {
  var events = Array.prototype.slice.call(document.querySelectorAll("[data-np-event]"));
  var btns = Array.prototype.slice.call(document.querySelectorAll("[data-np-town-btn]"));
  var upcoming = document.querySelector("[data-np-upcoming]");
  var empty = document.querySelector("[data-np-empty]");
  var marquee = document.querySelector("[data-np-marquee]");
  var counts = Array.prototype.slice.call(document.querySelectorAll("[data-np-count]"));
  function todayCentral() {
    try {
      return new Intl.DateTimeFormat("en-CA", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).format(new Date());
    } catch (e) { return new Date().toISOString().slice(0, 10); }
  }
  var today = todayCentral();
  var current = "all";
  /* Ongoing multi-day tiles (Paul, pt1226u / pt1245u): started before today (Central) and ending
     today or later -> today's weekday / day / month plus a small "through <end>" line.
     Single-day and future events -> their start date. Same rule as js/date-sort.js updateTile. */
  var DOW = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
  var MON = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
  function parts(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || "");
    if (!m) { return null; }
    var y = +m[1], mo = +m[2], d = +m[3];
    var dt = new Date(Date.UTC(y, mo - 1, d));
    if (dt.getUTCMonth() !== mo - 1 || dt.getUTCDate() !== d) { return null; }
    return { iso: m[0], dow: DOW[dt.getUTCDay()], day: String(d), mon: MON[mo - 1] };
  }
  function updateTile(el) {
    var badge = el.querySelector(".np-badge");
    if (!badge) { return; }
    var start = parts(el.getAttribute("data-start"));
    var end = parts(el.getAttribute("data-end")) || start;
    if (!start) { return; }
    var now = parts(today);
    if (!now) { return; }
    var ongoing = start.iso < today && today <= end.iso && end.iso > start.iso;
    var html;
    if (ongoing) {
      html = '<span class="np-badge__dow">' + now.dow + '</span>' +
        '<span class="np-badge__big">' + now.day + '</span>' +
        '<span class="np-badge__mon">' + now.mon + '</span>' +
        '<span class="tile__through np-badge__through">through ' + end.mon + ' ' + end.day + '</span>';
    } else {
      html = '<span class="np-badge__top">' + start.mon + '</span>' +
        '<span class="np-badge__big">' + start.day + '</span>';
    }
    if (badge.innerHTML !== html) { badge.innerHTML = html; }
    if (ongoing) { badge.classList.add("np-badge--ongoing"); }
    else { badge.classList.remove("np-badge--ongoing"); }
  }
  function expired(el) {
    var end = el.getAttribute("data-end") || "";
    return !end || end < today;
  }
  function apply() {
    var shownUpcoming = 0, shownMarquee = 0, byTown = {};
    events.forEach(function (el) {
      var live = !expired(el);
      var match = live && (current === "all" || el.getAttribute("data-town") === current);
      if (!live && el.parentNode) {
        el.parentNode.removeChild(el);  // ended: take it out of the page, not just hidden
        return;
      }
      el.hidden = !match;
      updateTile(el);
      if (live) {
        var t = el.getAttribute("data-town") || "";
        byTown[t] = (byTown[t] || 0) + 1;
      }
      if (match) {
        if (marquee && marquee.contains(el)) shownMarquee++;
        else shownUpcoming++;
      }
    });
    var shown = shownUpcoming + shownMarquee;
    if (upcoming) upcoming.hidden = shownUpcoming === 0;
    if (marquee) marquee.hidden = shownMarquee === 0;
    btns.forEach(function (b) {
      b.setAttribute("aria-pressed", b.getAttribute("data-np-town-btn") === current ? "true" : "false");
    });
    if (empty) {
      empty.hidden = shown > 0;
      if (current === "all") {
        empty.textContent = "No upcoming events right now. This page checks the official calendars every week.";
      } else {
        var name = "";
        btns.forEach(function (b) { if (b.getAttribute("data-np-town-btn") === current) name = b.textContent; });
        empty.textContent = "No upcoming events for " + name + " right now. This page checks the official calendars every week.";
      }
    }
    counts.forEach(function (p) {
      var n = byTown[p.getAttribute("data-np-count")] || 0;
      var a = p.querySelector("a") || p;
      a.textContent = n
        ? (n + " upcoming event" + (n === 1 ? "" : "s") + " on this page")
        : "No verified upcoming events right now; this page checks again every week";
    });
  }
  btns.forEach(function (b) {
    b.addEventListener("click", function () { current = b.getAttribute("data-np-town-btn"); apply(); });
  });
  Array.prototype.slice.call(document.querySelectorAll("[data-np-show]")).forEach(function (a) {
    a.addEventListener("click", function () { current = a.getAttribute("data-np-show"); apply(); });
  });
  apply();
  setInterval(function () {
    var next = todayCentral();
    if (next !== today) { today = next; apply(); }
  }, 60000);
})();
