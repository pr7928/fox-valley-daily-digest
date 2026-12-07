/* Holiday Celebrations (/holiday-celebrations/): town filter, Next 30 Days, instant holiday jumps. Paul pt957u. */
(function () {
  "use strict";
  var root = document.querySelector("[data-hc-page]");
  if (!root) return;
  var town = "all", next30 = false;
  function todayCentral() {
    try {
      var p = new Intl.DateTimeFormat("en-CA", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).format(new Date());
      return p.slice(0, 10);
    } catch (e) { return new Date().toISOString().slice(0, 10); }
  }
  function plusDays(iso, n) {
    var d = new Date(iso + "T12:00:00Z"); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10);
  }
  var cards = Array.prototype.slice.call(root.querySelectorAll("[data-hc-card]"));
  var sections = Array.prototype.slice.call(root.querySelectorAll("[data-hc-section]"));
  var status = root.querySelector("[data-hc-status]");
  var empty = root.querySelector("[data-hc-empty]");
  function apply() {
    var today = todayCentral(), until = plusDays(today, 30), shown = 0;
    cards.forEach(function (c) {
      var ok = town === "all" || c.getAttribute("data-town") === town;
      if (ok && next30) {
        var s = c.getAttribute("data-start"), e = c.getAttribute("data-end") || s;
        ok = !!s && s <= until && e >= today;
      }
      c.hidden = !ok;
      if (ok) shown++;
    });
    sections.forEach(function (sec) {
      var any = sec.querySelector("[data-hc-card]:not([hidden])");
      sec.hidden = !any;
      var btn = root.querySelector('[data-hc-jump="' + sec.getAttribute("data-hc-section") + '"]');
      if (btn) { btn.classList.toggle("is-empty", !any); btn.setAttribute("aria-disabled", any ? "false" : "true"); }
    });
    if (status) status.textContent = "Showing " + shown + " celebration" + (shown === 1 ? "" : "s") + (next30 ? " in the next 30 days" : "") + ".";
    if (empty) empty.hidden = shown > 0;
  }
  root.addEventListener("click", function (ev) {
    var t = ev.target.closest("[data-hc-town],[data-hc-next30],[data-hc-reset],[data-hc-jump]");
    if (!t) return;
    if (t.hasAttribute("data-hc-jump")) {
      var sec = document.getElementById("hc-sec-" + t.getAttribute("data-hc-jump"));
      if (!sec) return;
      ev.preventDefault();
      if (sec.hidden) { town = "all"; next30 = false; syncButtons(); apply(); }
      sec.scrollIntoView({ behavior: "auto", block: "start" });
      var h = sec.querySelector("h2");
      if (h) h.focus({ preventScroll: true });
      if (history.replaceState) history.replaceState(null, "", "#" + sec.id);
      return;
    }
    if (t.hasAttribute("data-hc-town")) town = t.getAttribute("data-hc-town");
    if (t.hasAttribute("data-hc-next30")) next30 = !next30;
    if (t.hasAttribute("data-hc-reset")) { town = "all"; next30 = false; }
    syncButtons(); apply();
  });
  function syncButtons() {
    root.querySelectorAll("[data-hc-town]").forEach(function (b) { b.setAttribute("aria-pressed", b.getAttribute("data-hc-town") === town ? "true" : "false"); });
    var n = root.querySelector("[data-hc-next30]");
    if (n) n.setAttribute("aria-pressed", next30 ? "true" : "false");
  }
  // Local-only test flag: ?hc-test-alert=1 shows a sample alert banner. Disabled on the live domain.
  var live = /(^|\.)foxvalleydailydigest\.com$|hostingersite\.com$/.test(location.hostname);
  if (!live && /[?&]hc-test-alert=1\b/.test(location.search)) {
    var box = root.querySelector("[data-hc-alerts]"), first = cards[0];
    if (box) {
      box.hidden = false; box.className = "hc-alerts hc-alerts--organizer"; box.setAttribute("role", "alert");
      box.innerHTML = '<p class="hc-alerts__title">\u26a0 Celebration alerts for the next 7 days</p><ul class="hc-alerts__list"><li><strong>TEST:</strong> sample alert (local test only).</li></ul>';
    }
    if (first) first.classList.add("hc-card--alert");
  }
  apply();
})();
