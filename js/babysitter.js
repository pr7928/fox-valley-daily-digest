/* Fox Valley Daily Digest: Need a Babysitter panel on /community/ (#need-a-babysitter). Paul, Dec. 4, 2026 (t635u).
   Parents list their own teen sitters (12-17); every listing is reviewed before it appears. Families contact the PARENT
   through a private relay. The daily build bakes the cards; this refreshes them from /data/babysitters.json (public fields
   only: first name + last initial, age, town, availability, experience, courses), runs the forms and the town filter.
   The card Report button is handled by neighbors.js. Text only, all escaped. */
(function () {
  "use strict";
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var AVAIL = { "weekday-after": "Weekday Afternoons", "weekday-eve": "Weekday Evenings", "fri-sat-nights": "Friday & Saturday Nights",
    "weekend-days": "Weekend Days", summer: "Summer Break", holidays: "School Holidays" };
  var CERTS = { "babysitting-course": "Babysitting Course", cpr: "CPR", "first-aid": "First Aid", "safe-sitter": "Safe Sitter" };
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  var items = [], town = "all";

  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function pretty(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || "");
    return m ? MONTHS[+m[2] - 1] + " " + (+m[3]) : "";
  }

  /* ---------- cards (keep in step with card_html() in babysitter.py) ---------- */
  function card(it) {
    var id = esc(it.id), age = parseInt(it.age, 10) || 0;
    var name = (it.first || "Sitter") + " " + String(it.initial || "").slice(0, 1).toUpperCase() + ".";
    var city = CITIES[it.city] || "";
    var chips = city ? '<span class="nb-chip nb-chip--city">' + esc(city) + "</span>" : "";
    (it.certs || []).forEach(function (c) { if (CERTS[c]) chips += '<span class="nb-chip bs-chip--cert">' + esc(CERTS[c]) + "</span>"; });
    var avail = (it.availability || []).filter(function (a) { return AVAIL[a]; }).map(function (a) { return AVAIL[a]; });
    var meta = [];
    if (avail.length) meta.push("Available: " + esc(avail.join(", ")));
    var posted = pretty(it.posted);
    if (posted) meta.push("Listed " + esc(posted));
    return '<article class="nb-card bs-card" id="bs-' + id + '" data-id="' + id + '" data-city="' + esc(it.city || "") + '">' +
      '<div class="nb-card__body"><p class="nb-card__chips">' + chips + "</p>" +
      '<h3 class="nb-card__title">' + esc(name) + (age ? ", " + age : "") + "</h3>" +
      (meta.length ? '<p class="nb-card__meta">' + meta.join(" · ") + "</p>" : "") +
      (it.experience ? '<p class="nb-card__msg">' + esc(it.experience) + "</p>" : "") +
      '<p class="nb-card__from">Listed by a parent or guardian. Courses are self-reported.</p>' +
      '<div class="nb-card__actions"><button class="nb-btn" type="button" data-bs-relay="' + id + '" aria-expanded="false">Contact the Parent</button>' +
      '<form class="nb-report bs-report" method="post" action="/api/babysitter.php"><input type="hidden" name="report_id" value="' + id + '">' +
      '<button class="nb-report__btn" type="submit">Report</button></form></div></div></article>';
  }

  function applyTown() {
    var shown = 0;
    $$(".bs-card").forEach(function (c) {
      var on = town === "all" || c.getAttribute("data-city") === town;
      c.hidden = !on;
      if (on) shown++;
    });
    $$("[data-bs-town]").forEach(function (b) { b.setAttribute("aria-pressed", b.getAttribute("data-bs-town") === town ? "true" : "false"); });
    var empty = $("[data-bs-empty]"), count = $("[data-bs-count]");
    if (empty) {
      var total = $$(".bs-card").length;
      empty.hidden = shown > 0;
      if (!shown && total) empty.textContent = "No sitters are listed in " + (CITIES[town] || "this town") + " yet. Try All Towns.";
      else if (!shown) empty.textContent = "No sitters are listed yet. Parents of teen babysitters can add one below; every listing is reviewed before it appears.";
    }
    if (count) count.textContent = shown ? String(shown) : "";
  }

  function render() {
    var list = $("[data-bs-list]");
    if (!list) return;
    var rows = items.slice().sort(function (a, b) { return String(b.posted || "").localeCompare(String(a.posted || "")); });
    list.innerHTML = rows.map(card).join("");
    applyTown();
  }

  function load() {
    if (!window.fetch) return;
    fetch("/data/babysitters.json?t=" + Date.now(), { cache: "no-store" })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function (d) { if (d && Array.isArray(d.items)) { items = d.items; render(); } })
      .catch(function () {});
  }

  /* ---------- helpers ---------- */
  function post(form) {
    return fetch(form.getAttribute("action") || "/api/babysitter.php", {
      method: "POST", body: new FormData(form), credentials: "same-origin",
      headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, message: "Something went wrong. Please try again." }; });
    });
  }
  function showError(form, msg) {
    var e = $(".nb-form__error:not(.bs-group-error)", form);
    if (e) { e.textContent = msg; e.hidden = false; e.scrollIntoView && e.scrollIntoView({ block: "center" }); }
  }
  function ageCheck(input) {
    if (!input) return;
    var v = input.value.trim(), n = parseInt(v, 10);
    var msg = "";
    if (v === "") msg = "";
    else if (!/^\d{1,2}$/.test(v)) msg = "Please enter the sitter’s age as a number.";
    else if (n < 12) msg = "Sitters must be at least 12 years old to be listed.";
    else if (n > 17) msg = "This board is for teen sitters ages 12 to 17.";
    input.setCustomValidity(msg);
  }
  function groupCheck(form) {
    var ok = true;
    $$("[data-bs-group]", form).forEach(function (fs) {
      var boxes = $$("input[type=checkbox]", fs), any = boxes.some(function (b) { return b.checked; });
      var err = $(".bs-group-error", fs);
      if (err) err.hidden = any;
      if (boxes[0]) boxes[0].setCustomValidity(any ? "" : "Please choose at least one time.");
      if (!any) ok = false;
    });
    return ok;
  }
  function validate(form) {
    ageCheck($("[data-bs-age]", form));
    groupCheck(form);
    if (form.checkValidity && !form.checkValidity()) {
      var bad = $(":invalid", form);
      if (bad && bad.type === "checkbox") {
        var err = document.getElementById(bad.getAttribute("aria-describedby") || "");
        if (err) err.hidden = false;
      }
      form.reportValidity && form.reportValidity();
      return false;
    }
    return true;
  }

  /* ---------- the parent's listing form ---------- */
  function thanks(d) {
    var t = $(".bs-thanks");
    if (!t) return;
    $("[data-bs-thanks-label]", t).textContent = d.state === "held" ? "Sent for Review" : "Received";
    $("[data-bs-thanks-msg]", t).textContent = d.message || "";
    var row = $("[data-bs-thanks-link]", t), a = $("[data-bs-private]", t);
    if (d.manage_url) { a.href = d.manage_url; a.textContent = d.manage_url; row.hidden = false; } else { row.hidden = true; }
    t.hidden = false;
    t.scrollIntoView({ block: "center" });
    t.focus();
  }
  function initListingForm() {
    $$("[data-bs-form]").forEach(function (form) {
      var started = $('input[name="started"]', form);
      if (started) started.value = String(Date.now());
      var age = $("[data-bs-age]", form);
      if (age) age.addEventListener("input", function () { ageCheck(age); });
      $$("[data-bs-group] input", form).forEach(function (b) { b.addEventListener("change", function () { groupCheck(form); }); });
      $$("input[type=checkbox][required]", form).forEach(function (b) {
        b.addEventListener("change", function () {
          var err = document.getElementById(b.getAttribute("aria-describedby") || "");
          if (err) err.hidden = b.checked;
        });
      });
      form.addEventListener("submit", function (e) {
        e.preventDefault();
        if (!validate(form)) return;
        if (!window.fetch || !window.FormData) { form.submit(); return; }
        var btn = $(".nb-submit", form), label = btn ? btn.textContent : "";
        var err = $(".nb-form__error:not(.bs-group-error)", form); if (err) err.hidden = true;
        if (btn) { btn.disabled = true; btn.textContent = "Sending…"; }
        post(form).then(function (d) {
          if (btn) { btn.disabled = false; btn.textContent = label; }
          if (!d || !d.ok) { showError(form, (d && d.message) || "Please check the form and try again."); return; }
          form.reset();
          if (started) started.value = String(Date.now());
          var wrap = form.closest("details"); if (wrap) wrap.open = false;
          thanks(d);
        }).catch(function () {
          if (btn) { btn.disabled = false; btn.textContent = label; }
          showError(form, "Your listing could not be sent just now. Please try again shortly.");
        });
      });
    });
    var close = $("[data-bs-close]");
    if (close) close.addEventListener("click", function () { $(".bs-thanks").hidden = true; });
  }

  /* ---------- relay: Contact the Parent ---------- */
  var seq = 0;
  function openRelay(btn) {
    var id = btn.getAttribute("data-bs-relay"), c = btn.closest(".bs-card");
    var open = $(".bs-relay", c);
    if (open) { open.remove(); btn.setAttribute("aria-expanded", "false"); return; }
    var tpl = $("#bs-relay-tpl");
    if (!tpl) return;
    var wrap = document.createElement("div");
    wrap.innerHTML = tpl.innerHTML.replace(/__ID__/g, id + "-" + (++seq));
    var form = wrap.firstElementChild;
    $("[name=relay_id]", form).value = id;
    $(".nb-card__body", c).appendChild(form);
    btn.setAttribute("aria-expanded", "true");
    var first = $("input[name=name]", form); if (first) first.focus();
    form.addEventListener("submit", function (ev) {
      ev.preventDefault();
      if (!validate(form)) return;
      var sb = $("button[type=submit]", form); if (sb) sb.disabled = true;
      post(form).then(function (d) {
        if (sb) sb.disabled = false;
        if (!d || !d.ok) { showError(form, (d && d.message) || "Please check your message."); return; }
        form.innerHTML = '<p class="nb-relay__done" role="status">' + esc(d.message || "Thanks! Your message was sent to the parent.") + "</p>";
      }).catch(function () { if (sb) sb.disabled = false; showError(form, "Your message could not be sent just now. Please try again shortly."); });
    });
  }

  /* ---------- Report a Concern ---------- */
  function initConcern() {
    var form = $("[data-bs-concern]");
    if (!form) return;
    form.addEventListener("submit", function (e) {
      e.preventDefault();
      if (!validate(form)) return;
      var btn = $(".nb-submit", form); if (btn) btn.disabled = true;
      post(form).then(function (d) {
        if (btn) btn.disabled = false;
        if (!d || !d.ok) { showError(form, (d && d.message) || "Please check the form and try again."); return; }
        form.reset();
        var done = $(".bs-concern-done", form);
        if (done) { done.textContent = d.message || "Thank you."; done.hidden = false; }
      }).catch(function () { if (btn) btn.disabled = false; showError(form, "That could not be sent just now. Please try again shortly."); });
    });
  }

  function init() {
    if (!$("#need-a-babysitter")) return;
    initListingForm();
    initConcern();
    document.addEventListener("click", function (e) {
      var b = e.target.closest && e.target.closest("[data-bs-relay]");
      if (b) { e.preventDefault(); openRelay(b); return; }
      var t = e.target.closest && e.target.closest("[data-bs-town]");
      if (t) { town = t.getAttribute("data-bs-town"); applyTown(); }
    });
    applyTown();
    openFromHash();
    window.addEventListener("hashchange", openFromHash);
    load();
  }
  function openFromHash() {
    var h = (location.hash || "").replace(/^#/, "");
    var d = (h === "bs-report-concern" || h === "bs-working-minors" || h === "post-babysitter") ? document.getElementById(h) : null;
    if (d && d.tagName === "DETAILS") { d.open = true; setTimeout(function () { d.scrollIntoView({ block: "start" }); }, 60); }
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
