/* Fox Valley Daily Digest: Get to Know Your Neighbors (/get-to-know/).
   Town filter and keyword search (quoted phrases, AND of words, simple plurals) over the approved profiles, newest first;
   "Read Full Story" opens a card in place (instant, no smooth scroll; #np-ID deep links open it); the Neighbor of the Week
   block and the list are refreshed from /data/neighbor-profiles.json (written by the server when Paul approves a profile);
   the "Tell Your Story" and "Nominate a Neighbor" forms (30-second video check in the browser, server checks again).
   Text only, all escaped. ES5 for older iOS Safari. No smooth scroll. */
(function () {
  "use strict";
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var MAX_VIDEO_SECONDS = 30;
  var town = "all", query = "", searchTimer = null;
  var root, list;

  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function centralToday() {
    try {
      var p = new Intl.DateTimeFormat("en-US", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(new Date()), o = {};
      p.forEach(function (x) { o[x.type] = x.value; });
      return o.year + "-" + o.month + "-" + o.day;
    } catch (e) { return new Date().toISOString().slice(0, 10); }
  }
  function safeUrl(u) { return /^https?:\/\/[^\s"'<>]+$/i.test(u || "") ? u : ""; }
  function excerpt(s) {
    s = String(s || "").replace(/\s+/g, " ").replace(/^\s+|\s+$/g, "");
    if (s.length <= 170) return s;
    return s.slice(0, 170).replace(/\s+\S*$/, "").replace(/[,;:\u2014\- ]+$/, "") + "\u2026";
  }
  function paras(t) {
    return String(t || "").replace(/^\s+|\s+$/g, "").split(/\n\s*\n/).map(function (p) {
      p = p.replace(/^\s+|\s+$/g, "");
      return p ? "<p>" + esc(p).replace(/\n/g, "<br>") + "</p>" : "";
    }).join("");
  }
  function details(it) {
    var h = "";
    if (it.years) h += '<p class="gtk-fact"><strong>Lived here:</strong> ' + esc(it.years) + "</p>";
    if (it.spot) h += '<p class="gtk-fact"><strong>Favorite local spot:</strong> ' + esc(it.spot) + "</p>";
    if (it.advice) h += '<p class="gtk-fact"><strong>What I want neighbors to know:</strong> ' + esc(it.advice) + "</p>";
    var ls = (it.links || []).filter(function (u) { return safeUrl(u); }).map(function (u) {
      return '<li><a href="' + esc(u) + '" target="_blank" rel="noopener noreferrer nofollow">' + esc(String(u).replace(/^https?:\/\/(www\.)?/, "").replace(/\/$/, "")) +
        ' <span aria-hidden="true">\u2197</span><span class="vl-sr"> (opens in a new tab)</span></a></li>';
    }).join("");
    if (ls) h += '<ul class="gtk-links">' + ls + "</ul>";
    if (it.video && it.video.src) {
      h += '<video class="gtk-video" controls preload="none" playsinline poster="' + esc(it.video.poster || "") + '"><source src="' + esc(it.video.src) + '" type="video/mp4"></video>';
    }
    return h;
  }
  function photo(it, big) {
    var ph = it.photo;
    if (ph && ph.src) {
      return '<img class="gtk-card__photo" src="' + esc(big ? ph.src : (ph.thumb || ph.src)) + '" alt="' + esc(ph.alt || ("Photo of " + it.name)) + '" loading="lazy" decoding="async">';
    }
    return '<span class="gtk-card__initial" aria-hidden="true">' + esc((String(it.name || "?").charAt(0) || "?").toUpperCase()) + "</span>";
  }
  function cardEl(it) {
    var t = CITIES[it.town] ? it.town : "batavia";
    var text = [it.name, CITIES[t], it.headline, it.story, it.years, it.spot, it.advice].join(" ").toLowerCase();
    var a = document.createElement("article");
    a.className = "nb-card gtk-card"; a.id = "np-" + it.id;
    a.setAttribute("data-gtk-card", ""); a.setAttribute("data-gtk-id", it.id); a.setAttribute("data-gtk-town", t);
    a.setAttribute("data-gtk-date", it.published || ""); a.setAttribute("data-gtk-text", text);
    a.innerHTML =
      '<div class="gtk-card__media">' + photo(it, false) + "</div>" +
      '<div class="nb-card__body gtk-card__body">' +
      '<p class="nb-card__chips"><span class="nb-chip nb-chip--city">' + esc(CITIES[t]) + "</span></p>" +
      '<h3 class="gtk-card__name">' + esc(it.name) + "</h3>" +
      '<p class="gtk-card__headline">' + esc(it.headline) + "</p>" +
      '<p class="gtk-card__excerpt" data-gtk-excerpt>' + esc(excerpt(it.story)) + "</p>" +
      '<div class="gtk-card__more" id="np-' + esc(it.id) + '-more" data-gtk-more hidden><div class="gtk-card__full">' + paras(it.story) + "</div>" + details(it) + "</div>" +
      '<button type="button" class="nb-filter__btn gtk-card__toggle" data-gtk-toggle aria-expanded="false" aria-controls="np-' + esc(it.id) + '-more">Read Full Story</button></div>';
    return a;
  }
  function featureEl(it) {
    var t = CITIES[it.town] ? it.town : "batavia";
    var a = document.createElement("article");
    a.className = "nb-card gtk-card gtk-card--feature";
    a.setAttribute("data-gtk-featured-card", ""); a.setAttribute("data-gtk-id", it.id);
    a.innerHTML =
      '<div class="gtk-card__media">' + photo(it, true) + "</div>" +
      '<div class="nb-card__body gtk-card__body">' +
      '<p class="nb-card__chips"><span class="nb-chip nb-chip--city">' + esc(CITIES[t]) + '</span><span class="nb-chip gtk-chip--week">Neighbor of the Week</span></p>' +
      '<h3 class="gtk-card__name">' + esc(it.name) + "</h3>" +
      '<p class="gtk-card__headline">' + esc(it.headline) + "</p>" +
      '<div class="gtk-card__full">' + paras(it.story) + "</div>" + details(it) + "</div>";
    return a;
  }

  /* ---------- open / close a card ---------- */
  function setOpen(card, open) {
    var more = $("[data-gtk-more]", card), btn = $("[data-gtk-toggle]", card);
    if (!more || !btn) return;
    more.hidden = !open;
    btn.setAttribute("aria-expanded", open ? "true" : "false");
    btn.textContent = open ? "Show Less" : "Read Full Story";
    if (open) card.classList.add("is-open"); else card.classList.remove("is-open");
  }
  function bindCards() {
    $$("[data-gtk-card]", list).forEach(function (c) {
      var btn = $("[data-gtk-toggle]", c);
      if (btn && !btn.getAttribute("data-bound")) {
        btn.setAttribute("data-bound", "1");
        btn.addEventListener("click", function () { setOpen(c, btn.getAttribute("aria-expanded") !== "true"); });
      }
    });
  }
  function openFromHash(jump) {
    var h = (location.hash || "").replace(/^#/, "");
    if (!/^np-p\d+$/.test(h)) return;
    var el = document.getElementById(h);
    if (!el) return;
    if (/\bgtk-card\b/.test(el.className) && $("[data-gtk-toggle]", el)) {
      if (el.hidden) resetAll();
      setOpen(el, true);
      if (jump && el.scrollIntoView) el.scrollIntoView({ block: "start" });
    }
  }

  /* ---------- filtering ---------- */
  function words(q) {
    var out = [], re = /"([^"]+)"|(\S+)/g, m;
    while ((m = re.exec(q))) out.push((m[1] || m[2]).toLowerCase());
    return out;
  }
  function stem(w) { return w.length > 3 ? w.replace(/(ies|es|s)$/, "") : w; }
  function matches(text, q) {
    if (!q) return true;
    var re = /"([^"]+)"|(\S+)/g, m;
    while ((m = re.exec(q))) {
      if (m[1]) { if (text.indexOf(m[1].toLowerCase()) < 0) return false; }
      else {
        var w = m[2].toLowerCase();
        if (text.indexOf(w) < 0 && text.indexOf(stem(w)) < 0) return false;
      }
    }
    return true;
  }
  function press(attr, val) {
    $$("[" + attr + "]", root).forEach(function (b) { b.setAttribute("aria-pressed", b.getAttribute(attr) === val ? "true" : "false"); });
  }
  function apply() {
    var cards = $$("[data-gtk-card]", list), shown = 0;
    cards.forEach(function (c) {
      var ok = (town === "all" || c.getAttribute("data-gtk-town") === town) && matches(c.getAttribute("data-gtk-text") || "", query);
      c.hidden = !ok;
      if (ok) shown++;
    });
    var total = cards.length, st = $("[data-gtk-status]", root), empty = $("[data-gtk-empty]", root), fe = $("[data-gtk-filter-empty]", root);
    if (empty) empty.hidden = total > 0;
    var filtered = total > 0 && shown === 0;
    if (fe) {
      fe.hidden = !filtered;
      var msg = $("[data-gtk-filter-msg]", fe);
      if (filtered && msg) msg.textContent = "No neighbors match" + (query ? " \u201c" + query + "\u201d" : "") + (town !== "all" ? " in " + CITIES[town] : "") + ".";
    }
    if (st) {
      if (!total) st.textContent = "";
      else st.textContent = (town === "all" && !query) ? "Showing " + shown + " neighbor" + (shown === 1 ? "" : "s") + "." :
        "Showing " + shown + " of " + total + " neighbor" + (total === 1 ? "" : "s") + ".";
    }
  }
  function resetAll() {
    town = "all"; query = "";
    var input = $("[data-gtk-search]", root), clr = $("[data-gtk-search-clear]", root);
    if (input) input.value = "";
    if (clr) clr.hidden = true;
    press("data-gtk-town-btn", "all");
    apply();
  }
  function initSearch() {
    var form = $("[data-gtk-search-form]", root), input = $("[data-gtk-search]", root), clr = $("[data-gtk-search-clear]", root);
    function armClear() { if (clr) clr.hidden = !(input && /\S/.test(input.value)); }
    function run(now) {
      query = input ? String(input.value || "").replace(/^\s+|\s+$/g, "") : "";
      armClear();
      if (searchTimer) { clearTimeout(searchTimer); searchTimer = null; }
      if (now) apply(); else searchTimer = setTimeout(apply, 250);
    }
    if (input) {
      input.addEventListener("input", function () { run(false); });
      input.addEventListener("change", function () { run(true); });
    }
    if (form) form.addEventListener("submit", function (e) { e.preventDefault(); run(true); if (input && input.blur) input.blur(); return false; });
    if (clr) clr.addEventListener("click", function () { if (input) { input.value = ""; input.focus(); } run(true); });
    armClear();
  }

  /* ---------- live feed ---------- */
  function sameIds(items) {
    var have = $$("[data-gtk-card]", list).map(function (c) { return c.getAttribute("data-gtk-id"); }).join(",");
    return have === items.map(function (i) { return i.id; }).join(",");
  }
  function renderFeed(d) {
    var items = (d.items || []).filter(function (it) { return it && it.id && it.name && it.headline && it.story && CITIES[it.town]; });
    if (!sameIds(items)) {
      var open = {};
      $$("[data-gtk-card].is-open", list).forEach(function (c) { open[c.getAttribute("data-gtk-id")] = 1; });
      list.innerHTML = "";
      items.forEach(function (it) { var c = cardEl(it); list.appendChild(c); if (open[it.id]) setOpen(c, true); });
      bindCards();
    }
    var wrap = $("[data-gtk-feature-wrap]", root), slot = $("[data-gtk-feature]", root), feat = null;
    if (d.featured_id && d.featured_until && String(d.featured_until) > centralToday()) {
      items.forEach(function (it) { if (it.id === d.featured_id) feat = it; });
    }
    if (wrap && slot) {
      var cur = $("[data-gtk-featured-card]", slot), curId = cur ? cur.getAttribute("data-gtk-id") : "";
      if (!feat) { slot.innerHTML = ""; wrap.hidden = true; }
      else if (curId !== feat.id) { slot.innerHTML = ""; slot.appendChild(featureEl(feat)); wrap.hidden = false; }
    }
    apply();
    openFromHash(false);
  }
  function load() {
    if (!window.fetch) return;
    fetch("/data/neighbor-profiles.json?t=" + Date.now(), { cache: "no-store" })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) { if (d && d.items) renderFeed(d); })
      .catch(function () {});
  }

  /* ---------- forms ---------- */
  function setError(form, msg) {
    var e = $(".nb-form__error", form);
    if (!e) return;
    e.textContent = msg || ""; e.hidden = !msg;
    if (msg && e.scrollIntoView) e.scrollIntoView({ block: "center" });
  }
  function checkVideo(file, done) {
    if (!file) return done(null);
    var url = window.URL && URL.createObjectURL ? URL.createObjectURL(file) : "";
    if (!url) return done(null);
    var v = document.createElement("video"), finished = false;
    function end(msg) { if (finished) return; finished = true; try { URL.revokeObjectURL(url); } catch (e) {} done(msg); }
    v.preload = "metadata"; v.muted = true;
    v.onloadedmetadata = function () {
      if (v.duration && isFinite(v.duration) && v.duration > MAX_VIDEO_SECONDS + 0.05) end("Videos must be 30 seconds or shorter. Please trim it and try again.");
      else if (Math.max(v.videoWidth, v.videoHeight) > 1920 || Math.min(v.videoWidth, v.videoHeight) > 1088) end("Videos must be 1080p or smaller. Please choose a lower-resolution clip and try again.");
      else end(null);
    };
    v.onerror = function () { end(null); };   // the server checks again
    setTimeout(function () { end(null); }, 4000);
    v.src = url;
  }
  function initForms() {
    $$("[data-gtk-form]", root).forEach(function (form) {
      var kind = form.getAttribute("data-gtk-form");
      var started = $('input[name="started"]', form);
      if (started) started.value = String(Date.now());
      function send() {
        setError(form, "");
        var btn = $(".nb-submit", form);
        if (btn) btn.disabled = true;
        fetch(form.getAttribute("action"), { method: "POST", body: new FormData(form), credentials: "same-origin",
          headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
          .then(function (r) { return r.json().catch(function () { return {}; }); })
          .then(function (d) {
            if (btn) btn.disabled = false;
            if (!d || !d.ok) { setError(form, (d && (d.message || d.error)) || "That could not be saved. Please try again."); return; }
            var box = $('[data-gtk-thanks="' + kind + '"]', root);
            $("[data-gtk-thanks-msg]", box).textContent = d.message || "Thank you!";
            form.reset();
            form.hidden = true;
            box.hidden = false; if (box.focus) box.focus();
            if (started) started.value = String(Date.now());
          })
          .catch(function () { if (btn) btn.disabled = false; setError(form, "We could not reach the site. Please check your connection and try again."); });
      }
      form.addEventListener("submit", function (e) {
        if (!window.fetch || !window.FormData) return;
        e.preventDefault();
        if (!form.checkValidity()) { setError(form, "Please fill in each required field and tick the boxes at the bottom."); if (form.reportValidity) form.reportValidity(); return; }
        var vf = $("[data-gtk-video]", form), file = vf && vf.files && vf.files[0];
        var pf = $("[data-gtk-photo]", form), pfile = pf && pf.files && pf.files[0];
        if (pfile && pfile.size > 8 * 1024 * 1024) { setError(form, "That photo is larger than 8 MB. Please choose a smaller one, or leave the photo out."); return; }
        if (file && file.size > 60 * 1024 * 1024) { setError(form, "That video is larger than 60 MB. Please trim it or record at a lower resolution."); return; }
        checkVideo(file, function (msg) {
          if (msg) { setError(form, msg); return; }
          send();
        });
      });
      var back = $('[data-gtk-thanks="' + kind + '"] a', root);
      if (back) back.addEventListener("click", function () { form.hidden = false; $('[data-gtk-thanks="' + kind + '"]', root).hidden = true; });
    });
  }

  function init() {
    root = document.querySelector("[data-gtk-page]");
    if (!root) return;
    list = $("[data-gtk-list]", root);
    $$("[data-gtk-town-btn]", root).forEach(function (b) {
      b.addEventListener("click", function () { town = b.getAttribute("data-gtk-town-btn"); press("data-gtk-town-btn", town); apply(); });
    });
    var reset = $("[data-gtk-reset]", root);
    if (reset) reset.addEventListener("click", resetAll);
    initSearch();
    initForms();
    bindCards();
    apply();
    openFromHash(true);
    window.addEventListener("hashchange", function () { openFromHash(true); });
    load();
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
