/* Fox Valley Daily Digest — "From the community" line items on section pages.
   The daily build bakes items into the HTML; this refreshes them from
   /data/community.json so new posts appear right away. Text only, all escaped. */
(function () {
  "use strict";
  var KINDS = { event: "Event", fundraiser: "Fundraiser", tip: "News tip" };
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles", all: "All three cities" };
  var DAYS = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
  var MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }
  function parseStart(s) {
    var m = /^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2}))?/.exec(s || "");
    if (!m) return null;
    return { y: +m[1], mo: +m[2], d: +m[3], h: m[4] ? +m[4] : 0, mi: m[5] ? +m[5] : 0 };
  }
  function whenLabel(p) {
    var dt = new Date(p.y, p.mo - 1, p.d);
    var label = DAYS[dt.getDay()] + ", " + MONTHS[p.mo - 1] + " " + p.d;
    if (p.h || p.mi) {
      var h = p.h % 12 || 12;
      label += " · " + h + (p.mi ? ":" + (p.mi < 10 ? "0" : "") + p.mi : "") + " " + (p.h < 12 ? "AM" : "PM");
    }
    return label;
  }
  function todayKey() {
    var d = new Date();
    return d.getFullYear() * 10000 + (d.getMonth() + 1) * 100 + d.getDate();
  }
  function sep() {
    var s = el("span", null, "·");
    s.setAttribute("aria-hidden", "true");
    return s;
  }

  function renderItem(it) {
    var li = el("li", "story story--community");
    li.id = "community-" + (parseInt(it.id, 10) || 0);
    var start = String(it.starts || "").slice(0, 10);
    var end = String(it.ends || it.event_end || "").slice(0, 10);
    if (/^\d{4}-\d{2}-\d{2}$/.test(start)) {
      li.setAttribute("data-date", start);
      if (/^\d{4}-\d{2}-\d{2}$/.test(end) && end !== start) li.setAttribute("data-date-end", end);
    }
    var body = el("div", "story__body");
    var chips = el("p", "cm-chips");
    var kind = KINDS[it.kind] ? it.kind : "";
    chips.appendChild(el("span", "cm-chip cm-chip--" + kind, KINDS[it.kind] || "Community"));
    if (CITIES[it.city]) {
      chips.appendChild(document.createTextNode(" "));
      chips.appendChild(el("span", "cm-chip cm-chip--city", CITIES[it.city]));
    }
    body.appendChild(chips);
    var h = el("h4", "story__title");
    var link = String(it.link || "");
    if (/^https?:\/\//i.test(link)) {
      var a = el("a", null, it.title || "");
      a.href = link;
      a.target = "_blank";
      a.rel = "noopener noreferrer nofollow ugc";
      h.appendChild(a);
    } else {
      h.textContent = it.title || "";
    }
    body.appendChild(h);
    body.appendChild(el("p", "story__summary", it.description || ""));
    var meta = el("p", "story__meta");
    var parts = [];
    var p = parseStart(it.starts);
    if (p) {
      var t = el("time", null, whenLabel(p));
      t.setAttribute("datetime", String(it.starts).slice(0, 16));
      parts.push(t);
    }
    if (it.location) parts.push(el("span", null, it.location));
    if (it.org) parts.push(el("span", null, "Submitted by " + it.org));
    for (var i = 0; i < parts.length; i++) {
      if (i) { meta.appendChild(document.createTextNode(" ")); meta.appendChild(sep()); meta.appendChild(document.createTextNode(" ")); }
      meta.appendChild(parts[i]);
    }
    body.appendChild(meta);
    li.appendChild(body);
    return li;
  }

  function apply(block, items) {
    var slug = block.getAttribute("data-community-section");
    var today = todayKey();
    var mine = [];
    for (var i = 0; i < items.length && mine.length < 20; i++) {
      var it = items[i];
      if (!it || it.section !== slug) continue;
      var p = parseStart(it.starts);
      if (p && p.y * 10000 + p.mo * 100 + p.d < today) continue;
      mine.push(it);
    }
    mine.sort(function (a, b) { /* soonest first; undated tips last, newest first (Paul, Dec 4) */
      var ka = String(a.starts || ""), kb = String(b.starts || "");
      if (ka && kb) return ka < kb ? -1 : ka > kb ? 1 : 0;
      if (ka) return -1;
      if (kb) return 1;
      return (parseInt(b.id, 10) || 0) - (parseInt(a.id, 10) || 0);
    });
    var list = block.querySelector("[data-community-list]");
    var count = block.querySelector("[data-community-count]");
    var note = block.querySelector("[data-community-note]");
    while (list.firstChild) list.removeChild(list.firstChild);
    for (var j = 0; j < mine.length; j++) list.appendChild(renderItem(mine[j]));
    var n = mine.length;
    list.hidden = n === 0;
    list.setAttribute("aria-label", n + " community " + (n === 1 ? "post" : "posts"));
    count.hidden = n === 0;
    count.textContent = String(n);
    note.hidden = n !== 0;
    block.className = "community-block" + (n ? "" : " community-block--empty");
    if (n && location.hash && /^#community-\d+$/.test(location.hash)) {
      var target = document.getElementById(location.hash.slice(1));
      if (target) target.scrollIntoView({ block: "center" });
    }
    if (window.fvDateSort && typeof window.fvDateSort.sort === "function") {
      window.fvDateSort.sort();
    }
  }

  function run() {
    var block = document.querySelector("[data-community-section]");
    if (!block || !window.fetch) return;
    fetch("/data/community.json?t=" + Math.floor(Date.now() / 30000), { credentials: "same-origin", cache: "no-store" })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) { if (data && data.items && data.items.length !== undefined) apply(block, data.items); })
      .catch(function () { /* keep the baked-in items */ });
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", run);
  else run();
})();
