/* Breaking news takeover for "Today's Top Stories".
   Reads data/breaking.json (written every ~10 minutes by the poller / Hostinger cron). While an item is
   unexpired, it replaces the LAST top-story card(s) (never more than 2, so at least 2 normal stories stay).
   Photo and headline both link straight to the story. When the item expires, the original card comes back.
   Plain ES5 + XHR so it runs the same in Chrome, Safari (iOS too), Edge and Firefox. */
(function () {
  "use strict";
  var SRC = "data/breaking.json";
  var MAX_SWAP = 2, KEEP_NORMAL = 2, REPOLL_MS = 300000;
  var grid = null, swapped = [], sig = "", timer = null, lastData = null;

  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn); else fn();
  }
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }
  function safeUrl(u) {
    return typeof u === "string" && /^https?:\/\//i.test(u) ? u : "";
  }
  function safeImg(u) {
    return typeof u === "string" && /^images\/breaking\/[A-Za-z0-9._-]+$/.test(u) ? u : "";
  }
  function townId(city) {
    return { "Batavia": "batavia", "Geneva": "geneva", "St. Charles": "stcharles" }[city] || "fv";
  }
  function fmtTime(iso) {
    try {
      return new Date(iso).toLocaleTimeString("en-US", { timeZone: "America/Chicago", hour: "numeric", minute: "2-digit" });
    } catch (e) { return ""; }
  }
  function linkAttrs(a, url) {
    a.setAttribute("href", url);
    var own = false;
    try { own = new URL(url, location.href).origin === location.origin; } catch (e) { own = false; }
    if (!own) { a.setAttribute("target", "_blank"); a.setAttribute("rel", "noopener noreferrer"); }
    return own;
  }

  function cityColor(id) {
    // Reuse the town colour the build already gave a sibling card; fall back to the site navy.
    var kids = grid ? grid.children : [], i, v;
    for (i = 0; i < kids.length; i++) {
      if (kids[i].getAttribute("data-city") === id && !/ts-card--breaking/.test(kids[i].className)) {
        v = kids[i].style.getPropertyValue("--city");
        if (v) return v;
      }
    }
    return "#0b3d5c";
  }

  function buildCard(it) {
    var url = safeUrl(it.url);
    if (!url) return null;
    var card = el("article", "ts-card ts-card--breaking");
    card.setAttribute("data-city", townId(it.city));
    card.setAttribute("data-breaking-id", String(it.id || ""));
    card.style.setProperty("--city", cityColor(townId(it.city)));
    card.style.setProperty("--accent", "#c8102e");

    var media = el("div", "ts-card__media");
    var src = safeImg(it.image && it.image.src);
    if (src) {
      var pl = el("a", "ts-card__photo-link");
      linkAttrs(pl, url);
      pl.setAttribute("aria-hidden", "true");
      pl.setAttribute("tabindex", "-1");
      var img = document.createElement("img");
      img.setAttribute("src", src);
      img.setAttribute("alt", "");
      img.setAttribute("width", "960");
      img.setAttribute("height", "600");
      img.setAttribute("decoding", "async");
      pl.appendChild(img);
      media.appendChild(pl);
    }
    card.appendChild(media);

    var body = el("div", "ts-card__body");
    var meta = el("p", "ts-card__meta");
    meta.appendChild(el("span", "ts-breaking-label", "Breaking"));
    var city = el("span", "ts-card__city", it.city || "Fox Valley");
    meta.appendChild(city);
    body.appendChild(meta);

    var h = el("h3", "ts-card__title");
    var a = el("a", "ts-card__link");
    var own = linkAttrs(a, url);
    a.appendChild(el("span", "visually-hidden", "Breaking news: "));
    a.appendChild(document.createTextNode(String(it.headline || "")));
    if (!own) a.appendChild(el("span", "visually-hidden", " (opens in a new tab)"));
    h.appendChild(a);
    body.appendChild(h);

    var foot = el("p", "ts-card__foot");
    var t = fmtTime(it.posted);
    if (t) {
      var time = el("time", null, t);
      time.setAttribute("datetime", String(it.posted));
      foot.appendChild(time);
    }
    var credit = it.image && it.image.kind === "photo" && it.image.credit ? it.image.credit : "";
    var cu = safeUrl(it.image && it.image.credit_url);
    if (credit && cu) {
      var c = el("a", "ts-card__credit", credit);
      c.setAttribute("href", cu); c.setAttribute("target", "_blank"); c.setAttribute("rel", "noopener noreferrer");
      foot.appendChild(c);
    } else if (it.source) {
      foot.appendChild(el("span", "ts-card__credit", "Source: " + it.source));
    }
    body.appendChild(foot);
    card.appendChild(body);
    return card;
  }

  function cards() {
    var out = [], kids = grid.children, i;
    for (i = 0; i < kids.length; i++) {
      if (kids[i].className && /(^|\s)ts-card(\s|$)/.test(kids[i].className)) out.push(kids[i]);
    }
    return out;
  }
  function restore() {
    for (var i = 0; i < swapped.length; i++) {
      var s = swapped[i];
      if (s.card.parentNode) s.card.parentNode.replaceChild(s.original, s.card);
    }
    swapped = []; sig = "";
  }
  function active(data) {
    var now = Date.now(), out = [], items = (data && data.items) || [], i;
    for (i = 0; i < items.length; i++) {
      var ex = Date.parse(items[i].expires);
      if (items[i] && ex && ex > now && safeUrl(items[i].url) && items[i].headline) out.push(items[i]);
    }
    return out.slice(0, MAX_SWAP);
  }
  function apply(data) {
    var items = active(data);
    var list = cards();
    // Never replace more than the grid can spare.
    var live = [], i;
    for (i = 0; i < list.length; i++) if (!/ts-card--breaking/.test(list[i].className)) live.push(list[i]);
    var n = Math.min(items.length, Math.max(0, live.length + swapped.length - KEEP_NORMAL));
    items = items.slice(0, n);
    var newSig = items.map(function (x) { return x.id + "|" + x.expires + "|" + x.headline + "|" + (x.image && x.image.src); }).join(";");
    if (newSig !== sig) {
      restore();
      list = cards();
      var built = [];
      for (i = 0; i < items.length; i++) { var c = buildCard(items[i]); if (c) built.push(c); }
      // Highest priority sits in the earlier of the replaced slots; the last slot takes the next one.
      var first = list.length - built.length;
      for (i = 0; i < built.length; i++) {
        var target = list[first + i];
        if (!target || !target.parentNode) continue;
        target.parentNode.replaceChild(built[i], target);
        swapped.push({ card: built[i], original: target });
      }
      sig = swapped.length ? newSig : "";
    }
    schedule(items);
  }
  function schedule(items) {
    if (timer) clearTimeout(timer);
    var soon = 0, i;
    for (i = 0; i < items.length; i++) {
      var ex = Date.parse(items[i].expires);
      if (ex && (!soon || ex < soon)) soon = ex;
    }
    var wait = REPOLL_MS;
    if (soon) wait = Math.max(1000, Math.min(wait, soon - Date.now() + 500));
    timer = setTimeout(poll, wait);
  }
  function poll() {
    var x = new XMLHttpRequest();
    x.open("GET", SRC + "?t=" + Math.floor(Date.now() / 60000), true);
    x.onreadystatechange = function () {
      if (x.readyState !== 4) return;
      var data = lastData;  // a failed fetch keeps what is showing; expiry still applies to it
      if (x.status === 200) { try { data = JSON.parse(x.responseText); lastData = data; } catch (e) { /* keep last good */ } }
      apply(data);
    };
    try { x.send(); } catch (e) { schedule([]); }
  }
  ready(function () {
    grid = document.querySelector(".top-stories");
    if (!grid) return;
    poll();
    document.addEventListener("visibilitychange", function () { if (!document.hidden) poll(); });
  });
})();
