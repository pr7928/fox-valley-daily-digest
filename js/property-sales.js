/* Recent Property Sales (/real-estate/sales/): client-side filters, sort, paging and the Leaflet map.
   Data: /data/property-sales.json (built weekly by property_sales.py). Cards match property_sales.card_html.
   Every jump is instant (no smooth scrolling). */
(function () {
  "use strict";
  var PAGE = 40;
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  var root = document.querySelector("[data-ps-page]");
  if (!root) return;
  var me = document.currentScript || document.querySelector("script[data-ps-json]");
  var jsonUrl = (me && me.getAttribute("data-ps-json")) || "../../data/property-sales.json";
  var form = root.querySelector("[data-ps-filters]");
  var listEl = root.querySelector("[data-ps-list]");
  var statusEl = root.querySelector("[data-ps-status]");
  var emptyEl = root.querySelector("[data-ps-empty]");
  var moreBtn = root.querySelector("[data-ps-more]");
  var mapEl = root.querySelector("[data-ps-map]");
  var DATA = null, filtered = [], shown = 0, map = null, cluster = null, markers = {}, byId = {};

  function esc(s) {
    return String(s == null ? "" : s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#x27;");
  }
  function money(n) { return n ? "$" + Number(n).toLocaleString("en-US") : "\u2014"; }
  function dateLabel(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || "");
    return m ? MONTHS[+m[2] - 1] + " " + (+m[3]) + ", " + m[1] : "";
  }
  function todayCentral() {
    try {
      var p = new Intl.DateTimeFormat("en-CA", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).format(new Date());
      return p.slice(0, 10);
    } catch (e) { return new Date().toISOString().slice(0, 10); }
  }
  function isoMinusDays(iso, days) {
    var d = new Date(iso + "T12:00:00Z");
    d.setUTCDate(d.getUTCDate() - days);
    return d.toISOString().slice(0, 10);
  }
  function townName(s) { return DATA.towns[s.t] || ""; }
  function photosUrl(s) { return "https://www.google.com/search?q=" + encodeURIComponent((s.a + ", " + townName(s) + ", IL " + (s.z || "")).trim()); }
  function osmUrl(s) {
    if (s.lat) return "https://www.openstreetmap.org/?mlat=" + s.lat + "&mlon=" + s.lon + "#map=18/" + s.lat + "/" + s.lon;
    return "https://www.openstreetmap.org/search?query=" + encodeURIComponent(s.a + ", " + townName(s) + ", IL");
  }
  function where(s) {
    var t = townName(s);
    if (s.lim !== "out") return t;
    return t + " area" + (s.m ? " (" + s.m + ")" : " (unincorporated)");
  }
  function renderCard(s) {
    var chips = (s.tags || []).map(function (t) { return '<span class="ps-chip ps-chip--' + esc(t) + '">' + esc(DATA.tags[t] || t) + "</span>"; }).join("");
    var rows = [];
    if (s.sub) rows.push(["Neighborhood", s.sub]);
    if (s.lot) rows.push(["Lot size", s.lot]);
    if (s.sd) rows.push(["Schools", s.sd]);
    if (s.deed) rows.push(["Deed type", s.deed]);
    rows.push(["Recorded", dateLabel(s.r)]);
    if (s.n > 1) rows.push(["Parcels", s.n + " parcels in one sale"]);
    var dl = rows.map(function (r) { return "<div><dt>" + esc(r[0]) + "</dt><dd>" + esc(r[1]) + "</dd></div>"; }).join("");
    var mapBtn = s.lat ? '<button type="button" class="ps-link-btn" data-ps-show="' + esc(s.id) + '">Show on Map</button>' : "";
    return '<article class="ps-card" id="sale-' + esc(s.id) + '" data-id="' + esc(s.id) + '">' +
      '<div class="ps-card__top"><p class="ps-card__price">' + money(s.p) + '</p><p class="ps-card__date">Sold ' + esc(dateLabel(s.d)) + "</p></div>" +
      '<h3 class="ps-card__addr">' + esc(s.a) + "</h3>" +
      '<p class="ps-card__meta">' + esc(where(s)) + " \u00b7 " + esc(DATA.types[s.ty] || "") + "</p>" +
      (chips ? '<p class="ps-card__chips">' + chips + "</p>" : "") +
      '<dl class="ps-card__facts">' + dl + "</dl>" +
      '<p class="ps-card__links">' + mapBtn +
      '<a href="' + esc(photosUrl(s)) + '" target="_blank" rel="noopener noreferrer nofollow">See Photos (Google search) <span aria-hidden="true">\u2197</span></a>' +
      '<a href="' + esc(osmUrl(s)) + '" target="_blank" rel="noopener noreferrer">Open in OpenStreetMap <span aria-hidden="true">\u2197</span></a></p>' +
      "</article>";
  }

  function val(name) {
    var el = form.querySelector('[data-f="' + name + '"]');
    if (!el) return "";
    return el.type === "checkbox" ? (el.checked ? "1" : "") : String(el.value || "").trim();
  }
  var DISTRESSED = { reo: 1, short: 1, auction: 1, court: 1, foreclosure: 1 };
  function applyFilters() {
    var town = val("town"), min = +val("min") || 0, max = +val("max") || 0, sub = val("sub").toLowerCase(), type = val("type");
    var when = +val("when") || 0, sale = val("sale"), school = val("school"), q = val("q").toLowerCase(), limits = val("limits"), sort = val("sort") || "newest";
    var since = when ? isoMinusDays(todayCentral(), when) : "";
    filtered = DATA.sales.filter(function (s) {
      if (town && s.t !== town) return false;
      if (min && s.p < min) return false;
      if (max && s.p > max) return false;
      if (sub && (s.sub || "").toLowerCase().indexOf(sub) < 0) return false;
      if (type && s.ty !== type) return false;
      if (since && s.d < since) return false;
      if (school && s.sd !== school) return false;
      if (q && (s.a || "").toLowerCase().indexOf(q) < 0) return false;
      if (limits && s.lim !== "in") return false;
      var tags = s.tags || [];
      if (sale === "new" && tags.indexOf("new") < 0) return false;
      if (sale === "distressed" && !tags.some(function (t) { return DISTRESSED[t]; })) return false;
      if (sale === "regular" && tags.length) return false;
      return true;
    });
    var cmp = {
      newest: function (a, b) { return a.d < b.d ? 1 : a.d > b.d ? -1 : (a.r < b.r ? 1 : a.r > b.r ? -1 : 0); },
      oldest: function (a, b) { return a.d > b.d ? 1 : a.d < b.d ? -1 : 0; },
      "price-desc": function (a, b) { return b.p - a.p; },
      "price-asc": function (a, b) { return a.p - b.p; },
      "lot-desc": function (a, b) { return (b.ls || 0) - (a.ls || 0); }
    }[sort] || null;
    if (cmp) filtered.sort(cmp);
    shown = 0;
    listEl.innerHTML = "";
    renderMore();
    updateStatus();
    updateMap();
  }
  function renderMore(upTo) {
    var end = Math.min(filtered.length, Math.max(shown + PAGE, upTo || 0));
    var html = "";
    for (var i = shown; i < end; i++) html += renderCard(filtered[i]);
    listEl.insertAdjacentHTML("beforeend", html);
    shown = end;
    moreBtn.hidden = shown >= filtered.length;
    moreBtn.textContent = "Show More Sales (" + (filtered.length - shown).toLocaleString("en-US") + " more)";
    emptyEl.hidden = filtered.length > 0;
  }
  function updateStatus() {
    var n = filtered.length;
    var prices = filtered.map(function (s) { return s.p; }).sort(function (a, b) { return a - b; });
    var med = n ? (n % 2 ? prices[(n - 1) / 2] : Math.round((prices[n / 2 - 1] + prices[n / 2]) / 2)) : 0;
    statusEl.textContent = n ? ("Showing " + n.toLocaleString("en-US") + " sale" + (n === 1 ? "" : "s") + ". Median price of these sales: " + money(med) + ".")
      : "No sales match those filters.";
  }

  function popupHtml(s) {
    return '<div class="ps-pop"><strong>' + money(s.p) + "</strong>" + esc(s.a) + "<br>" + esc(where(s)) + " \u00b7 Sold " + esc(dateLabel(s.d)) +
      '<br><button type="button" data-ps-goto="' + esc(s.id) + '">See Details</button></div>';
  }
  function initMap() {
    if (!mapEl || typeof L === "undefined") { if (mapEl) mapEl.hidden = true; return; }
    map = L.map(mapEl, { scrollWheelZoom: false, zoomSnap: 0.5, attributionControl: true, tap: false, keyboard: true });
    L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
      maxZoom: 19, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors'
    }).addTo(map);
    map.setView([41.88, -88.32], 12);
    // Ctrl (or Cmd) + mouse wheel zooms the map; a plain wheel keeps scrolling the page.
    var zoomHint = document.createElement("div");
    zoomHint.className = "ps-zoomhint"; zoomHint.setAttribute("aria-hidden", "true");
    zoomHint.textContent = "Hold Ctrl and scroll to zoom the map";
    mapEl.appendChild(zoomHint);
    var hintTimer = null;
    mapEl.addEventListener("wheel", function (e) {
      if (e.ctrlKey || e.metaKey) {
        e.preventDefault();
        var pt = map.mouseEventToContainerPoint(e);
        var dz = e.deltaY < 0 ? 1 : -1;
        map.setZoomAround(pt, map.getZoom() + dz * (Math.abs(e.deltaY) < 20 ? 0.5 : 1));
        zoomHint.classList.remove("is-on");
      } else {
        zoomHint.classList.add("is-on");
        clearTimeout(hintTimer);
        hintTimer = setTimeout(function () { zoomHint.classList.remove("is-on"); }, 1200);
      }
    }, { passive: false });
    cluster = L.markerClusterGroup ? L.markerClusterGroup({ showCoverageOnHover: false, maxClusterRadius: 45 }) : L.layerGroup();
    map.addLayer(cluster);
    map.on("popupopen", function (e) {
      var b = e.popup.getElement() && e.popup.getElement().querySelector("[data-ps-goto]");
      if (b) b.addEventListener("click", function () { gotoCard(b.getAttribute("data-ps-goto")); });
    });
  }
  function updateMap() {
    if (!map) return;
    cluster.clearLayers();
    markers = {};
    var pts = [];
    filtered.forEach(function (s) {
      if (!s.lat) return;
      var m = L.marker([s.lat, s.lon], { title: s.a + ", " + money(s.p), alt: s.a });
      m.bindPopup(function () { return popupHtml(s); });
      markers[s.id] = m;
      pts.push(m);
    });
    if (cluster.addLayers) cluster.addLayers(pts); else pts.forEach(function (m) { cluster.addLayer(m); });
    if (pts.length) {
      var b = L.latLngBounds(pts.map(function (m) { return m.getLatLng(); }));
      map.fitBounds(b.pad(0.08), { maxZoom: 16, animate: false });
    }
  }
  function jumpTo(el) {
    if (!el) return;
    el.scrollIntoView({ behavior: "instant", block: "start" });
  }
  function gotoCard(id) {
    var idx = -1;
    for (var i = 0; i < filtered.length; i++) if (filtered[i].id === id) { idx = i; break; }
    if (idx < 0) return;
    if (idx >= shown) renderMore(idx + 1);
    var card = document.getElementById("sale-" + id);
    if (!card) return;
    Array.prototype.forEach.call(listEl.querySelectorAll(".is-focus"), function (c) { c.classList.remove("is-focus"); });
    card.classList.add("is-focus");
    jumpTo(card);
    card.setAttribute("tabindex", "-1");
    card.focus({ preventScroll: true });
  }
  function showOnMap(id) {
    var m = markers[id];
    if (!map || !m) return;
    jumpTo(mapEl);
    var open = function () { m.openPopup(); };
    if (cluster.zoomToShowLayer) cluster.zoomToShowLayer(m, open); else { map.setView(m.getLatLng(), 17, { animate: false }); open(); }
  }

  function reset() {
    form.reset();
    applyFilters();
  }
  function bind() {
    var t = null;
    form.addEventListener("change", applyFilters);
    form.addEventListener("input", function (e) {
      if (e.target.type !== "search") return;
      clearTimeout(t);
      t = setTimeout(applyFilters, 200);
    });
    Array.prototype.forEach.call(root.querySelectorAll("[data-ps-reset]"), function (b) { b.addEventListener("click", reset); });
    moreBtn.addEventListener("click", function () { renderMore(); });
    listEl.addEventListener("click", function (e) {
      var b = e.target.closest("[data-ps-show]");
      if (b) showOnMap(b.getAttribute("data-ps-show"));
    });
  }
  function start(data) {
    DATA = data;
    DATA.sales.forEach(function (s) { byId[s.id] = s; });
    initMap();
    bind();
    applyFilters();
    if (/^#sale-/.test(location.hash)) gotoCard(location.hash.slice(6));
  }
  function load() {
    fetch(jsonUrl, { credentials: "same-origin" }).then(function (r) {
      if (!r.ok) throw new Error(r.status);
      return r.json();
    }).then(start).catch(function () {
      statusEl.textContent = "Showing the newest sales. The filters could not load; please refresh the page.";
      if (mapEl) mapEl.hidden = true;
    });
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", load); else load();
})();
