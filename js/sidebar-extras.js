/* Sidebar boxes under the last "Advertise Here" box (sidebar_extras.py).
   The page already carries a complete baked version of every box; this file
   refreshes the live parts (quote, weekend list, deals, visitor question) and
   sizes or pins the stack. If any request fails, the baked box stays as it is.
   No prices are shown. Today's Poll is not in this stack; it stays at the top
   of the sidebar. */
(function () {
  "use strict";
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

  /* ---- Message of the Day ---- */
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
  function shortWhen(w) {
    w = String(w || "").trim().replace(SHORT, "");
    return w.indexOf(" · ") > -1 ? w.split(" · ")[0].trim() : w;
  }
  function loadWeekend() {
    var card = $('[data-sx="weekend"]');
    if (!card) return Promise.resolve();
    return getJSON("/data/visit-weekend.json").then(function (d) {
      if (!d || !d.events) return;
      var towns = ["Batavia", "Geneva", "St. Charles"], html = "", any = false;
      towns.forEach(function (town) {
        var rows = (d.events[town] || []).filter(function (e) { return e.kind !== "school" && (e.title || "").indexOf("$") < 0; });
        var seen = {}, picked = [];
        rows.forEach(function (e) {
          var k = String(e.title || "").trim().toLowerCase();
          if (!k || seen[k] || picked.length >= 3) return;
          seen[k] = 1; picked.push(e);
        });
        var lis = picked.map(function (e) {
          any = true;
          var url = String(e.url || "").trim();
          var name = /^https?:/i.test(url)
            ? '<a href="' + esc(url) + '" target="_blank" rel="noopener noreferrer">' + esc(e.title) + "</a>" : esc(e.title);
          var meta = [shortWhen(e.when), e.venue].filter(Boolean).join(" · ");
          return '<li><span class="sx-ev__title">' + name + '</span><span class="sx-ev__meta">' + esc(meta) + "</span></li>";
        }).join("") || '<li class="sx-ev--none">Nothing listed yet. Check back soon.</li>';
        html += '<div class="sx-town"><h3 class="sx-town__name">' + esc(town) + '</h3><ul class="sx-ev">' + lis + "</ul></div>";
      });
      if (!any) return; // keep the baked list
      $("[data-sx-weekend]", card).innerHTML = html;
      var r = $("[data-sx-range]", card); if (r && d.range) r.textContent = d.range;
    }).catch(function () {});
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
