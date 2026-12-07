/* Fox Valley Daily Digest: Community Board (/community/).
   Tabs (deep-linkable: #shout-outs, #milestones, #pets, #need-a-babysitter (tab: Babysitters & Nannies; also #home-from-college), #help-a-neighbor, #volunteer (js/volunteer.js); the Need a Babysitter or Nanny? panel is js/babysitter.js + js/college-sitter.js, the Help a Neighbor panel is js/help-neighbor.js), the lost-pet
   map, forms, relay messages, click-to-reveal email, and reports.
   The daily build bakes the posts into the page; this refreshes them from
   /data/neighbors.json so new pet posts appear right away. Text only, all escaped. */
(function () {
  "use strict";
  var TABS = ["shout-outs", "milestones", "pets", "need-a-babysitter", "help-a-neighbor", "volunteer"];
  var BOARD_TAB = { shoutout: "shout-outs", pet: "pets", milestone: "milestones" };
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var SPECIES = { dog: "Dog", cat: "Cat", bird: "Bird", rabbit: "Rabbit", other: "Other" };
  var MILESTONES = { birthday: "Birthday", anniversary: "Anniversary", graduation: "Graduation", "new-baby": "New Baby", "eagle-scout": "Eagle Scout", other: "Other" };
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  var items = [];
  var map = null, markers = null, petFilter = "all";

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
  function safeVideo(u) { return /^\/images\/neighbors\/video\/\d+(?:-poster\.jpg|\.mp4)$/.test(u || "") ? u : ""; }
  function safePhoto(u) { return /^\/images\/neighbors\/\d+(?:-thumb)?\.(?:webp|jpg)$/.test(u || "") ? u : ""; }

  /* ---------- tabs ---------- */
  function tabFromHash() {
    var h = (location.hash || "").replace(/^#/, "");
    if (h === "photos" || h === "panel-photos") {
      location.replace("../photos/");
      return null;
    }
    if (TABS.indexOf(h) >= 0) return h;
    if (h === "post-pet") return "pets";
    if (h === "post-shout-out") return "shout-outs";
    if (h === "post-milestone") return "milestones";
    if (h === "post-babysitter" || h === "bs-sitters" || h === "bs-safety" || h === "bs-working-minors" || h === "bs-report-concern" || /^bs-\d+$/.test(h) ||
        h === "home-from-college" || h === "post-college-sitter" || h === "cs-sitters" || /^cs-\d+$/.test(h)) return "need-a-babysitter";
    if (h === "post-volunteer-need" || /^vl-/.test(h)) return "volunteer";
    if (h === "post-help-request" || h === "post-help-offer" || h === "hn-requests" || h === "hn-offers" || /^hn-\d+$/.test(h)) return "help-a-neighbor";
    var m = /^nb-(\d+)$/.exec(h);
    if (m) {
      var el = document.getElementById(h);
      if (el) return BOARD_TAB[el.getAttribute("data-board")] || TABS[0];
    }
    return null;
  }
  function show(tab, focus) {
    $$("[data-nb-tab]").forEach(function (a) {
      var on = a.getAttribute("data-nb-tab") === tab;
      a.setAttribute("aria-selected", on ? "true" : "false");
      a.setAttribute("tabindex", on ? "0" : "-1");
      if (on && focus) a.focus();
    });
    $$("[data-nb-panel]").forEach(function (p) { p.hidden = p.getAttribute("data-nb-panel") !== tab; });
    if (tab === "pets") initMap();
  }
  function initTabs() {
    document.documentElement.classList.add("nb-js");
    var tabs = $$("[data-nb-tab]");
    tabs.forEach(function (a, i) {
      a.addEventListener("click", function (e) {
        e.preventDefault();
        var t = a.getAttribute("data-nb-tab");
        show(t, false);
        if (history.replaceState) history.replaceState(null, "", "#" + t);
      });
      a.addEventListener("keydown", function (e) {
        var k = e.key, n = null;
        if (k === "ArrowRight" || k === "Right") n = (i + 1) % tabs.length;
        else if (k === "ArrowLeft" || k === "Left") n = (i - 1 + tabs.length) % tabs.length;
        else if (k === "Home") n = 0;
        else if (k === "End") n = tabs.length - 1;
        if (n === null) return;
        e.preventDefault();
        var t = tabs[n].getAttribute("data-nb-tab");
        show(t, true);
        if (history.replaceState) history.replaceState(null, "", "#" + t);
      });
    });
    var start = tabFromHash() || TABS[0];
    show(start, false);
    if (TABS.indexOf((location.hash || "").replace(/^#/, "")) >= 0) scrollToTabs();
    openFormFromHash();
    window.addEventListener("hashchange", function () {
      var t = tabFromHash();
      if (t) { show(t, false); if (TABS.indexOf(location.hash.slice(1)) >= 0) scrollToTabs(); openFormFromHash(); }
    });
  }
  // A deep link like /community/#pets lands with the tab bar in view, not under the header.
  function scrollToTabs() {
    var bar = $(".nb-tabs"), hdr = $(".site-header");
    if (!bar) return;
    var go = function () {
      var y = bar.getBoundingClientRect().top + (window.pageYOffset || 0) - (hdr ? hdr.offsetHeight : 64) - 12;
      window.scrollTo(0, Math.max(0, y));
    };
    setTimeout(go, 0);
    window.addEventListener("load", go);
  }
  function openFormFromHash() {
    var h = (location.hash || "").replace(/^#/, "");
    if (/^post-/.test(h)) {
      var d = document.getElementById(h);
      if (d) { d.open = true; setTimeout(function () { d.scrollIntoView({ block: "start" }); }, 30); }
    } else if (/^nb-\d+$/.test(h)) {
      var c = document.getElementById(h);
      if (c) setTimeout(function () { c.scrollIntoView({ block: "center" }); c.classList.add("nb-card--hl"); }, 60);
    }
  }

  /* ---------- cards (keep in step with card_html() in neighbors.py) ---------- */
  function card(it) {
    var board = it.board || "", id = esc(it.id), city = CITIES[it.city] || "";
    var chips = [];
    if (board === "pet") {
      chips.push('<span class="nb-chip nb-chip--' + esc(it.kind) + '">' + (it.kind === "lost" ? "Lost" : "Found") + " " + esc(SPECIES[it.species] || "Pet") + "</span>");
      if (it.reunited) chips.push('<span class="nb-chip nb-chip--reunited">Reunited</span>');
    } else if (board === "milestone") {
      chips.push('<span class="nb-chip">' + esc(MILESTONES[it.kind] || "Milestone") + "</span>");
    } else {
      chips.push('<span class="nb-chip">Shout-Out</span>');
    }
    if (city) chips.push('<span class="nb-chip nb-chip--city">' + esc(city) + "</span>");
    var title = esc(it.title || "");
    if (board === "shoutout") title = "Thank You, " + title;
    var fig = "", ph = it.photo || null;
    if (ph && safePhoto(ph.thumb)) {
      var full = safePhoto(ph.src) || safePhoto(ph.thumb);
      var alt = String(ph.alt || "").trim() ||
        (board === "shoutout" ? "Photo shared with the Shout-Out for " + (it.title || "this post") : "Photo for " + (it.title || "this post"));
      fig = '<a class="nb-card__photo" href="' + esc(full) + '" target="_blank" rel="noopener noreferrer"><img src="' + esc(safePhoto(ph.thumb)) +
        '" alt="' + esc(alt) + '" loading="lazy" decoding="async" width="' + esc(ph.w || 480) + '" height="' + esc(ph.h || 360) + '"></a>';
    }
    var vd = it.video || null;
    if (vd && safeVideo(vd.src) && safeVideo(vd.poster)) {
      var vw = +vd.w || 16, vh = +vd.h || 9;
      var valt = String(vd.alt || "").trim() || "Video shared with the Shout-Out for " + (it.title || "this post");
      fig += '<div class="nb-card__video" style="aspect-ratio:' + vw + "/" + vh + '"><video controls playsinline preload="none" poster="' + esc(safeVideo(vd.poster)) +
        '" width="' + vw + '" height="' + vh + '" aria-label="' + esc(valt) + '"><source src="' + esc(safeVideo(vd.src)) +
        '" type="video/mp4">Your browser can\u2019t play this video.</video></div>';
    }
    var meta = [];
    if (board === "pet") {
      var seen = pretty(it.seen_date);
      meta.push((it.kind === "lost" ? "Last seen" : "Found") + " near " + esc(it.seen_place || "") + (seen ? " · " + esc(seen) : ""));
    }
    var posted = pretty(it.posted);
    if (posted) meta.push("Posted " + esc(posted));
    var by = it.from ? '<p class="nb-card__from">From ' + esc(it.from) + "</p>" : "";
    var replyHtml = "";
    if (it.reply && typeof it.reply === "object" && String(it.reply.text || "").trim()) {
      var rby = "Paul, Fox Valley Daily Digest";
      replyHtml = '<aside class="nb-card__reply" aria-label="Reply from ' + esc(rby) + '"><p class="nb-card__reply-text">' +
        esc(String(it.reply.text).trim()) + '</p><p class="nb-card__reply-by">\u2014 ' + esc(rby) + "</p></aside>";
    }
    var actions = "";
    if (board === "pet" && !it.reunited) {
      if (it.contact === "phone" && it.phone) {
        var digits = String(it.phone).replace(/\D/g, "").slice(-10);
        actions += '<a class="nb-btn nb-btn--call" href="tel:+1' + esc(digits) + '">Call ' + esc(it.phone) + "</a>";
      } else if (it.contact === "email") {
        actions += '<button class="nb-btn" type="button" data-nb-reveal="' + id + '">Show Email</button>';
      } else {
        actions += '<button class="nb-btn" type="button" data-nb-relay="' + id + '" aria-expanded="false">Message the Owner</button>';
      }
      if (it.photo_pending && !fig) meta.push("Photo coming after review");
    }
    actions += '<form class="nb-report" method="post" action="/api/neighbors.php"><input type="hidden" name="report_id" value="' + id +
      '"><button class="nb-report__btn" type="submit">Report</button></form>';
    return '<article class="nb-card nb-card--' + esc(board) + '" id="nb-' + id + '" data-id="' + id + '" data-board="' + esc(board) +
      '" data-city="' + esc(it.city || "") + '" data-kind="' + esc(it.kind || "") + '">' + fig +
      '<div class="nb-card__body"><p class="nb-card__chips">' + chips.join("") + '</p><h3 class="nb-card__title">' + title + "</h3>" +
      (meta.length ? '<p class="nb-card__meta">' + meta.join(" · ") + "</p>" : "") +
      '<p class="nb-card__msg">' + esc(it.message || "") + "</p>" + by + replyHtml + '<div class="nb-card__actions">' + actions + "</div></div></article>";
  }

  function render() {
    ["shoutout", "pet", "milestone"].forEach(function (b) {
      var list = $('[data-nb-list="' + b + '"]'), empty = $('[data-nb-empty="' + b + '"]'), count = $('[data-nb-count="' + b + '"]');
      if (!list) return;
      var rows = items.filter(function (it) { return it.board === b; });
      rows.sort(function (a, c) {
        if (!!a.reunited !== !!c.reunited) return a.reunited ? 1 : -1;
        return String(c.posted_at || c.posted || "").localeCompare(String(a.posted_at || a.posted || ""));
      });
      list.innerHTML = rows.map(card).join("");
      if (empty) empty.hidden = rows.length > 0;
      if (count) count.textContent = rows.length ? String(rows.length) : "";
    });
    applyFilter();
    drawPins();
  }

  function applyFilter() {
    $$('[data-nb-list="pet"] .nb-card').forEach(function (c) {
      c.hidden = petFilter !== "all" && c.getAttribute("data-kind") !== petFilter;
    });
    $$("[data-nb-filter]").forEach(function (b) { b.setAttribute("aria-pressed", b.getAttribute("data-nb-filter") === petFilter ? "true" : "false"); });
  }

  /* ---------- map ---------- */
  function initMap() {
    if (map || !window.L) return;
    var el = document.getElementById("nb-map");
    if (!el || el.offsetParent === null) return;
    map = L.map(el, { scrollWheelZoom: false, zoomSnap: 0.5, attributionControl: true });
    map.attributionControl.setPrefix('<a href="https://leafletjs.com/" target="_blank" rel="noopener noreferrer">Leaflet</a>');
    L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
      maxZoom: 18,
      attribution: '© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors'
    }).addTo(map);
    map.setView([41.8875, -88.3054], 12);
    if (window.FVDDMapCtrlZoom) FVDDMapCtrlZoom(map, el);
    markers = L.layerGroup().addTo(map);
    drawPins();
  }
  function pin(kind) {
    return L.divIcon({ className: "nb-pin nb-pin--" + (kind === "lost" ? "lost" : "found"),
      html: '<span class="nb-pin__dot" aria-hidden="true"></span>', iconSize: [30, 38], iconAnchor: [15, 36], popupAnchor: [0, -32] });
  }
  function drawPins() {
    if (!map || !markers) return;
    markers.clearLayers();
    var pts = [];
    items.forEach(function (it) {
      if (it.board !== "pet" || it.lat == null || it.lng == null) return;
      if (petFilter !== "all" && it.kind !== petFilter) return;
      var ll = [+it.lat, +it.lng];
      pts.push(ll);
      var label = (it.reunited ? "Reunited: " : (it.kind === "lost" ? "Lost " : "Found ") + (SPECIES[it.species] || "Pet") + ": ") + (it.title || "");
      L.marker(ll, { icon: pin(it.kind), title: label, keyboard: true }).addTo(markers)
        .bindPopup('<strong>' + esc(label) + "</strong><br>" + esc(it.seen_place || "") + (it.pin_kind === "town" ? " (approximate)" : "") +
          '<br><a href="#nb-' + esc(it.id) + '">See the post</a>');
    });
    if (pts.length === 1) map.setView(pts[0], 14);
    else if (pts.length > 1) map.fitBounds(pts, { padding: [28, 28], maxZoom: 14 });
    else map.setView([41.8875, -88.3054], 12);
  }

  /* ---------- forms ---------- */
  function post(form, extra) {
    var fd = new FormData(form);
    if (extra) Object.keys(extra).forEach(function (k) { fd.set(k, extra[k]); });
    return fetch(form.getAttribute("action") || "/api/neighbors.php", {
      method: "POST", body: fd, credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
    }).then(function (r) {
      return r.json().catch(function () {
        return { ok: false, message: r.status === 413 ? "That upload is too large. Photos can be up to 10 MB and videos up to 60 MB (30 seconds or shorter), or send your post without them." : "Something went wrong. Please try again." };
      });
    });
  }
  /* Optional photo (Shout-Outs): same limits and preview as the Reader Photos form. */
  var PHOTO_MAX = 10 * 1024 * 1024;
  function initPhoto(form) {
    var file = $("[data-nb-photo]", form), prev = $("[data-nb-preview]", form);
    if (!file) return;
    var url = null;
    function clear() {
      if (url && window.URL) { URL.revokeObjectURL(url); url = null; }
      if (prev) { prev.hidden = true; var im = $("img", prev); if (im) im.removeAttribute("src"); }
    }
    file.addEventListener("change", function () {
      var e = $(".nb-form__error", form); if (e) e.hidden = true;
      var f = file.files && file.files[0];
      clear();
      if (!f) return;
      if (f.size > PHOTO_MAX) { showError(form, "That photo is larger than 10 MB. Please choose a smaller one."); file.value = ""; return; }
      if (f.type && !/^image\//.test(f.type)) { showError(form, "That file isn’t a photo. Please choose a JPEG, PNG, WebP, or HEIC image."); file.value = ""; return; }
      if (prev && window.URL && /jpe?g|png|webp|gif/i.test(f.type || "")) {
        url = URL.createObjectURL(f);
        $("img", prev).src = url;
        prev.hidden = false;
      }
    });
    form.addEventListener("reset", clear);
  }
  /* Optional video (Shout-Outs): 30 s, 1080p, 60 MB. This is a convenience; the server checks again and is the authority. */
  var VIDEO_MAX_BYTES = 60 * 1024 * 1024, VIDEO_MAX_SECONDS = 30.05, VIDEO_MSG_LONG = "Videos must be 30 seconds or shorter. Please trim it and try again.";
  var VIDEO_MSG_BIG = "Videos must be 1080p or smaller. Please choose a lower-resolution clip and try again.";
  function initVideo(form) {
    var file = $("[data-nb-video]", form), info = $("[data-nb-video-info]", form);
    if (!file) return;
    var url = null, probe = null, seq = 0;
    function say(t) { if (info) { info.textContent = t || ""; info.hidden = !t; } }
    function clear() {
      seq++;
      if (probe) { probe.removeAttribute("src"); try { probe.load(); } catch (x) {} probe = null; }
      if (url && window.URL) { URL.revokeObjectURL(url); url = null; }
      say("");
    }
    function reject(msg) { clear(); file.value = ""; showError(form, msg); }
    file.addEventListener("change", function () {
      var e = $(".nb-form__error", form); if (e) e.hidden = true;
      var f = file.files && file.files[0];
      clear();
      if (!f) return;
      if (f.size > VIDEO_MAX_BYTES) { reject("That video is larger than 60 MB. Please trim it or record at a lower resolution and try again."); return; }
      if ((f.type && !/^video\//.test(f.type)) || (!f.type && !/\.(mp4|mov|webm)$/i.test(f.name || ""))) { reject("That file doesn\u2019t look like a video. Please choose an MP4, MOV, or WebM file."); return; }
      if (!window.URL || !document.createElement("video").canPlayType) return;
      var mine = ++seq;
      url = URL.createObjectURL(f);
      probe = document.createElement("video");
      probe.preload = "metadata"; probe.muted = true; probe.setAttribute("playsinline", "");
      probe.onloadedmetadata = function () {
        if (mine !== seq) return;
        var d = probe.duration, w = probe.videoWidth, h = probe.videoHeight;
        if (isFinite(d) && d > VIDEO_MAX_SECONDS) { reject(VIDEO_MSG_LONG); return; }
        if (w && h && (Math.max(w, h) > 1920 || Math.min(w, h) > 1088)) { reject(VIDEO_MSG_BIG); return; }
        if (isFinite(d)) say("Video ready: " + Math.round(d) + " seconds" + (w && h ? ", " + w + " \u00d7 " + h : "") + ".");
        if (url && window.URL) { URL.revokeObjectURL(url); url = null; }
      };
      probe.onerror = function () { /* the browser can't preview this format; the server will check it */ };
      probe.src = url;
    });
    form.addEventListener("reset", clear);
  }
  function showError(form, msg) {
    var e = $(".nb-form__error", form);
    if (e) { e.textContent = msg; e.hidden = false; e.focus && e.setAttribute("tabindex", "-1"); }
  }
  function initForms() {
    $$("[data-nb-form]").forEach(function (form) {
      var started = $('input[name="started"]', form);
      if (started) started.value = String(Date.now());
      initPhoto(form);
      initVideo(form);
      var contact = $("[data-nb-contact]", form), phone = $("[data-nb-phone]", form);
      if (contact && phone) {
        var sync = function () { phone.hidden = contact.value !== "phone"; $("input", phone).required = contact.value === "phone"; };
        contact.addEventListener("change", sync); sync();
      }
      form.addEventListener("submit", function (e) {
        if (!window.fetch || !window.FormData) return;
        e.preventDefault();
        if (form.checkValidity && !form.checkValidity()) { form.reportValidity && form.reportValidity(); return; }
        var btn = $(".nb-submit", form), label = btn ? btn.textContent : "";
        var vf = $("[data-nb-video]", form);
        if (btn) { btn.disabled = true; btn.textContent = vf && vf.files && vf.files.length ? "Uploading Video…" : "Sending…"; }
        post(form).then(function (d) {
          if (btn) { btn.disabled = false; btn.textContent = label; }
          if (!d || !d.ok) { showError(form, (d && d.message) || "Please check your post and try again."); return; }
          var t = $(".nb-thanks");
          var live = d.state === "published" && /Shout-Out is live/i.test(d.message || "");
          $("[data-nb-thanks-label]", t).textContent = live ? "Your Shout-Out Is Live!" : (d.state === "published" ? "Posted" : "Received");
          $("[data-nb-thanks-msg]", t).textContent = d.message || "";
          var linkRow = $("[data-nb-thanks-link]", t), a = $("[data-nb-reunite]", t);
          if (d.reunite_url) { a.href = d.reunite_url; a.textContent = d.reunite_url; linkRow.hidden = false; } else { linkRow.hidden = true; }
          form.reset();
          if (started) started.value = String(Date.now());
          var wrap = form.closest("details");
          if (wrap) wrap.open = false;
          var panel = form.closest("[data-nb-panel]");
          panel.appendChild(t);
          t.hidden = false; t.focus();
          if (d.state === "published") load();
        }).catch(function () {
          if (btn) { btn.disabled = false; btn.textContent = label; }
          showError(form, "Your post could not be sent just now. Please try again shortly.");
        });
      });
    });
    var again = $("[data-nb-again]");
    if (again) again.addEventListener("click", function () {
      var t = $(".nb-thanks"); t.hidden = true;
      var d = t.closest("[data-nb-panel]") && $("details", t.closest("[data-nb-panel]"));
      if (d) { d.open = true; var f = $("input:not([type=hidden]), select, textarea", d); if (f) f.focus(); }
    });
  }

  /* ---------- card actions ---------- */
  function initActions() {
    document.addEventListener("click", function (e) {
      var t = e.target;
      var f = t.closest && t.closest("[data-nb-filter]");
      if (f) { petFilter = f.getAttribute("data-nb-filter"); applyFilter(); drawPins(); return; }
      var rv = t.closest && t.closest("[data-nb-reveal]");
      if (rv) {
        rv.disabled = true;
        var fd = new FormData(); fd.set("reveal_id", rv.getAttribute("data-nb-reveal"));
        fetch("/api/neighbors.php", { method: "POST", body: fd, credentials: "same-origin", headers: { Accept: "application/json" } })
          .then(function (r) { return r.json(); })
          .then(function (d) {
            if (d && d.ok && d.email) {
              var a = document.createElement("a");
              a.className = "nb-btn nb-btn--call"; a.href = "mailto:" + d.email; a.textContent = d.email;
              rv.parentNode.replaceChild(a, rv);
            } else { rv.textContent = "Email Not Available"; }
          }).catch(function () { rv.disabled = false; });
        return;
      }
      var rl = t.closest && t.closest("[data-nb-relay]");
      if (rl) {
        var cardEl = rl.closest(".nb-card"), open = $(".nb-relay", cardEl);
        if (open) { open.parentNode.removeChild(open); rl.setAttribute("aria-expanded", "false"); return; }
        var tpl = document.getElementById("nb-relay-tpl");
        var node = tpl && tpl.content ? tpl.content.firstElementChild.cloneNode(true) : null;
        if (!node) return;
        $('input[name="relay_id"]', node).value = rl.getAttribute("data-nb-relay");
        $(".nb-card__body", cardEl).appendChild(node);
        rl.setAttribute("aria-expanded", "true");
        var first = $("input[name=name]", node); if (first) first.focus();
        node.addEventListener("submit", function (ev) {
          ev.preventDefault();
          if (node.checkValidity && !node.checkValidity()) { node.reportValidity && node.reportValidity(); return; }
          post(node).then(function (d) {
            if (!d || !d.ok) { showError(node, (d && d.message) || "Please check your message."); return; }
            node.innerHTML = '<p class="nb-relay__done" role="status">' + esc(d.message || "Thanks! Your message was received.") + "</p>";
          });
        });
      }
    });
    document.addEventListener("submit", function (e) {
      var form = e.target;
      if (!form.classList || !form.classList.contains("nb-report") || !window.fetch) return;
      e.preventDefault();
      if (!window.confirm("Report this post for review? It will be hidden until we check it.")) return;
      post(form).then(function () {
        var c = form.closest(".nb-card");
        if (c) c.innerHTML = '<div class="nb-card__body"><p class="nb-card__msg">Thanks. We’ll review this post.</p></div>';
      });
    });
  }

  /* ---------- data ---------- */
  function load() {
    if (!window.fetch) return;
    fetch("/data/neighbors.json?t=" + Date.now(), { cache: "no-store" })
      .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function (d) { if (d && Array.isArray(d.items)) { items = d.items; render(); } })
      .catch(function () {});
  }

  function init() {
    try { items = (JSON.parse(($("#nb-data") || {}).textContent || "{}").items) || []; } catch (e) { items = []; }
    initTabs();
    initForms();
    initActions();
    applyFilter();
    load();
    window.addEventListener("load", function () { if (!$('[data-nb-panel="pets"]').hidden) initMap(); });
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
