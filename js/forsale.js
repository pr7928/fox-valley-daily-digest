/* Fox Valley Daily Digest — For Sale form, filters, and map.
   The form works without this file (plain POST to /api/forsale.php). */
(function () {
  "use strict";
  var CATS = {
    furniture: "Furniture",
    electronics: "Electronics",
    "clothing-shoes": "Clothing & Shoes",
    "kids-baby": "Kids & Baby",
    "toys-games": "Toys & Games",
    "tools-garden": "Tools & Garden",
    "sports-outdoors": "Sports & Outdoors",
    "home-kitchen": "Home & Kitchen",
    "vehicles-parts": "Vehicles & Parts",
    "collectibles-antiques": "Collectibles & Antiques",
    "free-stuff": "Free Stuff",
    other: "Other"
  };
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var MAX_PHOTOS = 3;
  var MAX_BYTES = 8 * 1024 * 1024;
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  var items = [];
  var map, cluster, markers = {}, popup, popupId = "", openedAt = 0;

  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }
  function esc(s) {
    return String(s || "").replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function safePhoto(url) {
    url = String(url || "").trim();
    return /^\/images\/for-sale\/[0-9]+-[0-9]+(?:-thumb)?\.(?:webp|jpg|jpeg)$/i.test(url) ? url : "";
  }
  function todayISO() {
    var parts = new Intl.DateTimeFormat("en-CA", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(new Date());
    var y, m, d;
    parts.forEach(function (p) {
      if (p.type === "year") y = p.value;
      if (p.type === "month") m = p.value;
      if (p.type === "day") d = p.value;
    });
    return y + "-" + m + "-" + d;
  }
  function chicagoDate(d) {
    // d is a Date; return YYYY-MM-DD in Chicago. For a date-only string, pass noon to avoid DST edges.
    return todayISO.call && (function () {
      var parts = new Intl.DateTimeFormat("en-CA", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(d);
      var y, m, day;
      parts.forEach(function (p) {
        if (p.type === "year") y = p.value;
        if (p.type === "month") m = p.value;
        if (p.type === "day") day = p.value;
      });
      return y + "-" + m + "-" + day;
    })();
  }
  function weekday(iso) {
    // 0 Sun .. 6 Sat, evaluated at noon UTC-6-ish via Date
    var d = new Date(iso + "T12:00:00");
    return d.getDay();
  }
  function prettyDate(iso) {
    var s = String(iso || "").slice(0, 10);
    if (!/^\d{4}-\d{2}-\d{2}$/.test(s)) return "";
    var d = new Date(s + "T12:00:00");
    if (isNaN(d.getTime())) return "";
    return MONTHS[d.getMonth()] + " " + d.getDate();
  }
  function itemSpan(it) {
    var start = String(it.sale_start || "").slice(0, 10);
    var end = String(it.sale_end || "").slice(0, 10);
    var posted = String(it.posted || "").slice(0, 10);
    if (!/^\d{4}-\d{2}-\d{2}$/.test(start)) start = posted;
    if (!/^\d{4}-\d{2}-\d{2}$/.test(end)) end = start;
    if (start && end && end < start) end = start;
    return { start: start, end: end };
  }
  function dayNum(iso) { return Math.floor(Date.parse(iso + "T12:00:00Z") / 864e5); }
  function sortItems(list) {
    // t643u: garage sales that have not ended, by START date, soonest first;
    // then other listings by posted date, newest first; undated last.
    var today = todayISO();
    function key(it) {
      var s = itemSpan(it);
      if (!s.start) return [2, 0, it.title || ""];
      if (it.garage_sale) {
        if (s.end >= today) return [0, dayNum(s.start), it.title || ""];
        return [3, -dayNum(s.end), it.title || ""];
      }
      return [1, -dayNum(s.start), it.title || ""];
    }
    return list.slice().filter(function (it) {
      var s = itemSpan(it);
      return !(it.garage_sale && s.end && s.end < today); // a sale that is over is not listed
    }).sort(function (a, b) {
      var ka = key(a), kb = key(b);
      if (ka[0] !== kb[0]) return ka[0] - kb[0];
      if (ka[1] !== kb[1]) return ka[1] - kb[1];
      return String(ka[2]).localeCompare(String(kb[2]));
    });
  }
  function weekendRange(today) {
    var d = new Date(today + "T12:00:00");
    var day = d.getDay(); // 0 Sun .. 6 Sat
    var sat = new Date(d.getTime());
    var sun = new Date(d.getTime());
    if (day === 0) { // Sunday: this weekend is yesterday + today
      sat.setDate(d.getDate() - 1);
    } else if (day === 6) { // Saturday: today + tomorrow
      sun.setDate(d.getDate() + 1);
    } else {
      sat.setDate(d.getDate() + (6 - day));
      sun.setDate(sat.getDate() + 1);
    }
    function iso(x) {
      var y = x.getFullYear();
      var m = String(x.getMonth() + 1).padStart(2, "0");
      var da = String(x.getDate()).padStart(2, "0");
      return y + "-" + m + "-" + da;
    }
    return { start: iso(sat), end: iso(sun) };
  }
  function weekRange(today) {
    var d = new Date(today + "T12:00:00");
    var day = d.getDay();
    var mondayOffset = day === 0 ? -6 : 1 - day;
    var mon = new Date(d.getTime());
    mon.setDate(d.getDate() + mondayOffset);
    var sun = new Date(mon.getTime());
    sun.setDate(mon.getDate() + 6);
    function iso(x) {
      var y = x.getFullYear();
      var m = String(x.getMonth() + 1).padStart(2, "0");
      var da = String(x.getDate()).padStart(2, "0");
      return y + "-" + m + "-" + da;
    }
    return { start: iso(mon), end: iso(sun) };
  }
  function overlaps(span, start, end) {
    if (!span.start) return false;
    return span.start <= end && span.end >= start;
  }
  function currentFilters() {
    var city = document.getElementById("fs-filter-city");
    var cat = document.getElementById("fs-filter-cat");
    var when = document.getElementById("fs-filter-when");
    var date = document.getElementById("fs-filter-date");
    return {
      city: city ? city.value : "",
      category: cat ? cat.value : "",
      when: when ? when.value : "",
      date: date ? date.value : ""
    };
  }
  function applyFilters(list) {
    var f = currentFilters();
    var today = todayISO();
    var wknd = weekendRange(today);
    var week = weekRange(today);
    return sortItems((list || []).filter(function (it) {
      if (f.city && it.city !== f.city) return false;
      if (f.category && it.category !== f.category) return false;
      if (!f.when) return true;
      var span = itemSpan(it);
      var posted = String(it.posted || "").slice(0, 10);
      function inRange(start, end) {
        if (posted && posted >= start && posted <= end) return true;
        return overlaps(span, start, end);
      }
      if (f.when === "today") return inRange(today, today);
      if (f.when === "weekend") return inRange(wknd.start, wknd.end);
      if (f.when === "week") return inRange(week.start, week.end);
      if (f.when === "date") return f.date ? inRange(f.date, f.date) : true;
      return true;
    }));
  }

  function saleLabel(it) {
    if (!it.garage_sale) return "";
    var a = prettyDate(it.sale_start);
    var b = prettyDate(it.sale_end);
    if (!a) return "Garage Sale";
    var range = (b && b !== a) ? a + "–" + b : a;
    var hours = it.sale_hours ? " · " + it.sale_hours : "";
    return "Sale " + range + hours;
  }

  function renderItem(item) {
    var title = esc(item.title || "Listing");
    var cat = CATS[item.category] || "";
    var city = CITIES[item.city] || "";
    var price = esc(item.price_label || "");
    var id = String(item.id || "");
    var photos = Array.isArray(item.photos) ? item.photos : [];
    var fig = "";
    if (photos.length) {
      var first = photos[0] || {};
      var src = safePhoto(first.thumb || first.src);
      var full = safePhoto(first.src) || src;
      if (src) {
        fig = '<div class="fs-card__media"><a class="fs-card__photo" href="' + esc(full) + '" target="_blank" rel="noopener noreferrer">' +
          '<img src="' + esc(src) + '" alt="" width="' + esc(first.w || 480) + '" height="' + esc(first.h || 320) + '" loading="lazy"></a>';
        if (photos.length > 1) {
          fig += '<p class="fs-card__thumbs">';
          for (var i = 1; i < photos.length && i < 3; i++) {
            var p = photos[i] || {};
            var t = safePhoto(p.thumb || p.src);
            var f = safePhoto(p.src) || t;
            if (t) fig += '<a href="' + esc(f) + '" target="_blank" rel="noopener noreferrer"><img src="' + esc(t) + '" alt="" loading="lazy"></a>';
          }
          fig += "</p>";
        }
        fig += "</div>";
      }
    }
    var chips = "";
    if (item.garage_sale) chips += '<span class="cm-chip">Garage Sale</span> ';
    if (cat) chips += '<span class="cm-chip">' + esc(cat) + "</span> ";
    if (city) chips += '<span class="cm-chip cm-chip--city">' + esc(city) + "</span>";
    var meta = [];
    if (item.garage_sale && item.address) meta.push("<span>" + esc(item.address) + "</span>");
    else if (city) meta.push("<span>" + esc(city) + " only</span>");
    var sale = saleLabel(item);
    if (sale) meta.push("<span>" + esc(sale) + "</span>");
    var posted = prettyDate(item.posted);
    if (posted) meta.push("<span>Posted " + esc(posted) + "</span>");
    var phone = String(item.phone || "").trim();
    var phoneHref = phone.replace(/[^\d+]/g, "");
    var contact = "";
    if (phone && phoneHref.length >= 10) {
      contact += '<a class="fs-phone" href="tel:+1' + esc(phoneHref.slice(-10)) + '">' + esc(phone) + "</a>";
    }
    return (
      '<article class="cn-card fs-card" id="fs-' + esc(id) + '" data-id="' + esc(id) +
        '" data-city="' + esc(item.city || "") + '" data-category="' + esc(item.category || "") +
        '" data-posted="' + esc(item.posted || "") + '" data-sale-start="' + esc(item.sale_start || "") +
        '" data-sale-end="' + esc(item.sale_end || "") + '" data-garage="' + (item.garage_sale ? "1" : "0") + '">' +
        fig +
        '<div class="fs-card__body">' +
          (chips ? '<p class="cn-card__chips">' + chips + "</p>" : "") +
          '<h3 class="cn-card__title">' + title + "</h3>" +
          (price ? '<p class="fs-card__price">' + price + "</p>" : "") +
          (meta.length ? '<p class="cn-card__meta">' + meta.join(' <span aria-hidden="true">·</span> ') + "</p>" : "") +
          (item.description ? '<p class="cn-card__desc">' + esc(item.description) + "</p>" : "") +
          '<p class="cn-card__actions">' + contact +
            '<form class="cn-report" method="post" action="/api/forsale.php">' +
              '<input type="hidden" name="report_id" value="' + esc(id) + '">' +
              '<button type="submit" class="cn-report__btn">Report</button>' +
            "</form></p>" +
          '<p class="cn-report__done" hidden>Thanks. We’ll take a look.</p>' +
        "</div>" +
      "</article>"
    );
  }

  function emptyMessage(all, shown) {
    if (all && all.length && !shown.length) return "No listings match those filters. Try another town, category, or date.";
    return "No listings are posted right now. Neighbors can add a free item or garage sale below.";
  }

  function renderBoard(list) {
    var board = document.getElementById("fs-board");
    var empty = document.querySelector("#fs-board .fs-empty");
    var wrap = document.querySelector("#fs-board .fs-list");
    if (!board || !wrap) return;
    var shown = applyFilters(list);
    if (!shown.length) {
      wrap.innerHTML = "";
      if (empty) {
        empty.hidden = false;
        empty.textContent = emptyMessage(list, shown);
      }
    } else {
      if (empty) empty.hidden = true;
      wrap.innerHTML = shown.map(renderItem).join("");
    }
    bindReports(board);
    bindCardClicks(wrap);
    syncMap(shown);
  }

  function bindReports(root) {
    var forms = (root || document).querySelectorAll(".cn-report");
    for (var i = 0; i < forms.length; i++) {
      forms[i].addEventListener("submit", function (event) {
        event.preventDefault();
        var form = event.currentTarget;
        var card = form.closest(".fs-card");
        fetch(form.getAttribute("action") || "/api/forsale.php", {
          method: "POST",
          body: new FormData(form),
          credentials: "same-origin",
          headers: { Accept: "application/json" }
        })
          .then(function (res) { return res.json().then(function (data) { return { ok: res.ok && data && data.ok, data: data || {} }; }); })
          .then(function (r) {
            var done = card && card.querySelector(".cn-report__done");
            if (done) done.hidden = false;
            form.hidden = true;
            if (card) {
              window.setTimeout(function () {
                var id = card.getAttribute("data-id");
                items = items.filter(function (it) { return String(it.id) !== String(id); });
                renderBoard(items);
              }, 1200);
            }
          })
          .catch(function () { form.submit(); });
      });
    }
  }

  function bindCardClicks(root) {
    if (!root) return;
    root.addEventListener("click", function (e) {
      if (e.target.closest("a, button, form, input")) return;
      var card = e.target.closest(".fs-card");
      if (!card) return;
      openPin(card.getAttribute("data-id"), false);
    });
  }

  function pinIcon(it) {
    var garage = !!it.garage_sale && it.pin_kind === "exact";
    var fill = garage ? "#C9A227" : "#1B365D";
    var html = '<svg xmlns="http://www.w3.org/2000/svg" width="36" height="44" viewBox="0 0 36 44" aria-hidden="true"><path fill="' + fill + '" stroke="#fff" stroke-width="2" d="M18 2c-8 0-14 6.2-14 14 0 10.5 14 26 14 26s14-15.5 14-26C32 8.2 26 2 18 2z"/><circle cx="18" cy="16" r="5" fill="#fff"/></svg>';
    return L.divIcon({ className: "fs-pin", html: html, iconSize: [36, 44], iconAnchor: [18, 42], popupAnchor: [0, -38] });
  }

  function popupContent(it) {
    var city = CITIES[it.city] || "";
    var cat = CATS[it.category] || "";
    var where = (it.garage_sale && it.address) ? it.address : (city ? city + " (town only)" : "");
    var sale = saleLabel(it);
    return '<p class="fs-pop__title">' + esc(it.title || "Listing") + "</p>" +
      (it.price_label ? "<p>" + esc(it.price_label) + "</p>" : "") +
      '<p class="fs-pop__meta">' + esc([cat, city].filter(Boolean).join(" · ")) + "</p>" +
      (where ? "<p>" + esc(where) + "</p>" : "") +
      (sale ? "<p>" + esc(sale) + "</p>" : "") +
      '<p><a href="#fs-' + esc(it.id) + '">View listing</a></p>';
  }

  function highlight(id, scroll) {
    var cards = document.querySelectorAll(".fs-card");
    for (var i = 0; i < cards.length; i++) {
      var on = cards[i].getAttribute("data-id") === String(id);
      cards[i].classList.toggle("is-active", on);
      if (on && scroll) cards[i].scrollIntoView({ behavior: "smooth", block: "center" });
    }
  }

  function openPin(id, scrollList) {
    var it = null;
    for (var i = 0; i < items.length; i++) if (String(items[i].id) === String(id)) it = items[i];
    if (!it || !map) {
      highlight(id, true);
      return;
    }
    var m = markers[id];
    function open() {
      if (popup && popupId === String(id) && map.hasLayer(popup)) {
        highlight(id, scrollList);
        return;
      }
      popup = L.popup({ maxWidth: 300, autoPanPadding: [12, 48], closeButton: true, closeOnClick: false, offset: [0, -34] })
        .setLatLng(m ? m.getLatLng() : [it.lat, it.lng])
        .setContent(popupContent(it))
        .openOn(map);
      popupId = String(id);
      highlight(id, scrollList);
    }
    if (cluster && m && cluster.getVisibleParent && cluster.hasLayer(m)) {
      cluster.zoomToShowLayer(m, open);
    } else {
      open();
    }
  }

  function initMap() {
    var mapEl = document.getElementById("fs-map");
    if (!mapEl || typeof L === "undefined") return;
    map = L.map(mapEl, { scrollWheelZoom: false, zoomSnap: 0.5, attributionControl: true });
    map.attributionControl.setPrefix('<a href="https://leafletjs.com/" target="_blank" rel="noopener noreferrer">Leaflet</a>');
    L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
      maxZoom: 19,
      attribution: '© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors'
    }).addTo(map);
    map.setView([41.8875, -88.3054], 12);
    if (window.FVDDMapCtrlZoom) FVDDMapCtrlZoom(map, mapEl);
    if (L.markerClusterGroup) {
      cluster = L.markerClusterGroup({ showCoverageOnHover: false, maxClusterRadius: 48, spiderfyOnMaxZoom: true });
      map.addLayer(cluster);
    }
    map.on("popupopen", function () { openedAt = Date.now(); });
    map.on("popupclose", function () { popupId = ""; });
    map.on("click", function () {
      if (Date.now() - openedAt < 400) return;
    });
  }

  function syncMap(shown) {
    if (!map) return;
    if (cluster) cluster.clearLayers();
    else {
      Object.keys(markers).forEach(function (k) { map.removeLayer(markers[k]); });
    }
    markers = {};
    var pts = [];
    (shown || []).forEach(function (it) {
      var lat = Number(it.lat), lng = Number(it.lng);
      if (!isFinite(lat) || !isFinite(lng)) return;
      var m = L.marker([lat, lng], {
        icon: pinIcon(it),
        title: (it.title || "Listing") + (it.garage_sale ? " (garage sale)" : " (" + (CITIES[it.city] || "") + ")"),
        alt: it.title || "Listing",
        riseOnHover: true,
        keyboard: true
      });
      m.on("click", function () { openPin(it.id, true); });
      markers[it.id] = m;
      pts.push([lat, lng]);
      if (cluster) cluster.addLayer(m);
      else m.addTo(map);
    });
    if (pts.length === 1) map.setView(pts[0], 14);
    else if (pts.length > 1) map.fitBounds(pts, { padding: [28, 28], maxZoom: 14 });
    else map.setView([41.8875, -88.3054], 12);
  }

  function loadBoard() {
    fetch("/data/forsale.json", { credentials: "same-origin", cache: "no-store" })
      .then(function (res) { return res.ok ? res.json() : null; })
      .then(function (data) {
        if (data && Array.isArray(data.items)) items = data.items;
        renderBoard(items);
      })
      .catch(function () {
        bindReports(document.getElementById("fs-board"));
        bindCardClicks(document.querySelector("#fs-board .fs-list"));
      });
  }

  ready(function () {
    if (document.getElementById("fs-map")) initMap();

    var when = document.getElementById("fs-filter-when");
    var onDate = document.querySelector("[data-fs-on-date]");
    var dateInput = document.getElementById("fs-filter-date");
    function syncWhen() {
      var show = when && when.value === "date";
      if (onDate) onDate.hidden = !show;
    }
    ["fs-filter-city", "fs-filter-cat", "fs-filter-when", "fs-filter-date"].forEach(function (id) {
      var el = document.getElementById(id);
      if (!el) return;
      el.addEventListener("change", function () {
        syncWhen();
        renderBoard(items);
      });
    });
    syncWhen();

    var baked = [];
    document.querySelectorAll("#fs-board .fs-card").forEach(function (card) {
      baked.push({
        id: card.getAttribute("data-id"),
        city: card.getAttribute("data-city"),
        category: card.getAttribute("data-category"),
        posted: card.getAttribute("data-posted"),
        sale_start: card.getAttribute("data-sale-start"),
        sale_end: card.getAttribute("data-sale-end"),
        garage_sale: card.getAttribute("data-garage") === "1",
        title: (card.querySelector(".cn-card__title") || {}).textContent || "",
        lat: Number(card.getAttribute("data-lat") || ""),
        lng: Number(card.getAttribute("data-lng") || "")
      });
    });
    if (baked.length) items = baked;
    bindReports(document.getElementById("fs-board"));
    bindCardClicks(document.querySelector("#fs-board .fs-list"));
    loadBoard();

    var form = document.getElementById("fs-form");
    if (!form) return;
    var thanks = document.querySelector(".submit-thanks");
    var errBox = form.querySelector(".submit-error");
    var garage = document.getElementById("fs-garage");
    var garageFields = form.querySelector("[data-fs-garage]");
    var photoInput = document.getElementById("fs-photos");
    var previews = form.querySelector("[data-fs-previews]");
    var desc = document.getElementById("fs-description");
    var count = form.querySelector("[data-desc-count]");
    var cat = document.getElementById("fs-category");
    var price = document.getElementById("fs-price");

    function syncGarage() {
      var on = !!(garage && garage.checked);
      if (garageFields) garageFields.hidden = !on;
      ["fs-address", "fs-sale-start"].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) el.required = on;
      });
    }
    if (garage) garage.addEventListener("change", syncGarage);
    syncGarage();

    if (cat && price) {
      cat.addEventListener("change", function () {
        if (cat.value === "free-stuff" && !String(price.value || "").trim()) price.value = "Free";
      });
    }
    if (desc && count) {
      var upd = function () { count.textContent = String((desc.value || "").length); };
      desc.addEventListener("input", upd);
      upd();
    }
    function showPreviews() {
      if (!photoInput || !previews) return;
      previews.innerHTML = "";
      var files = Array.prototype.slice.call(photoInput.files || []);
      if (!files.length) { previews.hidden = true; return; }
      previews.hidden = false;
      files.slice(0, MAX_PHOTOS).forEach(function (file) {
        var li = document.createElement("li");
        var img = document.createElement("img");
        img.alt = "";
        img.src = URL.createObjectURL(file);
        li.appendChild(img);
        previews.appendChild(li);
      });
    }
    if (photoInput) {
      photoInput.addEventListener("change", function () {
        var files = Array.prototype.slice.call(photoInput.files || []);
        if (files.length > MAX_PHOTOS) {
          showError("Please attach up to 3 photos.");
        }
        files.forEach(function (f) {
          if (f.size > MAX_BYTES) showError("Each photo must be 8 MB or smaller.");
        });
        showPreviews();
      });
    }

    function showError(msg, field) {
      if (errBox) { errBox.hidden = !msg; errBox.textContent = msg || ""; }
      if (field && field.focus) field.focus();
    }
    function firstMissing() {
      var req = form.querySelectorAll("[required]");
      for (var i = 0; i < req.length; i++) {
        if (req[i].type === "checkbox" && !req[i].checked) return req[i];
        if (!String(req[i].value || "").trim()) return req[i];
      }
      return null;
    }

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      showError("");
      if (garage && garage.checked) {
        var addr = document.getElementById("fs-address");
        if (addr && !/\d/.test(addr.value || "")) {
          showError("Please enter a street address with a house or building number.", addr);
          return;
        }
        var start = document.getElementById("fs-sale-start");
        if (start && !start.value) {
          showError("Please enter the garage sale start date.", start);
          return;
        }
      }
      var miss = firstMissing();
      var tf = document.getElementById("fs-title");
      if (!miss && tf && String(tf.value || "").trim().length < 3) miss = tf;
      if (miss) {
        showError(miss.getAttribute("data-fs-msg") || "Please fill in every required field.", miss);
        return;
      }
      var btn = form.querySelector(".submit-btn");
      if (btn) { btn.disabled = true; btn.setAttribute("aria-busy", "true"); }
      fetch(form.getAttribute("action") || "/api/forsale.php", {
        method: "POST",
        body: new FormData(form),
        credentials: "same-origin",
        headers: { Accept: "application/json" }
      })
        .then(function (res) {
          return res.json().then(function (data) { return { ok: res.ok && data && data.ok, data: data || {} }; });
        })
        .then(function (r) {
          if (btn) { btn.disabled = false; btn.removeAttribute("aria-busy"); }
          if (!r.ok) {
            showError((r.data && r.data.message) || "Please check your listing and try again.");
            return;
          }
          form.hidden = true;
          if (!thanks) return;
          thanks.hidden = false;
          var label = thanks.querySelector("[data-thanks-label]");
          var msg = thanks.querySelector("[data-thanks-message]");
          var link = thanks.querySelector("[data-thanks-link]");
          if (label) label.textContent = r.data.state === "published" ? "Posted" : "Received";
          if (msg) msg.textContent = r.data.message || "";
          if (link) {
            link.hidden = r.data.state !== "published";
          }
          thanks.focus();
          if (r.data.state === "published") loadBoard();
        })
        .catch(function () {
          if (btn) { btn.disabled = false; btn.removeAttribute("aria-busy"); }
          form.submit();
        });
    });
  });
})();
