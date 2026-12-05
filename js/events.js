/* Events Map & Calendar (/events/): filters, Leaflet map, month grid, list view, Add to My Calendar.
   Plain ES5 so it runs the same in Chrome, Safari (iOS too), Edge and Firefox. All times are America/Chicago wall time. */
(function () {
  "use strict";

  var DATA_URL = "../data/events.json";
  var ICS_URL = "../api/event-ics.php?id=";
  var COMMUNITY_URL = "/data/community.json";
  var COMMUNITY_GEO_URL = "/data/community-geo.json";
  var COMMUNITY_GEO_API = "/api/community-geo.php";
  var TOWN_CENTER = {
    "Batavia": { lat: 41.851976, lng: -88.308207 },
    "Geneva": { lat: 41.886451, lng: -88.308889 },
    "St. Charles": { lat: 41.914156, lng: -88.313159 }
  };
  var SECTION_CAT = {
    "schools": "Schools", "parks": "Parks & Nature", "forest-preserve": "Parks & Nature",
    "library": "Library", "city-events": "Community", "local-business": "Community",
    "attractions": "Community", "city-business": "Community", "impacts": "Community",
    "trending-news": "Community", "kane-county": "Community", "new-illinois-laws": "Community"
  };
  var TOWN_SLUG = { "Batavia": "batavia", "Geneva": "geneva", "St. Charles": "st-charles" };
  var SLUG_TOWN = { "batavia": "Batavia", "geneva": "Geneva", "st-charles": "St. Charles" };
  var TOWN_COLOR = { "Batavia": "#0B6E6B", "Geneva": "#8B3044", "St. Charles": "#1B4F91" };
  var MONTHS = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
  var DAYS = ["Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
  var LIST_PAGE = 50;

  var root = document.getElementById("ev-app");
  if (!root) return;

  function $(sel, ctx) { return (ctx || document).querySelector(sel); }
  function $$(sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); }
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
  function slug(s) { return String(s).toLowerCase().replace(/&/g, "and").replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, ""); }

  /* ---------- Chicago clock and date math (strings "YYYY-MM-DD") ---------- */
  function chicagoNow() {
    var out = { date: "", min: 0 };
    try {
      var parts = new Intl.DateTimeFormat("en-US", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit", hourCycle: "h23" }).formatToParts(new Date());
      var p = {};
      parts.forEach(function (x) { p[x.type] = x.value; });
      out.date = p.year + "-" + p.month + "-" + p.day;
      out.min = (parseInt(p.hour, 10) % 24) * 60 + parseInt(p.minute, 10);
    } catch (e) {
      var d = new Date();
      out.date = d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate());
      out.min = d.getHours() * 60 + d.getMinutes();
    }
    return out;
  }
  function toD(s) { var m = s.split("-"); return new Date(Date.UTC(+m[0], +m[1] - 1, +m[2])); }
  function fromD(d) { return d.getUTCFullYear() + "-" + pad(d.getUTCMonth() + 1) + "-" + pad(d.getUTCDate()); }
  function addDays(s, n) { var d = toD(s); d.setUTCDate(d.getUTCDate() + n); return fromD(d); }
  function dow(s) { return toD(s).getUTCDay(); }
  function endOfMonth(s) { var d = toD(s); return fromD(new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 0))); }
  function validDate(s) { return /^\d{4}-\d{2}-\d{2}$/.test(s || "") && fromD(toD(s)) === s; }
  function longDay(s) { var d = toD(s); return DAYS[d.getUTCDay()] + ", " + MONTHS[d.getUTCMonth()] + " " + d.getUTCDate(); }
  function shortDay(s) { var d = toD(s); return MONTHS[d.getUTCMonth()].slice(0, 3) + " " + d.getUTCDate(); }
  function fmtMin(m) {
    var h = Math.floor(m / 60) % 24, mi = m % 60, ap = h >= 12 ? "p.m." : "a.m.";
    var h12 = h % 12 === 0 ? 12 : h % 12;
    return h12 + (mi ? ":" + pad(mi) : "") + " " + ap;
  }

  var NOW = chicagoNow();
  var TODAY = NOW.date;

  /* ---------- Data prep ---------- */
  var ALL = [], BY_ID = {}, GEN = "";
  function prep(e) {
    e.d1 = e.start.slice(0, 10);
    e.d2 = (e.end || e.start).slice(0, 10);
    e.m1 = e.all_day ? null : (+e.start.slice(11, 13)) * 60 + (+e.start.slice(14, 16));
    e.m2 = (!e.all_day && e.end && e.d2 === e.d1) ? (+e.end.slice(11, 13)) * 60 + (+e.end.slice(14, 16)) : null;
    e.hay = (e.title + " " + e.venue + " " + e.description).toLowerCase();
    return e;
  }
  function ended(e) {
    if (e.d2 < TODAY) return true;
    if (e.d2 === TODAY && e.d1 === TODAY && e.m1 !== null) {
      var end = e.m2 !== null ? e.m2 : e.m1 + 120;
      return end < NOW.min;
    }
    return false;
  }

  /* ---------- State and URL ---------- */
  var S = { town: "", when: "", date: "", fam: false, free: false, cat: "", view: "", month: "", day: "" };
  var CATS = {};   // slug -> label

  function readURL() {
    var q = {}, s = (location.search || "").replace(/^\?/, "");
    s.split("&").forEach(function (kv) {
      if (!kv) return;
      var i = kv.indexOf("="), k = decodeURIComponent(kv.slice(0, i < 0 ? kv.length : i)), v = i < 0 ? "" : decodeURIComponent(kv.slice(i + 1).replace(/\+/g, " "));
      q[k] = v;
    });
    S.town = SLUG_TOWN[q.town] ? q.town : "";
    S.when = /^(today|weekend|week|month)$/.test(q.when || "") ? q.when : "";
    S.date = validDate(q.date) ? q.date : "";
    if (S.date) S.when = "";
    S.fam = q.family === "1";
    S.free = q.free === "1";
    S.cat = q.cat && CATS[q.cat] ? q.cat : "";
    S.view = /^(month|list)$/.test(q.view || "") ? q.view : "";
    S.month = /^\d{4}-\d{2}$/.test(q.month || "") ? q.month : "";
    S.day = validDate(q.day) ? q.day : "";
  }
  function writeURL() {
    var p = [];
    if (S.town) p.push("town=" + S.town);
    if (S.when) p.push("when=" + S.when);
    if (S.date) p.push("date=" + S.date);
    if (S.fam) p.push("family=1");
    if (S.free) p.push("free=1");
    if (S.cat) p.push("cat=" + S.cat);
    if (S.view) p.push("view=" + S.view);
    if (S.month && S.view !== "list") p.push("month=" + S.month);
    if (S.day) p.push("day=" + S.day);
    var url = location.pathname + (p.length ? "?" + p.join("&") : "") + (location.hash || "");
    try { history.replaceState(null, "", url); } catch (e) { /* file:// and old webviews */ }
  }

  /* ---------- Filtering ---------- */
  function range() {
    var from = TODAY, to = "9999-12-31", dw = dow(TODAY);
    if (S.date) { from = to = S.date; }
    else if (S.when === "today") { to = TODAY; }
    else if (S.when === "weekend") {
      if (dw >= 1 && dw <= 4) from = addDays(TODAY, 5 - dw);
      to = addDays(TODAY, dw === 0 ? 0 : 7 - dw);
    }
    else if (S.when === "week") { to = addDays(TODAY, 6); }
    else if (S.when === "month") { to = endOfMonth(TODAY); }
    return { from: from, to: to };
  }
  function matches(e, r) {
    if (ended(e)) return false;
    if (S.town && TOWN_SLUG[e.town] !== S.town && !e.everywhere) return false;
    if (S.fam && !e.family_friendly) return false;
    if (S.free && !e.free) return false;
    if (S.cat && slug(e.category) !== S.cat) return false;
    return e.d1 <= r.to && e.d2 >= r.from;
  }
  var FILTERED = [];
  function applyFilters() {
    var r = range();
    FILTERED = ALL.filter(function (e) { return matches(e, r); });
    FILTERED.sort(function (a, b) {
      var ak = a.d1 < TODAY ? TODAY : a.d1, bk = b.d1 < TODAY ? TODAY : b.d1;
      if (ak !== bk) return ak < bk ? -1 : 1;
      if (a.m1 == null && b.m1 == null) return (a.title || "").localeCompare(b.title || "");
      if (a.m1 == null) return -1;
      if (b.m1 == null) return 1;
      if (a.m1 !== b.m1) return a.m1 - b.m1;
      return (a.title || "").localeCompare(b.title || "");
    });
    return r;
  }

  /* ---------- Event text and Add to My Calendar ---------- */
  function whenText(e) {
    var day = e.d1 === e.d2 ? shortDay(e.d1) : shortDay(e.d1) + " – " + shortDay(e.d2);
    if (e.all_day) return day + " · " + (e.time_listed === false && e.d1 === e.d2 ? "Time Not Listed" : "All Day");
    var t = fmtMin(e.m1);
    if (e.m2 !== null && e.m2 > e.m1) t += " – " + fmtMin(e.m2);
    return day + " · " + t;
  }
  function compact(s) { return s.replace(/[-:]/g, ""); }
  function wall(e, which) {   // wall-clock "YYYYMMDDTHHMMSS" for start or end (end defaults to +1 hour)
    if (which === "s") return compact(e.start.slice(0, 19));
    if (e.end) return compact(e.end.slice(0, 19));
    var d = toD(e.d1); d.setUTCHours(Math.floor(e.m1 / 60) + 1, e.m1 % 60, 0, 0);
    return fromD(d).replace(/-/g, "") + "T" + pad(d.getUTCHours()) + pad(d.getUTCMinutes()) + "00";
  }
  function wallISO(e, which) { var w = wall(e, which); return w.slice(0, 4) + "-" + w.slice(4, 6) + "-" + w.slice(6, 8) + "T" + w.slice(9, 11) + ":" + w.slice(11, 13) + ":" + w.slice(13, 15); }
  function loc(e) { return e.venue + (e.address ? ", " + e.address : ""); }
  function body(e) { return (e.description ? e.description + "\n\n" : "") + (e.url ? "Details: " + e.url + "\n" : "") + "Listed by the Fox Valley Daily Digest."; }
  function googleURL(e) {
    var dates = e.all_day ? e.d1.replace(/-/g, "") + "/" + addDays(e.d2, 1).replace(/-/g, "") : wall(e, "s") + "/" + wall(e, "e");
    return "https://calendar.google.com/calendar/render?action=TEMPLATE&text=" + encodeURIComponent(e.title) + "&dates=" + dates +
      "&ctz=America%2FChicago&details=" + encodeURIComponent(body(e)) + "&location=" + encodeURIComponent(loc(e));
  }
  function outlookURL(e) {
    var s = e.all_day ? e.d1 + "T00:00:00" : wallISO(e, "s"), n = e.all_day ? addDays(e.d2, 1) + "T00:00:00" : wallISO(e, "e");
    return "https://outlook.live.com/calendar/0/deeplink/compose?path=%2Fcalendar%2Faction%2Fcompose&rru=addevent&subject=" + encodeURIComponent(e.title) +
      "&startdt=" + encodeURIComponent(s) + "&enddt=" + encodeURIComponent(n) + "&allday=" + (e.all_day ? "true" : "false") +
      "&location=" + encodeURIComponent(loc(e)) + "&body=" + encodeURIComponent(body(e));
  }
  function calMenu(e) {
    var d = el("details", { "class": "ev-cal" });
    d.appendChild(el("summary", { "class": "ev-btn ev-btn--gold", text: "Add to My Calendar", "aria-label": "Add " + e.title + " to my calendar" }));
    var menu = el("div", { "class": "ev-cal__menu", role: "group", "aria-label": "Calendar choices" });
    menu.appendChild(el("a", { href: ICS_URL + encodeURIComponent(e.id), download: "fox-valley-event.ics", text: "Apple Calendar or Outlook (.ics File)" }));
    menu.appendChild(el("a", { href: googleURL(e), target: "_blank", rel: "noopener noreferrer", text: "Google Calendar" }, [el("span", { "class": "visually-hidden", text: " (opens in a new tab)" })]));
    menu.appendChild(el("a", { href: outlookURL(e), target: "_blank", rel: "noopener noreferrer", text: "Outlook.com" }, [el("span", { "class": "visually-hidden", text: " (opens in a new tab)" })]));
    d.appendChild(menu);
    // One menu open at a time.
    d.addEventListener("toggle", function () {
      if (!d.open) return;
      $$("details.ev-cal[open]").forEach(function (o) { if (o !== d) o.removeAttribute("open"); });
    });
    return d;
  }
  function tags(e) {
    var ul = el("ul", { "class": "ev-tags", "aria-label": "Event details" });
    ul.appendChild(el("li", { "class": "ev-tag ev-tag--town ev-tag--" + TOWN_SLUG[e.town], text: e.town }));
    if (e.free) ul.appendChild(el("li", { "class": "ev-tag ev-tag--free", text: "Free" }));
    if (e.family_friendly) ul.appendChild(el("li", { "class": "ev-tag ev-tag--family", text: "Family Friendly" }));
    ul.appendChild(el("li", { "class": "ev-tag", text: e.category }));
    if (e.submitted) ul.appendChild(el("li", { "class": "ev-tag ev-tag--submitted", text: "Reader Submitted" }));
    return ul;
  }
  function detailsLink(e) {
    if (!e.url) return null;
    return el("a", { "class": "ev-btn ev-btn--line", href: e.url, target: "_blank", rel: "noopener noreferrer" },
      ["Details", el("span", { "class": "visually-hidden", text: " for " + e.title + " (opens in a new tab)" })]);
  }
  function card(e, opts) {
    opts = opts || {};
    var a = el("article", { "class": "ev-card" + (opts.popup ? " ev-card--pop" : ""), id: opts.popup ? null : "ev-" + e.id });
    a.appendChild(el("h4", { "class": "ev-card__title", text: e.title }));
    a.appendChild(el("p", { "class": "ev-card__when", text: whenText(e) }));
    var v = e.venue + (e.address && e.address.indexOf(e.venue) !== 0 ? " · " + e.address : "");
    if (v) a.appendChild(el("p", { "class": "ev-card__venue", text: v + (e.approx ? " (approximate pin)" : "") }));
    a.appendChild(tags(e));
    if (e.description && !opts.popup) a.appendChild(el("p", { "class": "ev-card__desc", text: e.description }));
    var act = el("div", { "class": "ev-card__actions" });
    if (e.page && !opts.popup) act.appendChild(el("a", { "class": "ev-btn ev-btn--gold", href: "../" + e.page }, ["Event Page", el("span", { "class": "visually-hidden", text: " for " + e.title })]));
    var dl = detailsLink(e); if (dl) act.appendChild(dl);
    if (!opts.popup && e.lat != null) {
      var b = el("button", { "class": "ev-btn ev-btn--line", type: "button", text: "Show on Map", "aria-label": "Show " + e.title + " on the map" });
      b.addEventListener("click", function () { showOnMap(e); });
      act.appendChild(b);
    }
    act.appendChild(calMenu(e));
    a.appendChild(act);
    return a;
  }

  /* ---------- Filter bar ---------- */
  function syncControls() {
    $$("[data-town]").forEach(function (b) { b.setAttribute("aria-pressed", String((b.getAttribute("data-town") || "") === S.town)); });
    $$("[data-when]").forEach(function (b) {
      var w = b.getAttribute("data-when");
      b.setAttribute("aria-pressed", String(w === (S.date ? "__none" : (S.when || "any"))));
    });
    $("#ev-family").setAttribute("aria-pressed", String(S.fam));
    $("#ev-free").setAttribute("aria-pressed", String(S.free));
    $("#ev-date").value = S.date || "";
    $("#ev-cat").value = S.cat;
  }
  function rangeLabel(r) {
    if (S.date) return longDay(S.date);
    if (!S.when) return "Every upcoming date";
    if (r.from === r.to) return longDay(r.from);
    return shortDay(r.from) + " – " + shortDay(r.to);
  }

  /* ---------- Map ---------- */
  var map, cluster, markers = {}, mapReady = false;
  var coarse = (window.matchMedia && window.matchMedia("(pointer: coarse)").matches) || ("ontouchstart" in window && navigator.maxTouchPoints > 0);

  function pinIcon(town, n) {
    var html = '<span class="ev-pin ev-pin--' + TOWN_SLUG[town] + '"><b>' + (n > 1 ? n : "") + '</b></span>';
    return L.divIcon({ html: html, className: "ev-pin-wrap", iconSize: [38, 44], iconAnchor: [19, 40], popupAnchor: [0, -36] });
  }
  function groupByVenue(list) {
    var g = {}, order = [];
    list.forEach(function (e) {
      if (e.lat == null) return;
      var k = e.lat.toFixed(5) + "," + e.lng.toFixed(5);
      if (!g[k]) { g[k] = { key: k, lat: e.lat, lng: e.lng, town: e.town, events: [] }; order.push(k); }
      g[k].events.push(e);
    });
    return order.map(function (k) { return g[k]; });
  }
  // Keep the popup node in the document while paging. Leaflet treats a click as a
  // map click (and closes the popup) if setContent detaches the event target, because
  // _isClickDisabled then cannot walk up to the popup's _leaflet_disable_click flag.
  function stopMapEvent(ev, alsoPrevent) {
    if (!ev) return;
    if (ev.stopPropagation) ev.stopPropagation();
    if (ev.stopImmediatePropagation) ev.stopImmediatePropagation();
    if (alsoPrevent && ev.preventDefault) ev.preventDefault();
    if (window.L && L.DomEvent) {
      L.DomEvent.stopPropagation(ev);
      if (alsoPrevent) L.DomEvent.preventDefault(ev);
    }
  }
  function shield(node) {
    if (!node) return;
    node._leaflet_disable_click = true;
    if (window.L && L.DomEvent) {
      L.DomEvent.disableClickPropagation(node);
      L.DomEvent.disableScrollPropagation(node);
    }
  }
  function popupNode(group, startIdx) {
    var wrap = el("div", { "class": "ev-pop", tabindex: "0", role: "dialog", "aria-label": "Events at this venue" });
    var idx = startIdx || 0;
    var n = group.events.length;
    var count, body, prev, next;
    if (n > 1) {
      var nav = el("div", { "class": "ev-pop__nav" });
      prev = el("button", { type: "button", "class": "ev-pop__step ev-pop__step--prev", "aria-label": "Previous event at this venue", text: "‹" });
      next = el("button", { type: "button", "class": "ev-pop__step ev-pop__step--next", "aria-label": "Next event at this venue", text: "›" });
      count = el("span", { "class": "ev-pop__count", "aria-live": "polite" });
      nav.appendChild(prev); nav.appendChild(count); nav.appendChild(next);
      wrap.appendChild(nav);
      function go(delta, ev) {
        stopMapEvent(ev, true);
        idx = (idx + delta + n) % n;
        paint();
        var stay = delta < 0 ? prev : next;
        if (stay && stay.focus) {
          try { stay.focus({ preventScroll: true }); } catch (err) { stay.focus(); }
        }
      }
      function bindArrow(btn, delta) {
        btn.addEventListener("click", function (ev) { go(delta, ev); });
        ["mousedown", "pointerdown", "touchstart", "dblclick"].forEach(function (type) {
          btn.addEventListener(type, function (ev) { stopMapEvent(ev, false); }, type === "touchstart" ? { passive: true } : false);
        });
        shield(btn);
      }
      bindArrow(prev, -1);
      bindArrow(next, 1);
      shield(nav);
      wrap.addEventListener("keydown", function (ev) {
        var k = ev.key || ev.keyCode;
        if (k === "ArrowLeft" || k === "Left" || k === 37) go(-1, ev);
        else if (k === "ArrowRight" || k === "Right" || k === 39) go(1, ev);
      });
    }
    body = el("div", { "class": "ev-pop__body" });
    wrap.appendChild(body);
    shield(wrap);
    function paint() {
      var e = group.events[idx];
      if (count) count.textContent = (idx + 1) + " of " + n + " Events Here";
      if (prev) prev.setAttribute("aria-label", "Previous event at this venue, " + (idx + 1) + " of " + n);
      if (next) next.setAttribute("aria-label", "Next event at this venue, " + (idx + 1) + " of " + n);
      wrap.setAttribute("aria-label", (e.title || "Event") + " at this venue" + (n > 1 ? ", " + (idx + 1) + " of " + n : ""));
      body.innerHTML = "";
      body.appendChild(card(e, { popup: true }));
      var m = markers[group.key];
      var pop = m && m.getPopup && m.getPopup();
      if (pop && pop._map && pop.isOpen && pop.isOpen()) {
        setTimeout(function () {
          if (!pop._map || (pop.isOpen && !pop.isOpen())) return;
          if (pop._updateLayout) pop._updateLayout();
          if (pop._updatePosition) pop._updatePosition();
          if (pop._adjustPan) pop._adjustPan();
        }, 0);
      }
    }
    paint();
    return wrap;
  }
  function renderMap() {
    if (!mapReady) return;
    cluster.clearLayers();
    markers = {};
    var groups = groupByVenue(FILTERED), bounds = [];
    groups.forEach(function (g) {
      var m = L.marker([g.lat, g.lng], { icon: pinIcon(g.town, g.events.length), keyboard: true, title: g.events[0].venue + " · " + g.events.length + (g.events.length === 1 ? " event" : " events"), alt: g.events[0].venue, riseOnHover: true });
      m.bindPopup(function () { return popupNode(g, 0); }, { maxWidth: 320, minWidth: 240, autoPanPadding: [24, 24], className: "ev-popup" });
      markers[g.key] = m; m._g = g;
      cluster.addLayer(m);
      bounds.push([g.lat, g.lng]);
    });
    var note = $("#ev-map-note");
    var onMap = groups.reduce(function (n, g) { return n + g.events.length; }, 0);
    var off = FILTERED.length - onMap;
    note.textContent = FILTERED.length ? (onMap + " of " + FILTERED.length + " events are pinned on the map" + (off ? ". " + off + " more " + (off === 1 ? "has" : "have") + " no street address and appear" + (off === 1 ? "s" : "") + " only in the calendar and list below." : ".")) : "";
    $("#ev-map-empty").hidden = groups.length > 0;
    if (bounds.length) {
      try { map.fitBounds(bounds, { padding: [36, 36], maxZoom: 15, animate: false }); } catch (e) { /* hidden map */ }
    } else {
      map.setView([41.8886, -88.3094], 12, { animate: false });
    }
  }
  function showOnMap(e) {
    var k = e.lat.toFixed(5) + "," + e.lng.toFixed(5), m = markers[k];
    var sec = $(".ev-map-wrap");
    if (sec && sec.scrollIntoView) sec.scrollIntoView({ behavior: "smooth", block: "start" });
    if (!m) return;
    unlockMap();
    setTimeout(function () {
      cluster.zoomToShowLayer(m, function () {
        m._g.events.forEach(function (x, i) { if (x.id === e.id) m.getPopup().setContent(popupNode(m._g, i)); });
        m.openPopup();
      });
    }, 350);
  }

  var lockBtn, overlay, hintEl, unlocked = false, hintTimer;
  function lockMap() {
    unlocked = false;
    if (!coarse) return;
    map.dragging.disable();
    overlay.hidden = false;
    lockBtn.hidden = true;
  }
  function unlockMap() {
    if (!coarse) return;
    unlocked = true;
    map.dragging.enable();
    overlay.hidden = true;
    lockBtn.hidden = false;
  }
  function initMap() {
    if (typeof L === "undefined") { $("#ev-map-fail").hidden = false; return; }
    var el0 = $("#ev-map");
    map = L.map(el0, { scrollWheelZoom: false, zoomSnap: 0.5, attributionControl: true, tap: false, keyboard: true });
    L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
      maxZoom: 19, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors'
    }).addTo(map);
    cluster = L.markerClusterGroup({
      showCoverageOnHover: false, maxClusterRadius: 48, spiderfyOnMaxZoom: true, zoomToBoundsOnClick: true,
      iconCreateFunction: function (c) {
        var n = c.getChildCount(), total = c.getAllChildMarkers().reduce(function (s, m) { return s + m._g.events.length; }, 0);
        return L.divIcon({ html: "<span><b>" + total + "</b></span>", className: "ev-cluster", iconSize: [44, 44] });
      }
    });
    map.addLayer(cluster);
    map.setView([41.8886, -88.3094], 12);
    mapReady = true;

    if (!coarse) {
      // Mouse: wheel-zoom only after a click, so page scrolling is never hijacked.
      hintEl = el("div", { "class": "ev-map__hint", "aria-hidden": "true", text: "Click the map to zoom with your scroll wheel" });
      el0.appendChild(hintEl);
      el0.addEventListener("wheel", function () {
        if (map.scrollWheelZoom.enabled()) return;
        hintEl.classList.add("is-on"); clearTimeout(hintTimer);
        hintTimer = setTimeout(function () { hintEl.classList.remove("is-on"); }, 1400);
      }, { passive: true });
      map.on("click focus", function () { map.scrollWheelZoom.enable(); hintEl.classList.remove("is-on"); });
      el0.addEventListener("mouseleave", function () { map.scrollWheelZoom.disable(); });
    } else {
      // Touch: the map starts locked so a thumb swipe scrolls the page. Tap to use it; tap Done to give scrolling back.
      overlay = el("button", { type: "button", "class": "ev-map__lock", "aria-label": "Tap to use the map. Until then, swiping scrolls the page." }, [el("span", { "class": "ev-map__pill", text: "Tap to Use the Map" })]);
      lockBtn = el("button", { type: "button", "class": "ev-map__done", text: "Done", hidden: true, "aria-label": "Done with the map. Swiping scrolls the page again." });
      el0.appendChild(overlay); el0.appendChild(lockBtn);
      overlay.addEventListener("click", unlockMap);
      lockBtn.addEventListener("click", lockMap);
      document.addEventListener("touchstart", function (ev) {
        if (unlocked && !el0.contains(ev.target)) lockMap();
      }, { passive: true });
      lockMap();
    }
    map.on("popupopen", function (ev) {
      var n = ev.popup.getElement();
      if (!n) return;
      $$("details.ev-cal", n).forEach(function (d) { d.addEventListener("toggle", function () { if (d.open) setTimeout(function () { ev.popup._adjustPan && ev.popup._adjustPan(); }, 30); }); });
      var wrap = n.querySelector(".ev-pop");
      if (wrap && wrap.focus) {
        try { wrap.focus({ preventScroll: true }); } catch (err) { wrap.focus(); }
      }
    });
    window.addEventListener("resize", function () { map.invalidateSize(); });
  }

  /* ---------- Calendar ---------- */
  var listShown = LIST_PAGE;
  function eventsOn(dateStr) {
    return FILTERED.filter(function (e) { return e.d1 <= dateStr && e.d2 >= dateStr; });
  }
  function setView(v) {
    var vis = v || "list";
    $("#ev-view-month").setAttribute("aria-pressed", String(vis === "month"));
    $("#ev-view-list").setAttribute("aria-pressed", String(vis === "list"));
    $("#ev-month-wrap").hidden = vis !== "month";
    $("#ev-list-wrap").hidden = vis !== "list";
  }
  function revealDayPanel() {
    var p = $("#ev-day-panel");
    if (!S.day || !p || !p.scrollIntoView) return;
    p.scrollIntoView({ behavior: "smooth", block: "start" });
  }
  function showDay(ds) {
    S.day = ds;
    render(false);
    revealDayPanel();
  }
  function toggleDay(ds) {
    S.day = (S.day === ds ? "" : ds);
    render(false);
    if (S.day) revealDayPanel();
  }
  function renderMonth() {
    var grid = $("#ev-grid"), ym = S.month || TODAY.slice(0, 7);
    var y = +ym.slice(0, 4), m = +ym.slice(5, 7);
    $("#ev-month-label").textContent = MONTHS[m - 1] + " " + y;
    var first = ym + "-01", lead = dow(first), days = new Date(Date.UTC(y, m, 0)).getUTCDate();
    grid.innerHTML = "";
    var i, cells = [];
    for (i = 0; i < lead; i++) cells.push(null);
    for (i = 1; i <= days; i++) cells.push(ym + "-" + pad(i));
    while (cells.length % 7) cells.push(null);
    var r = range();
    cells.forEach(function (ds) {
      if (!ds) { grid.appendChild(el("div", { "class": "ev-day ev-day--blank", "aria-hidden": "true" })); return; }
      var evs = eventsOn(ds), n = evs.length;
      var cell = el("div", { "class": "ev-day" + (ds === TODAY ? " is-today" : "") + (n ? " has-events" : "") + (ds === S.day ? " is-selected" : ""), "data-date": ds, role: "group", "aria-label": longDay(ds) });
      var pick = el("button", { type: "button", "class": "ev-day__pick",
        "aria-pressed": String(ds === S.day), "aria-label": longDay(ds) + ", " + (n ? n + (n === 1 ? " event" : " events") : "no events") + (ds === TODAY ? ", today" : "") + ". Show this day's events." });
      pick.appendChild(el("span", { "class": "ev-day__num", text: String(+ds.slice(8)) }));
      if (n) pick.appendChild(el("span", { "class": "ev-day__count", text: String(n) }));
      if (n) {
        var dots = el("span", { "class": "ev-day__dots", "aria-hidden": "true" });
        var seen = {};
        evs.forEach(function (e) { if (!seen[e.town]) { seen[e.town] = 1; dots.appendChild(el("i", { "class": "ev-dot ev-dot--" + TOWN_SLUG[e.town] })); } });
        pick.appendChild(dots);
      }
      pick.addEventListener("click", function (ev) { ev.stopPropagation(); toggleDay(ds); });
      cell.appendChild(pick);
      if (n) {
        var pv = el("div", { "class": "ev-day__preview" });
        evs.slice(0, 2).forEach(function (e) {
          if (e.url) {
            var a = el("a", { "class": "ev-day__item ev-day__item--" + TOWN_SLUG[e.town], href: e.url, target: "_blank", rel: "noopener noreferrer", title: e.title },
              [e.title, el("span", { "class": "visually-hidden", text: " (opens in a new tab)" })]);
            a.addEventListener("click", function (ev) { ev.stopPropagation(); });
            pv.appendChild(a);
          } else {
            var stub = el("button", { type: "button", "class": "ev-day__item ev-day__item--" + TOWN_SLUG[e.town], title: e.title, text: e.title });
            stub.addEventListener("click", function (ev) { ev.stopPropagation(); showDay(ds); });
            pv.appendChild(stub);
          }
        });
        if (n > 2) {
          var more = el("button", { type: "button", "class": "ev-day__more", text: "+" + (n - 2) + " More", "aria-label": "Show all " + n + " events on " + longDay(ds) });
          more.addEventListener("click", function (ev) { ev.preventDefault(); ev.stopPropagation(); showDay(ds); });
          pv.appendChild(more);
        }
        cell.appendChild(pv);
      }
      cell.addEventListener("click", function (ev) {
        if (ev.target.closest("a, button")) return;
        toggleDay(ds);
      });
      grid.appendChild(cell);
    });

    // prev / next month
    var prev = addMonth(ym, -1), next = addMonth(ym, 1);
    $("#ev-prev").setAttribute("aria-label", "Previous month, " + monthName(prev));
    $("#ev-next").setAttribute("aria-label", "Next month, " + monthName(next));
    $("#ev-prev").disabled = prev < TODAY.slice(0, 7);
    var panel = $("#ev-day-panel");
    panel.innerHTML = "";
    if (S.day && S.day.slice(0, 7) === ym) {
      var evs = eventsOn(S.day);
      panel.appendChild(el("h3", { "class": "ev-day-panel__title", text: longDay(S.day) }));
      if (!evs.length) panel.appendChild(el("p", { "class": "ev-muted", text: "No events match your filters on this day." }));
      evs.forEach(function (e) { panel.appendChild(card(e)); });
    } else {
      panel.appendChild(el("p", { "class": "ev-muted", text: "Select a day to see its events." }));
    }
  }
  function addMonth(ym, n) { var d = new Date(Date.UTC(+ym.slice(0, 4), +ym.slice(5, 7) - 1 + n, 1)); return d.getUTCFullYear() + "-" + pad(d.getUTCMonth() + 1); }
  function monthName(ym) { return MONTHS[+ym.slice(5, 7) - 1] + " " + ym.slice(0, 4); }

  function renderList() {
    var box = $("#ev-list"); box.innerHTML = "";
    var shown = FILTERED.slice(0, listShown), cur = "", sec;
    shown.forEach(function (e) {
      var key = e.d1 < TODAY ? TODAY : e.d1;   // multi-day events already under way list under today
      if (key !== cur) { cur = key; sec = el("section", { "class": "ev-list__day", "aria-label": longDay(key) }); sec.appendChild(el("h3", { "class": "ev-list__date", text: longDay(key) + (key === TODAY ? " · Today" : "") })); box.appendChild(sec); }
      sec.appendChild(card(e));
    });
    var more = $("#ev-more");
    more.hidden = FILTERED.length <= listShown;
    more.textContent = "Show More Events (" + (FILTERED.length - listShown) + " Left)";
  }

  /* ---------- Render everything ---------- */
  function render(recenter) {
    var r = applyFilters();
    syncControls();
    var n = FILTERED.length;
    $("#ev-results").textContent = n === 0 ? "No events match those filters" : n + (n === 1 ? " event" : " events") + " · " + rangeLabel(r);
    $("#ev-empty").hidden = n > 0;
    $("#ev-cal-body").hidden = n === 0;
    // month: keep it on a month that has something when the filter moves
    if (recenter !== false) {
      if (FILTERED.length) {
        var f = FILTERED[0].d1 < TODAY ? TODAY : FILTERED[0].d1;
        if (!S.month || (S.when || S.date)) S.month = f.slice(0, 7);
      } else if (!S.month) S.month = TODAY.slice(0, 7);
      if (S.day && eventsOn(S.day).length === 0) S.day = "";
    }
    if (!S.month) S.month = TODAY.slice(0, 7);
    if (recenter !== false) renderMap();
    if (n) { renderMonth(); renderList(); }
    setView(S.view || "list");
    writeURL();
  }
  function resetAll() {
    S.town = ""; S.when = ""; S.date = ""; S.fam = false; S.free = false; S.cat = ""; S.day = ""; S.month = "";
    listShown = LIST_PAGE;
    render(true);
  }
  function bind() {
    $$("[data-town]").forEach(function (b) { b.addEventListener("click", function () { S.town = b.getAttribute("data-town"); S.day = ""; listShown = LIST_PAGE; render(true); }); });
    $$("[data-when]").forEach(function (b) { b.addEventListener("click", function () { var w = b.getAttribute("data-when"); S.when = w === "any" ? "" : w; S.date = ""; S.day = ""; S.month = ""; listShown = LIST_PAGE; render(true); }); });
    $("#ev-family").addEventListener("click", function () { S.fam = !S.fam; S.day = ""; listShown = LIST_PAGE; render(true); });
    $("#ev-free").addEventListener("click", function () { S.free = !S.free; S.day = ""; listShown = LIST_PAGE; render(true); });
    $("#ev-cat").addEventListener("change", function (ev) { S.cat = ev.target.value; S.day = ""; listShown = LIST_PAGE; render(true); });
    $("#ev-date").addEventListener("change", function (ev) {
      var v = ev.target.value;
      if (validDate(v)) { S.date = v; S.when = ""; S.day = ""; S.month = v.slice(0, 7); } else { S.date = ""; }
      listShown = LIST_PAGE; render(true);
    });
    $("#ev-date").setAttribute("min", TODAY);
    $$(".ev-reset").forEach(function (b) { b.addEventListener("click", resetAll); });
    $("#ev-view-month").addEventListener("click", function () { S.view = "month"; render(false); });
    $("#ev-view-list").addEventListener("click", function () { S.view = "list"; render(false); });
    $("#ev-prev").addEventListener("click", function () { S.month = addMonth(S.month, -1); S.day = ""; render(false); });
    $("#ev-next").addEventListener("click", function () { S.month = addMonth(S.month, 1); S.day = ""; render(false); });
    $("#ev-more").addEventListener("click", function () { listShown += LIST_PAGE; renderList(); });
    window.addEventListener("popstate", function () { readURL(); render(true); });
    document.addEventListener("keydown", function (ev) { if (ev.key === "Escape") $$("details.ev-cal[open]").forEach(function (d) { d.removeAttribute("open"); }); });
    bindSubmitJump();
  }
  function firstSubmitField() {
    var box = document.getElementById("submit-event");
    if (!box) return null;
    return box.querySelector("#sf-section") || box.querySelector("input:not([tabindex='-1']):not([type='hidden']), select, textarea");
  }
  function jumpToSubmit(ev) {
    var box = document.getElementById("submit-event");
    if (!box) return;
    if (ev) ev.preventDefault();
    if (history.replaceState) history.replaceState(null, "", "#submit-event");
    box.scrollIntoView({ behavior: "smooth", block: "start" });
    var first = firstSubmitField();
    setTimeout(function () { if (first && first.focus) first.focus(); }, 400);
  }
  function bindSubmitJump() {
    $$('a[href="#submit-event"], .ev-submit-jump').forEach(function (a) {
      a.addEventListener("click", jumpToSubmit);
    });
    var again = document.querySelector("[data-thanks-again]");
    if (again) {
      again.addEventListener("click", function (ev) {
        ev.preventDefault();
        var form = document.getElementById("submit-form");
        var thanks = document.querySelector(".submit-thanks");
        if (thanks) thanks.hidden = true;
        if (form) {
          form.hidden = false;
          form.reset();
          var evRadio = form.querySelector("[name='kind'][value='event']");
          if (evRadio) evRadio.checked = true;
          var count = form.querySelector("[data-desc-count]");
          if (count) count.textContent = "0";
        }
        jumpToSubmit();
      });
    }
    if (location.hash === "#submit-event") setTimeout(function () { jumpToSubmit(); }, 80);
  }

  function splitLocation(loc) {
    var raw = String(loc || "").replace(/\s+[-–—]\s+[A-Za-z][^-]*$/, "").trim();
    if (!raw) return { venue: "", address: "" };
    var m = raw.match(/^([^,]+),\s+(\d[\s\S]*)$/);
    if (m) return { venue: m[1].trim(), address: m[2].trim() };
    return { venue: raw, address: raw };
  }
  function chicagoOffset(iso) {
    var day = String(iso || "").slice(0, 10);
    if (!/^\d{4}-\d{2}-\d{2}$/.test(day)) return String(iso || "");
    var y = +day.slice(0, 4), mo = +day.slice(5, 7), d = +day.slice(8, 10);
    function nthSunday(year, month, n) {
      var first = new Date(Date.UTC(year, month - 1, 1));
      var day1 = 1 + ((7 - first.getUTCDay()) % 7);
      return day1 + (n - 1) * 7;
    }
    var dst = (mo > 3 && mo < 11) || (mo === 3 && d >= nthSunday(y, 3, 2)) || (mo === 11 && d < nthSunday(y, 11, 1));
    var t = String(iso).length > 10 ? String(iso).slice(10) : "T00:00:00";
    if (t.charAt(0) !== "T") t = "T" + t;
    if (!/T\d{2}:\d{2}/.test(t)) t = "T00:00:00";
    if (t.length < 9) t += ":00";
    return day + t.slice(0, 9) + (dst ? "-05:00" : "-06:00");
  }
  function communityEvents(payload, geo) {
    var out = [], items = (payload && payload.items) || [], i;
    geo = geo || {};
    for (i = 0; i < items.length; i++) {
      var it = items[i];
      if (!it || it.kind !== "event" || !it.starts) continue;
      var town = SLUG_TOWN[it.city] || "";
      var loc = splitLocation(it.location || "");
      var hit = geo[it.id] || geo[String(it.id)] || {};
      if (hit.town && TOWN_SLUG[hit.town]) town = hit.town;
      if (it.geo_town && TOWN_SLUG[it.geo_town]) town = it.geo_town;
      var lat = it.lat != null ? +it.lat : (hit.lat != null ? +hit.lat : null);
      var lng = it.lng != null ? +it.lng : (hit.lng != null ? +hit.lng : null);
      var approx = !!(it.approx || hit.approx);
      if (lat == null || lng == null) {
        var c = TOWN_CENTER[town] || TOWN_CENTER.Geneva;
        lat = c.lat;
        lng = c.lng;
        approx = true;
        if (!town) town = "Geneva";
      }
      if (!town) town = "Geneva";
      var allDay = !/T\d{2}:\d{2}/.test(String(it.starts));
      out.push({
        id: "c" + it.id,
        title: it.title || "Community Event",
        start: chicagoOffset(it.starts),
        end: null,
        all_day: allDay,
        time_listed: !allDay,
        venue: loc.venue || town,
        address: loc.address,
        lat: lat,
        lng: lng,
        approx: approx,
        town: town,
        url: it.link || "",
        source: "Reader submitted" + (it.org ? " · " + it.org : ""),
        description: it.description || "",
        family_friendly: false,
        free: false,
        category: SECTION_CAT[it.section] || "Community",
        submitted: true,
        everywhere: it.city === "all"
      });
    }
    return out;
  }
  function getJSON(url, cb) {
    var x = new XMLHttpRequest();
    x.open("GET", url);
    x.onload = function () {
      if (x.status !== 200) { cb(null); return; }
      try { cb(JSON.parse(x.responseText)); } catch (err) { cb(null); }
    };
    x.onerror = function () { cb(null); };
    x.send();
  }
  function openHash() {
    var h = (location.hash || "").replace(/^#/, "");
    if (h.indexOf("ev-") !== 0) return;
    var e = BY_ID[h.slice(3)];
    if (!e) return;
    if (e.lat != null) showOnMap(e);
    else {
      var node = document.getElementById("ev-" + e.id);
      if (node && node.scrollIntoView) node.scrollIntoView({ block: "center" });
    }
  }
  function applyGeo(geo) {
    var changed = false;
    ALL.forEach(function (e) {
      if (!e.submitted) return;
      var id = String(e.id).replace(/^c/, "");
      var hit = geo[id] || geo[e.id];
      if (!hit || hit.lat == null) return;
      if (e.lat !== hit.lat || e.lng !== hit.lng || !!e.approx !== !!hit.approx) {
        e.lat = hit.lat;
        e.lng = hit.lng;
        e.approx = !!hit.approx;
        if (hit.town && TOWN_SLUG[hit.town]) e.town = hit.town;
        changed = true;
      }
    });
    if (changed) render(true);
  }
  function start(data) {
    ALL = (data.events || []).map(prep).filter(function (e) { return TOWN_SLUG[e.town]; });
    ALL.forEach(function (e) { BY_ID[e.id] = e; CATS[slug(e.category)] = e.category; });
    // Town stat cards: upcoming events that have not ended yet.
    ["Batavia", "Geneva", "St. Charles"].forEach(function (t) {
      var n = ALL.filter(function (e) { return e.town === t && !ended(e); }).length, c = $('[data-stat="' + TOWN_SLUG[t] + '"]');
      if (c) c.textContent = String(n);
    });
    var sel = $("#ev-cat");
    Object.keys(CATS).sort().forEach(function (k) { sel.appendChild(el("option", { value: k, text: CATS[k] })); });
    readURL();
    initMap();
    bind();
    $("#ev-loading").hidden = true;
    $("#ev-ui").hidden = false;
    if (mapReady) map.invalidateSize();
    render(true);
    if (mapReady) setTimeout(function () { map.invalidateSize(); renderMap(); }, 60);
    var src = $("#ev-updated");
    if (src && data.generated_at) src.textContent = "List updated " + data.generated_at.slice(0, 10) + " (America/Chicago).";
    setTimeout(openHash, 400);
  }

  function load() {
    var evData = null, comm = null, geo = {}, left = 3;
    function tick() {
      if (--left > 0) return;
      if (!evData) return fail();
      evData.events = (evData.events || []).concat(communityEvents(comm, geo));
      start(evData);
      var missing = ((comm && comm.items) || []).some(function (it) {
        return it && it.kind === "event" && !((geo[it.id] || geo[String(it.id)] || it).lat);
      });
      if (!missing) return;
      getJSON(COMMUNITY_GEO_API + "?t=" + Date.now(), function (d) {
        if (d && d.items) applyGeo(d.items);
      });
    }
    var bust = "?t=" + Math.floor(Date.now() / 30000);
    getJSON(DATA_URL + "?v=" + (root.getAttribute("data-v") || "1"), function (d) { evData = d; tick(); });
    getJSON(COMMUNITY_URL + bust, function (d) { comm = d; tick(); });
    getJSON(COMMUNITY_GEO_URL + bust, function (d) {
      geo = (d && d.items) ? d.items : (d || {});
      tick();
    });
  }
  function fail() { $("#ev-loading").hidden = true; $("#ev-error").hidden = false; }
  load();
})();
