/* My Fox Valley quick toggle: town, school district and commute, saved only in this browser
   (localStorage "fvdd.my", version 1). No cookies, no server, no tracking.
   Progressive enhancement: every page works without this script. */
(function () {
  "use strict";
  var KEY = "fvdd.my", VER = 1;
  var TOWNS = { batavia: { name: "Batavia", district: "d101", anchor: "batavia" },
                geneva: { name: "Geneva", district: "d304", anchor: "geneva" },
                stcharles: { name: "St. Charles", district: "d303", anchor: "st-charles" } };
  var DISTRICTS = { d101: "Batavia D101", d304: "Geneva D304", d303: "St. Charles D303" };
  /* Reverse of TOWNS[x].district: district -> its town (Dec. 7, 2026: the picker works both ways). */
  var DISTRICT_TOWN = {};
  Object.keys(TOWNS).forEach(function (t) { DISTRICT_TOWN[TOWNS[t].district] = t; });
  var COMMUTES = { upw: "Metra UP-W", i88: "I-88", i90: "I-90", i355: "I-355", randall: "Randall Rd", il25: "IL-25",
                   il31: "IL-31", il38: "IL-38/Roosevelt", il47: "IL-47", il64: "IL-64/Main St", none: "No Commute / Work From Home" };
  var ROADS = { i88: /\bI[- ]?88\b|Reagan\s+(Memorial\s+)?Tollway/i,
                i90: /\bI[- ]?90\b|Jane\s+Addams(\s+Memorial)?\s+Tollway/i,
                i355: /\bI[- ]?355\b|Veterans\s+(Memorial\s+)?Tollway/i,
                randall: /\bRandall\s+R(oa)?d\b/i,
                il25: /\b(IL|Ill\.?|Route|Rt\.?)[- ]?25\b/i,
                il38: /\b(IL|Ill\.?|Route|Rt\.?)[- ]?38\b|Roosevelt\s+R(oa)?d/i,
                il47: /\b(IL|Ill\.?|Route|Rt\.?)[- ]?47\b/i,
                il64: /\b(IL|Ill\.?|Route|Rt\.?)[- ]?64\b|North\s+Ave(nue)?\b/i,
                il31: /\b(IL|Ill\.?|Route|Rt\.?)[- ]?31\b|\bBatavia\s+Ave(nue)?\b/i,
                upw: /\bMetra\b|\bUP-?W\b|Union\s+Pacific\s+West/i };
  var doc = document, root = doc.documentElement;
  var bar = doc.getElementById("myfv");
  if (!bar || !doc.querySelector) return;
  var base = bar.getAttribute("data-base") || "";
  var sel = { town: doc.getElementById("myfv-town"), district: doc.getElementById("myfv-district"),
              commute: doc.getElementById("myfv-commute") };
  var note = doc.getElementById("myfv-note"), noteText = note ? note.querySelector("span") : null;
  var chip = doc.getElementById("myfv-chip"), summary = doc.getElementById("myfv-summary");
  var resetBtn = doc.getElementById("myfv-reset");

  /* ---------- storage (fails soft: Safari private mode, blocked site data) ---------- */
  var canStore = (function () {
    try { var k = "fvdd.test"; window.localStorage.setItem(k, "1"); window.localStorage.removeItem(k); return true; }
    catch (e) { return false; }
  })();
  var memory = null;
  function clean(p) {
    var o = { v: VER, town: "", district: "", commute: "", dset: false };
    if (!p || typeof p !== "object" || p.v !== VER) return o;
    if (TOWNS.hasOwnProperty(p.town)) o.town = p.town;
    if (DISTRICTS.hasOwnProperty(p.district)) o.district = p.district;
    if (COMMUTES.hasOwnProperty(p.commute)) o.commute = p.commute;
    o.dset = !!p.dset;
    return o;
  }
  function load() {
    if (!canStore) return clean(memory);
    try { return clean(JSON.parse(window.localStorage.getItem(KEY) || "null")); } catch (e) { return clean(memory); }
  }
  function save(p) {
    memory = p;
    if (!canStore) return false;
    try {
      if (!p.town && !p.district && !p.commute) window.localStorage.removeItem(KEY);
      else window.localStorage.setItem(KEY, JSON.stringify({ v: VER, town: p.town, district: p.district, commute: p.commute, dset: p.dset, saved: new Date().toISOString().slice(0, 10) }));
      return true;
    } catch (e) { return false; }
  }

  /* ---------- helpers ---------- */
  function $all(s, ctx) { return Array.prototype.slice.call((ctx || doc).querySelectorAll(s)); }
  function setAttr(k, v) { if (v) root.setAttribute("data-myfv-" + k, v); else root.removeAttribute("data-myfv-" + k); }
  var live = doc.getElementById("myfv-live");
  /* Short visible status next to Reset; the full sentence goes to the polite live region. */
  function say(msg, warn, shortTxt) {
    if (live) { live.textContent = ""; setTimeout(function () { live.textContent = msg; }, 30); }
    if (!noteText) return;
    noteText.textContent = shortTxt || (canStore ? "Saved in Your Browser" : "Not Saved: Storage Blocked");
    note.classList.toggle("is-warn", !!warn);
    note.setAttribute("title", msg);
  }
  var baseNote = canStore ? "Saved in Your Browser" : "Your browser is blocking storage, so picks last for this page only.";
  /* Move the items matching fn to the front of their run of siblings; remember the original order. */
  function prioritize(items, fn) {
    if (!items.length) return;
    var parent = items[0].parentNode;
    if (!parent) return;
    if (!parent._myfvOrig) parent._myfvOrig = items.slice();
    var orig = parent._myfvOrig.filter(function (n) { return n.parentNode === parent; });
    if (!orig.length) return;
    var marker = doc.createComment("myfv");
    parent.insertBefore(marker, orig[0]);
    var first = orig.filter(fn), rest = orig.filter(function (n) { return !fn(n); });
    var order = first.concat(rest), ref = marker.nextSibling;
    for (var i = 0; i < order.length; i++) { parent.insertBefore(order[i], ref); ref = order[i].nextSibling; }
    parent.removeChild(marker);
  }

  /* ---------- apply picks to the page ---------- */
  function apply(p, initial) {
    setAttr("town", p.town); setAttr("district", p.district); setAttr("commute", p.commute);
    sel.town.value = p.town; sel.district.value = p.district; sel.commute.value = p.commute;
    for (var k in sel) if (sel.hasOwnProperty(k)) sel[k].classList.toggle("is-set", !!sel[k].value);
    var bits = [];
    if (p.town) bits.push(TOWNS[p.town].name);
    if (p.district) bits.push(DISTRICTS[p.district].replace(/^.* /, ""));
    if (p.commute) bits.push(p.commute === "none" ? "Work From Home" : COMMUTES[p.commute]);
    if (summary) summary.textContent = bits.length ? bits.join(" · ") : "Pick Your Town";
    var picks = doc.getElementById("mym-picks");
    if (picks) picks.textContent = [p.town && TOWNS[p.town].name, p.district && DISTRICTS[p.district], p.commute && COMMUTES[p.commute]].filter(Boolean).join(" · ");

    var town = p.town, anchor = town ? TOWNS[town].anchor : "";
    // Homepage: top stories, city cards, section-card city links.
    prioritize($all(".top-stories > .ts-card"), function (n) { return town && n.getAttribute("data-city") === town; });
    prioritize($all(".city-grid > .city-card"), function (n) { return town && n.getAttribute("data-city") === town; });
    $all(".inside-card__cities").forEach(function (nav) {
      prioritize($all("a", nav), function (n) { return town && n.getAttribute("data-city") === town; });
    });
    // Section pages: the visitor's town block first among the town blocks, and its tab first.
    // Attractions stays Batavia, Geneva, St. Charles at all times (Paul, Dec. 1, 2026).
    var isAttractionsPage = !!(doc.querySelector(".attr-city, .attr-grid") || /\/sections\/attractions\.html$/.test(location.pathname));
    var blocks = $all(".city-block[data-city], .city-block#batavia, .city-block#geneva, .city-block#st-charles");
    var seen = [];
    blocks = blocks.filter(function (b) { if (seen.indexOf(b) > -1) return false; seen.push(b); return true; });
    var tabs = $all(".city-tabs__link").filter(function (a) { return /#(batavia|geneva|st-charles)$/.test(a.getAttribute("href") || ""); });
    if (!isAttractionsPage) {
      prioritize(blocks, function (n) { return anchor && n.id === anchor; });
      prioritize(tabs, function (a) { return anchor && a.getAttribute("href") === "#" + anchor; });
    }
    tabs.forEach(function (a) { a.classList.toggle("is-myfv", !!anchor && a.getAttribute("href") === "#" + anchor); });
    // Schools: the visitor's district card first.
    prioritize($all(".pulse-card[data-district]"), function (n) { return p.district && n.getAttribute("data-district") === p.district; });
    // Impacts: Metra tile first for UP-W riders; highlight stories naming the corridor.
    prioritize($all(".pulse__grid:not(.pulse__grid--roads) > .pulse-card[data-tile]"), function (n) { return p.commute === "upw" && n.getAttribute("data-tile") === "metra"; });
    // Interstate tiles (I-90 / I-88 / I-355): the visitor's road first.
    prioritize($all(".pulse__grid--roads > .pulse-card[data-tile]"), function (n) { return n.getAttribute("data-tile") === p.commute; });
    var rx = ROADS[p.commute];
    $all(".section-page .story").forEach(function (li) {
      var hit = false;
      if (rx && doc.getElementById("daily-life")) {
        var t = li.querySelector(".story__title"), s = li.querySelector(".story__summary");
        hit = rx.test(((t && t.textContent) || "") + " " + ((s && s.textContent) || ""));
      }
      li.classList.toggle("is-myfv", hit);
    });
    if (initial && location.hash && town) {
      var target = doc.getElementById(location.hash.slice(1));
      if (target && target.closest && target.closest(".city-block") && window.requestAnimationFrame) {
        requestAnimationFrame(function () { target.scrollIntoView(); });
      }
    }
  }

  function current() {
    return clean({ v: VER, town: sel.town.value, district: sel.district.value, commute: sel.commute.value, dset: state.dset });
  }
  var state = load();

  function changed(which) {
    var p = current();
    if (which === "town") {
      if (p.town && !state.dset) p.district = TOWNS[p.town].district;
      if (!p.town && !state.dset) p.district = "";
    }
    var matchedTown = "";
    if (which === "district") {
      p.dset = !!p.district;
      /* Two-way link: picking a district also picks its town (D101 Batavia, D304 Geneva, D303 St. Charles).
         Clearing the district, or a district with no matching town, leaves the town alone.
         Values are set directly (no synthetic change events), so there is no loop. */
      matchedTown = (p.district && DISTRICT_TOWN[p.district]) || "";
      if (matchedTown) p.town = matchedTown;
    }
    state = p;
    var ok = save(p);
    apply(p, false);
    var msg = [];
    if (which === "town") msg.push(p.town ? TOWNS[p.town].name + " news now comes first" : "Town cleared");
    if (which === "district") msg.push(p.district ? DISTRICTS[p.district] + " school status now comes first" : "School district cleared");
    if (matchedTown) msg.push(TOWNS[matchedTown].name + " news now comes first");
    if (which === "commute") msg.push(p.commute ? COMMUTES[p.commute] + " set as your commute" : "Commute cleared");
    say(msg.join(". ") + (ok ? ". Saved in your browser." : ". Not saved: your browser is blocking storage."), !ok);
    refreshLive();
  }
  sel.town.addEventListener("change", function () { changed("town"); });
  sel.district.addEventListener("change", function () { changed("district"); });
  sel.commute.addEventListener("change", function () { changed("commute"); });
  if (resetBtn) resetBtn.addEventListener("click", function (e) {
    e.preventDefault();
    state = clean(null);
    save(state);
    if (canStore) { try { window.localStorage.removeItem(KEY); } catch (x) {} }
    apply(state, false);
    say("Picks cleared. Showing all three towns in the usual order.", !canStore, canStore ? "Picks Cleared" : "Not Saved: Storage Blocked");
  });
  function setOpen(open) {
    bar.classList.toggle("is-open", open);
    if (chip) chip.setAttribute("aria-expanded", open ? "true" : "false");
  }
  if (chip) chip.addEventListener("click", function () { setOpen(!bar.classList.contains("is-open")); });
  bar.addEventListener("keydown", function (e) {
    if ((e.key === "Escape" || e.key === "Esc") && bar.classList.contains("is-open")) { setOpen(false); chip && chip.focus(); }
  });
  $all("[data-myfv-open]").forEach(function (b) {
    b.addEventListener("click", function () {
      var y = bar.getBoundingClientRect().top + (window.pageYOffset || 0) - 80;
      window.scrollTo(0, Math.max(0, y));
      if (chip && chip.offsetParent !== null) setOpen(true);
      setTimeout(function () { sel.town.focus(); }, 60);
    });
  });

  /* ---------- live status (school, Metra, weather, roads) ---------- */
  function ctToday() {
    try {
      var o = {};
      new Intl.DateTimeFormat("en-CA", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" })
        .formatToParts(new Date()).forEach(function (x) { o[x.type] = x.value; });
      return o.year + "-" + o.month + "-" + o.day;
    } catch (e) { return null; }
  }
  var SCHOOL_KIND = { open: "ok", weekend: "info", noschool: "info", institute: "info", early: "warn", late: "warn", closed: "bad", elearning: "bad" };
  function setStatus(key, kind, label, noteTxt) {
    $all('[data-live="' + key + '"]').forEach(function (el) {
      el.className = "mym-st mym-st--" + (kind || "unknown");
      var l = el.querySelector(".mym-st__label"); if (l && label) l.textContent = label;
    });
    if (noteTxt != null) $all('[data-live-note="' + key + '"]').forEach(function (el) { el.textContent = noteTxt; });
  }
  function getJSON(path) {
    if (!window.fetch) return Promise.reject();
    return fetch(base + path + "?t=" + Date.now(), { cache: "no-store" }).then(function (r) { return r.ok ? r.json() : null; });
  }
  var lastLive = 0;
  function refreshLive() {
    if (!doc.querySelector("[data-live]") || Date.now() - lastLive < 60000) return;
    lastLive = Date.now();
    var today = ctToday();
    getJSON("data/school_status.json").then(function (j) {
      if (!j || !j.districts || (today && j.date && j.date !== today)) return;
      Object.keys(j.districts).forEach(function (d) {
        var r = j.districts[d];
        setStatus("school:" + d, SCHOOL_KIND[r.kind] || "unknown", r.label, r.note_text || "");
        if ((r.kind === "check" || r.kind === "unknown") && r.link) {
          $all('[data-live-note="school:' + d + '"]').forEach(function (el) {
            el.textContent = "";
            el.appendChild(document.createTextNode("Check "));
            var a = document.createElement("a");
            a.href = r.link; a.target = "_blank"; a.rel = "noopener";
            try { a.textContent = (new URL(r.link)).hostname.replace(/^www\./, ""); }
            catch (e) { a.textContent = "the district site"; }
            el.appendChild(a);
            el.appendChild(document.createTextNode(" for updates."));
          });
        }
      });
    })["catch"](function () {});
    getJSON("data/impacts_pulse.json").then(function (j) {
      if (!j || !j.tiles || (today && j.date && j.date !== today)) return;
      var m = j.tiles.metra; if (m) setStatus("pulse:metra", m.kind, m.label, m.note || "");
      var w = j.tiles.weather;
      if (w) setStatus("pulse:weather", w.kind, (w.temp_f != null ? w.temp_f + "\u00b0 \u00b7 " : "") + (w.label || "Weather"), w.note || "");
    })["catch"](function () {});
    getJSON("data/corridors.json").then(function (j) {
      if (!j || !j.corridors || (today && j.date && j.date !== today)) return;
      Object.keys(j.corridors).forEach(function (id) {
        var c = j.corridors[id];
        setStatus("road:" + id, c.kind, c.label, c.note || "");
        $all('[data-live-items="road:' + id + '"]').forEach(function (box) {
          while (box.firstChild) box.removeChild(box.firstChild);
          var items = (c.items || []).slice(0, 3);
          if (!items.length) return;
          var ul = doc.createElement("ul"); ul.className = "mym-road";
          items.forEach(function (it) {
            var li = doc.createElement("li"), a = doc.createElement("a");
            a.textContent = it.text || ""; a.target = "_blank"; a.rel = "noopener";
            if (/^https:\/\//.test(it.url || "")) a.href = it.url;
            li.appendChild(a);
            if (it.detail) { var s = doc.createElement("span"); s.className = "mym-meta"; s.textContent = it.detail; li.appendChild(s); }
            ul.appendChild(li);
          });
          box.appendChild(ul);
        });
      });
      if (j.as_of) $all("[data-mym-asof]").forEach(function (el) { el.textContent = "Roads updated " + j.as_of; });
    })["catch"](function () {});
  }

  /* ---------- Your Town alerts (NWS live + data/alerts.json fallback) ---------- */
  var TOWN_POINTS = { batavia: "41.8500,-88.3126", geneva: "41.8875,-88.3054", stcharles: "41.9142,-88.3087" };
  var TOWN_NAME = { batavia: "Batavia", geneva: "Geneva", stcharles: "St. Charles" };
  var AREA_CITIES = { "kane county": 1, "fox valley": 1, "tri-cities": 1, "area-wide": 1, "illinois": 1, "kane": 1 };
  var NWS_FALLBACK = "https://forecast.weather.gov/showsigwx.php?warnzone=ILZ012&warncounty=ILC089";
  var LIVE_HOST = /foxvalleydailydigest\.com$/.test(location.hostname);
  var ALERT_ICON = '<svg class="mym-alert__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' +
    '<path d="M12 3 2 20h20L12 3z" fill="currentColor"/><path d="M12 9v5" stroke="#fff" stroke-width="2.2" stroke-linecap="round"/>' +
    '<circle cx="12" cy="17" r="1.25" fill="#fff"/></svg>';
  var lastAlertSig = {};

  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function safeHttps(u) { return /^https:\/\//i.test(u || "") ? u : ""; }
  function untilLabel(iso) {
    var d = new Date(iso);
    if (isNaN(d)) return "";
    var t = d.toLocaleTimeString("en-US", { timeZone: "America/Chicago", hour: "numeric", minute: "2-digit" })
      .replace("AM", "a.m.").replace("PM", "p.m.");
    var today = ctToday();
    var parts = {};
    try {
      new Intl.DateTimeFormat("en-CA", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" })
        .formatToParts(d).forEach(function (x) { parts[x.type] = x.value; });
    } catch (e) { return "Until " + t; }
    var day = parts.year + "-" + parts.month + "-" + parts.day;
    if (today && day === today) return "Until " + t;
    var mon = d.toLocaleDateString("en-US", { timeZone: "America/Chicago", month: "short", day: "numeric" })
      .replace(/^(\w{3})/, "$1.").replace("May.", "May");
    return "Until " + mon + ", " + t;
  }
  function alertTitle(a) {
    var h = String(a.headline || "").replace(/\s+/g, " ").trim();
    var dtl = String(a.detail || "").replace(/\s+/g, " ").trim();
    if (dtl && dtl.length <= 80 && h.length > 90) return dtl;
    if (h.length > 90) {
      var cut = h.slice(0, 89);
      var sp = cut.lastIndexOf(" ");
      return (sp > 40 ? cut.slice(0, sp) : cut).replace(/[,;:]+$/, "") + "\u2026";
    }
    return h;
  }
  function alertApplies(a, townId) {
    var city = String(a.city || "").trim();
    if (!city || AREA_CITIES[city.toLowerCase()]) return true;
    var want = TOWN_NAME[townId];
    if (!want) return false;
    if (city === want) return true;
    var names = Object.keys(TOWN_NAME).map(function (k) { return TOWN_NAME[k]; });
    var named = names.filter(function (n) {
      return new RegExp("\\b" + n.replace(/\./g, "\\.") + "\\b", "i").test(city);
    });
    if (named.indexOf(want) >= 0) return true;
    return named.length === 0;
  }
  function isActiveAlert(a, now) {
    if (!a || !a.id || !safeHttps(a.url)) return false;
    if (LIVE_HOST && /^test-/.test(a.id)) return false;
    var exp = Date.parse(a.expires);
    if (exp && !(exp > now)) return false;
    if (!exp) {
      var posted = Date.parse(a.posted);
      if (posted && now - posted > 12 * 60 * 60 * 1000) return false;
      if (!posted) return false;
    }
    return true;
  }
  function fromNws(f) {
    var p = f && f.properties;
    if (!p || p.status !== "Actual" || p.messageType === "Cancel") return null;
    var ev = p.event || "";
    if (!/Warning|Watch|Advisory|Emergency/i.test(ev)) return null;
    var ends = p.ends || p.expires;
    if (!ends || !(Date.parse(ends) > Date.now())) return null;
    var url = safeHttps(p.web) || NWS_FALLBACK;
    var aid = String(p.id || f.id || ev + ends);
    return {
      id: "nws-" + aid.replace(/[^A-Za-z0-9]+/g, "-").slice(-64),
      kind: "weather",
      city: "Kane County",
      headline: ev,
      detail: p.headline || "",
      posted: p.sent || p.effective || "",
      expires: ends,
      source: "National Weather Service",
      url: url
    };
  }
  function mergeAlerts(lists) {
    var out = [], seen = {};
    function add(a) {
      if (!isActiveAlert(a, Date.now())) return;
      var keys = [
        a.id,
        String(a.headline || "").toLowerCase().replace(/[^a-z0-9]+/g, "").slice(0, 60) + "|" + String(a.expires || "").slice(0, 16)
      ];
      var i;
      for (i = 0; i < keys.length; i++) if (keys[i] && seen[keys[i]]) return;
      for (i = 0; i < keys.length; i++) if (keys[i]) seen[keys[i]] = 1;
      out.push(a);
    }
    lists.forEach(function (list) { (list || []).forEach(add); });
    out.sort(function (a, b) {
      var rank = function (x) {
        var h = (x.headline || "") + " " + (x.kind || "");
        if (/Warning|Emergency/i.test(h) || x.level === "red") return 0;
        if (/Watch/i.test(h)) return 1;
        if (/Advisory/i.test(h)) return 2;
        return 3;
      };
      var d = rank(a) - rank(b);
      if (d) return d;
      return (Date.parse(a.expires || "") || 0) - (Date.parse(b.expires || "") || 0);
    });
    return out;
  }
  function alertsHtml(list) {
    if (!list.length) return "";
    return '<ul class="mym-alerts" role="list">' + list.map(function (a) {
      var until = untilLabel(a.expires);
      return '<li class="mym-alert" data-id="' + esc(a.id) + '" data-expires="' + esc(a.expires || "") + '">' +
        ALERT_ICON + '<p><a href="' + esc(safeHttps(a.url)) + '" target="_blank" rel="noopener noreferrer">' +
        esc(alertTitle(a)) + '<span class="visually-hidden"> (opens in a new tab)</span></a>' +
        (until ? '<time datetime="' + esc(a.expires) + '">' + esc(until) + "</time>" : "") +
        "</p></li>";
    }).join("") + "</ul>";
  }
  function paintTownAlerts(all) {
    $all(".mym-town-alerts[data-city]").forEach(function (box) {
      var town = box.getAttribute("data-city");
      var keep = (all || []).filter(function (a) { return alertApplies(a, town); });
      var sig = keep.map(function (a) { return a.id + "|" + a.headline + "|" + a.expires; }).join("\n");
      if (sig === lastAlertSig[town]) return;
      lastAlertSig[town] = sig;
      box.innerHTML = alertsHtml(keep);
    });
  }
  function pruneTownAlerts() {
    var now = Date.now();
    $all(".mym-town-alerts[data-city]").forEach(function (box) {
      Array.prototype.forEach.call(box.querySelectorAll(".mym-alert"), function (li) {
        var exp = Date.parse(li.getAttribute("data-expires"));
        var id = li.getAttribute("data-id") || "";
        if ((exp && !(exp > now)) || (LIVE_HOST && /^test-/.test(id))) {
          if (li.parentNode) li.parentNode.removeChild(li);
        }
      });
      var ul = box.querySelector(".mym-alerts");
      if (ul && !ul.querySelector(".mym-alert")) box.removeChild(ul);
      if (!box.querySelector(".mym-alert")) box.innerHTML = "";
    });
  }
  var lastAlertLoad = 0;
  function loadTownAlerts(force) {
    var boxes = $all(".mym-town-alerts[data-city]");
    if (!boxes.length) return;
    if (!force && Date.now() - lastAlertLoad < 60000) return;
    lastAlertLoad = Date.now();
    pruneTownAlerts();
    if (!window.fetch) return;
    var pending = [getJSON("data/alerts.json").then(function (j) { return (j && j.alerts) || []; })["catch"](function () { return []; })];
    Object.keys(TOWN_POINTS).forEach(function (id) {
      var url = "https://api.weather.gov/alerts/active?point=" + TOWN_POINTS[id];
      pending.push(
        fetch(url, { cache: "no-store", headers: { "Accept": "application/geo+json" } })
          .then(function (r) { return r.ok ? r.json() : null; })
          .then(function (j) { return ((j && j.features) || []).map(fromNws).filter(Boolean); })
          ["catch"](function () { return []; })
      );
    });
    Promise.all(pending).then(function (lists) { paintTownAlerts(mergeAlerts(lists)); })["catch"](pruneTownAlerts);
  }

  apply(state, true);
  if (noteText) { noteText.textContent = canStore ? "Saved in Your Browser" : "Not Saved: Storage Blocked"; note.classList.toggle("is-warn", !canStore); note.setAttribute("title", baseNote); }
  if (state.town || state.commute || state.district) refreshLive();
  loadTownAlerts(true);
  setInterval(function () { if (!document.hidden) loadTownAlerts(false); }, 5 * 60 * 1000);
  document.addEventListener("visibilitychange", function () { if (!document.hidden) loadTownAlerts(false); });
})();
