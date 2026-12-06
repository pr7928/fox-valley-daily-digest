/* Downtown Parking Guide (/parking/). Leaflet + markercluster with the same OpenStreetMap tiles and touch behavior as the
   Events Map. Town tabs and filters act instantly and keep the map and list in sync. The "Parking Tonight" banner reads
   the site's own /data/live-music.json and /data/events.json plus a short curated list in the page data. Text only, all
   escaped. ES5 for older iOS Safari. No smooth scroll. */
(function () {
  "use strict";
  var root = document.getElementById("pk-app");
  if (!root) return;

  var TOWNS = { "batavia": "Batavia", "geneva": "Geneva", "st-charles": "St. Charles" };
  var ORDER = ["batavia", "geneva", "st-charles"];
  var TOWN_COLOR = { "batavia": "#0B6E6B", "geneva": "#8B3044", "st-charles": "#1B4F91" };
  var LETTER = { lot: "P", garage: "G", street: "S" };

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

  var DATA = { spots: [], towns: {}, major_events: [], watch: { venues: [], titles: [] } };
  try { DATA = JSON.parse(document.getElementById("pk-data").textContent); } catch (e) { /* the list still works without data */ }
  var SPOTS = DATA.spots || [], BY_ID = {}, i;
  for (i = 0; i < SPOTS.length; i++) BY_ID[SPOTS[i].id] = SPOTS[i];

  var state = { town: "batavia", type: "all", cost: "all", limit: "all", overnight: false, access: false, ev: false };
  var statusEl = $("[data-pk-status]");
  var map, cluster, markers = {}, mapOK = false, activeId = "", curShown = [];
  var coarse = (window.matchMedia && window.matchMedia("(pointer: coarse)").matches) || ("ontouchstart" in window && navigator.maxTouchPoints > 0);
  var lockBtn, overlay, hintEl, unlocked = false, hintTimer;

  /* ---------- filters ---------- */
  function matches(s) {
    if (s.town !== state.town) return false;
    if (state.type === "lots" && s.kind === "street") return false;
    if (state.type === "street" && s.kind !== "street") return false;
    if (state.cost !== "all" && s.fee !== state.cost) return false;
    if (state.limit !== "all" && (s.limits || []).indexOf(state.limit) < 0) return false;
    if (state.overnight && s.overnight !== "yes") return false;
    if (state.access && !s.accessible) return false;
    if (state.ev && !s.ev) return false;
    return true;
  }
  function anyFilter() { return state.type !== "all" || state.cost !== "all" || state.limit !== "all" || state.overnight || state.access || state.ev; }

  /* ---------- map ---------- */
  function pinIcon(s) {
    var w = s.kind === "street" ? 46 : 38, h = s.kind === "street" ? 42 : 38;
    return L.divIcon({ html: '<span class="pk-pin pk-pin--' + s.kind + " pk-pin--" + s.town + '">' + LETTER[s.kind] + "</span>", className: "pk-pin-wrap", iconSize: [w, h], iconAnchor: [w / 2, h / 2], popupAnchor: [0, -h / 2 + 2] });
  }
  function lockMap() { unlocked = false; if (!coarse) return; map.dragging.disable(); overlay.hidden = false; lockBtn.hidden = true; }
  function unlockMap() { if (!coarse) return; unlocked = true; map.dragging.enable(); overlay.hidden = true; lockBtn.hidden = false; }
  function shield(node) { if (window.L && L.DomEvent) { L.DomEvent.disableClickPropagation(node); L.DomEvent.disableScrollPropagation(node); } }

  function initMap() {
    var host = $("#pk-leaflet");
    if (typeof L === "undefined" || !L.markerClusterGroup || !host) { var f = $("[data-pk-map-fail]"); if (f) f.hidden = false; return; }
    map = L.map(host, { scrollWheelZoom: false, zoomSnap: 0.5, attributionControl: true, tap: false, keyboard: true });
    var openedAt = 0;
    map.on("popupopen", function () { openedAt = Date.now(); });
    map.on("popupclose", function () { setActive(""); });
    map.on("click", function () { if (Date.now() - openedAt > 600) map.closePopup(); });
    L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
      maxZoom: 19, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors'
    }).addTo(map);
    cluster = L.markerClusterGroup({
      showCoverageOnHover: false, maxClusterRadius: 38, spiderfyOnMaxZoom: true, zoomToBoundsOnClick: true, disableClusteringAtZoom: 17,
      iconCreateFunction: function (c) { return L.divIcon({ html: "<span><b>" + c.getChildCount() + "</b></span>", className: "pk-cluster", iconSize: [44, 44] }); }
    });
    map.addLayer(cluster);
    var t = DATA.towns[state.town] || { center: [41.8886, -88.3094], zoom: 15 };
    map.setView(t.center, t.zoom);
    mapOK = true;
    if (!coarse) {
      hintEl = el("div", { "class": "pk-map__hint", "aria-hidden": "true", text: "Click the map to zoom with your scroll wheel" });
      host.appendChild(hintEl);
      host.addEventListener("wheel", function () {
        if (map.scrollWheelZoom.enabled()) return;
        hintEl.classList.add("is-on"); clearTimeout(hintTimer);
        hintTimer = setTimeout(function () { hintEl.classList.remove("is-on"); }, 1400);
      }, { passive: true });
      map.on("click focus", function () { map.scrollWheelZoom.enable(); hintEl.classList.remove("is-on"); });
      host.addEventListener("mouseleave", function () { map.scrollWheelZoom.disable(); });
    } else {
      overlay = el("button", { type: "button", "class": "pk-map__lock", "aria-label": "Tap to use the map. Until then, swiping scrolls the page." }, [el("span", { "class": "pk-map__pill", text: "Tap to Use the Map" })]);
      lockBtn = el("button", { type: "button", "class": "pk-map__done", text: "Done", hidden: true, "aria-label": "Done with the map. Swiping scrolls the page again." });
      host.appendChild(overlay); host.appendChild(lockBtn);
      shield(overlay); shield(lockBtn);
      overlay.addEventListener("click", unlockMap);
      lockBtn.addEventListener("click", lockMap);
      document.addEventListener("touchstart", function (ev) { if (unlocked && !host.contains(ev.target)) lockMap(); }, { passive: true });
      lockMap();
    }
  }

  function popupFor(s) {
    var box = el("div", { "class": "pk-pop" });
    box.appendChild(el("h3", { "class": "pk-pop__name", text: s.name }));
    if (s.address) box.appendChild(el("p", { "class": "pk-pop__line", text: s.address }));
    var bits = [];
    if (s.limit) bits.push(s.limit);
    if (s.fee === "free") bits.push("Free"); else if (s.fee === "paid") bits.push("Paid");
    if (s.overnight === "yes") bits.push("Overnight OK");
    if (bits.length) box.appendChild(el("p", { "class": "pk-pop__line", text: bits.join(" · ") }));
    var btns = el("div", { "class": "pk-pop__btns" });
    btns.appendChild(el("a", { "class": "btn btn--gold pk-dir", href: s.directions, target: "_blank", rel: "noopener noreferrer" }, ["Directions", el("span", { "class": "vl-sr", text: " (opens Google Maps in a new tab)" })]));
    btns.appendChild(el("button", { type: "button", "class": "nb-filter__btn", "data-pk-pop-details": s.id, text: "Details" }));
    box.appendChild(btns);
    return box;
  }
  function setActive(id) {
    activeId = id;
    $$("[data-pk-id]").forEach(function (c) { c.classList.toggle("is-active", c.getAttribute("data-pk-id") === id); });
    Object.keys(markers).forEach(function (k) { var e = markers[k].getElement && markers[k].getElement(); if (e) e.classList.toggle("is-active", k === id); });
  }
  function scrollCardIntoList(id) {
    var card = document.getElementById("pk-" + id), col = $("[data-pk-listcol]");
    if (!card || card.hidden) return;
    var colScrolls = col && col.scrollHeight > col.clientHeight + 4 && getComputedStyle(col).overflowY !== "visible";
    if (colScrolls) {
      col.scrollTop = card.offsetTop - col.offsetTop - 4;
    } else if (card.scrollIntoView) { card.scrollIntoView({ block: "start" }); }
  }
  function openSpot(id, fromList) {
    var s = BY_ID[id];
    if (!s) return;
    if (s.town !== state.town) setTown(s.town, true);
    if (!matches(s)) { resetFilters(); }
    setActive(id);
    if (mapOK && markers[id]) {
      map.closePopup();
      cluster.zoomToShowLayer(markers[id], function () { markers[id].openPopup(); });
      if (fromList) { var mc = $(".pk-mapcol"); if (mc && mc.getBoundingClientRect().top < 0 || (mc && mc.getBoundingClientRect().top > window.innerHeight * 0.6)) { try { mc.scrollIntoView({ block: "start" }); } catch (e) { /* ignore */ } } }
    }
  }

  function refresh(fit) {
    var shown = SPOTS.filter(matches), ids = {}, n = 0;
    curShown = shown;
    shown.forEach(function (s) { ids[s.id] = true; });
    $$(".pk-card").forEach(function (c) { c.hidden = !ids[c.getAttribute("data-pk-id")]; });
    var emp = $('[data-pk-empty="' + state.town + '"]');
    $$("[data-pk-empty]").forEach(function (e) { e.hidden = true; });
    if (emp) emp.hidden = shown.length > 0;
    SPOTS.forEach(function (s) { if (s.town === state.town) n++; });
    statusEl.textContent = "Showing " + shown.length + " of " + n + " spots in " + TOWNS[state.town] + (anyFilter() ? " with these filters." : ".");
    var me = $("[data-pk-map-empty]"); if (me) me.hidden = shown.length > 0 || !mapOK;
    if (mapOK) {
      cluster.clearLayers(); markers = {};
      var pts = [];
      shown.forEach(function (s) {
        var m = L.marker([s.lat, s.lng], { icon: pinIcon(s), title: s.name, keyboard: true, riseOnHover: true, alt: s.name });
        m.bindPopup(function () { return popupFor(s); }, { className: "pk-popup", maxWidth: 300, autoPanPadding: [24, 24] });
        m.on("click", function () { setActive(s.id); scrollCardIntoList(s.id); });
        markers[s.id] = m; cluster.addLayer(m); pts.push([s.lat, s.lng]);
      });
      if (fit) {
        var t = DATA.towns[state.town];
        if (pts.length > 1 && anyFilter()) map.fitBounds(pts, { padding: [40, 40], maxZoom: 17, animate: false });
        else if (pts.length === 1) map.setView(pts[0], 17, { animate: false });
        else if (t) map.setView(t.center, t.zoom, { animate: false });
      }
      if (activeId && !ids[activeId]) setActive("");
    }
  }

  /* ---------- tabs ---------- */
  function setTown(t, noFit) {
    if (!TOWNS[t]) return;
    state.town = t;
    $$("[data-pk-tab]").forEach(function (b) {
      var on = b.getAttribute("data-pk-tab") === t;
      b.setAttribute("aria-selected", on ? "true" : "false"); b.setAttribute("tabindex", on ? "0" : "-1");
    });
    $$("[data-pk-panel]").forEach(function (p) { p.hidden = p.getAttribute("data-pk-panel") !== t; });
    $$("[data-pk-tips]").forEach(function (p) { p.hidden = p.getAttribute("data-pk-tips") !== t; });
    var tn = $("[data-pk-tips-town]"); if (tn) tn.textContent = TOWNS[t];
    var col = $("[data-pk-listcol]"); if (col) col.scrollTop = 0;
    setActive("");
    if (mapOK) map.closePopup();
    refresh(!noFit);
    if (mapOK && noFit) { var tt = DATA.towns[t]; if (tt) map.setView(tt.center, tt.zoom, { animate: false }); refresh(false); }
    if (mapOK) setTimeout(function () { map.invalidateSize(); }, 0);
  }
  function initTabs() {
    var tabs = $$("[data-pk-tab]");
    tabs.forEach(function (b, k) {
      b.addEventListener("click", function () { setTown(b.getAttribute("data-pk-tab")); });
      b.addEventListener("keydown", function (ev) {
        var d = ev.key === "ArrowRight" ? 1 : ev.key === "ArrowLeft" ? -1 : 0;
        if (ev.key === "Home") d = -k; else if (ev.key === "End") d = tabs.length - 1 - k;
        if (!d) return;
        ev.preventDefault();
        var nb = tabs[(k + d + tabs.length) % tabs.length];
        setTown(nb.getAttribute("data-pk-tab")); nb.focus();
      });
    });
  }
  function resetFilters() {
    state.type = "all"; state.cost = "all"; state.limit = "all"; state.overnight = false; state.access = false; state.ev = false;
    $$("[data-pk-f]").forEach(function (b) {
      var f = b.getAttribute("data-pk-f"), v = b.getAttribute("data-v");
      b.setAttribute("aria-pressed", (f === "overnight" || f === "access" || f === "ev") ? "false" : (v === "all" ? "true" : "false"));
    });
    refresh(true);
  }
  function initFilters() {
    $$("[data-pk-f]").forEach(function (b) {
      b.addEventListener("click", function () {
        var f = b.getAttribute("data-pk-f"), v = b.getAttribute("data-v");
        if (f === "overnight" || f === "access" || f === "ev") {
          state[f] = !state[f]; b.setAttribute("aria-pressed", state[f] ? "true" : "false");
        } else {
          state[f] = v;
          $$('[data-pk-f="' + f + '"]').forEach(function (x) { x.setAttribute("aria-pressed", x === b ? "true" : "false"); });
        }
        refresh(true);
      });
    });
    root.addEventListener("click", function (ev) {
      var t = ev.target;
      while (t && t !== root) {
        if (t.hasAttribute && t.hasAttribute("data-pk-reset")) { resetFilters(); return; }
        if (t.hasAttribute && t.hasAttribute("data-pk-show")) { openSpot(t.getAttribute("data-pk-show"), true); return; }
        if (t.hasAttribute && t.hasAttribute("data-pk-pop-details")) { var id = t.getAttribute("data-pk-pop-details"); setActive(id); scrollCardIntoList(id); var c = document.getElementById("pk-" + id); if (c && c.focus) { try { c.focus({ preventScroll: true }); } catch (e) { c.focus(); } } return; }
        if (t.hasAttribute && t.hasAttribute("data-pk-fix")) { setFixSpot(t.getAttribute("data-pk-fix")); return; }
        t = t.parentNode;
      }
    });
  }

  /* ---------- tips link follows the current town ---------- */
  /* One #pk-tips section holds the current town's tips, so the jump link just targets it. */

  /* ---------- Parking Tonight banner ---------- */
  function chicagoDate(offsetDays) {
    var d = new Date(), p = {};
    try {
      new Intl.DateTimeFormat("en-US", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(d).forEach(function (x) { p[x.type] = x.value; });
      var base = Date.UTC(+p.year, +p.month - 1, +p.day) + (offsetDays || 0) * 86400000, b = new Date(base);
      return { iso: b.getUTCFullYear() + "-" + pad(b.getUTCMonth() + 1) + "-" + pad(b.getUTCDate()), dow: b.getUTCDay() };
    } catch (e) {
      var b2 = new Date(d.getTime() + (offsetDays || 0) * 86400000);
      return { iso: b2.getFullYear() + "-" + pad(b2.getMonth() + 1) + "-" + pad(b2.getDate()), dow: b2.getDay() };
    }
  }
  function clock(hhmm) {
    var m = /^(\d{1,2}):(\d{2})/.exec(hhmm || ""); if (!m) return "";
    var h = +m[1], mm = m[2], ap = h >= 12 ? "pm" : "am"; h = h % 12; if (h === 0) h = 12;
    return h + (mm === "00" ? "" : ":" + mm) + " " + ap;
  }
  function getJSON(url) {
    if (!window.fetch) return Promise.resolve(null);
    return fetch(url, { credentials: "same-origin" }).then(function (r) { return r.ok ? r.json() : null; }).catch(function () { return null; });
  }
  function initTonight() {
    var box = $("[data-pk-tonight]"), list = $("[data-pk-tonight-list]"), title = $("[data-pk-tonight-title]");
    if (!box) return;
    var today = chicagoDate(0), tomorrow = chicagoDate(1), found = [], W = DATA.watch || { venues: [], titles: [] };
    function when(iso) { return iso === today.iso ? "Tonight" : "Tomorrow"; }
    function add(iso, townKey, label, note, url, time) { found.push({ iso: iso, town: townKey, label: label, note: note, url: url, time: time }); }
    Promise.all([getJSON("../data/live-music.json"), getJSON("../data/events.json")]).then(function (res) {
      var lm = res[0], ev = res[1], seen = {};
      ((lm && lm.shows) || []).forEach(function (s) {
        if (s.date !== today.iso && s.date !== tomorrow.iso) return;
        W.venues.forEach(function (v) {
          if (String(s.venue || "").toLowerCase().indexOf(v.match.toLowerCase()) < 0) return;
          var key = v.match + s.date + s.start; if (seen[key]) return; seen[key] = 1;
          add(s.date, v.town, v.label + (s.act ? ": " + s.act : ""), v.note, s.url, clock(s.start));
        });
      });
      ((ev && ev.events) || []).forEach(function (e) {
        var d0 = String(e.start || "").slice(0, 10), d1 = String(e.end || e.start || "").slice(0, 10) || d0;
        [today.iso, tomorrow.iso].forEach(function (iso) {
          if (iso < d0 || iso > d1) return;
          W.titles.forEach(function (t) {
            if (!new RegExp(t.re, "i").test(e.title || "")) return;
            if (t.not && new RegExp(t.not, "i").test(e.title || "")) return;
            var key = t.label + iso; if (seen[key]) return; seen[key] = 1;
            add(iso, t.town, t.label, t.note, e.url, "");
          });
        });
      });
      (DATA.major_events || []).forEach(function (m) {
        [today, tomorrow].forEach(function (d) {
          if (d.iso < m.from || d.iso > m.to || d.dow !== m.weekday) return;
          var key = m.id + d.iso; if (seen[key]) return; seen[key] = 1;
          add(d.iso, m.town, m.title, m.note, m.url, m.time);
        });
      });
      if (!found.length) return;
      found.sort(function (a, b) { return a.iso < b.iso ? -1 : a.iso > b.iso ? 1 : (ORDER.indexOf(a.town) - ORDER.indexOf(b.town)); });
      title.textContent = found.some(function (f) { return f.iso === today.iso; }) ? "Parking Tonight: Expect Busy Downtown Streets" : "Parking Tomorrow: Expect Busy Downtown Streets";
      found.forEach(function (f) {
        var li = el("li", null, [el("strong", { text: when(f.iso) + " in " + TOWNS[f.town] + ": " }), f.label + (f.time ? " (" + f.time + ")" : "") + ". " + f.note + " "]);
        var a = el("a", { href: "#pk-tips", "data-pk-tonight-town": f.town, text: "See " + TOWNS[f.town] + " parking tips" });
        li.appendChild(a); list.appendChild(li);
      });
      box.hidden = false;
      $$("[data-pk-tonight-town]").forEach(function (a) { a.addEventListener("click", function () { setTown(a.getAttribute("data-pk-tonight-town")); }); });
    });
  }

  /* ---------- correction form ---------- */
  var refSel = $("[data-pk-ref]"), refLabel = $("[data-pk-ref-label]"), refTown = $("[data-pk-ref-town]");
  function buildRefs() {
    if (!refSel) return;
    ORDER.forEach(function (t) {
      var g = el("optgroup", { label: TOWNS[t] });
      SPOTS.filter(function (s) { return s.town === t; }).forEach(function (s) { g.appendChild(el("option", { value: s.id, text: s.name })); });
      g.appendChild(el("option", { value: "missing-" + t, text: "Not listed: a spot in " + TOWNS[t] }));
      refSel.appendChild(g);
    });
    refSel.addEventListener("change", syncRef);
  }
  function syncRef() {
    var v = refSel.value, s = BY_ID[v], t = "", lab = "";
    if (s) { t = s.town; lab = s.name; }
    else if (/^missing-/.test(v)) { t = v.slice(8); lab = "Not listed (" + TOWNS[t] + ")"; }
    if (refLabel) refLabel.value = lab; if (refTown) refTown.value = t;
  }
  function setFixSpot(id) { if (refSel && BY_ID[id]) { refSel.value = id; syncRef(); } }
  function setError(form, msg) {
    var e = $(".nb-form__error", form);
    if (!e) return;
    e.textContent = msg || ""; e.hidden = !msg;
    if (msg && e.scrollIntoView) e.scrollIntoView({ block: "center" });
  }
  function initForm() {
    var form = $("[data-pk-form]");
    if (!form) return;
    var started = $('input[name="started"]', form), thanks = $("[data-pk-thanks]");
    if (started) started.value = String(Date.now());
    form.addEventListener("submit", function (e) {
      if (!window.fetch || !window.FormData) return;
      syncRef();
      if (!form.checkValidity()) { e.preventDefault(); setError(form, "Please fill in each required field, and agree to the Legal Statements."); if (form.reportValidity) form.reportValidity(); return; }
      e.preventDefault(); setError(form, "");
      var btn = $(".nb-submit", form); if (btn) btn.disabled = true;
      fetch(form.getAttribute("action"), { method: "POST", body: new FormData(form), credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
        .then(function (r) { return r.json().catch(function () { return null; }); })
        .then(function (d) {
          if (btn) btn.disabled = false;
          if (!d || !d.ok) { setError(form, (d && (d.message || d.error)) || "Your correction could not be saved. Please try again."); return; }
          form.hidden = true; thanks.hidden = false;
          $("[data-pk-thanks-msg]", thanks).textContent = d.message || "Thank you! We will check this against the city's information.";
          form.reset(); if (started) started.value = String(Date.now());
          if (thanks.focus) thanks.focus();
        })
        .catch(function () { if (btn) btn.disabled = false; setError(form, "We could not reach the site. Please check your connection and try again."); });
    });
    var back = $('[data-pk-thanks] a[href="#pk-map"]');
    if (back) back.addEventListener("click", function () { form.hidden = false; thanks.hidden = true; });
  }

  /* ---------- start ---------- */
  function start() {
    var q = /[?&]town=([a-z-]+)/.exec(location.search), hash = (location.hash || "").replace("#", "");
    if (q && TOWNS[q[1]]) state.town = q[1];
    var deep = /^pk-(.+)$/.exec(hash), spot = deep && BY_ID[deep[1]];
    if (spot) state.town = spot.town;
    initTabs(); initFilters(); buildRefs(); initForm();
    initMap();
    setTown(state.town);
    initTonight();
    if (spot) { setTimeout(function () { openSpot(spot.id, false); var c = document.getElementById("pk-" + spot.id); if (c && c.scrollIntoView) c.scrollIntoView({ block: "start" }); }, 80); }
    else if (hash === "pk-tips" || hash === "correction" || hash === "pk-map" || hash === "pk-about") {
      setTimeout(function () { var t = document.getElementById(hash); if (t && t.scrollIntoView) t.scrollIntoView({ block: "start" }); }, 80);
    }
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start); else start();
  window.addEventListener("load", function () { if (mapOK) map.invalidateSize(); });
})();
