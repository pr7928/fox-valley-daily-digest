/* Fox Valley Daily Digest: Volunteer tab on the Community Board (/community/#volunteer).
   Town and type filters, dated opportunities (soonest first; a dated card disappears after its last day at midnight
   Central, checked every 30 seconds), "Show More Dates", the Post a Volunteer Need form, and the posts organizations
   made themselves (/data/volunteer-community.json). Text only, all escaped. ES5 for older iOS Safari. No smooth scroll. */
(function () {
  "use strict";
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var TYPES = { food: "Food & Basic Needs", animals: "Animals", seniors: "Seniors", kids: "Kids & Schools", environment: "Environment & Parks", health: "Health", events: "Events" };
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  var DAYS = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
  var town = "all", type = "all", expanded = false, comm = [];
  var panel;

  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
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
  function pretty(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || "");
    if (!m) return "";
    var d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]));
    var y = +centralToday().slice(0, 4);
    return DAYS[d.getUTCDay()] + ", " + MONTHS[+m[2] - 1] + " " + (+m[3]) + (+m[1] !== y ? ", " + m[1] : "");
  }
  function safeUrl(u) { return /^https?:\/\/[^\s"'<>]+$/i.test(u || "") ? u : ""; }

  /* ---------- cards from organizations' own posts (keep in step with card_html() in volunteer.py) ---------- */
  function commCard(it) {
    var dated = it.kind === "date" && /^\d{4}-\d{2}-\d{2}$/.test(it.date || "");
    var chips = "";
    if (dated) chips += '<span class="nb-chip vl-chip--date">' + esc(pretty(it.date) + (it.time ? " \u00b7 " + it.time : "")) + "</span>";
    chips += '<span class="nb-chip vl-chip--posted">Posted by the Organization</span>';
    if (CITIES[it.town]) chips += '<span class="nb-chip nb-chip--city">' + esc(CITIES[it.town]) + "</span>";
    if (TYPES[it.type]) chips += '<span class="nb-chip vl-chip--type">' + esc(TYPES[it.type]) + "</span>";
    var url = safeUrl(it.url);
    var link = url ? '<a class="nb-btn nb-btn--call" href="' + esc(url) + '" target="_blank" rel="noopener noreferrer nofollow">Learn More / Sign Up<span class="vl-sr"> (opens in a new tab)</span></a>' : "";
    var el = document.createElement("div");
    el.innerHTML = '<article class="nb-card vl-card" id="vl-' + esc(it.id) + '" data-towns="' + esc(it.town || "") + '" data-type="' + esc(it.type || "events") + '"' +
      (dated ? ' data-start="' + esc(it.date) + '" data-end="' + esc(it.date) + '" data-clock="0000"' : "") + ' data-community="1"><div class="nb-card__body">' +
      '<p class="nb-card__chips">' + chips + '</p><h4 class="nb-card__title">' + esc(it.org) + '</h4><p class="nb-card__msg">' + esc(it.what) + "</p>" +
      '<div class="nb-card__actions">' + link + "</div></div></article>";
    return { el: el.firstChild, dated: dated };
  }
  function mergeCommunity() {
    $$("[data-community]", panel).forEach(function (c) { c.parentNode.removeChild(c); });
    var dl = $('[data-vl-list="dated"]', panel), ol = $('[data-vl-list="ongoing"]', panel);
    comm.forEach(function (it) {
      var c = commCard(it);
      if (c.dated) dl.appendChild(c.el); else ol.insertBefore(c.el, ol.firstChild);
    });
  }

  /* ---------- dated list: drop past, sort soonest first ---------- */
  function sortDated() {
    var list = $('[data-vl-list="dated"]', panel), today = centralToday();
    var cards = $$(".vl-card", list);
    cards.forEach(function (c) { c._k = [(c.getAttribute("data-start") || "") > today ? c.getAttribute("data-start") : today, c.getAttribute("data-clock") || "0000", c.id]; });
    cards.sort(function (a, b) { return a._k < b._k ? -1 : (a._k > b._k ? 1 : 0); });
    cards.forEach(function (c) { list.appendChild(c); });
  }
  function dropPast() {
    var today = centralToday();
    $$('[data-vl-list="dated"] .vl-card', panel).forEach(function (c) {
      var end = c.getAttribute("data-end") || c.getAttribute("data-start") || "";
      if (end && end < today) c.parentNode.removeChild(c);
    });
  }

  /* ---------- filters ---------- */
  function matches(c) {
    var towns = (c.getAttribute("data-towns") || "").split(" ");
    if (town !== "all" && towns.indexOf(town) < 0) return false;
    if (type !== "all" && c.getAttribute("data-type") !== type) return false;
    return true;
  }
  function apply() {
    dropPast();
    var limit = +($('[data-vl-list="dated"]', panel).getAttribute("data-vl-initial") || 8);
    var total = 0;
    ["dated", "ongoing"].forEach(function (k) {
      var shown = 0, matched = 0, hiddenByLimit = 0;
      $$('[data-vl-list="' + k + '"] .vl-card', panel).forEach(function (c) {
        var ok = matches(c);
        if (ok) matched++;
        var show = ok;
        if (ok && k === "dated" && !expanded && shown >= limit) { show = false; hiddenByLimit++; }
        if (show) shown++;
        c.hidden = !show;
      });
      total += matched;
      var empty = $('[data-vl-empty="' + k + '"]', panel);
      if (empty) empty.hidden = matched > 0;
      var cnt = $("[data-vl-count-" + k + "]", panel);
      if (cnt) cnt.textContent = String(matched);
      if (k === "dated") {
        var more = $("[data-vl-more]", panel);
        if (more) {
          more.hidden = hiddenByLimit < 1 && !(expanded && matched > limit);
          more.textContent = expanded ? "Show Fewer Dates" : "Show More Dates (" + hiddenByLimit + " More)";
        }
      }
    });
    var cnt2 = $("[data-vl-count]", panel);
    if (cnt2) cnt2.textContent = String(total);
    var st = $("[data-vl-status]", panel);
    if (st) {
      var tn = town === "all" ? "all three towns" : CITIES[town];
      var ty = type === "all" ? "" : " in " + TYPES[type];
      st.textContent = "Showing " + total + (total === 1 ? " opportunity" : " opportunities") + " for " + tn + ty + ".";
    }
  }
  function press(attr, val) {
    $$("[" + attr + "]", panel).forEach(function (b) { b.setAttribute("aria-pressed", b.getAttribute(attr) === val ? "true" : "false"); });
  }

  /* ---------- form ---------- */
  function setError(form, msg) {
    var e = $(".nb-form__error", form);
    if (!e) return;
    e.textContent = msg || ""; e.hidden = !msg;
    if (msg && e.scrollIntoView) e.scrollIntoView({ block: "center" });
  }
  function initForm() {
    var form = $("[data-vl-form]", panel);
    if (!form) return;
    var started = $('input[name="started"]', form);
    if (started) started.value = String(Date.now());
    var kind = $("[data-vl-kind]", form), dateRow = $("[data-vl-datefields]", form), dateIn = $('input[name="event_date"]', form);
    function syncKind() {
      var on = kind.value === "date";
      dateRow.hidden = !on;
      if (dateIn) { dateIn.required = on; }
    }
    if (dateIn) {
      var t = centralToday();
      dateIn.min = t;
      var far = new Date(); far.setDate(far.getDate() + 395);
      dateIn.max = far.getFullYear() + "-" + ("0" + (far.getMonth() + 1)).slice(-2) + "-" + ("0" + far.getDate()).slice(-2);
    }
    if (kind) { kind.addEventListener("change", syncKind); syncKind(); }
    form.addEventListener("submit", function (e) {
      if (!window.fetch || !window.FormData) return;
      if (!form.checkValidity()) { e.preventDefault(); setError(form, "Please fill in each required field."); if (form.reportValidity) form.reportValidity(); return; }
      e.preventDefault();
      setError(form, "");
      var btn = $(".nb-submit", form);
      if (btn) btn.disabled = true;
      fetch(form.getAttribute("action"), { method: "POST", body: new FormData(form), credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
        .then(function (r) { return r.json().catch(function () { return {}; }); })
        .then(function (d) {
          if (btn) btn.disabled = false;
          if (!d || !d.ok) { setError(form, (d && (d.message || d.error)) || "Your post could not be saved. Please try again."); return; }
          var box = $(".vl-thanks", panel);
          $("[data-vl-thanks-label]", box).textContent = d.state === "held" ? "Received" : "Thank You";
          $("[data-vl-thanks-msg]", box).textContent = d.message || "";
          form.reset(); syncKind();
          var wrap = form.parentNode; if (wrap && wrap.tagName === "DETAILS") wrap.open = false;
          box.hidden = false; if (box.focus) box.focus();
          if (started) started.value = String(Date.now());
        })
        .catch(function () { if (btn) btn.disabled = false; setError(form, "We could not reach the site. Please check your connection and try again."); });
    });
    var close = $("[data-vl-close]", panel);
    if (close) close.addEventListener("click", function () { $(".vl-thanks", panel).hidden = true; });
  }
  function openFormFromHash() {
    var h = (location.hash || "").replace(/^#/, "");
    if (h === "post-volunteer-need") {
      var d = document.getElementById(h);
      if (d && d.tagName === "DETAILS") { d.open = true; setTimeout(function () { d.scrollIntoView({ block: "start" }); }, 40); }
    }
  }

  function load() {
    if (!window.fetch) return;
    fetch("/data/volunteer-community.json?t=" + Date.now(), { cache: "no-store" })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d || !d.items) return;
        comm = d.items.filter(function (it) { return it && it.id && it.org; });
        mergeCommunity(); sortDated(); apply();
      })
      .catch(function () {});
  }

  function init() {
    panel = document.getElementById("volunteer");
    if (!panel) return;
    $$("[data-vl-town]", panel).forEach(function (b) {
      b.addEventListener("click", function () { town = b.getAttribute("data-vl-town"); press("data-vl-town", town); expanded = false; apply(); });
    });
    $$("[data-vl-type]", panel).forEach(function (b) {
      b.addEventListener("click", function () { type = b.getAttribute("data-vl-type"); press("data-vl-type", type); expanded = false; apply(); });
    });
    var more = $("[data-vl-more]", panel);
    if (more) more.addEventListener("click", function () { expanded = !expanded; apply(); });
    initForm();
    sortDated(); apply();
    openFormFromHash();
    window.addEventListener("hashchange", openFormFromHash);
    setInterval(function () { dropPast(); apply(); }, 30000);
    load();
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
