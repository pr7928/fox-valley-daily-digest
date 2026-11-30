/* What's Being Built? (/building/): Leaflet map + clustered pins, filter chips kept
   in sync with the project list, and the per-pin "Snap a Photo / Submit an Update"
   form. Every reader update is held for review on the server. */
(function () {
  "use strict";
  var root = document.documentElement;
  root.classList.add("js");
  var dataEl = document.getElementById("bld-data");
  if (!dataEl) return;
  var DATA;
  try { DATA = JSON.parse(dataEl.textContent); } catch (e) { return; }
  var projects = DATA.projects || [];
  var CATS = DATA.cats || {};
  var CITIES = DATA.cities || {};
  var byId = {};
  projects.forEach(function (p) { byId[p.id] = p; });
  var updates = groupUpdates(DATA.updates || []);
  var state = { cat: "all", city: "all" };
  var map = null, cluster = null, markers = {};
  var PHOTO_RE = /^\/images\/building\/[a-f0-9]{16}(?:-thumb)?\.(?:webp|jpg)$/;

  function $(sel, ctx) { return (ctx || document).querySelector(sel); }
  function $$(sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); }
  function el(tag, attrs, kids) {
    var n = document.createElement(tag);
    if (attrs) Object.keys(attrs).forEach(function (k) {
      if (k === "text") n.textContent = attrs[k];
      else if (k === "class") n.className = attrs[k];
      else n.setAttribute(k, attrs[k]);
    });
    (kids || []).forEach(function (c) { if (c) n.appendChild(typeof c === "string" ? document.createTextNode(c) : c); });
    return n;
  }
  function fmtDate(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || "");
    if (!m) return "";
    var months = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
    return months[+m[2] - 1] + " " + (+m[3]) + ", " + m[1];
  }
  function groupUpdates(list) {
    var g = {};
    (list || []).forEach(function (u) {
      if (!u || !byId[u.project_id]) return;
      (g[u.project_id] = g[u.project_id] || []).push(u);
    });
    return g;
  }
  function chips(p) {
    var c = CATS[p.category] || {};
    return [
      el("span", { "class": "bld-chip bld-chip--" + p.category }, [el("span", { "class": "bld-chip__dot", "aria-hidden": "true", text: c.short || "" }), c.label || ""]),
      el("span", { "class": "bld-chip bld-chip--city", text: CITIES[p.city] || "" })
    ];
  }
  function sourceLinks(p) {
    var frag = el("span");
    frag.appendChild(document.createTextNode("Source: "));
    (p.sources || []).forEach(function (s, i) {
      if (i) frag.appendChild(document.createTextNode(" · "));
      frag.appendChild(el("a", { href: s.url, target: "_blank", rel: "noopener noreferrer", text: s.name }));
    });
    return frag;
  }
  function photoOf(u) {
    var ph = u && u.photo;
    if (!ph || !PHOTO_RE.test(ph.src || "") || !PHOTO_RE.test(ph.thumb || "")) return null;
    return ph;
  }

  /* ---------------------------------------------------------------- map */
  function pinIcon(p) {
    var c = CATS[p.category] || {};
    return L.divIcon({
      className: "bld-pin bld-pin--" + p.category + (p.approx ? " bld-pin--approx" : ""),
      html: '<span style="--cat:' + (c.color || "#0B3D5C") + '"><b>' + (c.short || "") + "</b></span>",
      iconSize: [44, 44], iconAnchor: [22, 42], popupAnchor: [0, -38]
    });
  }
  function popupContent(p) {
    var box = el("div", { "class": "bld-pop" });
    box.appendChild(el("p", { "class": "bld-pop__chips" }, chips(p)));
    box.appendChild(el("h3", { "class": "bld-pop__name", text: p.name }));
    box.appendChild(el("p", { "class": "bld-pop__addr", text: p.address + (p.approx ? " (approximate location)" : "") }));
    box.appendChild(el("p", { "class": "bld-pop__status" }, [el("strong", { text: "Status: " }), p.status]));
    box.appendChild(el("p", { "class": "bld-pop__summary", text: p.summary }));
    box.appendChild(el("p", { "class": "bld-pop__meta" }, ["Updated " + fmtDate(p.updated) + " · ", sourceLinks(p)]));
    var ups = updates[p.id] || [];
    if (ups.length) {
      var u = ups[0], ph = photoOf(u);
      var upd = el("div", { "class": "bld-pop__upd" });
      if (ph) upd.appendChild(el("a", { href: ph.src, target: "_blank", rel: "noopener noreferrer" }, [el("img", { src: ph.thumb, alt: "Reader photo of " + p.name, loading: "lazy" })]));
      if (u.note) upd.appendChild(el("span", { text: u.note + " " }));
      upd.appendChild(el("span", { "class": "bld-upd__by", text: "Reader update from " + u.name + ", " + fmtDate(u.submitted || u.date) + (ups.length > 1 ? " · " + (ups.length - 1) + " more in the list" : "") }));
      box.appendChild(upd);
    }
    var actions = el("p", { "class": "bld-pop__actions" }, [
      el("a", { "class": "bld-btn bld-btn--gold", href: "?project=" + encodeURIComponent(p.id) + "#update", "data-update": p.id, text: "Snap a Photo / Submit an Update" }),
      el("a", { "class": "bld-btn bld-btn--ghost", href: "#p-" + p.id, "data-details": p.id, text: "See Details in the List" })
    ]);
    box.appendChild(actions);
    return box;
  }

  function initMap() {
    var mapEl = document.getElementById("bld-map");
    if (!mapEl || !window.L || !L.markerClusterGroup) return;
    map = L.map(mapEl, { scrollWheelZoom: false, zoomSnap: 0.5, attributionControl: true });
    // Touch taps can deliver a late "click" to the map after the popup auto-pans, which would
    // close the popup the reader just opened. Popups ignore map clicks for a moment after opening.
    var openedAt = 0;
    map.on("popupopen", function () { openedAt = Date.now(); });
    map.on("popupclose", function () { popupId = ""; });
    map.on("click", function () { if (Date.now() - openedAt > 600) map.closePopup(); });
    map.attributionControl.setPrefix('<a href="https://leafletjs.com/" target="_blank" rel="noopener noreferrer">Leaflet</a>');
    L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
      maxZoom: 19, minZoom: 10,
      attribution: '© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors'
    }).addTo(map);
    cluster = L.markerClusterGroup({
      showCoverageOnHover: false, maxClusterRadius: 38, spiderfyOnMaxZoom: true, zoomToBoundsOnClick: true,
      iconCreateFunction: function (c) {
        var n = c.getChildCount();
        return L.divIcon({ className: "bld-cluster", html: "<div><span>" + n + "</span></div>", iconSize: [44, 44], iconAnchor: [22, 22] });
      }
    });
    projects.forEach(function (p) {
      var m = L.marker([p.lat, p.lng], { icon: pinIcon(p), title: p.name + " (" + ((CATS[p.category] || {}).label || "") + ", " + (CITIES[p.city] || "") + ")", alt: p.name, riseOnHover: true, keyboard: true });
      // Open popups ourselves (no toggle): touch browsers can send two clicks for one tap,
      // and Leaflet's bound popups would open and immediately close again.
      m.on("click keypress", function (e) {
        if (e.type === "keypress" && e.originalEvent && e.originalEvent.key !== "Enter") return;
        openPopupFor(p);
      });
      markers[p.id] = m;
    });
    map.addLayer(cluster);
    applyFilters(true);
    // Scroll-wheel zoom only after the reader clicks or focuses the map, so the page scrolls normally.
    var hint = el("div", { "class": "bld-map__hint", "aria-hidden": "true", text: "Click the map to zoom with your scroll wheel" });
    mapEl.appendChild(hint);
    var hintTimer;
    mapEl.addEventListener("wheel", function () {
      if (map.scrollWheelZoom.enabled()) return;
      hint.classList.add("is-on");
      clearTimeout(hintTimer);
      hintTimer = setTimeout(function () { hint.classList.remove("is-on"); }, 1400);
    }, { passive: true });
    map.on("click focus", function () { map.scrollWheelZoom.enable(); hint.classList.remove("is-on"); });
    mapEl.addEventListener("mouseleave", function () { map.scrollWheelZoom.disable(); });
    window.addEventListener("resize", debounce(function () { map.invalidateSize(); }, 150));
    $$(".bld-card [data-show]").forEach(function (b) { b.hidden = false; });
  }
  var popup = null, popupId = "";
  function openPopupFor(p) {
    var m = markers[p.id];
    if (!map || !m) return;
    if (popup && popupId === p.id && map.hasLayer(popup)) return;
    var h = map.getSize().y;
    popup = L.popup({ maxWidth: 320, maxHeight: Math.max(220, h - 96), autoPanPadding: [12, 48], closeButton: true, closeOnClick: false, offset: [0, -34] })
      .setLatLng(m.getLatLng()).setContent(popupContent(p)).openOn(map);
    popupId = p.id;
    highlight(p.id, false);
  }
  function debounce(fn, ms) { var t; return function () { clearTimeout(t); t = setTimeout(fn, ms); }; }

  function fitTo(list) {
    if (!map || !list.length) return;
    var b = L.latLngBounds(list.map(function (p) { return [p.lat, p.lng]; }));
    map.fitBounds(b.pad(0.08), { maxZoom: 15, animate: false, padding: [24, 24] });
  }

  function highlight(id, scroll) {
    $$(".bld-card.is-active").forEach(function (c) { c.classList.remove("is-active"); });
    var card = document.getElementById("p-" + id);
    if (card) {
      card.classList.add("is-active");
      if (scroll) card.scrollIntoView({ behavior: "smooth", block: "center" });
    }
  }

  function showOnMap(id) {
    var m = markers[id];
    if (!map || !m) return;
    var mapEl = document.getElementById("bld-map");
    mapEl.scrollIntoView({ behavior: "smooth", block: "center" });
    if (!cluster.hasLayer(m)) { state.cat = "all"; state.city = "all"; syncChips(); applyFilters(false); }
    setTimeout(function () {
      cluster.zoomToShowLayer(m, function () { openPopupFor(byId[id]); });
    }, 250);
  }

  /* ---------------------------------------------------------------- filters + list */
  function matches(p) {
    return (state.cat === "all" || p.category === state.cat) && (state.city === "all" || p.city === state.city);
  }
  function syncChips() {
    $$(".bld-filter").forEach(function (b) {
      b.setAttribute("aria-pressed", String(state[b.getAttribute("data-filter")] === b.getAttribute("data-value")));
    });
  }
  function applyFilters(fit) {
    var shown = projects.filter(matches);
    $$(".bld-card").forEach(function (c) {
      var p = byId[c.getAttribute("data-id")];
      c.hidden = !(p && matches(p));
    });
    var empty = $(".bld-empty");
    if (empty) empty.hidden = shown.length > 0;
    var res = document.getElementById("bld-results");
    if (res) {
      var bits = [];
      if (state.cat !== "all") bits.push((CATS[state.cat] || {}).label);
      if (state.city !== "all") bits.push("in " + CITIES[state.city]);
      res.textContent = shown.length + " project" + (shown.length === 1 ? "" : "s") + (bits.length ? " · " + bits.join(" ") : " across Batavia, Geneva, and St. Charles");
    }
    if (cluster) {
      cluster.clearLayers();
      cluster.addLayers(shown.map(function (p) { return markers[p.id]; }));
      if (fit !== false) fitTo(shown.length ? shown : projects);
    }
  }
  function initFilters() {
    var box = $(".bld-filters");
    if (!box) return;
    box.hidden = false;
    box.addEventListener("click", function (e) {
      var b = e.target.closest(".bld-filter");
      if (!b) return;
      state[b.getAttribute("data-filter")] = b.getAttribute("data-value");
      syncChips();
      if (map) map.closePopup();
      applyFilters(true);
    });
  }

  function renderCardUpdates() {
    projects.forEach(function (p) {
      var card = document.getElementById("p-" + p.id);
      if (!card) return;
      var old = $(".bld-card__updates", card);
      var ups = updates[p.id] || [];
      if (!ups.length) { if (old) old.remove(); return; }
      var list = el("ul", { "class": "bld-upd-list" });
      ups.slice(0, 6).forEach(function (u) {
        var ph = photoOf(u);
        var li = el("li", { "class": "bld-upd" });
        if (ph) li.appendChild(el("a", { "class": "bld-upd__img", href: ph.src, target: "_blank", rel: "noopener noreferrer" }, [el("img", { src: ph.thumb, alt: "Reader photo of this project", loading: "lazy", width: "96", height: "72" })]));
        li.appendChild(el("span", { "class": "bld-upd__text" }, [
          u.note ? el("span", { "class": "bld-upd__note", text: u.note }) : null,
          el("span", { "class": "bld-upd__by", text: u.name + " · " + fmtDate(u.submitted || u.date) })
        ]));
        list.appendChild(li);
      });
      var box = el("div", { "class": "bld-card__updates" }, [el("p", { "class": "bld-card__updates-title", text: "Reader Updates" }), list]);
      if (old) old.replaceWith(box);
      else card.insertBefore(box, $(".bld-card__actions", card));
    });
  }
  function loadLiveUpdates() {
    if (!window.fetch) return;
    fetch("/data/building-updates.json", { credentials: "same-origin", cache: "no-store" })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d || !Array.isArray(d.items)) return;
        updates = groupUpdates(d.items);
        renderCardUpdates();
      })
      .catch(function () {});
  }

  /* ---------------------------------------------------------------- update form */
  var wrap = document.getElementById("bld-update");
  var panel = wrap && $(".bld-update__panel", wrap);
  var form = wrap && $(".bld-form", wrap);
  var closeBtn = wrap && $(".bld-update__close", wrap);
  var lastFocus = null;

  function setProject(id) {
    if (!form) return;
    var sel = form.elements.project_id;
    if (id && byId[id]) sel.value = id;
    var forP = $(".bld-update__for", wrap);
    var p = byId[sel.value];
    if (forP) {
      forP.hidden = !p;
      if (p) $("[data-project-name]", forP).textContent = p.name + ", " + (CITIES[p.city] || "");
    }
  }
  function openForm(id, opener) {
    if (!wrap) return;
    resetDone();
    setProject(id);
    lastFocus = opener || document.activeElement;
    if (map) map.closePopup();
    wrap.classList.add("is-modal");
    root.classList.add("bld-modal-open");
    panel.setAttribute("aria-modal", "true");
    closeBtn.hidden = false;
    panel.scrollTop = 0;
    setTimeout(function () { panel.focus(); }, 30);
  }
  function closeForm() {
    if (!wrap || !wrap.classList.contains("is-modal")) return;
    wrap.classList.remove("is-modal");
    root.classList.remove("bld-modal-open");
    panel.setAttribute("aria-modal", "false");
    closeBtn.hidden = true;
    if (lastFocus && document.contains(lastFocus)) { try { lastFocus.focus({ preventScroll: true }); } catch (e) { lastFocus.focus(); } }
    lastFocus = null;
  }
  function resetDone() {
    if (!form) return;
    var done = $(".bld-done", wrap);
    if (done && !done.hidden) { done.hidden = true; form.hidden = false; }
  }

  function initForm() {
    if (!form) return;
    var startedSet = false;
    function markStart() {
      if (startedSet) return;
      startedSet = true;
      form.elements.started.value = String(Date.now());
    }
    form.addEventListener("focusin", markStart);
    form.addEventListener("pointerdown", markStart);
    form.elements.project_id.addEventListener("change", function () { setProject(); });

    var note = form.elements.note, counter = $("[data-count]", form);
    function count() { if (counter) counter.textContent = String(note.value.length); }
    note.addEventListener("input", count); count();

    var file = form.elements.photo, preview = $(".bld-preview", form), errBox = $(".bld-form__error", form);
    var objUrl = null;
    function showErr(msg) { errBox.textContent = msg; errBox.hidden = !msg; if (msg) errBox.scrollIntoView({ block: "nearest" }); }
    file.addEventListener("change", function () {
      if (objUrl) { URL.revokeObjectURL(objUrl); objUrl = null; }
      var f = file.files && file.files[0];
      if (!f) { preview.hidden = true; return; }
      if (f.size > 10485760) { showErr("That photo is over 10 MB. Please choose a smaller one."); file.value = ""; preview.hidden = true; return; }
      showErr("");
      var img = $("img", preview);
      if (/^image\/(jpeg|png|webp|gif)$/.test(f.type)) {
        objUrl = URL.createObjectURL(f);
        img.src = objUrl; img.hidden = false;
      } else { img.removeAttribute("src"); img.hidden = true; }
      preview.hidden = false;
    });
    $(".bld-preview__clear", form).addEventListener("click", function () {
      file.value = ""; preview.hidden = true;
      if (objUrl) { URL.revokeObjectURL(objUrl); objUrl = null; }
      file.focus();
    });

    form.addEventListener("submit", function (e) {
      e.preventDefault();
      var el_ = form.elements;
      var hasPhoto = el_.photo.files && el_.photo.files.length > 0;
      var msg = "";
      if (!el_.project_id.value) msg = "Please choose which project your update is about.";
      else if (!hasPhoto && el_.note.value.trim().length < 10) msg = "Please add a photo or a short note (at least 10 characters) about what you saw.";
      else if (el_.name.value.trim().length < 2) msg = "Please add your name or initials so we can credit you.";
      else if (!el_.email.value.trim() || !el_.email.checkValidity()) msg = "Please enter a valid email address. It stays private and is never published.";
      else if (!el_.consent.checked) msg = "Please confirm you took the photo (or saw this yourself) and that we may publish it after review.";
      if (msg) {
        showErr(msg);
        var bad = !el_.project_id.value ? el_.project_id : (!hasPhoto && el_.note.value.trim().length < 10) ? el_.note : el_.name.value.trim().length < 2 ? el_.name : (!el_.email.value.trim() || !el_.email.checkValidity()) ? el_.email : el_.consent;
        bad.focus();
        return;
      }
      showErr("");
      var btn = $(".bld-submit", form), label = btn.textContent;
      btn.disabled = true; btn.textContent = hasPhoto ? "Uploading Your Photo…" : "Sending…";
      fetch(form.getAttribute("action") || "/api/building.php", {
        method: "POST", body: new FormData(form), credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
      })
        .then(function (r) { return r.json().catch(function () { return { ok: false, message: r.status === 413 ? "That photo is too large. Please send one under 10 MB." : "Something went wrong. Please try again." }; }); })
        .then(function (d) {
          if (!d || !d.ok) { showErr((d && (d.message || d.error)) || "Something went wrong. Please try again."); return; }
          var keep = el_.project_id.value;
          form.reset(); count(); preview.hidden = true; startedSet = false;
          el_.project_id.value = keep;
          form.hidden = true;
          var done = $(".bld-done", wrap);
          $("[data-done-msg]", done).textContent = d.message || "Thanks! Your update is in our review queue.";
          done.hidden = false;
          $(".bld-done__again", done).focus();
        })
        .catch(function () { showErr("We couldn’t reach the server. Check your connection and try again."); })
        .then(function () { btn.disabled = false; btn.textContent = label; });
    });
    $(".bld-done__again", wrap).addEventListener("click", function () { resetDone(); form.elements.note.focus(); });

    closeBtn.addEventListener("click", closeForm);
    wrap.addEventListener("click", function (e) { if (e.target === wrap) closeForm(); });
    document.addEventListener("keydown", function (e) {
      if (!wrap.classList.contains("is-modal")) return;
      if (e.key === "Escape") { e.preventDefault(); closeForm(); return; }
      if (e.key === "Tab") {
        var f = $$('button:not([hidden]):not([disabled]), [href], input:not([type=hidden]):not([tabindex="-1"]), select, textarea', panel)
          .filter(function (n) { return n.offsetParent !== null; });
        if (!f.length) return;
        var first = f[0], last = f[f.length - 1];
        if (e.shiftKey && (document.activeElement === first || document.activeElement === panel)) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
      }
    });
  }

  /* ---------------------------------------------------------------- wiring */
  document.addEventListener("click", function (e) {
    var t = e.target.closest("[data-update],[data-show],[data-details]");
    if (!t) return;
    if (t.hasAttribute("data-update")) { e.preventDefault(); openForm(t.getAttribute("data-update"), t); }
    else if (t.hasAttribute("data-show")) { e.preventDefault(); showOnMap(t.getAttribute("data-show")); }
    else if (t.hasAttribute("data-details")) { e.preventDefault(); var id = t.getAttribute("data-details"); if (map) map.closePopup(); highlight(id, true); var c = document.getElementById("p-" + id); if (c) { var b = $("[data-update]", c); if (b) setTimeout(function () { b.focus({ preventScroll: true }); }, 400); } }
  });

  function start() {
    initFilters();
    initMap();
    initForm();
    loadLiveUpdates();
    var params = new URLSearchParams(location.search);
    if (params.get("sent") === "1") { var th = document.getElementById("thanks"); if (th) th.hidden = false; }
    var pid = params.get("project");
    if (pid && byId[pid]) {
      setProject(pid);
      if (location.hash === "#update") openForm(pid, null);
    }
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start);
  else start();
})();
