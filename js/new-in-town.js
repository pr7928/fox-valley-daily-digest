/* Fox Valley Daily Digest: New in Town (/new-in-town/).
   Town, type and keyword filters (debounced search, quoted phrases, AND of words, simple plurals); businesses opened
   in the last 90 days, newest first; a card disappears the moment the Central date reaches its roll-off day (checked
   every 30 seconds); readers' approved tips merged in from /data/new-in-town-community.json; the "Just Opened? Tell Us"
   form. Text only, all escaped. ES5 for older iOS Safari. No smooth scroll. */
(function () {
  "use strict";
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var TYPES = { food: "Restaurant & Food", shop: "Shop", service: "Service", health: "Health & Fitness", other: "Other" };
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  var SYN = [
    ["restaurant", "restaurants", "food", "eat", "dining"],
    ["shop", "shops", "store", "retail"],
    ["health", "fitness", "medical", "wellness", "doctor"],
    ["service", "services"]
  ];
  var ROLL = 90;
  var town = "all", type = "all", query = "", searchTimer = null, comm = [];
  var root, list;

  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function esc(s) {
    return String(s == null ? "" : s).replace(/[&<>"']/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
    });
  }
  function centralToday() {
    try {
      var p = new Intl.DateTimeFormat("en-US", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(new Date());
      var o = {};
      p.forEach(function (x) { o[x.type] = x.value; });
      return o.year + "-" + o.month + "-" + o.day;
    } catch (e) {
      var d = new Date();
      return d.getFullYear() + "-" + ("0" + (d.getMonth() + 1)).slice(-2) + "-" + ("0" + d.getDate()).slice(-2);
    }
  }
  function addDays(iso, n) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || "");
    if (!m) return "";
    var d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3] + n));
    return d.getUTCFullYear() + "-" + ("0" + (d.getUTCMonth() + 1)).slice(-2) + "-" + ("0" + d.getUTCDate()).slice(-2);
  }
  function pretty(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || "");
    return m ? MONTHS[+m[2] - 1] + " " + (+m[3]) + ", " + m[1] : "";
  }
  function safeUrl(u) { return /^https?:\/\/[^\s"'<>]+$/i.test(u || "") ? u : ""; }
  function mapUrl(it) {
    var q = [it.name, it.address, (CITIES[it.town] || "") + ", IL"].filter(Boolean).join(" ");
    return "https://www.google.com/maps/search/?api=1&query=" + encodeURIComponent(q);
  }

  /* ---------- cards ---------- */
  var EXT = ' <span class="nit-ext" aria-hidden="true">\u2197</span><span class="vl-sr"> (opens in a new tab)</span>';
  function commCard(it) {
    var town = CITIES[it.town] ? it.town : "batavia", typ = TYPES[it.type] ? it.type : "other";
    var url = safeUrl(it.url), addr = it.address ? String(it.address) : "";
    var date = String(it.date || "").slice(0, 10), exp = addDays(date, ROLL);
    var text = [it.name, CITIES[town], TYPES[typ], it.what, addr].join(" ").toLowerCase();
    var a = document.createElement("article");
    a.className = "nb-card vl-card nit-card";
    a.id = "nit-" + it.id;
    a.setAttribute("data-nit-card", ""); a.setAttribute("data-nit-community", "");
    a.setAttribute("data-nit-id", it.id); a.setAttribute("data-nit-town", town); a.setAttribute("data-nit-type", typ);
    a.setAttribute("data-nit-date", date); a.setAttribute("data-nit-expires", exp); a.setAttribute("data-nit-text", text);
    a.innerHTML =
      '<div class="nb-card__body"><p class="nb-card__chips"><span class="nb-chip nb-chip--city">' + esc(CITIES[town]) + '</span>' +
      '<span class="nb-chip vl-chip--type">' + esc(TYPES[typ]) + '</span><span class="nb-chip vl-chip--date">Opened ' + esc(pretty(date)) + '</span></p>' +
      '<h3 class="nb-card__title">' + esc(it.name) + '</h3><p class="nb-card__msg">' + esc(it.what) + '</p>' +
      (addr ? '<p class="vl-line"><strong>Address:</strong> ' + esc(addr) + ', ' + esc(CITIES[town]) + ', IL</p>' : "") +
      '<div class="nb-card__actions">' +
      (url ? '<a class="nb-btn" href="' + esc(url) + '" target="_blank" rel="noopener noreferrer">Visit Website' + EXT + '</a>' : "") +
      '<a class="nb-btn" href="' + esc(mapUrl({ name: it.name, address: addr, town: town })) + '" target="_blank" rel="noopener noreferrer">Google Maps' + EXT + '</a>' +
      '</div></div>';
    return a;
  }
  function norm(s) { return String(s || "").toLowerCase().replace(/[^a-z0-9]/g, ""); }
  function mergeCommunity() {
    $$("[data-nit-community]", root).forEach(function (c) { c.parentNode.removeChild(c); });
    var have = {};
    $$("[data-nit-card]", root).forEach(function (c) {
      have[norm($(".nb-card__title", c).textContent) + c.getAttribute("data-nit-town")] = 1;
    });
    comm.forEach(function (it) {
      if (!CITIES[it.town] || have[norm(it.name) + it.town]) return;
      have[norm(it.name) + it.town] = 1;
      list.appendChild(commCard(it));
    });
  }
  function sortNewest() {
    var cards = $$("[data-nit-card]", list);
    cards.forEach(function (c, i) { c._i = i; });
    cards.sort(function (a, b) {
      var x = a.getAttribute("data-nit-date"), y = b.getAttribute("data-nit-date");
      return x < y ? 1 : (x > y ? -1 : a._i - b._i);
    });
    cards.forEach(function (c) { list.appendChild(c); });
  }
  function dropExpired() {
    var today = centralToday();
    $$("[data-nit-card]", list).forEach(function (c) {
      var e = c.getAttribute("data-nit-expires") || "";
      if (e && e <= today) c.parentNode.removeChild(c);
    });
  }

  /* ---------- search ---------- */
  function escRe(s) { return String(s).replace(/[.*+?^${}()|[\]\\]/g, "\\$&"); }
  function expandWord(word) {
    var w = String(word || "").toLowerCase(), out = [w], i;
    if (!w) return [];
    if (w.length > 3 && /ies$/.test(w)) out.push(w.slice(0, -3) + "y");
    else if (w.length > 2 && /s$/.test(w) && !/ss$/.test(w)) out.push(w.slice(0, -1));
    else out.push(w + "s");
    for (i = 0; i < SYN.length; i++) {
      var g = SYN[i], hit = false;
      out.forEach(function (x) { if (g.indexOf(x) >= 0) hit = true; });
      if (hit) g.forEach(function (x) { if (out.indexOf(x) < 0) out.push(x); });
    }
    return out;
  }
  function parseQuery(q) {
    var phrases = [], words = [];
    var rest = String(q || "").replace(/"([^"]+)"|'([^']+)'/g, function (_, a, b) {
      var p = String(a || b || "").replace(/^\s+|\s+$/g, "");
      if (p) phrases.push(p);
      return " ";
    });
    rest.replace(/\s+/g, " ").replace(/^\s+|\s+$/g, "").split(" ").forEach(function (w) { if (w) words.push(w); });
    return { phrases: phrases, words: words };
  }
  function textMatches(c) {
    var p = parseQuery(query), hay = (c.getAttribute("data-nit-text") || "").toLowerCase(), i, j, ok;
    for (i = 0; i < p.phrases.length; i++) if (hay.indexOf(p.phrases[i].toLowerCase()) < 0) return false;
    for (i = 0; i < p.words.length; i++) {
      var alts = expandWord(p.words[i]); ok = false;
      for (j = 0; j < alts.length; j++) if (new RegExp("\\b" + escRe(alts[j]) + "\\b", "i").test(hay)) { ok = true; break; }
      if (!ok) return false;
    }
    return true;
  }

  /* ---------- filters ---------- */
  function press(attr, val) {
    $$("[" + attr + "]", root).forEach(function (b) {
      b.setAttribute("aria-pressed", b.getAttribute(attr) === val ? "true" : "false");
    });
  }
  function apply() {
    var cards = $$("[data-nit-card]", list), shown = 0, total = cards.length;
    cards.forEach(function (c) {
      var ok = (town === "all" || c.getAttribute("data-nit-town") === town) &&
               (type === "all" || c.getAttribute("data-nit-type") === type) && textMatches(c);
      c.hidden = !ok;
      if (ok) shown++;
    });
    var filtered = town !== "all" || type !== "all" || !!(query && /\S/.test(query));
    var status = $("[data-nit-status]", root);
    if (status) {
      status.textContent = total ? "Showing " + shown + " of " + total + " new business" + (total === 1 ? "" : "es") + "." : "";
    }
    var empty = $("[data-nit-empty]", root), fe = $("[data-nit-filter-empty]", root);
    if (empty) empty.hidden = total > 0;
    if (fe) {
      fe.hidden = !(total > 0 && shown === 0);
      var msg = $("[data-nit-filter-msg]", fe);
      if (msg && !fe.hidden) {
        var bits = [];
        if (town !== "all") bits.push("in " + CITIES[town]);
        if (type !== "all") bits.push("in " + TYPES[type]);
        if (query && /\S/.test(query)) bits.push("for \u201c" + query.replace(/^\s+|\s+$/g, "").replace(/^["']|["']$/g, "") + "\u201d");
        msg.textContent = "No new businesses " + (bits.length ? bits.join(", ") : "match") + ".";
      }
    }
    return filtered;
  }
  function resetAll() {
    town = "all"; type = "all"; query = "";
    var input = $("[data-nit-search]", root), clr = $("[data-nit-search-clear]", root);
    if (input) input.value = "";
    if (clr) clr.hidden = true;
    press("data-nit-town-btn", "all"); press("data-nit-type-btn", "all");
    apply();
  }
  function initSearch() {
    var form = $("[data-nit-search-form]", root), input = $("[data-nit-search]", root), clr = $("[data-nit-search-clear]", root);
    function armClear() { if (clr) clr.hidden = !(input && /\S/.test(input.value)); }
    function run(now) {
      query = input ? String(input.value || "").replace(/^\s+|\s+$/g, "") : "";
      armClear();
      if (searchTimer) { clearTimeout(searchTimer); searchTimer = null; }
      if (now) apply(); else searchTimer = setTimeout(apply, 250);
    }
    if (input) {
      input.addEventListener("input", function () { run(false); });
      input.addEventListener("change", function () { run(true); });
    }
    if (form) form.addEventListener("submit", function (e) { e.preventDefault(); run(true); if (input && input.blur) input.blur(); return false; });
    if (clr) clr.addEventListener("click", function () { if (input) { input.value = ""; input.focus(); } run(true); });
    armClear();
  }

  /* ---------- form ---------- */
  function setError(form, msg) {
    var e = $(".nb-form__error", form);
    if (!e) return;
    e.textContent = msg || ""; e.hidden = !msg;
    if (msg && e.scrollIntoView) e.scrollIntoView({ block: "center" });
  }
  function initForm() {
    var form = $("[data-nit-form]", root);
    if (!form) return;
    var started = $('input[name="started"]', form);
    if (started) started.value = String(Date.now());
    var dateIn = $("[data-nit-open-date]", form);
    if (dateIn) { var t = centralToday(); dateIn.max = t; dateIn.min = addDays(t, -(ROLL - 1)); }
    form.addEventListener("submit", function (e) {
      if (!window.fetch || !window.FormData) return;
      if (!form.checkValidity()) { e.preventDefault(); setError(form, "Please fill in each required field."); if (form.reportValidity) form.reportValidity(); return; }
      e.preventDefault();
      setError(form, "");
      var btn = $(".nb-submit", form);
      if (btn) btn.disabled = true;
      fetch(form.getAttribute("action"), { method: "POST", body: new FormData(form), credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
        .then(function (r) { return r.json().catch(function () { return {}; }); })
        .then(function (d) {
          if (btn) btn.disabled = false;
          if (!d || !d.ok) { setError(form, (d && (d.message || d.error)) || "Your tip could not be saved. Please try again."); return; }
          var box = $("[data-nit-thanks]", root);
          $("[data-nit-thanks-msg]", box).textContent = d.message || "Thank you!";
          form.reset();
          if (dateIn) { var t2 = centralToday(); dateIn.max = t2; dateIn.min = addDays(t2, -(ROLL - 1)); }
          form.hidden = true;
          box.hidden = false; if (box.focus) box.focus();
          if (started) started.value = String(Date.now());
        })
        .catch(function () { if (btn) btn.disabled = false; setError(form, "We could not reach the site. Please check your connection and try again."); });
    });
    var back = $("[data-nit-thanks] a", root);
    if (back) back.addEventListener("click", function () { form.hidden = false; $("[data-nit-thanks]", root).hidden = true; });
  }

  function load() {
    if (!window.fetch) return;
    fetch("/data/new-in-town-community.json?t=" + Date.now(), { cache: "no-store" })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d || !d.items) return;
        comm = d.items.filter(function (it) { return it && it.id && it.name && it.date; });
        mergeCommunity(); dropExpired(); sortNewest(); apply();
        var h = (location.hash || "").replace(/^#/, "");
        if (/^nit-c/.test(h) && document.getElementById(h)) document.getElementById(h).scrollIntoView({ block: "start" });
      })
      .catch(function () {});
  }

  function init() {
    root = document.querySelector("[data-nit-page]");
    if (!root) return;
    list = $("[data-nit-list]", root);
    $$("[data-nit-town-btn]", root).forEach(function (b) {
      b.addEventListener("click", function () { town = b.getAttribute("data-nit-town-btn"); press("data-nit-town-btn", town); apply(); });
    });
    $$("[data-nit-type-btn]", root).forEach(function (b) {
      b.addEventListener("click", function () { type = b.getAttribute("data-nit-type-btn"); press("data-nit-type-btn", type); apply(); });
    });
    var reset = $("[data-nit-reset]", root);
    if (reset) reset.addEventListener("click", resetAll);
    initSearch();
    initForm();
    dropExpired(); sortNewest(); apply();
    setInterval(function () { dropExpired(); apply(); }, 30000);
    load();
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
