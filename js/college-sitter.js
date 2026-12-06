/* Fox Valley Daily Digest: Home From College: Sitters Available (section of #need-a-babysitter on /community/). Paul, Dec. 6, 2026 (t813u).
   College students (18+) list THEMSELVES with services and availability windows. The daily build bakes the cards; this refreshes
   them from /data/college-sitters.json (public fields only), hides windows that have ended, drops listings with no window left,
   sorts soonest-available first (all by the America/Chicago date), and runs the form, the "Add another break" rows, the town
   filter and the private relay. The card Report button is handled by neighbors.js. Text only, all escaped. */
(function () {
  "use strict";
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var SERVICES = { babysitting: "Babysitting", nanny: "Nanny", "pet-sitting": "Pet Sitting", "dog-walking": "Dog Walking" };
  var LABELS = { winter: "Winter", spring: "Spring", summer: "Summer", other: "Other" };
  var MON3 = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
  var MAX_WINDOWS = 6;
  var items = [], town = "all";

  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  /* Today's date in Chicago, as YYYY-MM-DD (en-CA formats that way). */
  function today() {
    try { return new Date().toLocaleDateString("en-CA", { timeZone: "America/Chicago" }); }
    catch (e) { var d = new Date(); return d.getFullYear() + "-" + ("0" + (d.getMonth() + 1)).slice(-2) + "-" + ("0" + d.getDate()).slice(-2); }
  }
  function parts(iso) { var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || ""); return m ? { y: +m[1], m: +m[2], d: +m[3] } : null; }
  /* keep in step with pretty_range() in college_sitter.py */
  function range(w, t) {
    var s = parts(w.start), e = parts(w.end), ty = parts(t).y;
    if (!s || !e) return "";
    var cross = s.y !== e.y;
    return MON3[s.m - 1] + " " + s.d + (cross ? ", " + s.y : "") + " \u2013 " + MON3[e.m - 1] + " " + e.d + (cross || e.y !== ty ? ", " + e.y : "");
  }
  function active(it, t) {
    return (it.windows || []).filter(function (w) { return String(w.end || "") >= t; })
      .sort(function (a, b) { return String(a.start).localeCompare(String(b.start)) || String(a.end).localeCompare(String(b.end)); });
  }
  function nextDate(it, t) { var a = active(it, t); return a.length ? (String(a[0].start) > t ? String(a[0].start) : t) : "9999-12-31"; }

  /* ---------- cards (keep in step with card_html() in college_sitter.py) ---------- */
  function card(it, t) {
    var wins = active(it, t);
    if (!wins.length) return "";
    var id = esc(it.id), first = esc(it.first || "Student");
    var now = wins.some(function (w) { return String(w.start) <= t && t <= String(w.end); });
    var city = CITIES[it.city] || "";
    var chips = city ? '<span class="nb-chip nb-chip--city">' + esc(city) + "</span>" : "";
    (it.services || []).forEach(function (s) { if (SERVICES[s]) chips += '<span class="nb-chip cs-chip--svc">' + esc(SERVICES[s]) + "</span>"; });
    if (it.college) chips += '<span class="nb-chip cs-chip--college">' + esc(it.college) + "</span>";
    var li = wins.map(function (w) {
      var cur = String(w.start) <= t && t <= String(w.end), lab = LABELS[w.label || ""] || "";
      return '<li class="cs-win-item' + (cur ? " cs-win-item--now" : "") + '"><span class="cs-win-dates">' + esc(range(w, t)) + "</span>" +
        (lab ? '<span class="cs-win-label">' + esc(lab) + "</span>" : "") + (cur ? '<span class="cs-win-now">Available Now</span>' : "") + "</li>";
    }).join("");
    return '<article class="nb-card cs-card" id="cs-' + id + '" data-id="' + id + '" data-city="' + esc(it.city || "") + '" data-next="' + esc(nextDate(it, t)) + '">' +
      '<div class="nb-card__body"><p class="nb-card__chips">' + chips + "</p>" +
      '<h3 class="nb-card__title">' + first + (now ? " · Available Now" : "") + "</h3>" +
      '<div class="cs-wins-show"><p class="cs-wins-title">When ' + first + ' Can Be Hired</p><ul class="cs-win-list">' + li + "</ul></div>" +
      (it.blurb ? '<p class="nb-card__msg">' + esc(it.blurb) + "</p>" : "") +
      '<p class="nb-card__from">Listed by the student (18 or older). Please check references and meet first.</p>' +
      '<div class="nb-card__actions"><button class="nb-btn" type="button" data-cs-relay="' + id + '" aria-expanded="false">Contact ' + first + "</button>" +
      '<form class="nb-report cs-report" method="post" action="/api/college-sitter.php"><input type="hidden" name="report_id" value="' + id + '">' +
      '<button class="nb-report__btn" type="submit">Report</button></form></div></div></article>';
  }

  /* Hide cards whose windows all ended; drop ended windows on baked cards between builds. */
  function applyTown() {
    var shown = 0, total = 0, t = today();
    $$(".cs-card").forEach(function (c) {
      var nx = c.getAttribute("data-next") || "";
      var ended = $$(".cs-win-item", c).length === 0;
      total++;
      var on = !ended && (town === "all" || c.getAttribute("data-city") === town);
      c.hidden = !on;
      if (on) shown++;
    });
    $$("[data-cs-town]").forEach(function (b) { b.setAttribute("aria-pressed", b.getAttribute("data-cs-town") === town ? "true" : "false"); });
    var empty = $("[data-cs-empty]"), count = $("[data-cs-count]");
    if (empty) {
      empty.hidden = shown > 0;
      if (!shown && total) empty.textContent = "No students in " + (CITIES[town] || "this town") + " have listed their availability yet. Try All Towns.";
      else if (!shown) empty.textContent = "No college students have listed their availability yet. If you’re home on break, add yours below; every listing is reviewed before it appears.";
    }
    if (count) count.textContent = shown ? String(shown) : "";
  }

  function render() {
    var list = $("[data-cs-list]");
    if (!list) return;
    var t = today();
    var rows = items.filter(function (it) { return active(it, t).length; }).sort(function (a, b) {
      return nextDate(a, t).localeCompare(nextDate(b, t)) || String(active(a, t)[0].start).localeCompare(String(active(b, t)[0].start)) || (+a.id) - (+b.id);
    });
    var html = "", ev = 6, top = '<p class="to-top"><a href="#top">Back to Top <span aria-hidden="true">↑</span></a></p>';
    rows.forEach(function (it, i) {
      html += card(it, t);
      if ((i + 1) % ev === 0 && i + 1 < rows.length) html += top;
    });
    list.innerHTML = html;
    applyTown();
  }

  function load() {
    if (!window.fetch) return;
    fetch("/data/college-sitters.json?t=" + Date.now(), { cache: "no-store" })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function (d) { if (d && Array.isArray(d.items)) { items = d.items; render(); } })
      .catch(function () {});
  }

  /* ---------- helpers ---------- */
  function post(form) {
    return fetch(form.getAttribute("action") || "/api/college-sitter.php", {
      method: "POST", body: new FormData(form), credentials: "same-origin",
      headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, message: "Something went wrong. Please try again." }; });
    });
  }
  function showError(form, msg) {
    var e = $(".nb-form__error:not(.bs-group-error):not(.cs-win-error)", form);
    if (e) { e.textContent = msg; e.hidden = false; e.scrollIntoView && e.scrollIntoView({ block: "center" }); }
  }

  /* ---------- availability windows ---------- */
  function windowsCheck(form) {
    var box = $(".cs-win-error", form), t = today(), msg = "", rows = $$("[data-cs-win]", form), any = 0;
    rows.forEach(function (r) {
      var s = $("[data-cs-start]", r), e = $("[data-cs-end]", r);
      s.setCustomValidity(""); e.setCustomValidity("");
      var sv = s.value, ev = e.value;
      if (!sv && !ev) { return; }
      any++;
      var m = "";
      if (!sv || !ev) m = "Please give both a first day and a last day for each break.";
      else if (ev < sv) m = "A break can’t end before it starts.";
      else if (ev < t) m = "That break has already ended. Please choose dates that are still ahead.";
      if (m) { (!sv ? s : (!ev ? e : e)).setCustomValidity(m); if (!msg) msg = m; }
    });
    if (!any && !msg) { msg = "Please add at least one break when you are available."; var f = $("[data-cs-start]", form); if (f) f.setCustomValidity(msg); }
    if (box) { box.textContent = msg; box.hidden = !msg; }
    return !msg;
  }
  function addRow(form) {
    var wrap = $("[data-cs-wins]", form), tpl = $("#cs-win-tpl");
    if (!wrap || !tpl || $$("[data-cs-win]", wrap).length >= MAX_WINDOWS) return;
    var tmp = document.createElement("div");
    tmp.innerHTML = tpl.innerHTML;
    var row = tmp.firstElementChild;
    wrap.appendChild(row);
    minDates(row);
    var s = $("[data-cs-start]", row); if (s) s.focus();
    syncAdd(form);
  }
  function syncAdd(form) {
    var n = $$("[data-cs-win]", form).length, b = $("[data-cs-add]", form);
    if (b) { b.disabled = n >= MAX_WINDOWS; b.textContent = n >= MAX_WINDOWS ? "Up to " + MAX_WINDOWS + " breaks" : "Add another break"; }
  }
  function minDates(root) { var t = today(); $$("input[type=date]", root).forEach(function (i) { i.min = t; }); }

  function validate(form) {
    var ok = true;
    var g = $("[data-cs-group]", form);
    if (g) {
      var boxes = $$("input[type=checkbox]", g), any = boxes.some(function (b) { return b.checked; }), err = $(".bs-group-error", g);
      if (err) err.hidden = any;
      if (boxes[0]) boxes[0].setCustomValidity(any ? "" : "Please choose at least one service.");
      if (!any) ok = false;
    }
    if (!windowsCheck(form)) ok = false;
    if (form.checkValidity && !form.checkValidity()) {
      var bad = $(":invalid", form);
      if (bad && bad.type === "checkbox") {
        var er = document.getElementById(bad.getAttribute("aria-describedby") || "");
        if (er) er.hidden = false;
      }
      form.reportValidity && form.reportValidity();
      return false;
    }
    return ok;
  }

  /* ---------- the student's listing form ---------- */
  function thanks(d) {
    var t = $(".cs-thanks");
    if (!t) return;
    $("[data-cs-thanks-label]", t).textContent = d.state === "held" ? "Sent for Review" : "Received";
    $("[data-cs-thanks-msg]", t).textContent = d.message || "";
    var row = $("[data-cs-thanks-link]", t), a = $("[data-cs-private]", t);
    if (d.manage_url) { a.href = d.manage_url; a.textContent = d.manage_url; row.hidden = false; } else { row.hidden = true; }
    t.hidden = false;
    t.scrollIntoView({ block: "center" });
    t.focus();
  }
  function resetRows(form) {
    $$("[data-cs-win]", form).forEach(function (r, i) { if (i > 0) r.remove(); });
    syncAdd(form);
  }
  function initForm() {
    $$("[data-cs-form]").forEach(function (form) {
      var started = $('input[name="started"]', form);
      if (started) started.value = String(Date.now());
      minDates(form);
      syncAdd(form);
      form.addEventListener("click", function (e) {
        var add = e.target.closest && e.target.closest("[data-cs-add]");
        if (add) { e.preventDefault(); addRow(form); return; }
        var rm = e.target.closest && e.target.closest("[data-cs-remove]");
        if (rm) { e.preventDefault(); var row = rm.closest("[data-cs-win]"); if (row) row.remove(); syncAdd(form); windowsCheck(form); }
      });
      form.addEventListener("input", function (e) { if (e.target.matches && e.target.matches("input[type=date]")) windowsCheck(form); });
      $$("[data-cs-group] input", form).forEach(function (b) { b.addEventListener("change", function () { validate(form); }); });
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
        var err = $(".nb-form__error:not(.bs-group-error):not(.cs-win-error)", form); if (err) err.hidden = true;
        if (btn) { btn.disabled = true; btn.textContent = "Sending…"; }
        post(form).then(function (d) {
          if (btn) { btn.disabled = false; btn.textContent = label; }
          if (!d || !d.ok) { showError(form, (d && d.message) || "Please check the form and try again."); return; }
          form.reset();
          resetRows(form);
          if (started) started.value = String(Date.now());
          var wrap = form.closest("details"); if (wrap) wrap.open = false;
          thanks(d);
        }).catch(function () {
          if (btn) { btn.disabled = false; btn.textContent = label; }
          showError(form, "Your listing could not be sent just now. Please try again shortly.");
        });
      });
    });
    var close = $("[data-cs-close]");
    if (close) close.addEventListener("click", function () { $(".cs-thanks").hidden = true; });
  }

  /* ---------- relay: Contact the student ---------- */
  var seq = 0;
  function openRelay(btn) {
    var id = btn.getAttribute("data-cs-relay"), c = btn.closest(".cs-card");
    var open = $(".cs-relay", c);
    if (open) { open.remove(); btn.setAttribute("aria-expanded", "false"); return; }
    var tpl = $("#cs-relay-tpl");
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
      if (form.checkValidity && !form.checkValidity()) { form.reportValidity && form.reportValidity(); return; }
      var sb = $("button[type=submit]", form); if (sb) sb.disabled = true;
      post(form).then(function (d) {
        if (sb) sb.disabled = false;
        if (!d || !d.ok) { showError(form, (d && d.message) || "Please check your message."); return; }
        form.innerHTML = '<p class="nb-relay__done" role="status">' + esc(d.message || "Thanks! Your message was sent to the student.") + "</p>";
      }).catch(function () { if (sb) sb.disabled = false; showError(form, "Your message could not be sent just now. Please try again shortly."); });
    });
  }

  function openFromHash() {
    var h = (location.hash || "").replace(/^#/, "");
    var el = null;
    if (h === "post-college-sitter") el = document.getElementById(h);
    else if (h === "home-from-college" || h === "cs-sitters" || /^cs-\d+$/.test(h)) el = document.getElementById(h === "cs-sitters" ? "home-from-college" : h);
    if (!el) return;
    if (el.tagName === "DETAILS") el.open = true;
    setTimeout(function () {
      var hdr = $(".site-header"), y = el.getBoundingClientRect().top + (window.pageYOffset || 0) - (hdr ? hdr.offsetHeight : 64) - 12;
      window.scrollTo(0, Math.max(0, y));
    }, 120);
  }

  function init() {
    if (!$("#home-from-college")) return;
    initForm();
    document.addEventListener("click", function (e) {
      var b = e.target.closest && e.target.closest("[data-cs-relay]");
      if (b) { e.preventDefault(); openRelay(b); return; }
      var t = e.target.closest && e.target.closest("[data-cs-town]");
      if (t) { town = t.getAttribute("data-cs-town"); applyTown(); }
    });
    applyTown();
    openFromHash();
    window.addEventListener("hashchange", openFromHash);
    load();
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
