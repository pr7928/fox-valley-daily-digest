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
