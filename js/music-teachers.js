/* Fox Valley Daily Digest — Local Music Teachers: filters, click-to-load video players, the List Your Studio form and the contact form.
   The directory and profiles are plain HTML (baked at build time) and work without this file; the form also works as a plain POST.
   No video ever autoplays: a YouTube or Vimeo player loads only after the visitor clicks Play, and uploaded videos wait for the play button. */
(function () {
  "use strict";
  var TOWNS = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var MAX_BYTES = 104857600; // keep in step with MT_VIDEO_MAX_BYTES in api/music-teachers-lib.php
  var MAX_SECONDS = 90;
  var cur = { town: "all", inst: "all" };

  function ready(fn) { if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn); else fn(); }
  function $(sel, root) { return (root || document).querySelector(sel); }
  function $$(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

  /* ---------- filters ---------- */
  function applyFilter() {
    var cards = $$("#mt-board .mt-card[data-id]");
    var shown = 0;
    cards.forEach(function (c) {
      var okTown = cur.town === "all" || c.getAttribute("data-city") === cur.town;
      var inst = " " + (c.getAttribute("data-instruments") || "") + " ";
      var okInst = cur.inst === "all" || inst.indexOf(" " + cur.inst + " ") !== -1;
      c.hidden = !(okTown && okInst);
      if (!c.hidden) shown++;
    });
    var count = $("#mt-count"), none = $("#mt-empty-filter"), clear = $("#mt-clear");
    var active = cur.town !== "all" || cur.inst !== "all";
    if (count) { count.hidden = !cards.length; count.textContent = "Showing " + shown + " of " + cards.length + (cards.length === 1 ? " teacher" : " teachers"); }
    if (none) none.hidden = !(cards.length && shown === 0);
    if (clear) clear.hidden = !active;
    $$(".mt-town-btn").forEach(function (b) { b.setAttribute("aria-pressed", (b.getAttribute("data-town") || "all") === cur.town ? "true" : "false"); });
    var sel = $("#mt-instrument-filter"); if (sel) sel.value = cur.inst;
  }
  function writeUrl() {
    try {
      var u = new URL(window.location.href);
      if (cur.town === "all") u.searchParams.delete("town"); else u.searchParams.set("town", cur.town);
      if (cur.inst === "all") u.searchParams.delete("instrument"); else u.searchParams.set("instrument", cur.inst);
      history.replaceState(null, "", u.pathname + (u.search || "") + u.hash);
    } catch (e) {}
  }
  function initFilters() {
    if (!$("#mt-board")) return;
    var t = /[?&]town=([a-z-]+)/.exec(window.location.search), i = /[?&]instrument=([a-z-]+)/.exec(window.location.search);
    if (t && TOWNS[t[1]]) cur.town = t[1];
    if (i && $("#mt-instrument-filter option[value='" + i[1] + "']")) cur.inst = i[1];
    $$(".mt-town-btn").forEach(function (b) { b.addEventListener("click", function () { cur.town = b.getAttribute("data-town") || "all"; writeUrl(); applyFilter(); }); });
    var sel = $("#mt-instrument-filter");
    if (sel) sel.addEventListener("change", function () { cur.inst = sel.value || "all"; writeUrl(); applyFilter(); });
    var clear = $("#mt-clear");
    if (clear) clear.addEventListener("click", function () { cur.town = "all"; cur.inst = "all"; writeUrl(); applyFilter(); });
    applyFilter();
  }

  /* ---------- click-to-load players (YouTube / Vimeo). Nothing loads, and nothing plays, until the visitor clicks. ---------- */
  function initEmbeds() {
    $$(".mt-embed").forEach(function (box) {
      var btn = $(".mt-embed__btn", box);
      if (!btn) return;
      btn.addEventListener("click", function () {
        var src = box.getAttribute("data-src") || "";
        if (box.hasAttribute("data-sample")) {
          var note = $(".mt-embed__note", box);
          if (note) note.textContent = "Sample listing: a real profile plays the teacher’s own video here.";
          return;
        }
        if (!/^https:\/\/(www\.youtube-nocookie\.com\/embed\/|player\.vimeo\.com\/video\/)/.test(src)) return;
        var f = document.createElement("iframe");
        f.src = src; f.title = box.getAttribute("data-title") || "Video";
        f.setAttribute("allow", "autoplay; encrypted-media; picture-in-picture; fullscreen");
        f.setAttribute("allowfullscreen", "");
        f.setAttribute("referrerpolicy", "strict-origin-when-cross-origin");
        f.setAttribute("loading", "lazy");
        box.innerHTML = ""; box.appendChild(f);
        f.focus();
      });
    });
  }

  /* ---------- helpers for forms ---------- */
  function fmtMB(n) { return (n / 1048576).toFixed(n >= 10485760 ? 0 : 1) + " MB"; }
  function readDuration(file, cb) {
    var v = document.createElement("video"), url = URL.createObjectURL(file), done = false;
    function fin(d) { if (done) return; done = true; URL.revokeObjectURL(url); cb(d); }
    v.preload = "metadata"; v.muted = true;
    v.onloadedmetadata = function () { fin(isFinite(v.duration) ? v.duration : null); };
    v.onerror = function () { fin(null); };
    window.setTimeout(function () { fin(null); }, 6000);
    v.src = url;
  }
  function bindFile(input) {
    var info = $("[data-fileinfo='" + input.name + "']");
    input.addEventListener("change", function () {
      var f = input.files && input.files[0];
      if (!info) return;
      info.removeAttribute("data-bad"); info.hidden = !f;
      if (!f) { info.textContent = ""; return; }
      if (f.size > MAX_BYTES) { info.setAttribute("data-bad", "1"); info.textContent = f.name + " is " + fmtMB(f.size) + ". The limit is " + fmtMB(MAX_BYTES) + ". Please trim it, or paste a YouTube or Vimeo link instead."; input.value = ""; return; }
      if (!/\.(mp4|mov|m4v)$/i.test(f.name) && !/^video\/(mp4|quicktime)$/.test(f.type)) { info.setAttribute("data-bad", "1"); info.textContent = "That file is not an MP4 or MOV video."; input.value = ""; return; }
      info.textContent = f.name + " · " + fmtMB(f.size) + " (checking length…)";
      readDuration(f, function (d) {
        if (d && d > MAX_SECONDS + 0.5) { info.setAttribute("data-bad", "1"); info.textContent = f.name + " is " + Math.round(d) + " seconds. The limit is " + MAX_SECONDS + " seconds. Please trim it, or paste a link instead."; input.value = ""; return; }
        info.textContent = f.name + " · " + fmtMB(f.size) + (d ? " · " + Math.round(d) + " seconds" : "") + " · ready";
      });
    });
  }

  /* ---------- the List Your Studio form ---------- */
  function showError(form, msg) {
    var e = $(".submit-error", form);
    if (e) { e.textContent = msg; e.hidden = false; e.scrollIntoView({ block: "center", behavior: "smooth" }); }
  }
  function thanks(form, msg) {
    var box = form.parentNode.querySelector(".submit-thanks");
    form.hidden = true;
    if (box) { var m = $("[data-thanks-message]", box); if (m) m.textContent = msg; box.hidden = false; box.focus(); box.scrollIntoView({ block: "center", behavior: "smooth" }); }
  }
  function initForm(form, withProgress) {
    if (!form) return;
    var started = $("input[name='started']", form);
    if (started) started.value = String(Date.now());
    $$("input[type='file']", form).forEach(bindFile);
    var other = $("#mt-inst-other", form), otherBox = $(".mt-other", form);
    function syncOther() { if (otherBox && other) otherBox.hidden = !other.checked; }
    if (other) { other.addEventListener("change", syncOther); syncOther(); }
    var bio = $("#mt-bio", form), cnt = $("[data-bio-count]", form);
    if (bio && cnt) { var upd = function () { cnt.textContent = String(bio.value.length); }; bio.addEventListener("input", upd); upd(); }
    var bg = $("#mt-bg", form), bgc = $("[data-bg-count]", form);
    if (bg && bgc) { var upb = function () { bgc.textContent = String(bg.value.length); }; bg.addEventListener("input", upb); upb(); }
    var inst = $$("input[name='instruments[]']", form);
    // Instruments appear twice (Most Popular + A-Z): keep the twin boxes in step and count each instrument once.
    function chosenCount() { var seen = {}; inst.forEach(function (c) { if (c.checked) seen[c.value] = 1; }); return Object.keys(seen).length; }
    inst.forEach(function (c) { c.addEventListener("change", function () {
      inst.forEach(function (o) { if (o !== c && o.value === c.value) o.checked = c.checked; });
      if (chosenCount() > 6) { inst.forEach(function (o) { if (o.value === c.value) o.checked = false; }); syncOther(); showError(form, "Please choose no more than 6 instruments."); }
    }); });
    form.addEventListener("submit", function (ev) {
      var err = $(".submit-error", form); if (err) err.hidden = true;
      var legal = $(".legal-agree__input", form), lerr = $(".legal-agree__error", form);
      if (legal && !legal.checked) { ev.preventDefault(); if (lerr) lerr.hidden = false; legal.focus(); return; }
      if (lerr) lerr.hidden = true;
      var missing = $$("input[type='checkbox'][required]", form).filter(function (c) { return !c.checked; });
      if (missing.length) { ev.preventDefault(); showError(form, missing[0].name.indexOf("std_") === 0 ? "Please check every box under Upload Standards. Each one is required." : "Please check every confirmation box. Each one is required."); missing[0].focus(); return; }
      if (!window.FormData || !window.XMLHttpRequest) return;
      ev.preventDefault();
      var btn = $("[type='submit']", form); if (btn) btn.disabled = true;
      var data = new FormData(form);
      var xhr = new XMLHttpRequest();
      var prog = $(".mt-progress", form), fill = $(".mt-progress__fill", form), txt = $(".mt-progress__text", form);
      xhr.open("POST", form.getAttribute("action") || "/api/music-teachers.php");
      xhr.setRequestHeader("Accept", "application/json"); xhr.setRequestHeader("X-Requested-With", "XMLHttpRequest");
      if (xhr.upload && prog) {
        var hasFile = $$("input[type='file']", form).some(function (i) { return i.files && i.files.length; });
        if (hasFile) prog.hidden = false;
        xhr.upload.onprogress = function (e) { if (e.lengthComputable && fill) { var p = Math.round(e.loaded / e.total * 100); fill.style.width = p + "%"; if (txt) txt.textContent = p < 100 ? "Uploading… " + p + "%" : "Upload finished. Saving…"; } };
      }
      xhr.onload = function () {
        if (btn) btn.disabled = false;
        var d = null; try { d = JSON.parse(xhr.responseText); } catch (e) {}
        if (d && d.ok) { thanks(form, d.message || "Thank you!"); }
        else { if (prog) prog.hidden = true; showError(form, (d && (d.message || d.error)) || (xhr.status === 413 ? "That upload is too large. Each video must be 100 MB or smaller, or paste a YouTube or Vimeo link." : "That could not be sent. Please try again.")); }
      };
      xhr.onerror = function () { if (btn) btn.disabled = false; if (prog) prog.hidden = true; showError(form, "The connection dropped. Please try again, or paste a YouTube or Vimeo link instead of uploading."); };
      xhr.send(data);
    });
  }

  /* ---------- profile: contact form toggle and report ---------- */
  function initProfile() {
    var open = $("[data-open-contact]"), form = $("#mt-contact-form");
    if (open && form) open.addEventListener("click", function (e) { if (open.getAttribute("aria-disabled") === "true") { e.preventDefault(); return; } form.hidden = false; open.setAttribute("aria-expanded", "true"); var f = $("input, textarea", form); if (f) f.focus(); });
    var rep = $("[data-report]");
    if (rep) rep.addEventListener("click", function () {
      if (rep.hasAttribute("data-sample")) { rep.textContent = "Sample listing: nothing to report."; return; }
      if (!window.confirm("Report this listing for review? It will come down until we can take a look.")) return;
      var fd = new FormData(); fd.append("report_id", rep.getAttribute("data-report"));
      var pk = rep.getAttribute("data-pk"); if (pk) fd.append("pk", pk);
      fetch("/api/music-teachers.php", { method: "POST", body: fd, headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } }).then(function () { rep.textContent = "Thanks. We’ll take a look."; rep.disabled = true; });
    });
  }


  /* Right-sidebar music boxes (Paul, Dec 14, 2026, 4:13 PM, pt1606u). All dates are America/Chicago. Text only, escaped. */
  var SB_DAYS = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
  var SB_MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  var SB_TOWNS = { "batavia": "Batavia", "geneva": "Geneva", "st-charles": "St. Charles", "st. charles": "St. Charles" };
  var SB_INCLUDE = /concert|recital|live music|orchestra|\bband\b|choir|chorus|jazz|symphony|carol|opera|ensemble|on stage|sing-along|strings|quartet|quintet|acoustic|bluegrass|blues/i;
  var SB_EXCLUDE = /storytime|story time|music & movement|music and movement|strum|class\b|lesson|workshop|audition|meeting/i;

  function sbEsc(s) { return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; }); }
  function sbToday() {
    try {
      var p = new Intl.DateTimeFormat("en-CA", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(new Date());
      var o = {}; p.forEach(function (x) { o[x.type] = x.value; });
      return o.year + "-" + o.month + "-" + o.day;
    } catch (e) {
      var d = new Date();
      return d.getFullYear() + "-" + ("0" + (d.getMonth() + 1)).slice(-2) + "-" + ("0" + d.getDate()).slice(-2);
    }
  }
  function sbDate(iso) { var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || ""); return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])) : null; }
  function sbIso(d) { return d.toISOString().slice(0, 10); }
  function sbAddDays(iso, n) { var d = sbDate(iso); d.setUTCDate(d.getUTCDate() + n); return sbIso(d); }
  function sbTown(t) { return SB_TOWNS[String(t || "").trim().toLowerCase()] || ""; }
  function sbNorm(s) { return String(s || "").toLowerCase().replace(/[^a-z0-9]+/g, " ").replace(/^\s+|\s+$/g, ""); }
  function sbClock(t) { var m = /^(\d{1,2}):(\d{2})/.exec(t || ""); if (!m) return ""; var h = +m[1]; return ((h % 12) || 12) + ":" + m[2] + " " + (h < 12 ? "AM" : "PM"); }
  function sbDateLabel(iso) { var d = sbDate(iso); return d ? SB_DAYS[d.getUTCDay()] + ", " + SB_MONTHS[d.getUTCMonth()] + " " + d.getUTCDate() : ""; }
  function sbCleanTitle(t) {
    t = String(t || "").replace(/\s+/g, " ").replace(/^\s+|\s+$/g, "");
    var c = t.replace(/\s+(?:(?:east|west|north|south|main|front|back)\s+)?(?:side\s+)?(?:enter|entrance|doors?|cast and crew)\b.*$/i, "");
    c = c.replace(/\s*@\s*BFAC\s*$/i, "").replace(/[\s\-\u2013:]+$/, "");
    return c || t;
  }
  function sbGet(url, mode) {
    if (!window.fetch) return Promise.resolve(null);
    return fetch(url, { cache: mode || "no-cache" }).then(function (r) { return r.ok ? r.json() : null; }).catch(function () { return null; });
  }
  function sbSet(el, html) { if (el && el.innerHTML !== html) el.innerHTML = html; }

  function sbLocalItems(live, comm, events, today, eventPages) {
    var lo = today, hi = sbAddDays(today, 6), items = [], shows = ((live && live.shows) || []).slice(), seenKeys = {};
    shows.forEach(function (s) { seenKeys[s.venue + "|" + s.date + "|" + (s.start || "")] = 1; });
    ((comm && comm.items) || []).forEach(function (c) {
      if (!c || !c.id || !c.act || !c.date) return;
      var key = (c.venue || "") + "|" + c.date + "|" + (c.start || "");
      if (seenKeys[key]) return;
      seenKeys[key] = 1;
      shows.push({ id: String(c.id), date: c.date, start: c.start || "", act: c.act, venue: c.venue || "", town: c.town || "" });
    });
    shows.forEach(function (s) {
      var town = sbTown(s.town);
      if (!town || !s.id || !s.act || !s.date || s.date < lo || s.date > hi) return;
      items.push({ date: s.date, start: s.start || "", title: String(s.act).replace(/^\s+|\s+$/g, ""), town: town, venue: String(s.venue || "").replace(/^\s+|\s+$/g, ""), href: "/live-music/#lm-" + encodeURIComponent(s.id) });
    });
    ((events && events.events) || []).forEach(function (e) {
      var day = String(e.start || "").slice(0, 10), town = sbTown(e.town), title = String(e.title || "").replace(/^\s+|\s+$/g, ""), page = e.page || "";
      if (!town || !title || day < lo || day > hi) return;
      if (page.indexOf("events/") !== 0 || !/^events\/[a-z0-9\-]+\/$/.test(page)) return;
      if (eventPages && !eventPages[page]) return;
      if (!SB_INCLUDE.test(title) || SB_EXCLUDE.test(title)) return;
      var start = (e.all_day || e.time_listed === false) ? "" : String(e.start || "").slice(11, 16);
      items.push({ date: day, start: start, title: sbCleanTitle(title), town: town, venue: String(e.venue || "").replace(/\s*\u00b7.*$/, "").replace(/^\s+|\s+$/g, ""), href: "/" + page, event: true });
    });
    items.sort(function (a, b) {
      var as = a.start || "99:99", bs = b.start || "99:99";
      return a.date < b.date ? -1 : a.date > b.date ? 1 : as < bs ? -1 : as > bs ? 1 : a.title < b.title ? -1 : a.title > b.title ? 1 : 0;
    });
    var out = [], seen = {};
    items.forEach(function (it) {
      if (it.event && it.venue) {
        var kv = "venue-day|" + it.date + "|" + sbNorm(it.venue);
        if (seen[kv]) return;
        seen[kv] = 1;
      }
      var k = it.date + "|" + sbNorm(it.title), k2 = it.date + "|" + it.start + "|" + sbNorm(it.venue);
      if (seen[k] || (it.venue && seen[k2])) return;
      seen[k] = 1;
      if (it.venue) seen[k2] = 1;
      out.push(it);
    });
    return out.slice(0, 5);
  }
  function sbLocalHtml(items) {
    if (!items.length) return '<p class="mt-side-empty">No concerts or live music are listed for the next 7 days yet. See what\u2019s coming up on our <a href="/live-music/">Live Music</a> page or the <a href="/events/">Events calendar</a>.</p>';
    return '<ul class="mt-lmw">' + items.map(function (it) {
      var when = sbDateLabel(it.date) + (sbClock(it.start) ? " \u00b7 " + sbClock(it.start) : "");
      var where = [it.town, it.venue].filter(Boolean).join(" \u00b7 ");
      return '<li class="mt-lmw__item"><span class="mt-lmw__date">' + sbEsc(when) + '</span><a class="mt-lmw__title" href="' + sbEsc(it.href) + '">' + sbEsc(it.title) + '</a><span class="mt-lmw__where">' + sbEsc(where) + "</span></li>";
    }).join("") + "</ul>";
  }
  function initLocalMusic() {
    var body = $("[data-mt-lmw-body]");
    if (!body) return;
    Promise.all([sbGet("/data/live-music.json"), sbGet("/data/live-music-community.json?t=" + Date.now(), "no-store"), sbGet("/data/events.json")]).then(function (res) {
      if (!res[0] && !res[2]) return;   // keep the list baked in at build time
      var items = sbLocalItems(res[0], res[1], res[2], sbToday());
      sbSet(body, sbLocalHtml(items));
    });
  }

  function initHistory() {
    var box = $("[data-mt-history]"), body = $("[data-mt-history-body]");
    if (!box || !body) return;
    sbGet("/data/music-history.json").then(function (data) {
      if (!data || !data.days) return;
      var key = sbToday().slice(5), e = data.days[key];
      if (!e && key === "02-29") e = null;
      if (!e || !e.text) { box.hidden = true; return; }   // safe fallback: hide the box on a day with no verified fact
      box.hidden = false;
      sbSet(body, '<p class="mt-hist__fact">' + sbEsc(e.text) + '</p><p class="mt-side-src"><a href="' + sbEsc(e.source) + '" target="_blank" rel="noopener">Source: ' + sbEsc(e.source_label || "Wikipedia") + "</a></p>");
    });
  }

  function initThrowback() {
    var box = $("[data-mt-throwback]"), body = $("[data-mt-throwback-body]");
    if (!box || !body) return;
    sbGet("/data/number-one-throwback.json").then(function (data) {
      if (!data || !data.weeks) return;
      var today = sbToday(), d = sbDate(today), mon = sbIso(new Date(d.getTime() - ((d.getUTCDay() + 6) % 7) * 86400000));
      var w = data.weeks[mon], k;
      if (!w) { for (k in data.weeks) { if (data.weeks[k]["from"] <= today && today <= data.weeks[k].to) { w = data.weeks[k]; break; } } }
      if (!w || !w.lines || !w.lines.length) { box.hidden = true; return; }   // past the stored weeks: hide rather than show stale data
      var srcs = [], links = [];
      var html = '<ul class="mt-throw">' + w.lines.slice(0, 4).map(function (l) {
        if (l.source && srcs.indexOf(l.source) < 0) { srcs.push(l.source); links.push('<a href="' + sbEsc(l.source) + '" target="_blank" rel="noopener">' + sbEsc(String(l.source).replace(/\/$/, "").split("_").pop()) + "</a>"); }
        return '<li class="mt-throw__item"><span class="mt-throw__lead">' + sbEsc(l.lead || ("This week in " + l.year + ", the #1 song was")) + '</span> <span class="mt-throw__song">\u201c' + sbEsc(l.title) + '\u201d</span> by <span class="mt-throw__artist">' + sbEsc(l.artist) + '</span> <span class="mt-throw__chart">(' + sbEsc(l.chart || "Billboard Hot 100") + ")</span></li>";
      }).join("") + "</ul>";
      html += '<p class="mt-side-src">Source: Wikipedia, Billboard Hot 100 number ones of ' + links.join(", ") + "</p>";
      box.hidden = false;
      sbSet(body, html);
    });
  }

  ready(function () {
    initFilters(); initEmbeds(); initProfile();
  function initWord() {
    var box = $("[data-mt-word]"), body = $("[data-mt-word-body]");
    if (!box || !body) return;
    sbGet("/data/music-word-of-the-day.json").then(function (data) {
      if (!data || !data.words || !data.words.length) return;   // keep the word baked in at build time
      var today = sbDate(sbToday()), start = sbDate(data.start || "2026-12-14");
      var n = data.words.length, diff = Math.round((today.getTime() - start.getTime()) / 86400000);
      var w = data.words[((diff % n) + n) % n];
      if (!w || !w.term) { box.hidden = true; return; }
      box.hidden = false;
      sbSet(body, '<p class="mt-word__term">' + sbEsc(w.term) + (w.pronunciation ? '<span class="mt-word__pron">(' + sbEsc(w.pronunciation) + ")</span>" : "") + '</p><p class="mt-word__def">' + sbEsc(w.definition) + "</p>");
    });
  }

  function initBirthday() {
    var box = $("[data-mt-birthday]"), body = $("[data-mt-birthday-body]");
    if (!box || !body) return;
    sbGet("/data/composer-musician-birthday.json").then(function (data) {
      if (!data || !data.days) return;   // keep the entry baked in at build time
      var e = data.days[sbToday().slice(5)];
      if (!e || !e.text) { box.hidden = true; return; }
      box.hidden = false;
      sbSet(body, '<p class="mt-hist__fact">' + sbEsc(e.text) + '</p><p class="mt-side-src"><a href="' + sbEsc(e.source) + '" target="_blank" rel="noopener">Source: ' + sbEsc(e.source_label || "Wikipedia") + "</a></p>");
    });
  }

    initLocalMusic(); initHistory(); initThrowback(); initWord(); initBirthday();
    initForm($("#mt-form")); initForm($("#mt-contact-form"));
  });
})();
