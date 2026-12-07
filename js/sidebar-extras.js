/* Sidebar boxes under the last "Advertise Here" box (sidebar_extras.py).
   The page already carries a complete baked version of every box; this file
   refreshes the live parts (quote, weekend list, deals, visitor question) and
   sizes or pins the stack. If any request fails, the baked box stays as it is.
   No prices are shown. Today's Poll is not in this stack; it stays at the top
   of the sidebar. */
(function () {
  "use strict";
  try {
    var q = new URLSearchParams(window.location.search).get("fvdd_today");
    if (q && /^\d{4}-\d{2}-\d{2}$/.test(q)) window.FVDD_TODAY = q;
  } catch (e) {}
  var root = document.querySelector("[data-sx-root]");
  if (!root) return;
  var stick = root.querySelector(".side-extras__stick");

  function $(sel, ctx) { return (ctx || root).querySelector(sel); }
  function esc(s) {
    return String(s == null ? "" : s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;").replace(/'/g, "&#39;");
  }
  function getJSON(url) {
    return fetch(url, { credentials: "same-origin", headers: { Accept: "application/json" } })
      .then(function (r) { if (!r.ok) throw new Error(String(r.status)); return r.json(); });
  }
  function today() {
    try { return new Date().toLocaleDateString("en-CA", { timeZone: "America/Chicago" }); }
    catch (e) { return new Date().toISOString().slice(0, 10); }
  }
  function more(href, label) {
    return '<a class="sx-more" href="' + href + '">' + label + ' <span aria-hidden="true">→</span></a>';
  }

  /* ---- Quote of the Day ---- */
  function loadQuote() {
    var card = $('[data-sx="motd"]');
    if (!card) return Promise.resolve();
    return getJSON("/api/motivation.php?day=" + today()).then(function (d) {
      var q = d && d.quote;
      if (!d || !d.ok || !q || !q.text) return;
      var t = $("[data-sx-text]", card); if (t) t.textContent = q.text;
      var by = $("[data-sx-by]", card);
      if (by) { by.textContent = q.author ? "— " + q.author : ""; by.hidden = !q.author; }
      var n = (d.posts || []).length;
      var c = $("[data-sx-count]", card);
      if (c) c.textContent = n ? n + (n === 1 ? " Reader Take Today" : " Reader Takes Today") : "Be The First To Respond";
    }).catch(function () {});
  }

  /* ---- This Weekend ---- */
  var SHORT = /^(?:Fri|Sat|Sun)(?:\s*[&–-]\s*(?:Fri|Sat|Sun))*\s+(?=(?:Fri|Sat|Sun)\b)/;
  var DAY_RANGE = /\b(Fri|Sat|Sun)\s*[–-]\s*(Fri|Sat|Sun)\b/gi;
  var DAY_PAIR = /\b(Fri|Sat|Sun)\s*&\s*(Fri|Sat|Sun)\b/gi;
  var DAY_ONE = /\b(Fri|Sat|Sun)\b/gi;
  var DOW = { fri: 0, sat: 1, sun: 2 };
  var TOWNS = ["Batavia", "Geneva", "St. Charles"];
  function shortWhen(w) {
    w = String(w || "").trim().replace(SHORT, "");
    return w.indexOf(" · ") > -1 ? w.split(" · ")[0].trim() : w;
  }
  function chicagoToday() {
    if (typeof window !== "undefined" && window.FVDD_TODAY) return String(window.FVDD_TODAY);
    try { return new Date().toLocaleDateString("en-CA", { timeZone: "America/Chicago" }); }
    catch (e) { return new Date().toISOString().slice(0, 10); }
  }
  function addDays(iso, n) {
    var p = String(iso).slice(0, 10).split("-").map(Number);
    var d = new Date(Date.UTC(p[0], p[1] - 1, p[2] + n));
    return d.toISOString().slice(0, 10);
  }
  function eventDates(when, friday) {
    if (!friday) return [];
    var w = String(when || ""), offsets = {}, m, i;
    DAY_RANGE.lastIndex = 0;
    while ((m = DAY_RANGE.exec(w))) {
      var a = DOW[m[1].toLowerCase()], b = DOW[m[2].toLowerCase()];
      var lo = a < b ? a : b, hi = a < b ? b : a;
      for (i = lo; i <= hi; i++) offsets[i] = 1;
    }
    DAY_PAIR.lastIndex = 0;
    while ((m = DAY_PAIR.exec(w))) {
      offsets[DOW[m[1].toLowerCase()]] = 1;
      offsets[DOW[m[2].toLowerCase()]] = 1;
    }
    DAY_ONE.lastIndex = 0;
    while ((m = DAY_ONE.exec(w))) offsets[DOW[m[1].toLowerCase()]] = 1;
    var keys = Object.keys(offsets).map(Number).sort();
    if (!keys.length) keys = [0, 1, 2];
    return keys.map(function (off) { return addDays(friday, off); });
  }
  function datesOf(event, friday) {
    var raw = event && event.dates, out = [], i;
    if (Array.isArray(raw)) {
      for (i = 0; i < raw.length; i++) {
        var iso = String(raw[i] || "").slice(0, 10);
        if (/^\d{4}-\d{2}-\d{2}$/.test(iso)) out.push(iso);
      }
    }
    if (out.length) return out;
    if (event && event.date && /^\d{4}-\d{2}-\d{2}$/.test(String(event.date).slice(0, 10))) {
      return [String(event.date).slice(0, 10)];
    }
    return eventDates(event && event.when, friday);
  }
  function endDate(event, friday) {
    var days = datesOf(event, friday);
    return days.length ? days[days.length - 1] : "";
  }
  function nextUpLabel(iso) {
    var d = new Date(iso + "T12:00:00");
    var label = d.toLocaleDateString("en-US", { weekday: "short", month: "short", day: "numeric", timeZone: "America/Chicago" });
    return "Next up: " + label;
  }
  function isPublic(event) {
    if (!event) return false;
    if (event.kind === "school") return false;
    var cat = String(event.category || "").toLowerCase();
    if (cat.indexOf("school") === 0) return false;
    var title = event.title || "";
    return String(title).trim() && title.indexOf("$") < 0;
  }
  function remainingWeekend(rows, friday, today, cap) {
    cap = cap || 3;
    var kept = [];
    (rows || []).forEach(function (event, index) {
      if (!isPublic(event)) return;
      var days = datesOf(event, friday);
      if (!days.length || days[days.length - 1] < today) return;
      var start = days.filter(function (d) { return d >= today; })[0];
      kept.push({ start: start, index: index, event: event });
    });
    kept.sort(function (a, b) { return a.start < b.start ? -1 : a.start > b.start ? 1 : a.index - b.index; });
    var seen = {}, picked = [];
    kept.forEach(function (item) {
      var k = String(item.event.title || "").trim().toLowerCase();
      if (!k || seen[k] || picked.length >= cap) return;
      seen[k] = 1;
      picked.push(item.event);
    });
    return picked;
  }
  function eventItem(event, kind, friday, hidden) {
    var url = String(event.url || "").trim();
    var name = /^https?:/i.test(url)
      ? '<a href="' + esc(url) + '" target="_blank" rel="noopener noreferrer">' + esc(event.title) + "</a>" : esc(event.title);
    var end = endDate(event, friday) || String(event.date || "").slice(0, 10);
    var venue = event.venue || "";
    var body;
    if (kind === "next" && end) {
      body = '<span class="sx-ev__next">' + esc(nextUpLabel(end)) + '</span><span class="sx-ev__title">' + name + "</span>" +
        (venue ? '<span class="sx-ev__meta">' + esc(venue) + "</span>" : "");
    } else {
      body = '<span class="sx-ev__title">' + name + '</span><span class="sx-ev__meta">' + esc([shortWhen(event.when), venue].filter(Boolean).join(" · ")) + "</span>";
    }
    return '<li data-date="' + esc(end) + '" data-sx-kind="' + kind + '"' + (hidden ? " hidden" : "") + ">" + body + "</li>";
  }
  function emptyItem(hidden) {
    return '<li class="sx-ev--none" data-sx-kind="empty"' + (hidden ? " hidden" : "") + ">" +
      'No upcoming events listed yet. <a href="/sections/city-events.html">See all upcoming events</a>.</li>';
  }
  function renderTowns(data, today) {
    var friday = data && data.friday ? String(data.friday).slice(0, 10) : "";
    today = today || chicagoToday();
    var html = "";
    TOWNS.forEach(function (town) {
      var remaining = remainingWeekend((data.events || {})[town] || [], friday, today, 3);
      var lis = remaining.map(function (e) { return eventItem(e, "weekend", friday, false); }).join("");
      var shownNext = false;
      ((data.upcoming || {})[town] || []).forEach(function (event) {
        var day = endDate(event, friday) || String(event.date || "").slice(0, 10);
        if (!day || day < today) return;
        var hide = remaining.length > 0 || shownNext;
        lis += eventItem(event, "next", friday, hide);
        if (!hide) shownNext = true;
      });
      lis += emptyItem(remaining.length > 0 || shownNext);
      html += '<div class="sx-town" data-sx-town="' + esc(town) + '"><h3 class="sx-town__name">' + esc(town) + '</h3><ul class="sx-ev">' + lis + "</ul></div>";
    });
    return html;
  }
  /* Drop past items from the baked markup, then reveal a Next up fallback if a town is empty. */
  function pruneWeekend(card, today) {
    if (!card) return;
    today = today || chicagoToday();
    var towns = card.querySelectorAll(".sx-town");
    for (var i = 0; i < towns.length; i++) {
      var town = towns[i], visible = 0, shownNext = 0;
      var items = town.querySelectorAll('li[data-sx-kind="weekend"]');
      for (var j = 0; j < items.length; j++) {
        var iso = items[j].getAttribute("data-date") || "";
        if (!iso || iso < today) items[j].remove();
        else { items[j].hidden = false; visible++; }
      }
      var nexts = town.querySelectorAll('li[data-sx-kind="next"]');
      for (var k = 0; k < nexts.length; k++) {
        var day = nexts[k].getAttribute("data-date") || "";
        if (!day || day < today) { nexts[k].remove(); continue; }
        if (visible === 0 && shownNext === 0) {
          nexts[k].hidden = false;
          shownNext++;
        } else nexts[k].hidden = true;
      }
      var empty = town.querySelector('li[data-sx-kind="empty"]');
      if (empty) empty.hidden = visible > 0 || shownNext > 0;
    }
  }
  function loadWeekend() {
    var card = $('[data-sx="weekend"]');
    if (!card) return Promise.resolve();
    pruneWeekend(card);
    return getJSON("/data/visit-weekend.json").then(function (d) {
      if (!d || !d.events) return;
      var html = renderTowns(d, chicagoToday());
      if (!html) return;
      $("[data-sx-weekend]", card).innerHTML = html;
      var r = $("[data-sx-range]", card); if (r && d.range) r.textContent = d.range;
      pruneWeekend(card);
    }).catch(function () { pruneWeekend(card); });
  }
  if (typeof window !== "undefined") {
    window.FVDDWeekend = {
      chicagoToday: chicagoToday, eventDates: eventDates, datesOf: datesOf,
      remainingWeekend: remainingWeekend, renderTowns: renderTowns, pruneWeekend: pruneWeekend,
      nextUpLabel: nextUpLabel
    };
  }

  /* ---- Local Deals: the newest three live deals ---- */
  function loadDeals() {
    var card = $('[data-sx="deals"]');
    if (!card) return Promise.resolve();
    return getJSON("/api/deals.php?action=list").then(function (d) {
      var items = (d && d.ok && d.items) || [];
      if (!items.length) return; // baked invitation stays
      items = items.slice().sort(function (a, b) {
        return String(b.start_date || "").localeCompare(String(a.start_date || "")) || (b.id || 0) - (a.id || 0);
      }).slice(0, 3);
      $("[data-sx-deals]", card).innerHTML = items.map(function (it) {
        return '<div class="sx-deal"><a href="/deals/">' +
          '<span class="sx-deal__offer">' + esc(it.offer_headline) + "</span>" +
          '<span class="sx-deal__biz">' + esc([it.business_name, it.town_label].filter(Boolean).join(" · ")) + "</span></a></div>";
      }).join("");
      var f = $("[data-sx-deals-foot]", card);
      if (f) f.innerHTML = '<span class="sx-foot__note">Updated Weekly</span>' + more("/deals/", "See All Deals");
    }).catch(function () {});
  }

  /* ---- Ask a Local: the latest visitor question ---- */
  function loadAsk() {
    var card = $('[data-sx="ask"]');
    if (!card) return Promise.resolve();
    return getJSON("/api/askalocal.php").then(function (d) {
      var t = d && d.ok && d.threads && d.threads[0];
      var q = t && t.question;
      if (!q || !q.body) return;
      var from = q.visiting_from ? "Visiting from " + q.visiting_from : "";
      var by = [q.display_name, from].filter(Boolean).join(" · ");
      var n = (t.answers || []).length;
      $("[data-sx-ask]", card).innerHTML = '<p class="sx-ask__q">“' + esc(q.body) + '”</p>' +
        (by ? '<p class="sx-ask__by">' + esc(by) + "</p>" : "");
      var f = $("[data-sx-ask-foot]", card);
      if (f) f.innerHTML = '<span class="sx-foot__note">' + (n ? n + (n === 1 ? " Answer" : " Answers") : "No Answers Yet") + "</span>" +
        more("/visit/#ask-a-local", "Answer It");
    }).catch(function () {});
  }

  /* ---- Size or pin the stack (wide screens only) ---- */
  var wide = window.matchMedia ? window.matchMedia("(min-width: 1024px)") : { matches: true };
  var timer = 0;

  // Bottom edge of the page content next to the sidebar (the main column).
  function mainBottom() {
    var shell = root.closest(".page-shell"), side = root.closest(".sidebar");
    if (!shell) return 0;
    var max = 0;
    (function walk(parent) {
      for (var i = 0; i < parent.children.length; i++) {
        var el = parent.children[i];
        if (el === side) continue;
        if (getComputedStyle(el).display === "contents") { walk(el); continue; }
        var b = el.getBoundingClientRect().bottom;
        if (b > max) max = b;
      }
    })(shell);
    return max;
  }

  function layout() {
    if (!stick) return;
    var cards = stick.children, i;
    stick.classList.remove("is-filled", "is-sticky");
    stick.style.top = "";
    root.style.display = "";
    for (i = 0; i < cards.length; i++) cards[i].hidden = false;
    if (!wide.matches) return;

    var room = mainBottom() - root.getBoundingClientRect().top;   // space beside the main column
    var need = stick.getBoundingClientRect().height;               // what the boxes need
    if (room < need - 160) {
      // A clearly short page: keep only the whole boxes that fit, and let them fill the rest.
      // A small overflow (up to ~160px) is left as-is so a late-loading deal or question
      // is not dropped from the homepage.
      var used = 0, keep = 0;
      for (i = 0; i < cards.length; i++) {
        var h = cards[i].getBoundingClientRect().height + (i ? 16 : 0);
        if (used + h > room + 160) break;
        used += h; keep++;
      }
      for (i = keep; i < cards.length; i++) cards[i].hidden = true;
      if (!keep) { root.style.display = "none"; return; }
      stick.classList.add("is-filled");
      return;
    }
    var gap = room - need;
    if (gap <= Math.max(420, need * 0.5)) {
      // A small gap: stretch the boxes so the column ends level with the page content.
      stick.classList.add("is-filled");
      return;
    }
    // A long page: keep the stack in view while the reader scrolls. If all five
    // boxes do not fit under the header, pin the last few whole boxes and let the
    // first ones scroll away (a box is never cut off at the top).
    var cs = getComputedStyle(document.documentElement);
    var hv = cs.getPropertyValue("--header-h");
    var hdr = parseFloat(hv) || 68;
    if (/rem/.test(hv)) hdr *= parseFloat(cs.fontSize) || 16;
    var tabs = document.querySelector(".city-tabs");   // section pages pin a second bar under the header
    var pin = hdr + (tabs ? tabs.getBoundingClientRect().height : 0) + 16;
    var avail = window.innerHeight - pin - 16, shift = 0, base = stick.getBoundingClientRect().top;
    for (i = 0; i < cards.length; i++) {
      shift = cards[i].getBoundingClientRect().top - base;
      if (need - shift <= avail) break;
    }
    stick.style.top = (pin - shift) + "px";
    stick.classList.add("is-sticky");
  }
  function schedule() {
    clearTimeout(timer);
    timer = setTimeout(layout, 120);
  }

  layout();
  window.addEventListener("resize", schedule);
  window.addEventListener("load", function () { schedule(); setTimeout(layout, 900); setTimeout(layout, 2500); });
  if (wide.addEventListener) wide.addEventListener("change", layout);
  Promise.all([loadQuote(), loadWeekend(), loadDeals(), loadAsk()]).then(schedule);
})();
