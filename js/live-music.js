/* Fox Valley Daily Digest: Live Music (/live-music/).
   Town, venue, date (Today / This Weekend / Next 7 Days / All) and keyword filters, all instant (no smooth scrolling).
   Soonest first, never intermixed. A show disappears the moment the Central date passes its day (checked every 30 seconds),
   so a cached static page never lists a stale show. Tonight and This Weekend are rebuilt from the list each time the filters
   or the date change. Readers' approved shows are merged in from /data/live-music-community.json. The "Submit a Show" form
   posts to /api/livemusic.php. Text only, all escaped. ES5 for older iOS Safari. */
(function () {
  "use strict";
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var DAYS = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
  var LONG = ["Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  var town = "all", venue = "all", range = "all", query = "", searchTimer = null;
  var root, list, venues = {};

  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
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
  function dt(iso) { var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || ""); return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])) : null; }
  function iso(d) { return d.getUTCFullYear() + "-" + ("0" + (d.getUTCMonth() + 1)).slice(-2) + "-" + ("0" + d.getUTCDate()).slice(-2); }
  function addDays(s, n) { var d = dt(s); if (!d) return ""; d.setUTCDate(d.getUTCDate() + n); return iso(d); }
  function dow(s) { var d = dt(s); return d ? d.getUTCDay() : 0; }  // Sun=0
  function longDay(s) { var d = dt(s); return d ? LONG[d.getUTCDay()] + ", " + MONTHS[d.getUTCMonth()] + " " + d.getUTCDate() : ""; }
  function shortDay(s) { var d = dt(s); return d ? DAYS[d.getUTCDay()] + ", " + MONTHS[d.getUTCMonth()] + " " + d.getUTCDate() : ""; }
  function clock(t) { var m = /^(\d{1,2}):(\d{2})/.exec(t || ""); if (!m) return ""; var h = +m[1]; return ((h % 12) || 12) + ":" + m[2] + " " + (h < 12 ? "AM" : "PM"); }

  /* Weekend days still to come after today, plus the section title. Mon-Thu: this Fri-Sun. Fri/Sat: the rest of the
     weekend. Sun: nothing is left, so next weekend. */
  function weekendAfter(today) {
    var d = dow(today), days = [], title = "This Weekend", i;
    if (d >= 1 && d <= 4) { for (i = 0; i < 3; i++) days.push(addDays(today, (5 - d) + i)); }
    else if (d === 5) { days = [addDays(today, 1), addDays(today, 2)]; }
    else if (d === 6) { days = [addDays(today, 1)]; }
    else { for (i = 0; i < 3; i++) days.push(addDays(today, 5 + i)); title = "Next Weekend"; }
    return { days: days, title: title };
  }
  function rangeLabel(days) {
    if (!days.length) return "";
    var a = shortDay(days[0]), b = shortDay(days[days.length - 1]);
    return days.length === 1 ? a : a + " \u2013 " + b;
  }
  /* "This Weekend" date filter: Fri-Sun of the current weekend (today onward if today is in it), else the coming one. */
  function weekendFilterDays(today) {
    var d = dow(today), out = [], i;
    if (d === 5 || d === 6 || d === 0) { var n = d === 0 ? 0 : (d === 6 ? 1 : 2); for (i = 0; i <= n; i++) out.push(addDays(today, i)); }
    else { for (i = 0; i < 3; i++) out.push(addDays(today, (5 - d) + i)); }
    return out;
  }

  /* ---------- search ---------- */
  function norm(s) { return String(s || "").toLowerCase().replace(/[\u2018\u2019]/g, "'"); }
  function stem(w) { return w.length > 3 ? w.replace(/(ies|es|s)$/, function (m) { return m === "ies" ? "y" : ""; }) : w; }
  function terms(q) {
    var out = [], re = /"([^"]+)"|(\S+)/g, m;
    q = norm(q);
    while ((m = re.exec(q))) { if (m[1]) out.push({ phrase: m[1] }); else out.push({ word: stem(m[2].replace(/[^a-z0-9'$&-]/g, "")) }); }
    return out.filter(function (t) { return t.phrase || t.word; });
  }
  function matches(text, ts) {
    var hay = text.replace(/\s+/g, " "), stemmed = hay.split(" ").map(stem).join(" ");
    for (var i = 0; i < ts.length; i++) {
      if (ts[i].phrase) { if (hay.indexOf(ts[i].phrase) < 0) return false; }
      else if (stemmed.indexOf(ts[i].word) < 0 && hay.indexOf(ts[i].word) < 0) return false;
    }
    return true;
  }

  /* ---------- the list ---------- */
  function items() { return $$("[data-lm-show]", list); }
  function sortItems() {
    var rows = items();
    rows.sort(function (a, b) {
      var ka = a.getAttribute("data-lm-date") + " " + a.getAttribute("data-lm-start"), kb = b.getAttribute("data-lm-date") + " " + b.getAttribute("data-lm-start");
      return ka < kb ? -1 : ka > kb ? 1 : 0;
    });
    rows.forEach(function (r) { list.appendChild(r); });
  }
  function dropPast() {
    var today = centralToday();
    items().forEach(function (el) { if ((el.getAttribute("data-lm-date") || "") < today) el.parentNode.removeChild(el); });
  }
  function baseMatch(el, ts) {
    if (town !== "all" && el.getAttribute("data-lm-town") !== town) return false;
    if (venue !== "all" && el.getAttribute("data-lm-venue") !== venue) return false;
    if (ts.length && !matches(el.getAttribute("data-lm-text") || "", ts)) return false;
    return true;
  }
  function inRange(date, today) {
    if (range === "today") return date === today;
    if (range === "next7") return date >= today && date <= addDays(today, 6);
    if (range === "weekend") return weekendFilterDays(today).indexOf(date) >= 0;
    return date >= today;
  }
  function clone(el) {
    var c = el.cloneNode(true);
    c.removeAttribute("id"); c.hidden = false; c.className = "lm-show lm-show--compact";
    return c;
  }
  function fillNow(today, ts) {
    var rows = items().filter(function (el) { return baseMatch(el, ts); });
    var t = $("[data-lm-tonight]", root), w = $("[data-lm-weekend]", root);
    var wk = weekendAfter(today);
    while (t.firstChild) t.removeChild(t.firstChild);
    while (w.firstChild) w.removeChild(w.firstChild);
    var tn = 0, wn = 0, next = "";
    rows.forEach(function (el) {
      var d = el.getAttribute("data-lm-date");
      if (d === today) { t.appendChild(clone(el)); tn++; }
      else if (wk.days.indexOf(d) >= 0) { w.appendChild(clone(el)); wn++; }
      else if (!next && d > today) next = d;
    });
    var firstLater = "";
    rows.some(function (el) { var d = el.getAttribute("data-lm-date"); if (d > today) { firstLater = d; return true; } return false; });
    var te = $("[data-lm-tonight-empty]", root), we = $("[data-lm-weekend-empty]", root), filtered = town !== "all" || venue !== "all" || ts.length;
    t.hidden = !tn; w.hidden = !wn;
    te.hidden = tn > 0; we.hidden = wn > 0;
    var nu = $("[data-lm-nextup]", root);
    if (nu) nu.textContent = firstLater ? " Next up: " + longDay(firstLater) + "." : "";
    te.firstChild.nodeValue = filtered ? "No live music tonight for these filters." : "No live music listed for tonight.";
    we.textContent = filtered ? "No live music this weekend for these filters." : "No live music listed for the weekend yet.";
    $("[data-lm-weekend-title]", root).textContent = wk.title;
    $("[data-lm-weekend-range]", root).textContent = rangeLabel(wk.days);
  }
  function apply() {
    var today = centralToday(), ts = terms(query), n = 0;
    items().forEach(function (el) {
      var ok = baseMatch(el, ts) && inRange(el.getAttribute("data-lm-date"), today);
      el.hidden = !ok;
      if (ok) n++;
    });
    fillNow(today, ts);
    var st = $("[data-lm-status]", root), total = items().length;
    st.textContent = "Showing " + n + " of " + total + " upcoming show" + (total === 1 ? "" : "s") + ".";
    var fe = $("[data-lm-filter-empty]", root), empty = $("[data-lm-empty]", root);
    empty.hidden = total > 0;
    fe.hidden = !(total > 0 && n === 0);
    if (!fe.hidden) {
      var bits = [];
      if (query) bits.push("\u201c" + query + "\u201d");
      if (town !== "all") bits.push(CITIES[town]);
      if (venue !== "all") { var o = $("[data-lm-venue-select] option[value=\"" + venue + "\"]", root); if (o) bits.push(o.textContent); }
      if (range !== "all") bits.push({ today: "today", weekend: "this weekend", next7: "the next 7 days" }[range]);
      $("[data-lm-filter-msg]", root).textContent = "No shows match" + (bits.length ? " " + bits.join(", ") : "") + ".";
    }
    $$("[data-lm-venue-card]", root).forEach(function (c) { c.hidden = false; });
  }
  function press(attr, val) { $$("[" + attr + "]", root).forEach(function (b) { b.setAttribute("aria-pressed", b.getAttribute(attr) === val ? "true" : "false"); }); }
  function syncVenueOptions() {
    var sel = $("[data-lm-venue-select]", root);
    if (!sel) return;
    $$("option[data-lm-venue-town]", sel).forEach(function (o) { o.hidden = town !== "all" && o.getAttribute("data-lm-venue-town") !== town; o.disabled = o.hidden; });
    $$("optgroup", sel).forEach(function (g) { var any = $$("option", g).some(function (o) { return !o.hidden; }); g.hidden = !any; g.disabled = !any; });
    if (venue !== "all") { var cur = $("option[value=\"" + venue + "\"]", sel); if (!cur || cur.disabled) { venue = "all"; sel.value = "all"; } }
  }
  function resetAll() {
    town = "all"; venue = "all"; range = "all"; query = "";
    var input = $("[data-lm-search]", root), clr = $("[data-lm-search-clear]", root), sel = $("[data-lm-venue-select]", root);
    if (input) input.value = ""; if (clr) clr.hidden = true; if (sel) sel.value = "all";
    press("data-lm-town-btn", "all"); press("data-lm-range-btn", "all"); syncVenueOptions(); apply();
  }
  function initSearch() {
    var form = $("[data-lm-search-form]", root), input = $("[data-lm-search]", root), clr = $("[data-lm-search-clear]", root);
    function armClear() { if (clr) clr.hidden = !(input && /\S/.test(input.value)); }
    function run(now) {
      query = input ? String(input.value || "").replace(/^\s+|\s+$/g, "") : "";
      armClear();
      if (searchTimer) { clearTimeout(searchTimer); searchTimer = null; }
      if (now) apply(); else searchTimer = setTimeout(apply, 200);
    }
    if (input) { input.addEventListener("input", function () { run(false); }); input.addEventListener("change", function () { run(true); }); }
    if (form) form.addEventListener("submit", function (e) { e.preventDefault(); run(true); if (input && input.blur) input.blur(); return false; });
    if (clr) clr.addEventListener("click", function () { if (input) { input.value = ""; input.focus(); } run(true); });
    armClear();
  }

  /* ---------- readers' approved shows ---------- */
  function cardFor(r) {
    var v = venues[r.venue_id] || null;
    var d = dt(r.date);
    var name = v ? v.name : r.venue;
    var vlink = v && v.url ? '<a class="lm-venue-link" href="' + esc(v.url) + '" target="_blank" rel="noopener noreferrer">' + esc(name) + "</a>" : esc(name);
    var chips = "";
    if (r.genre) chips += '<span class="nb-chip lm-chip lm-chip--genre">' + esc(r.genre) + "</span>";
    if (r.cost) chips += '<span class="nb-chip lm-chip ' + (/^(free|no cover)/i.test(r.cost) ? "lm-chip--free" : "lm-chip--cost") + '">' + esc(r.cost) + "</span>";
    var src = r.url ? '<a class="nb-btn lm-show__link" href="' + esc(r.url) + '" target="_blank" rel="noopener noreferrer">Link <span aria-hidden="true">\u2197</span><span class="vl-sr"> (opens in a new tab)</span></a>' : "";
    var el = document.createElement("article");
    el.className = "lm-show"; el.id = "lm-" + r.id;
    el.setAttribute("data-lm-show", ""); el.setAttribute("data-lm-id", r.id);
    el.setAttribute("data-lm-date", r.date); el.setAttribute("data-lm-start", r.start || "");
    el.setAttribute("data-lm-town", r.town); el.setAttribute("data-lm-venue", r.venue_id || "");
    el.setAttribute("data-lm-text", norm([r.act, name, CITIES[r.town], r.genre, r.cost].join(" ")));
    el.innerHTML = '<div class="lm-show__when"><span class="lm-show__dow">' + DAYS[d.getUTCDay()] + '</span><span class="lm-show__day">' + MONTHS[d.getUTCMonth()] + " " + d.getUTCDate() +
      '</span><span class="lm-show__time">' + esc(clock(r.start)) + '</span></div><div class="lm-show__main"><h3 class="lm-show__act">' + esc(r.act) + '</h3><p class="lm-show__meta">' +
      vlink + " \u00b7 " + esc(CITIES[r.town] || "") + "</p>" + (chips ? '<p class="lm-show__chips">' + chips + "</p>" : "") + '</div><div class="lm-show__src">' + src + "</div>";
    return el;
  }
  function mergeCommunity(rows) {
    var have = {};
    items().forEach(function (el) { have[el.getAttribute("data-lm-id")] = 1; });
    var venueNames = {};
    items().forEach(function (el) { venueNames[el.getAttribute("data-lm-venue") + "|" + el.getAttribute("data-lm-date") + "|" + el.getAttribute("data-lm-start")] = 1; });
    rows.forEach(function (r) {
      var id = String(r.id);
      if (have[id] || !CITIES[r.town]) return;
      if (venueNames[(r.venue_id || "") + "|" + r.date + "|" + (r.start || "")] && r.venue_id) return;
      list.appendChild(cardFor({ id: id, act: r.act, venue: r.venue, venue_id: r.venue_id, town: r.town, date: r.date, start: r.start, genre: r.genre, cost: r.cost, url: r.url }));
    });
  }
  function load() {
    if (!window.fetch) return;
    fetch("/data/live-music-community.json?t=" + Date.now(), { cache: "no-store" })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d || !d.items) return;
        mergeCommunity(d.items.filter(function (it) { return it && it.id && it.act && it.date; }));
        dropPast(); sortItems(); apply();
        var h = (location.hash || "").replace(/^#/, "");
        if (/^lm-c/.test(h) && document.getElementById(h)) document.getElementById(h).scrollIntoView({ block: "start" });
      })
      .catch(function () {});
  }

  /* ---------- form ---------- */
  function setError(form, msg) {
    var e = $(".nb-form__error", form);
    if (!e) return;
    e.textContent = msg || ""; e.hidden = !msg;
    if (msg && e.scrollIntoView) e.scrollIntoView({ block: "center" });
  }
  function initForm() {
    var form = $("[data-lm-form]", root);
    if (!form) return;
    var started = $('input[name="started"]', form);
    if (started) started.value = String(Date.now());
    var dateIn = $("[data-lm-show-date]", form);
    function setDateBounds() { if (dateIn) { var t = centralToday(); dateIn.min = t; dateIn.max = addDays(t, 180); } }
    setDateBounds();
    var vIn = $('input[name="venue"]', form), vId = $('input[name="venue_id"]', form), tSel = $('select[name="town"]', form);
    function resolveVenue() {
      var val = norm(vIn.value).replace(/\s+/g, " ").trim(), hit = null;
      $$("datalist option", form).forEach(function (o) { if (norm(o.value) === val) hit = o; });
      vId.value = hit ? hit.getAttribute("data-id") : "";
      if (hit && tSel) tSel.value = hit.getAttribute("data-town");
    }
    if (vIn) { vIn.addEventListener("input", resolveVenue); vIn.addEventListener("change", resolveVenue); }
    form.addEventListener("submit", function (e) {
      if (!window.fetch || !window.FormData) return;
      if (vIn) resolveVenue();
      if (!form.checkValidity()) { e.preventDefault(); setError(form, "Please fill in each required field and agree to the Legal Statements."); if (form.reportValidity) form.reportValidity(); return; }
      e.preventDefault();
      setError(form, "");
      var btn = $(".nb-submit", form);
      if (btn) btn.disabled = true;
      fetch(form.getAttribute("action"), { method: "POST", body: new FormData(form), credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
        .then(function (r) { return r.json().catch(function () { return {}; }); })
        .then(function (d) {
          if (btn) btn.disabled = false;
          if (!d || !d.ok) { setError(form, (d && (d.message || d.error)) || "Your show could not be saved. Please try again."); return; }
          var box = $("[data-lm-thanks]", root);
          $("[data-lm-thanks-msg]", box).textContent = d.message || "Thank you!";
          form.reset(); setDateBounds();
          form.hidden = true;
          box.hidden = false; if (box.focus) box.focus();
          if (started) started.value = String(Date.now());
        })
        .catch(function () { if (btn) btn.disabled = false; setError(form, "We could not reach the site. Please check your connection and try again."); });
    });
    var back = $("[data-lm-thanks] a", root);
    if (back) back.addEventListener("click", function () { form.hidden = false; $("[data-lm-thanks]", root).hidden = true; });
  }

  function init() {
    root = document.querySelector("[data-lm-page]");
    if (!root) return;
    list = $("[data-lm-list]", root);
    $$("[data-lm-venue-card]", root).forEach(function (c) { venues[c.getAttribute("data-lm-venue-card")] = { name: ($("h4 a", c) || {}).textContent || "", url: ($("h4 a", c) || { getAttribute: function () { return ""; } }).getAttribute("href") }; });
    $$("[data-lm-town-btn]", root).forEach(function (b) {
      b.addEventListener("click", function () { town = b.getAttribute("data-lm-town-btn"); press("data-lm-town-btn", town); syncVenueOptions(); apply(); });
    });
    $$("[data-lm-range-btn]", root).forEach(function (b) {
      b.addEventListener("click", function () { range = b.getAttribute("data-lm-range-btn"); press("data-lm-range-btn", range); apply(); });
    });
    var sel = $("[data-lm-venue-select]", root);
    if (sel) sel.addEventListener("change", function () { venue = sel.value; apply(); });
    $$("[data-lm-pick-venue]", root).forEach(function (b) {
      b.addEventListener("click", function () {
        venue = b.getAttribute("data-lm-pick-venue"); town = "all"; press("data-lm-town-btn", "all"); syncVenueOptions();
        if (sel) sel.value = venue;
        apply();
        var all = document.getElementById("lm-all");
        if (all && all.scrollIntoView) all.scrollIntoView({ block: "start" });
      });
    });
    var reset = $("[data-lm-reset]", root);
    if (reset) reset.addEventListener("click", resetAll);
    initSearch();
    initForm();
    dropPast(); sortItems(); apply();
    var last = centralToday();
    setInterval(function () { var t = centralToday(); if (t !== last) { last = t; dropPast(); } apply(); }, 30000);
    document.addEventListener("visibilitychange", function () { if (!document.hidden) { dropPast(); apply(); } });
    load();
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
