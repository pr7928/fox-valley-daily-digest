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

  ready(function () {
    initFilters(); initEmbeds(); initProfile();
    initForm($("#mt-form")); initForm($("#mt-contact-form"));
  });
})();
