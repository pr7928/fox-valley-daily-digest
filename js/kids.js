/* Fox Valley Daily Digest: Free & Fun for Kids (/kids/).
   Same filter behavior as the Volunteer tab: keyword search (debounced, case-insensitive; quoted phrases; AND of words;
   simple plurals and synonyms), town, age group and cost filters, and the "I'm available" date row (From/To, This
   Weekend, Next 7 Days, This Month; no past dates). The dated list is soonest first and a card disappears after its
   last day at midnight Central (checked every 30 seconds). "This Weekend for Kids" is picked from the dated cards by the
   same rule as kids_activities.pick_weekend(). Cards are server-rendered; this file only filters and orders them.
   ES5 for older iOS Safari. Native date inputs. No smooth scroll. */
(function () {
  "use strict";
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var AGES = { toddlers: "Toddlers 0-4", "5-8": "Ages 5-8", "9-12": "Ages 9-12", teens: "Teens", all: "All Ages" };
  var COSTS = { free: "Free", under10: "Under $10" };
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  var DAYS = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
  var WEEKEND_CAP = 6;
  var town = "all", age = "any", cost = "all", from = "", to = "", query = "", searchTimer = null, expanded = false;
  var panel, weekendKey = "";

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
  function ymd(d) {
    return d.getUTCFullYear() + "-" + ("0" + (d.getUTCMonth() + 1)).slice(-2) + "-" + ("0" + d.getUTCDate()).slice(-2);
  }
  function parseDay(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || "");
    if (!m) return null;
    return new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]));
  }
  function addDays(iso, n) {
    var d = parseDay(iso);
    if (!d) return "";
    d.setUTCDate(d.getUTCDate() + n);
    return ymd(d);
  }
  function pretty(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || "");
    if (!m) return "";
    var d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]));
    var y = +centralToday().slice(0, 4);
    return DAYS[d.getUTCDay()] + ", " + MONTHS[+m[2] - 1] + " " + (+m[3]) + (+m[1] !== y ? ", " + m[1] : "");
  }
  function shortRange(a, b) {
    if (!a) return "";
    if (!b || a === b) return pretty(a);
    var pa = parseDay(a), pb = parseDay(b);
    if (!pa || !pb) return pretty(a);
    var left = MONTHS[pa.getUTCMonth()] + " " + pa.getUTCDate();
    var right;
    if (pa.getUTCFullYear() === pb.getUTCFullYear() && pa.getUTCMonth() === pb.getUTCMonth()) {
      right = String(pb.getUTCDate());
    } else if (pa.getUTCFullYear() === pb.getUTCFullYear()) {
      right = MONTHS[pb.getUTCMonth()] + " " + pb.getUTCDate();
    } else {
      right = MONTHS[pb.getUTCMonth()] + " " + pb.getUTCDate() + ", " + pb.getUTCFullYear();
    }
    return left + "\u2013" + right;
  }
  function farMax() { return addDays(centralToday(), 730); }
  function clampDay(iso) {
    var today = centralToday(), d = parseDay(iso);
    if (!d) return "";
    if (iso < today) return today;
    var max = farMax();
    if (iso > max) return max;
    return iso;
  }
  function weekendRange(today) {
    var dow = parseDay(today).getUTCDay();
    var start, end;
    if (dow === 0) { start = end = today; }
    else if (dow === 5) { start = today; end = addDays(today, 2); }
    else if (dow === 6) { start = today; end = addDays(today, 1); }
    else { start = addDays(today, 5 - dow); end = addDays(start, 2); }
    return { from: start, to: end };
  }
  function sevenRange(today) { return { from: today, to: addDays(today, 6) }; }
  function monthRange(today) {
    var d = parseDay(today);
    return { from: today, to: ymd(new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 0))) };
  }
  function dateFilterOn() { return !!(from || to); }
  function rangeFromTo() {
    var a = from || to, b = to || from;
    if (a && b && a > b) { var tmp = a; a = b; b = tmp; }
    return { from: a, to: b };
  }
  /* Near the end of a month, "This Month" covers the same days as "Next 7 Days" (e.g. Dec. 25-31).
     Remember which quick button the reader pressed so that button stays highlighted (link check Dec 25, 2026). */
  var quickPick = "";
  function matchingQuick() {
    if (!from || !to) return "";
    var today = centralToday();
    var w = weekendRange(today), s = sevenRange(today), m = monthRange(today);
    var hits = [];
    if (from === w.from && to === w.to) hits.push("weekend");
    if (from === s.from && to === s.to) hits.push("7days");
    if (from === m.from && to === m.to) hits.push("month");
    if (quickPick && hits.indexOf(quickPick) !== -1) return quickPick;
    return hits.length ? hits[0] : "";
  }
  function setRange(a, b, quick) {
    var today = centralToday(), max = farMax();
    a = clampDay(a); b = clampDay(b);
    if (a && b && a > b) { var tmp = a; a = b; b = tmp; }
    from = a; to = b;
    var fi = $("[data-kd-from]", panel), ti = $("[data-kd-to]", panel);
    if (fi) { fi.min = today; fi.max = max; fi.value = from; }
    if (ti) { ti.min = from || today; ti.max = max; ti.value = to; }
    var q = quick || matchingQuick();
    $$("[data-kd-quick]", panel).forEach(function (btn) {
      btn.setAttribute("aria-pressed", btn.getAttribute("data-kd-quick") === q ? "true" : "false");
    });
  }
  function safeUrl(u) { return /^https?:\/\/[^\s"'<>]+$/i.test(u || "") ? u : ""; }

  /* ---------- dated list: drop past, sort soonest first ---------- */
  function sortKey(c, today) {
    var s = c.getAttribute("data-start") || "";
    return [s > today ? s : today, c.getAttribute("data-clock") || "0000", c.id || c.getAttribute("data-id") || ""];
  }
  function cmp(a, b) { return a < b ? -1 : (a > b ? 1 : 0); }
  function sortDated() {
    var list = $('[data-kd-list="dated"]', panel), today = centralToday();
    var cards = $$(".vl-card", list);
    cards.forEach(function (c) { c._k = sortKey(c, today).join("|"); });
    cards.sort(function (a, b) { return cmp(a._k, b._k); });
    cards.forEach(function (c) { list.appendChild(c); });
  }
  function dropPast() {
    var today = centralToday();
    $$('[data-kd-list="dated"] .vl-card', panel).forEach(function (c) {
      var end = c.getAttribute("data-end") || c.getAttribute("data-start") || "";
      if (end && end < today) c.parentNode.removeChild(c);
    });
    $$("[data-kd-weekend-list] .kd-wk-card", panel).forEach(function (c) {
      var end = c.getAttribute("data-end") || c.getAttribute("data-start") || "";
      if (end && end < today) c.parentNode.removeChild(c);
    });
    if (from && from < today) setRange(from, to, "");
  }

  /* ---------- This Weekend for Kids (same rule as pick_weekend() in kids_activities.py) ---------- */
  function titleKey(c) {
    var t = $(".nb-card__title", c);
    return (t ? t.textContent : "").toLowerCase().replace(/[^a-z0-9]+/g, "");
  }
  function plain(card) {
    var copy = card.cloneNode(true);
    $$("mark.vl-mark", copy).forEach(function (m) { m.parentNode.replaceChild(document.createTextNode(m.textContent), m); });
    copy.removeAttribute("id");
    copy.removeAttribute("hidden");
    copy.setAttribute("data-id", card.id || "");
    copy.className = "nb-card kd-wk-card";
    return copy;
  }
  function renderWeekend() {
    var box = $("[data-kd-weekend-list]", panel);
    if (!box) return;
    var today = centralToday(), r = weekendRange(today);
    var cards = $$('[data-kd-list="dated"] .vl-card', panel).filter(function (c) {
      var s = c.getAttribute("data-start") || "", e = c.getAttribute("data-end") || s;
      return s <= r.to && e >= r.from;
    });
    cards.sort(function (a, b) { return cmp(sortKey(a, today).join("|"), sortKey(b, today).join("|")); });
    var seen = {}, uniq = [];
    cards.forEach(function (c) { var k = titleKey(c); if (!seen[k]) { seen[k] = 1; uniq.push(c); } });
    var ranked = uniq.map(function (c, i) { return { c: c, f: c.getAttribute("data-feat") === "1" ? 0 : 1, i: i }; });
    ranked.sort(function (a, b) { return a.f - b.f || a.i - b.i; });
    var pick = ranked.slice(0, WEEKEND_CAP).map(function (x) { return x.c; });
    pick.sort(function (a, b) { return cmp(sortKey(a, today).join("|"), sortKey(b, today).join("|")); });
    var key = today + ":" + pick.map(function (c) { return c.id; }).join(",");
    if (key !== weekendKey) {
      weekendKey = key;
      while (box.firstChild) box.removeChild(box.firstChild);
      pick.forEach(function (c) { box.appendChild(plain(c)); });
    }
    var empty = $("[data-kd-weekend-empty]", panel);
    if (empty) empty.hidden = pick.length > 0;
    var rng = $("[data-kd-weekend-range]", panel);
    if (rng) rng.textContent = r.from === r.to ? pretty(r.from) : pretty(r.from) + " to " + pretty(r.to);
    var all = $("[data-kd-weekend-all]", panel);
    if (all) all.parentNode.hidden = uniq.length <= WEEKEND_CAP && true;
  }

  /* ---------- keyword search ---------- */
  var SYN = [
    ["kid", "kids", "child", "children", "youth", "youths"],
    ["toddler", "toddlers", "baby", "babies", "infant", "infants", "preschool", "preschooler", "preschoolers", "pre-k"],
    ["teen", "teens", "teenager", "teenagers", "tween", "tweens"],
    ["story", "stories", "storytime", "storytimes", "reading", "read", "book", "books"],
    ["craft", "crafts", "art", "arts", "maker", "makers", "diy"],
    ["lego", "legos", "block", "blocks", "building", "build"],
    ["animal", "animals", "critter", "critters", "pet", "pets", "farm"],
    ["nature", "outdoor", "outdoors", "woods", "forest", "hike", "hikes", "hiking", "trail", "trails", "walk", "walks"],
    ["science", "stem", "steam", "experiment", "experiments"],
    ["music", "song", "songs", "sing", "singing"],
    ["game", "games", "gaming"],
    ["holiday", "holidays", "christmas", "santa", "winter", "lights"],
    ["sled", "sleds", "sledding", "snow", "ice", "skate", "skating"],
    ["splash", "sprayground", "water"]
  ];
  function escRe(s) { return String(s).replace(/[.*+?^${}()|[\]\\]/g, "\\$&"); }
  function expandWord(word) {
    var w = String(word || "").toLowerCase(), out = [], i, g, hit;
    if (!w) return out;
    out.push(w);
    if (w.length > 3 && /ies$/.test(w)) out.push(w.slice(0, -3) + "y");
    else if (w.length > 3 && /(?:s|x|z|ch|sh)es$/.test(w)) out.push(w.slice(0, -2));
    else if (w.length > 2 && /s$/.test(w) && !/ss$/.test(w)) out.push(w.slice(0, -1));
    else if (/y$/.test(w) && !/[aeiou]y$/.test(w)) out.push(w.slice(0, -1) + "ies");
    else if (/(?:s|x|z|ch|sh)$/.test(w)) out.push(w + "es");
    else out.push(w + "s");
    for (i = 0; i < SYN.length; i++) {
      g = SYN[i]; hit = false;
      out.forEach(function (x) { if (g.indexOf(x) >= 0) hit = true; });
      if (hit) g.forEach(function (x) { if (out.indexOf(x) < 0) out.push(x); });
    }
    return out;
  }
  function parseQuery(q) {
    var phrases = [], words = [], rest;
    q = String(q || "").replace(/^\s+|\s+$/g, "");
    rest = q.replace(/"([^"]+)"|'([^']+)'/g, function (_, a, b) {
      var p = String(a || b || "").replace(/^\s+|\s+$/g, "");
      if (p) phrases.push(p);
      return " ";
    });
    rest.replace(/\s+/g, " ").replace(/^\s+|\s+$/g, "").split(" ").forEach(function (w) {
      if (w) words.push(w);
    });
    return { raw: q, phrases: phrases, words: words };
  }
  function searchOn() {
    var p = parseQuery(query);
    return !!(p.phrases.length || p.words.length);
  }
  function quoted(s) {
    var q = String(s || "").replace(/^\s+|\s+$/g, "");
    var m = /^["']([^"']+)["']$/.exec(q);
    return "\u201c" + (m ? m[1] : q) + "\u201d";
  }
  function cardText(c) {
    var parts = [c.textContent || ""], ages = (c.getAttribute("data-ages") || "").split(" "), cost = c.getAttribute("data-cost") || "";
    var towns = (c.getAttribute("data-towns") || "").split(" "), i;
    for (i = 0; i < ages.length; i++) { if (AGES[ages[i]]) parts.push(AGES[ages[i]]); }
    if (COSTS[cost]) parts.push(COSTS[cost]);
    for (i = 0; i < towns.length; i++) {
      if (CITIES[towns[i]]) parts.push(CITIES[towns[i]], towns[i].replace(/-/g, " "));
    }
    if (c.getAttribute("data-start")) parts.push(c.getAttribute("data-start"), pretty(c.getAttribute("data-start")));
    if (c.getAttribute("data-end")) parts.push(c.getAttribute("data-end"), pretty(c.getAttribute("data-end")));
    return parts.join(" ").replace(/\s+/g, " ").toLowerCase();
  }
  function wordInHay(word, hay) {
    var alts = expandWord(word), i, re;
    for (i = 0; i < alts.length; i++) {
      re = new RegExp("\\b" + escRe(alts[i]) + "\\b", "i");
      if (re.test(hay)) return true;
    }
    return false;
  }
  function textMatches(c) {
    if (!searchOn()) return true;
    var p = parseQuery(query), hay = cardText(c), i;
    for (i = 0; i < p.phrases.length; i++) {
      if (hay.indexOf(p.phrases[i].toLowerCase()) < 0) return false;
    }
    for (i = 0; i < p.words.length; i++) {
      if (!wordInHay(p.words[i], hay)) return false;
    }
    return true;
  }
  function highlightTerms() {
    var p = parseQuery(query), terms = [], i, alts, j;
    for (i = 0; i < p.phrases.length; i++) terms.push(p.phrases[i]);
    for (i = 0; i < p.words.length; i++) {
      alts = expandWord(p.words[i]);
      for (j = 0; j < alts.length; j++) if (alts[j].length > 1) terms.push(alts[j]);
    }
    terms.sort(function (a, b) { return b.length - a.length; });
    var seen = {}, out = [];
    for (i = 0; i < terms.length; i++) {
      if (!seen[terms[i].toLowerCase()]) { seen[terms[i].toLowerCase()] = 1; out.push(terms[i]); }
    }
    return out;
  }
  function unhighlight(c) {
    $$("mark.vl-mark", c).forEach(function (m) {
      var parent = m.parentNode;
      if (!parent) return;
      while (m.firstChild) parent.insertBefore(m.firstChild, m);
      parent.removeChild(m);
      parent.normalize();
    });
  }
  function highlightCard(c, re) {
    unhighlight(c);
    if (!re) return;
    var roots = c.querySelectorAll(".nb-card__title, .vl-org, .nb-card__msg, .vl-line, .nb-chip");
    var skip = { A: 1, BUTTON: 1, SCRIPT: 1, STYLE: 1, MARK: 1 };
    Array.prototype.forEach.call(roots, function (root) {
      var nodes = [];
      (function collect(n) {
        var i;
        if (n.nodeType === 3) { nodes.push(n); return; }
        if (n.nodeType !== 1 || skip[n.tagName]) return;
        for (i = 0; i < n.childNodes.length; i++) collect(n.childNodes[i]);
      })(root);
      nodes.forEach(function (node) {
        var text = node.nodeValue || "";
        re.lastIndex = 0;
        if (!text || !re.test(text)) return;
        re.lastIndex = 0;
        var frag = document.createDocumentFragment(), last = 0, m;
        while ((m = re.exec(text))) {
          if (m.index > last) frag.appendChild(document.createTextNode(text.slice(last, m.index)));
          var mark = document.createElement("mark");
          mark.className = "vl-mark";
          mark.appendChild(document.createTextNode(m[0]));
          frag.appendChild(mark);
          last = m.index + m[0].length;
          if (!m[0].length) break;
        }
        if (last < text.length) frag.appendChild(document.createTextNode(text.slice(last)));
        if (node.parentNode) node.parentNode.replaceChild(frag, node);
      });
    });
  }
  function applyHighlights(cards) {
    var terms = highlightTerms(), re = null;
    if (terms.length) {
      re = new RegExp(terms.map(function (t) {
        return /\s/.test(t) ? escRe(t) : "\\b" + escRe(t) + "\\b";
      }).join("|"), "gi");
    }
    cards.forEach(function (c) { highlightCard(c, re); });
  }
  function clearSearch() {
    var input = $("[data-kd-search]", panel);
    if (searchTimer) { clearTimeout(searchTimer); searchTimer = null; }
    query = "";
    if (input) input.value = "";
    var clr = $("[data-kd-search-clear]", panel);
    if (clr) clr.hidden = true;
    expanded = false;
    apply();
  }
  function initSearch() {
    var form = $("[data-kd-search-form]", panel);
    var input = $("[data-kd-search]", panel);
    var clr = $("[data-kd-search-clear]", panel);
    function armClear() { if (clr) clr.hidden = !(input && input.value.replace(/^\s+|\s+$/g, "")); }
    function run(immediate) {
      query = input ? String(input.value || "").replace(/^\s+|\s+$/g, "") : "";
      armClear();
      if (searchTimer) { clearTimeout(searchTimer); searchTimer = null; }
      function go() { userActed = true; expanded = false; apply(); }
      if (immediate) go();
      else searchTimer = setTimeout(go, 250);
    }
    if (input) {
      input.addEventListener("input", function () { run(false); });
      input.addEventListener("change", function () { run(true); });
    }
    if (form) {
      form.addEventListener("submit", function (e) {
        e.preventDefault();
        run(true);
        if (input && input.blur) input.blur();
        return false;
      });
    }
    if (clr) clr.addEventListener("click", clearSearch);
    var emptyClr = $("[data-kd-search-empty-clear]", panel);
    if (emptyClr) emptyClr.addEventListener("click", clearSearch);
    armClear();
  }

  /* ---------- filters ---------- */
  function overlaps(c) {
    if (!dateFilterOn()) return true;
    var start = c.getAttribute("data-start") || "";
    var end = c.getAttribute("data-end") || start;
    var r = rangeFromTo();
    return !!(start && end && start <= r.to && end >= r.from);
  }
  function matches(c, kind, opts) {
    var towns = (c.getAttribute("data-towns") || "").split(" ");
    if (town !== "all" && towns.indexOf(town) < 0) return false;
    if (age !== "any") {
      var ages = (c.getAttribute("data-ages") || "").split(" ");
      if (ages.indexOf(age) < 0) return false;
    }
    if (cost !== "all" && c.getAttribute("data-cost") !== cost) return false;
    if (kind === "dated" && !overlaps(c)) return false;
    if (!(opts && opts.skipSearch) && !textMatches(c)) return false;
    return true;
  }
  function filterWords() {
    var bits = [];
    if (town !== "all") bits.push("in " + CITIES[town]);
    if (age !== "any") bits.push("for " + AGES[age]);
    if (cost !== "all") bits.push("that are " + COSTS[cost]);
    return bits.length ? " " + bits.join(" ") : "";
  }
  function apply() {
    dropPast();
    setRange(from, to, matchingQuick());
    var list = $('[data-kd-list="dated"]', panel);
    var limit = +(list.getAttribute("data-kd-initial") || 12);
    var useLimit = !(expanded || dateFilterOn() || searchOn());
    var datedMatched = 0, anyMatched = 0;
    $$(".vl-card", panel).forEach(unhighlight);
    ["dated", "anytime"].forEach(function (k) {
      var shown = 0, matched = 0, hiddenByLimit = 0;
      $$('[data-kd-list="' + k + '"] .vl-card', panel).forEach(function (c) {
        var ok = matches(c, k);
        if (ok) matched++;
        var show = ok;
        if (ok && k === "dated" && useLimit && shown >= limit) { show = false; hiddenByLimit++; }
        if (show) shown++;
        c.hidden = !show;
      });
      if (k === "dated") datedMatched = matched; else anyMatched = matched;
      var empty = $('[data-kd-empty="' + k + '"]', panel);
      if (empty) empty.hidden = matched > 0;
      var cnt = $("[data-kd-count-" + k + "]", panel);
      if (cnt) cnt.textContent = String(matched);
      if (k === "dated") {
        var more = $("[data-kd-more]", panel);
        if (more) {
          more.hidden = dateFilterOn() || searchOn() || (hiddenByLimit < 1 && !(expanded && matched > limit));
          more.textContent = expanded ? "Show Fewer Dates" : "Show More Dates (" + hiddenByLimit + " More)";
        }
      }
    });
    var label = $("[data-kd-anytime-label]", panel);
    if (label) label.textContent = dateFilterOn() ? "Any Time Places" : "Any Time";
    var banner = $("[data-kd-search-empty]", panel), bannerMsg = $("[data-kd-search-empty-msg]", panel);
    var none = searchOn() && datedMatched + anyMatched === 0;
    if (banner) {
      banner.hidden = !none;
      if (none && bannerMsg) bannerMsg.textContent = "No matches for " + quoted(parseQuery(query).raw) + ". Try fewer words or clear the filters.";
    }
    if (searchOn()) {
      var shownCards = [];
      $$(".vl-card", panel).forEach(function (c) { if (!c.hidden) shownCards.push(c); });
      applyHighlights(shownCards);
    }
    var st = $("[data-kd-status]", panel);
    if (st) {
      var tail = filterWords();
      if (searchOn()) {
        st.textContent = (datedMatched + anyMatched) + ((datedMatched + anyMatched) === 1 ? " activity matches " : " activities match ") + quoted(parseQuery(query).raw) +
          (dateFilterOn() ? " on " + shortRange(rangeFromTo().from, rangeFromTo().to) : "") + tail + ".";
      } else if (dateFilterOn()) {
        var r = rangeFromTo();
        st.textContent = "Showing " + datedMatched + (datedMatched === 1 ? " activity" : " activities") + " on " + shortRange(r.from, r.to) + tail +
          ", plus " + anyMatched + " any-time " + (anyMatched === 1 ? "place" : "places") + ".";
      } else {
        st.textContent = "Showing " + datedMatched + (datedMatched === 1 ? " dated activity" : " dated activities") + " and " + anyMatched +
          " any-time " + (anyMatched === 1 ? "place" : "places") + (tail || " for all three towns") + ".";
      }
    }
    renderWeekend();
    updateShowAll();
    /* Paul, Dec 17, 2026: choosing a filter must not move the page. The Dec 16 auto-scroll down to
       Coming Up hid the filter box, so the reader keeps their place while picking filters. */
    userActed = false;
  }

  function press(attr, val) {
    $$("[" + attr + "]", panel).forEach(function (b) { b.setAttribute("aria-pressed", b.getAttribute(attr) === val ? "true" : "false"); });
  }
  function readDateFields() {
    quickPick = "";
    var fi = $("[data-kd-from]", panel), ti = $("[data-kd-to]", panel);
    var a = clampDay(fi && fi.value), b = clampDay(ti && ti.value);
    if (a && !b) b = a;
    if (!a && b) a = b;
    setRange(a, b, "");
    expanded = false;
    apply();
  }
  function initDates() {
    var fi = $("[data-kd-from]", panel), ti = $("[data-kd-to]", panel);
    setRange("", "", "");
    if (fi) fi.addEventListener("change", function () { userActed = true; readDateFields(); });
    if (ti) ti.addEventListener("change", function () { userActed = true; readDateFields(); });
    $$("[data-kd-quick]", panel).forEach(function (b) {
      b.addEventListener("click", function () {
        userActed = true;
        var today = centralToday(), kind = b.getAttribute("data-kd-quick"), r;
        quickPick = kind;
        if (kind === "weekend") r = weekendRange(today);
        else if (kind === "7days") r = sevenRange(today);
        else r = monthRange(today);
        setRange(r.from, r.to, kind);
        expanded = false;
        apply();
      });
    });
    var clr = $("[data-kd-date-clear]", panel);
    if (clr) clr.addEventListener("click", function () { userActed = true; quickPick = ""; setRange("", "", ""); expanded = false; apply(); });
  }


  function placeFilters() {
    var box = document.querySelector("[data-kd-filters-box]");
    var home = document.querySelector("[data-kd-filters-home]");
    var dock = document.querySelector("[data-kd-filters-dock]");
    if (!box || !home || !dock) return;
    var narrow = window.matchMedia("(max-width: 1023px)").matches;
    var dest = narrow ? dock : home;
    if (box.parentNode !== dest) dest.appendChild(box);
    var root = document.documentElement;
    var btn = document.querySelector("[data-kd-filters-toggle]");
    if (narrow) {
      root.classList.add("kd-filters-narrow");
      root.classList.remove("kd-filters-wide");
    } else {
      root.classList.add("kd-filters-wide");
      root.classList.remove("kd-filters-narrow");
      root.classList.remove("kd-filters-collapsed");
      if (btn) { btn.setAttribute("aria-expanded", "true"); btn.textContent = "Filters"; }
    }
  }

  function initFilterToggle() {
    var btn = document.querySelector("[data-kd-filters-toggle]");
    if (!btn || btn.getAttribute("data-kd-bound") === "1") return;
    btn.setAttribute("data-kd-bound", "1");
    btn.addEventListener("click", function () {
      var root = document.documentElement;
      var collapsed = root.classList.toggle("kd-filters-collapsed");
      btn.setAttribute("aria-expanded", collapsed ? "false" : "true");
      btn.textContent = collapsed ? "Show Filters" : "Filters";
    });
  }

  /* ---------- filter feedback (Paul, Dec 16, 2026: sidebar filter picks seemed to change nothing) ----------
     The filters do filter Coming Up and Any Time, but on a wide screen "This Weekend for Kids" fills the left
     column beside the sidebar filters and ignores them (it is the featured strip, like the two featured videos on
     Words to Live By, and stays as it is). So after a filter is chosen, if the Coming Up heading is not on screen,
     the page moves down to Coming Up so the filtered list is visible. While any filter is on, a small
     "\u2190 All N activities" text link (styled like Back to Top, as on Words to Live By) sits under the Coming Up list
     and under the Any Time list; it clears every filter and search and restores the full lists. */
  var userActed = false;
  function filtersActive() {
    return town !== "all" || age !== "any" || cost !== "all" || dateFilterOn() || searchOn();
  }
  function headerH() {
    var h = document.querySelector("header.site-header, .site-header, header");
    if (h && getComputedStyle(h).position === "fixed") return h.getBoundingClientRect().height;
    return 0;
  }
  function revealResults() {
    if (!userActed) return;
    userActed = false;
    var sec = document.getElementById("kd-dated");
    var title = document.getElementById("kd-dated-title") || sec;
    if (!sec || !title) return;
    if (!filtersActive()) return; /* back to All: leave the reader where they are */
    var top = headerH() + 8, vh = window.innerHeight || document.documentElement.clientHeight;
    var t = title.getBoundingClientRect();
    /* The results start at the first Coming Up card (or its "nothing matches" note), else the Any Time list.
       On phones and tablets the filter box sits above the list and fills the screen, so lining up the Coming Up
       heading would still leave the results below the fold: line up the results themselves in that case. */
    var anchor = null, k;
    var dc = $$('[data-kd-list="dated"] .vl-card', panel);
    for (k = 0; k < dc.length; k++) { if (!dc[k].hidden && dc[k].offsetParent !== null) { anchor = dc[k]; break; } }
    if (!anchor) { var de = $('[data-kd-empty="dated"]', panel); if (de && !de.hidden) anchor = de; }
    if (!anchor) {
      var ac = $$('[data-kd-list="anytime"] .vl-card', panel);
      for (k = 0; k < ac.length; k++) { if (!ac[k].hidden && ac[k].offsetParent !== null) { anchor = ac[k]; break; } }
    }
    if (!anchor) anchor = document.getElementById("kd-anytime") || sec;
    var ar = anchor.getBoundingClientRect();
    if (ar.top >= top - 2 && ar.top < vh - 120) return; /* results already on screen */
    var y = window.pageYOffset || document.documentElement.scrollTop || 0;
    var narrow = window.matchMedia && window.matchMedia("(max-width: 1023px)").matches;
    var dest = narrow ? ar.top + y - top - 8 : t.top + y - top - 8;
    window.scrollTo(0, Math.max(0, Math.round(dest)));
  }
  function totalActivities() {
    return $$('[data-kd-list="dated"] .vl-card', panel).length + $$('[data-kd-list="anytime"] .vl-card', panel).length;
  }
  function resetAll(focus) {
    town = "all"; age = "any"; cost = "all";
    press("data-kd-town", "all"); press("data-kd-age", "any"); press("data-kd-cost", "all");
    var input = $("[data-kd-search]", panel);
    if (searchTimer) { clearTimeout(searchTimer); searchTimer = null; }
    query = "";
    if (input) input.value = "";
    var clr = $("[data-kd-search-clear]", panel);
    if (clr) clr.hidden = true;
    setRange("", "", "");
    var fi = $("[data-kd-from]", panel), ti = $("[data-kd-to]", panel);
    if (fi) fi.value = "";
    if (ti) ti.value = "";
    expanded = false;
    apply();
    if (focus) {
      var first = $("[data-kd-town='all']", panel);
      if (first && first.focus) { try { first.focus({ preventScroll: true }); } catch (e) { first.focus(); } }
    }
  }
  function updateShowAll() {
    var on = filtersActive(), n = totalActivities();
    ["kd-dated", "kd-anytime"].forEach(function (id) {
      var sec = document.getElementById(id);
      if (!sec) return;
      var box = sec.querySelector("[data-kd-showall]");
      if (!box) {
        box = document.createElement("p");
        box.className = "kd-showall to-top";
        box.setAttribute("data-kd-showall", "");
        box.hidden = true;
        box.innerHTML = '<a href="#kd-dated" class="kd-showall__link" data-kd-showall-link></a>';
        var top = null, kids = sec.children;
        for (var i = 0; i < kids.length; i++) { if (kids[i].classList.contains("to-top")) { top = kids[i]; break; } }
        if (top) sec.insertBefore(box, top); else sec.appendChild(box);
        box.querySelector("[data-kd-showall-link]").addEventListener("click", function (e) {
          e.preventDefault();
          resetAll(true);
        });
      }
      var a = box.querySelector("[data-kd-showall-link]");
      if (a) a.textContent = "\u2190 All " + n + (n === 1 ? " activity" : " activities");
      box.hidden = !on;
    });
  }

  /* Paul, Dec 17, 2026: on phones the filter box sits above the lists. When a filter button near the top edge
     of the screen is tapped, the browser focuses it and may scroll it into view, which moves the page (and,
     once the filtered lists shrink, can push the filter box off screen). Focus it without scrolling instead. */
  function keepFocusInPlace() {
    var box = document.querySelector("[data-kd-filters-box]");
    if (!box || box.getAttribute("data-kd-keepfocus") === "1") return;
    box.setAttribute("data-kd-keepfocus", "1");
    function noScrollFocus(e) {
      var t = e.target;
      if (!t || !t.closest) return;
      var c = t.closest("button, input, select, label");
      if (!c || !box.contains(c)) return;
      if (c.tagName === "LABEL") { var f = c.htmlFor && document.getElementById(c.htmlFor); if (f) c = f; }
      if (!c.focus || c === document.activeElement) return;
      try { c.focus({ preventScroll: true }); } catch (err) { /* older browsers: default focus */ }
    }
    if (window.PointerEvent) box.addEventListener("pointerdown", noScrollFocus, true);
    else { box.addEventListener("mousedown", noScrollFocus, true); box.addEventListener("touchstart", noScrollFocus, true); }
  }

  function init() {
    panel = document.getElementById("kids");
    keepFocusInPlace();
    placeFilters();
    initFilterToggle();
    if (window.matchMedia) {
      var mq = window.matchMedia("(max-width: 1023px)");
      if (mq.addEventListener) mq.addEventListener("change", placeFilters);
      else if (mq.addListener) mq.addListener(placeFilters);
    }
    if (!panel) return;
    [["town", function (v) { town = v; }], ["age", function (v) { age = v; }], ["cost", function (v) { cost = v; }]].forEach(function (pair) {
      $$("[data-kd-" + pair[0] + "]", panel).forEach(function (b) {
        b.addEventListener("click", function () { userActed = true; var v = b.getAttribute("data-kd-" + pair[0]); pair[1](v); press("data-kd-" + pair[0], v); expanded = false; apply(); });
      });
    });
    var more = $("[data-kd-more]", panel);
    if (more) more.addEventListener("click", function () { expanded = !expanded; apply(); });
    var wall = $("[data-kd-weekend-all]", panel);
    if (wall) wall.addEventListener("click", function () {
      var r = weekendRange(centralToday());
      setRange(r.from, r.to, "weekend"); expanded = false; apply();
      var target = document.getElementById("kd-dated");
      if (target && target.scrollIntoView) target.scrollIntoView({ block: "start" });
    });
    initDates();
    initSearch();
    sortDated(); apply();
    setInterval(function () { dropPast(); apply(); }, 30000);
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
