/* Fox Valley Daily Digest: Obituaries. Town filter + name search, Upcoming Services pruning at the Central date change,
   and the Share an Obituary form (held for review). Jumps are instant (no smooth scroll). */
(function () {
  "use strict";
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  function centralToday() {
    try {
      var p = new Intl.DateTimeFormat("en-CA", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(new Date());
      var g = function (t) { return p.filter(function (x) { return x.type === t; })[0].value; };
      return g("year") + "-" + g("month") + "-" + g("day");
    } catch (e) { var d = new Date(); return d.toISOString().slice(0, 10); }
  }
  function addDays(iso, n) { var d = new Date(iso + "T12:00:00Z"); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); }

  function initFilters() {
    var root = $("[data-obit-page]"); if (!root) return;
    var cards = $$("[data-obit-card]", root), town = "all";
    var input = $("[data-obit-search]", root), clr = $("[data-obit-search-clear]", root);
    var status = $("[data-obit-status]", root), fe = $("[data-obit-filter-empty]", root), fmsg = $("[data-obit-filter-msg]", root);
    function run() {
      var q = (input && input.value || "").trim().toLowerCase(), n = 0;
      cards.forEach(function (c) {
        var ok = (town === "all" || c.getAttribute("data-town") === town) && (!q || c.getAttribute("data-name").indexOf(q) >= 0);
        c.hidden = !ok; if (ok) n++;
      });
      if (clr) clr.hidden = !q;
      if (status) status.textContent = "Showing " + n + " obituar" + (n === 1 ? "y" : "ies") + ", newest first.";
      if (fe) { fe.hidden = !(cards.length && n === 0); if (fmsg) fmsg.textContent = q ? "No obituaries match \u201c" + q + "\u201d." : "No obituaries for this town right now."; }
    }
    $$("[data-obit-town-btn]", root).forEach(function (b) {
      b.addEventListener("click", function () {
        town = b.getAttribute("data-obit-town-btn");
        $$("[data-obit-town-btn]", root).forEach(function (x) { x.setAttribute("aria-pressed", x === b ? "true" : "false"); });
        run();
      });
    });
    if (input) input.addEventListener("input", run);
    var f = $("[data-obit-search-form]", root);
    if (f) f.addEventListener("submit", function (e) { e.preventDefault(); run(); if (input.blur) input.blur(); });
    if (clr) clr.addEventListener("click", function () { input.value = ""; input.focus(); run(); });
    var reset = $("[data-obit-reset]", root);
    if (reset) reset.addEventListener("click", function () {
      town = "all"; if (input) input.value = "";
      $$("[data-obit-town-btn]", root).forEach(function (x) { x.setAttribute("aria-pressed", x.getAttribute("data-obit-town-btn") === "all" ? "true" : "false"); });
      run();
    });
  }

  function pruneUpcoming() {
    var box = $("[data-obit-upcoming]"); if (!box) return;
    var days = parseInt(box.getAttribute("data-days") || "7", 10), t = centralToday(), last = addDays(t, days), n = 0;
    $$("[data-obit-svc]", box).forEach(function (li) {
      var d = li.getAttribute("data-date"), ok = d >= t && d <= last;
      li.hidden = !ok; if (ok) n++;
    });
    var e = $("[data-obit-up-empty]", box); if (e) e.hidden = n > 0;
  }

  function initForm() {
    var form = $("[data-obit-form]"); if (!form) return;
    var started = $('input[name="started"]', form);
    if (started) started.value = String(Date.now());
    function dates() {
      var t = centralToday(), death = $("[data-obit-death]", form), birth = $("[data-obit-birth]", form), sd = $("[data-obit-sdate]", form);
      if (death) { death.max = t; death.min = addDays(t, -365); }
      if (birth) birth.max = t;
      if (sd) { sd.min = addDays(t, -365); sd.max = addDays(t, 120); }
    }
    dates();
    function setError(msg) {
      var e = $(".nb-form__error", form); if (!e) return;
      e.textContent = msg || ""; e.hidden = !msg;
      if (msg && e.scrollIntoView) e.scrollIntoView({ block: "center", behavior: "auto" });
    }
    form.addEventListener("submit", function (e) {
      if (!window.fetch || !window.FormData) return;
      e.preventDefault();
      if (!form.checkValidity()) { setError("Please fill in each required field and check both boxes."); if (form.reportValidity) form.reportValidity(); return; }
      setError("");
      var btn = $(".nb-submit", form); if (btn) btn.disabled = true;
      fetch(form.getAttribute("action"), { method: "POST", body: new FormData(form), credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
        .then(function (r) { return r.json().catch(function () { return {}; }); })
        .then(function (d) {
          if (btn) btn.disabled = false;
          if (!d || !d.ok) { setError((d && (d.message || d.error)) || "Your submission could not be saved. Please try again."); return; }
          var box = $("[data-obit-thanks]");
          $("[data-obit-thanks-msg]", box).textContent = d.message || "Thank you.";
          form.reset(); dates(); form.hidden = true; box.hidden = false; if (box.focus) box.focus();
          if (started) started.value = String(Date.now());
        })
        .catch(function () { if (btn) btn.disabled = false; setError("We could not reach the site. Please check your connection and try again."); });
    });
    var back = $("[data-obit-thanks] a");
    if (back) back.addEventListener("click", function () { form.hidden = false; $("[data-obit-thanks]").hidden = true; });
  }

  function boot() { initFilters(); pruneUpcoming(); initForm(); setInterval(pruneUpcoming, 60000); }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot); else boot();
})();
