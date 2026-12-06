/* Holiday Lights map (/holiday-lights/). Leaflet + markercluster, same OpenStreetMap tiles and touch behavior as the
   Events Map. Filters by holiday and town act instantly and keep the map and list in sync. Only the current season's
   displays show. Street-only listings are a general-area circle. "Plan a Route" builds a Google Maps directions link
   (max 10 stops). Text only, all escaped. ES5 for older iOS Safari. No smooth scroll. */
(function () {
  "use strict";
  var root = document.getElementById("hl-app");
  if (!root) return;

  var TOWNS = { "batavia": "Batavia", "geneva": "Geneva", "st-charles": "St. Charles" };
  var TOWN_COLOR = { "batavia": "#0B6E6B", "geneva": "#8B3044", "st-charles": "#1B4F91" };
  var HOL_COLOR = { christmas: "#B3202A", halloween: "#D9731A" };
  var PHOTO_RE = /^\/images\/holiday-lights\/[a-f0-9]{16}(-thumb)?\.(webp|jpg)$/;
  var MAX_STOPS = 10, AREA_RADIUS = 200;
  var MONTHS = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];

  function $(sel, ctx) { return (ctx || root).querySelector(sel); }
  function $$(sel, ctx) { return Array.prototype.slice.call((ctx || root).querySelectorAll(sel)); }
  function el(tag, attrs, kids) {
    var n = document.createElement(tag), k;
    if (attrs) for (k in attrs) {
      if (!Object.prototype.hasOwnProperty.call(attrs, k) || attrs[k] == null || attrs[k] === false) continue;
      if (k === "text") n.textContent = attrs[k];
      else if (k === "class") n.className = attrs[k];
      else n.setAttribute(k, attrs[k] === true ? "" : attrs[k]);
    }
    (kids || []).forEach(function (c) { if (c) n.appendChild(typeof c === "string" ? document.createTextNode(c) : c); });
    return n;
  }
  function pad(n) { return (n < 10 ? "0" : "") + n; }

  /* ---------- data and seasons ---------- */
  var DATA = { config: { seasons: {} }, items: [] };
  try { DATA = JSON.parse(document.getElementById("hl-data").textContent); } catch (e) { /* page still works with no data */ }
  var CFG = DATA.config || { seasons: {} };
  var SEASONS = CFG.seasons || {};
  var COMMUNITY_LIVE = null;

  function chicagoToday() {
    try {
      var p = {};
      new Intl.DateTimeFormat("en-US", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(new Date())
        .forEach(function (x) { p[x.type] = x.value; });
      return p.year + "-" + p.month + "-" + p.day;
    } catch (e) { var d = new Date(); return d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate()); }
  }
  function span(h, y) {
    var s = SEASONS[h], ey = s.end[0] < s.start[0] ? y + 1 : y;
    return [y + "-" + pad(s.start[0]) + "-" + pad(s.start[1]), ey + "-" + pad(s.end[0]) + "-" + pad(s.end[1])];
  }
  function seasonYear(h, today) {
    if (!SEASONS[h]) return null;
    var y = parseInt(today.slice(0, 4), 10), c = [y, y - 1], i, sp;
    for (i = 0; i < c.length; i++) { sp = span(h, c[i]); if (today >= sp[0] && today <= sp[1]) return c[i]; }
    return null;
  }
  function isActive(h) { return seasonYear(h, chicagoToday()) !== null; }
  function currentItems() {
    var today = chicagoToday(), base = DATA.items || [];
    if (COMMUNITY_LIVE) base = base.filter(function (i) { return !i.community; }).concat(COMMUNITY_LIVE.map(function (i) { i.community = true; return i; }));
    return base.filter(function (i) { var y = seasonYear(i.holiday, today); return y !== null && i.season === y && typeof i.lat === "number"; })
      .sort(function (a, b) {
        var t = ["batavia", "geneva", "st-charles"], d = t.indexOf(a.town) - t.indexOf(b.town);
        if (d) return d;
        var x = titleOf(a).toLowerCase(), y = titleOf(b).toLowerCase();
        return x < y ? -1 : x > y ? 1 : 0;
      });
  }
  function crossOf(i) { return String(i.cross || i.cross_street || "").trim(); }
  function titleOf(i) { return i.name || i.label; }
  function whereLine(i) {
    var town = TOWNS[i.town], cross = crossOf(i);
    if (i.mode === "general") return cross ? (i.label + " near " + cross + ", " + town) : (i.label + ", " + town + ", look along the street");
    return i.label + ", " + town + ", IL";
  }
  function extrasOf(i) {
    var o = [];
    if (i.music) o.push(/fm|am|\d/i.test(i.music) ? "Music on " + i.music : "Music: " + i.music);
    if (i.donation) o.push("Donation drive: " + i.donation);
    if (i.walk) o.push("Walk-through");
    return o;
  }

  /* ---------- state ---------- */
  var state = { holiday: "all", town: "all" };
  var ITEMS = [], SHOWN = [], BY_ID = {};
  var route = [];
  try { route = JSON.parse(sessionStorage.getItem("hl-route") || "[]") || []; } catch (e) { route = []; }
  var statusEl = $("[data-hl-status]"), listEl = $("[data-hl-list]"), emptyEl = $("[data-hl-empty]");
  var filterEmpty = $("[data-hl-filter-empty]"), filterMsg = $("[data-hl-filter-msg]"), seasonMsg = $("[data-hl-season-msg]");
  var routeBox = $("[data-hl-route]"), routeText = $("[data-hl-route-text]"), routeGo = $("[data-hl-route-go]"), routeNote = $("[data-hl-route-note]");

  /* ---------- map ---------- */
  var map, cluster, circles, markers = {}, areaCircles = {}, mapOK = false, activeId = "";
  var coarse = (window.matchMedia && window.matchMedia("(pointer: coarse)").matches) || ("ontouchstart" in window && navigator.maxTouchPoints > 0);
  var lockBtn, overlay, hintEl, unlocked = false, hintTimer;

  function pinIcon(i) {
    if (i.mode === "general") {
      return L.divIcon({ html: '<span class="hl-dot hl-dot--' + i.holiday + '"></span>', className: "hl-pin-wrap", iconSize: [26, 26], iconAnchor: [13, 13], popupAnchor: [0, -12] });
    }
    return L.divIcon({ html: '<span class="hl-pin hl-pin--' + i.holiday + '"><b></b></span>', className: "hl-pin-wrap", iconSize: [38, 44], iconAnchor: [19, 40], popupAnchor: [0, -36] });
  }
  function lockMap() { unlocked = false; if (!coarse) return; map.dragging.disable(); overlay.hidden = false; lockBtn.hidden = true; }
  function unlockMap() { if (!coarse) return; unlocked = true; map.dragging.enable(); overlay.hidden = true; lockBtn.hidden = false; }

  function initMap() {
    var host = $("#hl-leaflet");
    if (typeof L === "undefined" || !L.markerClusterGroup || !host) { var f = $("[data-hl-map-fail]"); if (f) f.hidden = false; return; }
    map = L.map(host, { scrollWheelZoom: false, zoomSnap: 0.5, attributionControl: true, tap: false, keyboard: true });
    var openedAt = 0;
    map.on("popupopen", function () { openedAt = Date.now(); });
    map.on("popupclose", function () { setActive(""); });
    map.on("click", function () { if (Date.now() - openedAt > 600) map.closePopup(); });
    L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
      maxZoom: 19, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors'
    }).addTo(map);
    circles = L.layerGroup().addTo(map);
    cluster = L.markerClusterGroup({
      showCoverageOnHover: false, maxClusterRadius: 44, spiderfyOnMaxZoom: true, zoomToBoundsOnClick: true,
      iconCreateFunction: function (c) { return L.divIcon({ html: "<span><b>" + c.getChildCount() + "</b></span>", className: "hl-cluster", iconSize: [44, 44] }); }
    });
    map.addLayer(cluster);
    map.setView([41.8886, -88.3094], 12);
    mapOK = true;
    if (!coarse) {
      hintEl = el("div", { "class": "hl-map__hint", "aria-hidden": "true", text: "Click the map to zoom with your scroll wheel" });
      host.appendChild(hintEl);
      host.addEventListener("wheel", function () {
        if (map.scrollWheelZoom.enabled()) return;
        hintEl.classList.add("is-on"); clearTimeout(hintTimer);
        hintTimer = setTimeout(function () { hintEl.classList.remove("is-on"); }, 1400);
      }, { passive: true });
      map.on("click focus", function () { map.scrollWheelZoom.enable(); hintEl.classList.remove("is-on"); });
      host.addEventListener("mouseleave", function () { map.scrollWheelZoom.disable(); });
    } else {
      overlay = el("button", { type: "button", "class": "hl-map__lock", "aria-label": "Tap to use the map. Until then, swiping scrolls the page." }, [el("span", { "class": "hl-map__pill", text: "Tap to Use the Map" })]);
      lockBtn = el("button", { type: "button", "class": "hl-map__done", text: "Done", hidden: true, "aria-label": "Done with the map. Swiping scrolls the page again." });
      host.appendChild(overlay); host.appendChild(lockBtn);
      overlay.addEventListener("click", unlockMap);
      lockBtn.addEventListener("click", lockMap);
      document.addEventListener("touchstart", function (ev) { if (unlocked && !host.contains(ev.target)) lockMap(); }, { passive: true });
      lockMap();
    }
  }

  function shield(node) {
    if (window.L && L.DomEvent) { L.DomEvent.disableClickPropagation(node); L.DomEvent.disableScrollPropagation(node); }
  }
  function photoOf(i) {
    var ph = i && i.photo;
    if (!ph || !PHOTO_RE.test(ph.src || "") || !PHOTO_RE.test(ph.thumb || "")) return null;
    return ph;
  }
  function chipsFor(i) {
    return el("p", { "class": "nb-card__chips" }, [
      el("span", { "class": "nb-chip hl-chip hl-chip--" + i.holiday, text: SEASONS[i.holiday] ? SEASONS[i.holiday].label : i.holiday }),
      el("span", { "class": "nb-chip nb-chip--city", text: TOWNS[i.town] }),
      el("span", { "class": "nb-chip hl-chip hl-chip--" + (i.mode === "exact" ? "exact" : "area"), text: i.mode === "exact" ? "Exact address" : "General area" })
    ]);
  }
  function routeCheck(i, idPrefix) {
    var id = idPrefix + i.id;
    var cb = el("input", { type: "checkbox", id: id, "data-hl-route-cb": i.id });
    cb.checked = route.indexOf(i.id) >= 0;
    cb.addEventListener("change", function () { toggleRoute(i.id, cb.checked, cb); });
    return el("label", { "class": "bs-check hl-routechk", "for": id }, [cb, " Add to route"]);
  }
  function detailBlock(i, forPopup) {
    var box = el("div", { "class": forPopup ? "hl-pop" : "nb-card__body" });
    box.appendChild(chipsFor(i));
    box.appendChild(el("h3", { "class": forPopup ? "hl-pop__name" : "nb-card__title", text: titleOf(i) }));
    box.appendChild(el("p", { "class": "hl-card__where", text: whereLine(i) }));
    if (i.mode === "general") box.appendChild(el("p", { "class": "hl-card__area", text: "General area on the map. Look along the street for the display." }));
    box.appendChild(el("p", { "class": forPopup ? "hl-pop__desc" : "nb-card__msg", text: i.desc }));
    box.appendChild(el("p", { "class": "hl-card__when" }, [el("strong", { text: "Best viewing: " }), i.viewing]));
    var ex = extrasOf(i);
    if (ex.length) box.appendChild(el("ul", { "class": "hl-card__extras" }, ex.map(function (x) { return el("li", { text: x }); })));
    var ph = photoOf(i);
    if (ph) box.appendChild(el("a", { "class": "hl-card__photo", href: ph.src, target: "_blank", rel: "noopener noreferrer" },
      [el("img", { src: ph.thumb, alt: "Photo of the display at " + i.label, loading: "lazy", width: ph.w ? Math.min(ph.w, 640) : null })]));
    if (i.sources && i.sources.length) {
      var s = el("p", { "class": "hl-card__src" }, ["Source: "]);
      i.sources.forEach(function (src, k) {
        if (!/^https:\/\//.test(src.url)) return;
        if (k) s.appendChild(document.createTextNode(", "));
        s.appendChild(el("a", { href: src.url, target: "_blank", rel: "noopener noreferrer", text: src.name }));
      });
      box.appendChild(s);
    }
    var acts = el("div", { "class": "hl-card__actions" });
    if (!forPopup) acts.appendChild(el("button", { type: "button", "class": "nb-btn hl-btn", "data-hl-show": i.id, text: "Show on Map" }));
    acts.appendChild(el("a", { "class": "nb-btn hl-btn", href: "https://www.google.com/maps/dir/?api=1&travelmode=driving&destination=" + i.lat + "," + i.lng, target: "_blank", rel: "noopener noreferrer" },
      ["Directions", el("span", { "class": "vl-sr", text: " (opens in a new tab)" })]));
    acts.appendChild(routeCheck(i, forPopup ? "hlp-" : "hlc-"));
    box.appendChild(acts);
    box.appendChild(el("p", { "class": "hl-card__report" }, [el("a", { href: "?report=" + encodeURIComponent(i.id) + "#report", "data-hl-report": i.id, text: i.community ? "Request removal" : "Report a problem" })]));
    return box;
  }

  function setActive(id) {
    activeId = id;
    $$("[data-hl-card]").forEach(function (c) { c.classList.toggle("is-active", c.getAttribute("data-hl-id") === id); });
  }
  function scrollCardIntoList(id) {
    var c = $('[data-hl-card][data-hl-id="' + id + '"]');
    if (!c || !listEl) return;
    var col = listEl.parentNode;
    if (col && col.scrollHeight > col.clientHeight + 4) col.scrollTop = Math.max(0, c.offsetTop - 8);
  }
  function openPopupFor(i) {
    if (!mapOK) return;
    var m = markers[i.id];
    if (!m) return;
    var node = detailBlock(i, true);
    shield(node);
    var h = host_height();
    var pop = L.popup({ maxWidth: 320, maxHeight: Math.max(220, h - 96), autoPanPadding: [12, 48], closeButton: true, closeOnClick: false, offset: i.mode === "general" ? [0, -2] : [0, -34], className: "hl-popup" })
      .setLatLng(m.getLatLng()).setContent(node);
    pop._leaflet_disable_click = true;
    map.openPopup(pop);
    setActive(i.id);
    scrollCardIntoList(i.id);
  }
  function host_height() { var h = $("#hl-leaflet"); return h ? h.clientHeight : 420; }

  /* ---------- route ---------- */
  function saveRoute() { try { sessionStorage.setItem("hl-route", JSON.stringify(route)); } catch (e) { /* private mode */ } }
  function toggleRoute(id, on, cb) {
    var at = route.indexOf(id);
    if (on && at < 0) {
      if (route.length >= MAX_STOPS) {
        if (cb) cb.checked = false;
        routeNote.textContent = "A route can have up to " + MAX_STOPS + " stops. Remove one to add another.";
        routeBox.hidden = false;
        return;
      }
      route.push(id);
    } else if (!on && at >= 0) { route.splice(at, 1); }
    saveRoute(); syncRoute();
  }
  function routeUrl() {
    var pts = route.filter(function (id) { return BY_ID[id]; }).map(function (id) { return BY_ID[id].lat + "," + BY_ID[id].lng; });
    if (!pts.length) return "#";
    var u = "https://www.google.com/maps/dir/?api=1&travelmode=driving&destination=" + encodeURIComponent(pts[pts.length - 1]);
    if (pts.length > 1) u += "&waypoints=" + pts.slice(0, -1).map(encodeURIComponent).join("%7C");
    return u;
  }
  function syncRoute() {
    if (ITEMS.length) route = route.filter(function (id) { return BY_ID[id]; });
    $$("[data-hl-route-cb]").forEach(function (cb) { cb.checked = route.indexOf(cb.getAttribute("data-hl-route-cb")) >= 0; });
    var n = route.length;
    if (n === 0) { routeBox.hidden = true; routeNote.textContent = ""; return; }
    routeBox.hidden = false;
    routeText.textContent = "Your route: " + n + " stop" + (n === 1 ? "" : "s") + " (up to " + MAX_STOPS + ")";
    routeGo.setAttribute("href", routeUrl());
    routeNote.textContent = (n >= MAX_STOPS ? "That is the most a route can hold. " : "") + "Google Maps starts from where you are and visits the stops in the order you picked them.";
  }

  /* ---------- render ---------- */
  function applyFilters(fit) {
    var all = currentItems();
    BY_ID = {}; all.forEach(function (i) { BY_ID[i.id] = i; });
    var hol = state.holiday, msg = "";
    var inactive = hol !== "all" && !isActive(hol);
    SHOWN = inactive ? [] : all.filter(function (i) { return (hol === "all" || i.holiday === hol) && (state.town === "all" || i.town === state.town); });
    ITEMS = all;
    // chips
    $$("[data-hl-holiday-btn]").forEach(function (b) { b.setAttribute("aria-pressed", b.getAttribute("data-hl-holiday-btn") === hol ? "true" : "false"); });
    $$("[data-hl-town-btn]").forEach(function (b) { b.setAttribute("aria-pressed", b.getAttribute("data-hl-town-btn") === state.town ? "true" : "false"); });
    // season message
    if (inactive) {
      var s = SEASONS[hol] || {};
      seasonMsg.textContent = (s.label || "That holiday") + " displays are not up right now. Check back in " + (s.back || "the season") + "!";
      seasonMsg.hidden = false;
    } else { seasonMsg.hidden = true; }
    // list
    while (listEl.firstChild) listEl.removeChild(listEl.firstChild);
    SHOWN.forEach(function (i) {
      var card = el("article", { "class": "nb-card hl-card", id: "hl-" + i.id, "data-hl-card": true, "data-hl-id": i.id });
      card.appendChild(detailBlock(i, false));
      if (i.id === activeId) card.classList.add("is-active");
      listEl.appendChild(card);
    });
    var none = all.length === 0;
    emptyEl.hidden = !none;
    filterEmpty.hidden = none || inactive || SHOWN.length > 0;
    if (!filterEmpty.hidden) filterMsg.textContent = "No displays match those filters.";
    // status
    var t = state.town === "all" ? "" : " in " + TOWNS[state.town];
    if (inactive) statusEl.textContent = "Nothing to show for " + ((SEASONS[hol] || {}).label || "that holiday") + " right now.";
    else if (none) statusEl.textContent = "No displays yet this season.";
    else statusEl.textContent = "Showing " + SHOWN.length + " display" + (SHOWN.length === 1 ? "" : "s") + t + (SHOWN.length !== all.length ? " of " + all.length : "") + ".";
    renderMap(fit);
    syncRoute();
    fillRefs();
  }

  function renderMap(fit) {
    if (!mapOK) return;
    map.closePopup();
    cluster.clearLayers(); circles.clearLayers(); markers = {}; areaCircles = {};
    var layers = [], pts = [];
    SHOWN.forEach(function (i) {
      var m = L.marker([i.lat, i.lng], { icon: pinIcon(i), title: titleOf(i) + " (" + TOWNS[i.town] + (i.mode === "general" ? ", general area" : "") + ")", alt: titleOf(i), riseOnHover: true, keyboard: true });
      m.on("click keypress", function (e) {
        if (e.type === "keypress" && e.originalEvent && e.originalEvent.key !== "Enter") return;
        openPopupFor(i);
      });
      markers[i.id] = m; layers.push(m); pts.push([i.lat, i.lng]);
      if (i.mode === "general") {
        var c = L.circle([i.lat, i.lng], { radius: AREA_RADIUS, color: HOL_COLOR[i.holiday], weight: 2, dashArray: "6 6", fillColor: HOL_COLOR[i.holiday], fillOpacity: 0.16, interactive: false });
        circles.addLayer(c); areaCircles[i.id] = c;
      }
    });
    cluster.addLayers(layers);
    var emptyMsg = $("[data-hl-map-empty]");
    if (emptyMsg) emptyMsg.hidden = pts.length > 0;
    if (!fit) return;
    if (pts.length) map.fitBounds(L.latLngBounds(pts), { padding: [48, 48], maxZoom: 15, animate: false });
    else map.setView([41.8886, -88.3094], 12, { animate: false });
  }

  function showOnMap(id) {
    var i = BY_ID[id];
    if (!i || !mapOK) return;
    var wrap = $(".hl-map-wrap"), r = wrap.getBoundingClientRect();
    if (r.top < 0 || r.bottom > (window.innerHeight || 800)) wrap.scrollIntoView({ block: "center" });
    unlockMap();
    var m = markers[id];
    if (!m) return;
    if (i.mode === "general") { map.setView([i.lat, i.lng], 16, { animate: false }); openPopupFor(i); return; }
    cluster.zoomToShowLayer(m, function () { openPopupFor(i); });
  }

  /* ---------- reports ---------- */
  function fillRefs() {
    var sel = $("[data-hl-ref]");
    if (!sel) return;
    var keep = sel.value;
    while (sel.options.length > 1) sel.remove(1);
    ITEMS.forEach(function (i) {
      sel.appendChild(el("option", { value: i.id, text: titleOf(i) + " (" + TOWNS[i.town] + ")" }));
    });
    if (keep) sel.value = keep;
  }
  function openReport(id) {
    var sel = $("[data-hl-ref]");
    if (sel && id) { sel.value = id; if (sel.value !== id) { sel.appendChild(el("option", { value: id, text: id })); sel.value = id; } }
    var sec = document.getElementById("report");
    if (sec) sec.scrollIntoView({ block: "start" });
  }

  /* ---------- forms ---------- */
  function setError(form, msg) {
    var e = $(".nb-form__error", form);
    if (!e) return;
    e.textContent = msg || ""; e.hidden = !msg;
    if (msg && e.scrollIntoView) e.scrollIntoView({ block: "center" });
  }
  function postForm(form, onOk, failMsg) {
    var started = $('input[name="started"]', form);
    if (started) started.value = String(Date.now());
    form.addEventListener("submit", function (e) {
      if (!window.fetch || !window.FormData) return;
      if (!form.checkValidity()) { e.preventDefault(); setError(form, "Please fill in each required field."); if (form.reportValidity) form.reportValidity(); return; }
      e.preventDefault();
      setError(form, "");
      var fileIn = $('input[type="file"]', form);
      if (fileIn && fileIn.files && fileIn.files[0] && fileIn.files[0].size > 10485760) { setError(form, "That photo is too large. Please choose one under 10 MB."); return; }
      var btn = $(".nb-submit", form);
      if (btn) btn.disabled = true;
      fetch(form.getAttribute("action"), { method: "POST", body: new FormData(form), credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
        .then(function (r) { return r.json().catch(function () { return null; }); })
        .then(function (d) {
          if (btn) btn.disabled = false;
          if (!d || !d.ok) { setError(form, (d && (d.message || d.error)) || failMsg); return; }
          onOk(d);
          form.reset();
          if (started) started.value = String(Date.now());
        })
        .catch(function () { if (btn) btn.disabled = false; setError(form, "We could not reach the site. Please check your connection and try again."); });
    });
  }
  function initAddForm() {
    var form = $("[data-hl-form]");
    if (!form) return;
    var exactBox = $("[data-hl-exact]", form), streetBox = $("[data-hl-street]", form);
    var addr = $('input[name="address"]', form), street = $('input[name="street"]', form);
    var cross = $('input[name="cross_street"]', form);
    var ownerBox = $("[data-hl-owner]", form), owner = $('input[name="homeowner_ok"]', form);
    function mode() {
      var r = $('input[data-hl-mode]:checked', form), m = r ? r.value : "exact";
      exactBox.hidden = m !== "exact"; streetBox.hidden = m !== "street";
      addr.required = m === "exact"; street.required = m === "street";
      addr.disabled = m !== "exact"; street.disabled = m !== "street";
      if (cross) { cross.disabled = m !== "street"; if (m !== "street") cross.value = ""; }
      /* Homeowner permission applies only to an exact house address; a passerby can share a street. */
      if (ownerBox && owner) { ownerBox.hidden = m !== "exact"; owner.required = m === "exact"; owner.disabled = m !== "exact"; if (m !== "exact") owner.checked = false; }
    }
    $$('input[data-hl-mode]', form).forEach(function (r) { r.addEventListener("change", mode); });
    mode();
    $$("[data-hl-extra]", form).forEach(function (cb) {
      var field = cb.parentNode.parentNode.querySelector('input[type="text"], input:not([type])');
      function sync() { if (!field) return; field.hidden = !cb.checked; field.required = cb.checked; if (!cb.checked) field.value = ""; }
      cb.addEventListener("change", sync); sync();
    });
    var thanks = $("[data-hl-thanks]");
    postForm(form, function (d) {
      form.hidden = true; thanks.hidden = false;
      $("[data-hl-thanks-msg]", thanks).textContent = d.message || "Thank you!";
      var w = $("[data-hl-remove-wrap]", thanks), a = $("[data-hl-remove-link]", thanks);
      if (d.remove_url && /^https:\/\/foxvalleydailydigest\.com\//.test(d.remove_url)) { a.setAttribute("href", d.remove_url); a.textContent = d.remove_url; w.hidden = false; } else { w.hidden = true; }
      if (thanks.focus) thanks.focus();
    }, "Your listing could not be saved. Please try again.");
    var back = $('[data-hl-thanks] a[href="#hl-map"]');
    if (back) back.addEventListener("click", function () { form.hidden = false; thanks.hidden = true; });
  }
  function initReportForm() {
    var form = $("[data-hl-report-form]");
    if (!form) return;
    var thanks = $("[data-hl-report-thanks]");
    postForm(form, function (d) {
      form.hidden = true; thanks.hidden = false;
      $("[data-hl-report-thanks-msg]", thanks).textContent = d.message || "Thank you.";
      if (thanks.focus) thanks.focus();
    }, "Your request could not be saved. Please try again.");
    var back = $('[data-hl-report-thanks] a[href="#hl-map"]');
    if (back) back.addEventListener("click", function () { form.hidden = false; thanks.hidden = true; });
  }

  /* ---------- events ---------- */
  function wire() {
    root.addEventListener("click", function (e) {
      var t = e.target;
      while (t && t !== root && !(t.getAttribute && (t.getAttribute("data-hl-holiday-btn") || t.getAttribute("data-hl-town-btn") || t.getAttribute("data-hl-show") || t.getAttribute("data-hl-report") || t.hasAttribute("data-hl-reset") || t.hasAttribute("data-hl-route-clear")))) t = t.parentNode;
      if (!t || t === root) return;
      var v;
      if ((v = t.getAttribute("data-hl-holiday-btn"))) { state.holiday = v; applyFilters(true); syncUrl(); }
      else if ((v = t.getAttribute("data-hl-town-btn"))) { state.town = v; applyFilters(true); syncUrl(); }
      else if ((v = t.getAttribute("data-hl-show"))) { showOnMap(v); }
      else if ((v = t.getAttribute("data-hl-report"))) { e.preventDefault(); openReport(v); }
      else if (t.hasAttribute("data-hl-reset")) { state.holiday = "all"; state.town = "all"; applyFilters(true); syncUrl(); }
      else if (t.hasAttribute("data-hl-route-clear")) { route = []; saveRoute(); routeNote.textContent = ""; syncRoute(); }
    });
  }
  function syncUrl() {
    if (!window.history || !history.replaceState) return;
    var q = [];
    if (state.holiday !== "all") q.push("holiday=" + state.holiday);
    if (state.town !== "all") q.push("town=" + state.town);
    try { history.replaceState(null, "", location.pathname + (q.length ? "?" + q.join("&") : "") + location.hash); } catch (e) { /* ignore */ }
  }
  function fromUrl() {
    var q = {};
    (location.search || "").replace(/^\?/, "").split("&").forEach(function (p) { var kv = p.split("="); if (kv[0]) q[kv[0]] = decodeURIComponent(kv[1] || ""); });
    if (q.holiday && (SEASONS[q.holiday] || q.holiday === "all")) state.holiday = q.holiday;
    if (q.town && TOWNS[q.town]) state.town = q.town;
    return q;
  }

  function init() {
    var q = fromUrl();
    initMap();
    wire();
    initAddForm();
    initReportForm();
    applyFilters(true);
    if (q.report) setTimeout(function () { openReport(q.report); }, 0);
    var h = (location.hash || "").match(/^#hl-(.+)$/);
    if (h && BY_ID[h[1]]) setTimeout(function () { setActive(h[1]); var c = document.getElementById("hl-" + h[1]); if (c) c.scrollIntoView({ block: "center" }); }, 0);
    // Live neighbor listings (published the moment they are approved or removed).
    if (window.fetch) {
      fetch("/data/holiday-lights-community.json?t=" + Date.now(), { cache: "no-store" })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (d) { if (d && d.items) { COMMUNITY_LIVE = d.items; applyFilters(false); renderMapFit(); } })
        .catch(function () { /* the baked list stays */ });
    }
    // Midnight Central: keep seasons current if the tab stays open.
    var day = chicagoToday();
    setInterval(function () { var n = chicagoToday(); if (n !== day) { day = n; applyFilters(true); } }, 60000);
  }
  function renderMapFit() { if (mapOK && SHOWN.length) { var pts = SHOWN.map(function (i) { return [i.lat, i.lng]; }); map.fitBounds(L.latLngBounds(pts), { padding: [48, 48], maxZoom: 15, animate: false }); } }

  function boot() { init(); }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot); else boot();
})();
