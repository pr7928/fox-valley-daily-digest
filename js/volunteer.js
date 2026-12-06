/* Fox Valley Daily Digest: Volunteer tab on the Community Board (/community/#volunteer).
   Keyword search (debounced, case-insensitive; quoted phrases; AND of words; simple plurals and synonyms),
   town, type and "I'm available" date filters (From/To, This Weekend, Next 7 Days, This Month; no past dates;
   default is no date filter). Dated opportunities (soonest first; a dated card disappears after its last day at
   midnight Central, checked every 30 seconds), "Show More Dates", the Post a Volunteer Need form, and the posts
   organizations made themselves (/data/volunteer-community.json). Text only, all escaped. ES5 for older iOS Safari.
   Native date inputs. No smooth scroll. */
(function () {
  "use strict";
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var TYPES = { food: "Food & Basic Needs", animals: "Animals", seniors: "Seniors", kids: "Kids & Schools", environment: "Environment & Parks", health: "Health", events: "Events" };
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  var DAYS = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];
  var EMPTY_DATED = "No upcoming dates match these filters. Try another town or type, or see the ongoing opportunities below.";
  var EMPTY_DATED_RANGE = "Nothing scheduled on those dates. Here are ongoing ways to help";
  var town = "all", type = "all", from = "", to = "", query = "", searchTimer = null, expanded = false, comm = [];
  var panel;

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
  function matchingQuick() {
    if (!from || !to) return "";
    var today = centralToday();
    var w = weekendRange(today), s = sevenRange(today), m = monthRange(today);
    if (from === w.from && to === w.to) return "weekend";
    if (from === s.from && to === s.to) return "7days";
    if (from === m.from && to === m.to) return "month";
    return "";
  }
  function setRange(a, b, quick) {
    var today = centralToday(), max = farMax();
    a = clampDay(a); b = clampDay(b);
    if (a && b && a > b) { var tmp = a; a = b; b = tmp; }
    from = a; to = b;
    var fi = $("[data-vl-from]", panel), ti = $("[data-vl-to]", panel);
    if (fi) { fi.min = today; fi.max = max; fi.value = from; }
    if (ti) { ti.min = from || today; ti.max = max; ti.value = to; }
    var q = quick || matchingQuick();
    $$("[data-vl-quick]", panel).forEach(function (btn) {
      btn.setAttribute("aria-pressed", btn.getAttribute("data-vl-quick") === q ? "true" : "false");
    });
  }
  function safeUrl(u) { return /^https?:\/\/[^\s"'<>]+$/i.test(u || "") ? u : ""; }

  /* ---------- cards from organizations' own posts (keep in step with card_html() in volunteer.py) ---------- */
  function commCard(it) {
    var dated = it.kind === "date" && /^\d{4}-\d{2}-\d{2}$/.test(it.date || "");
    var chips = "";
    if (dated) chips += '<span class="nb-chip vl-chip--date">' + esc(pretty(it.date) + (it.time ? " \u00b7 " + it.time : "")) + "</span>";
    chips += '<span class="nb-chip vl-chip--posted">Posted by the Organization</span>';
    if (CITIES[it.town]) chips += '<span class="nb-chip nb-chip--city">' + esc(CITIES[it.town]) + "</span>";
    if (TYPES[it.type]) chips += '<span class="nb-chip vl-chip--type">' + esc(TYPES[it.type]) + "</span>";
    var url = safeUrl(it.url);
    var link = url ? '<a class="nb-btn nb-btn--call" href="' + esc(url) + '" target="_blank" rel="noopener noreferrer nofollow">Learn More / Sign Up<span class="vl-sr"> (opens in a new tab)</span></a>' : "";
    var el = document.createElement("div");
    el.innerHTML = '<article class="nb-card vl-card" id="vl-' + esc(it.id) + '" data-towns="' + esc(it.town || "") + '" data-type="' + esc(it.type || "events") + '"' +
      (dated ? ' data-start="' + esc(it.date) + '" data-end="' + esc(it.date) + '" data-clock="0000"' : "") + ' data-community="1"><div class="nb-card__body">' +
      '<p class="nb-card__chips">' + chips + '</p><h4 class="nb-card__title">' + esc(it.org) + '</h4><p class="nb-card__msg">' + esc(it.what) + "</p>" +
      '<div class="nb-card__actions">' + link + "</div></div></article>";
    return { el: el.firstChild, dated: dated };
  }
  function mergeCommunity() {
    $$("[data-community]", panel).forEach(function (c) { c.parentNode.removeChild(c); });
    var dl = $('[data-vl-list="dated"]', panel), ol = $('[data-vl-list="ongoing"]', panel);
    comm.forEach(function (it) {
      var c = commCard(it);
      if (c.dated) dl.appendChild(c.el); else ol.insertBefore(c.el, ol.firstChild);
    });
  }

  /* ---------- dated list: drop past, sort soonest first ---------- */
  function sortDated() {
    var list = $('[data-vl-list="dated"]', panel), today = centralToday();
    var cards = $$(".vl-card", list);
    cards.forEach(function (c) { c._k = [(c.getAttribute("data-start") || "") > today ? c.getAttribute("data-start") : today, c.getAttribute("data-clock") || "0000", c.id]; });
    cards.sort(function (a, b) { return a._k < b._k ? -1 : (a._k > b._k ? 1 : 0); });
    cards.forEach(function (c) { list.appendChild(c); });
  }
  function dropPast() {
    var today = centralToday();
    $$('[data-vl-list="dated"] .vl-card', panel).forEach(function (c) {
      var end = c.getAttribute("data-end") || c.getAttribute("data-start") || "";
      if (end && end < today) c.parentNode.removeChild(c);
    });
    if (from && from < today) setRange(from, to, "");
  }


  /* ---------- keyword search ---------- */
  var SYN = [
    ["dog", "dogs", "animal", "animals", "pet", "pets"],
    ["kid", "kids", "child", "children", "youth", "youths"],
    ["senior", "seniors", "elderly", "elder", "elders"]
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
    var parts = [c.textContent || ""], typ = c.getAttribute("data-type") || "";
    var towns = (c.getAttribute("data-towns") || "").split(" "), i;
    if (TYPES[typ]) parts.push(TYPES[typ]);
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
    var input = $("[data-vl-search]", panel);
    if (searchTimer) { clearTimeout(searchTimer); searchTimer = null; }
    query = "";
    if (input) input.value = "";
    var clr = $("[data-vl-search-clear]", panel);
    if (clr) clr.hidden = true;
    expanded = false;
    apply();
  }
  function initSearch() {
    var form = $("[data-vl-search-form]", panel);
    var input = $("[data-vl-search]", panel);
    var clr = $("[data-vl-search-clear]", panel);
    function armClear() { if (clr) clr.hidden = !(input && input.value.replace(/^\s+|\s+$/g, "")); }
    function run(immediate) {
      query = input ? String(input.value || "").replace(/^\s+|\s+$/g, "") : "";
      armClear();
      if (searchTimer) { clearTimeout(searchTimer); searchTimer = null; }
      function go() { expanded = false; apply(); }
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
    var emptyClr = $("[data-vl-search-empty-clear]", panel);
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
    if (type !== "all" && c.getAttribute("data-type") !== type) return false;
    if (kind === "dated" && !overlaps(c)) return false;
    if (!(opts && opts.skipSearch) && !textMatches(c)) return false;
    return true;
  }
  function apply() {
    dropPast();
    setRange(from, to, matchingQuick());
    var limit = +($('[data-vl-list="dated"]', panel).getAttribute("data-vl-initial") || 8);
    var useLimit = !(expanded || dateFilterOn() || searchOn());
    var total = 0, datedMatched = 0, ongoingMatched = 0, fallback = false;
    $$(".vl-card", panel).forEach(unhighlight);
    ["dated", "ongoing"].forEach(function (k) {
      var shown = 0, matched = 0, hiddenByLimit = 0;
      $$('[data-vl-list="' + k + '"] .vl-card', panel).forEach(function (c) {
        var ok = matches(c, k);
        if (ok) matched++;
        var show = ok;
        if (ok && k === "dated" && useLimit && shown >= limit) { show = false; hiddenByLimit++; }
        if (show) shown++;
        c.hidden = !show;
        c.removeAttribute("data-vl-fallback");
      });
      total += matched;
      if (k === "dated") datedMatched = matched; else ongoingMatched = matched;
      var empty = $('[data-vl-empty="' + k + '"]', panel);
      if (empty) {
        empty.hidden = matched > 0;
        if (k === "dated") {
          empty.textContent = searchOn() && matched < 1
            ? (dateFilterOn() ? EMPTY_DATED_RANGE : "No upcoming dates match " + quoted(parseQuery(query).raw) + ". See ongoing opportunities below.")
            : (dateFilterOn() ? EMPTY_DATED_RANGE : EMPTY_DATED);
        }
      }
      var cnt = $("[data-vl-count-" + k + "]", panel);
      if (cnt) cnt.textContent = String(matched);
      if (k === "dated") {
        var more = $("[data-vl-more]", panel);
        if (more) {
          more.hidden = dateFilterOn() || searchOn() || (hiddenByLimit < 1 && !(expanded && matched > limit));
          more.textContent = expanded ? "Show Fewer Dates" : "Show More Dates (" + hiddenByLimit + " More)";
        }
      }
    });
    if (searchOn() && total === 0) {
      fallback = true;
      ongoingMatched = 0;
      $$('[data-vl-list="ongoing"] .vl-card', panel).forEach(function (c) {
        var ok = matches(c, "ongoing", { skipSearch: true });
        c.hidden = !ok;
        if (ok) { c.setAttribute("data-vl-fallback", "1"); ongoingMatched++; }
      });
      var emptyOn = $('[data-vl-empty="ongoing"]', panel);
      if (emptyOn) emptyOn.hidden = ongoingMatched > 0;
      var cntOn = $("[data-vl-count-ongoing]", panel);
      if (cntOn) cntOn.textContent = String(ongoingMatched);
      var emptyD = $('[data-vl-empty="dated"]', panel);
      if (emptyD) emptyD.hidden = true;
    }
    var olabel = $("[data-vl-ongoing-label]", panel);
    if (olabel) {
      olabel.textContent = fallback ? "Ongoing ways to help" : (dateFilterOn() ? "Ongoing, any time" : "Ongoing Opportunities");
    }
    var shownTotal = fallback ? ongoingMatched : total;
    var cnt2 = $("[data-vl-count]", panel);
    if (cnt2) cnt2.textContent = String(shownTotal);
    var banner = $("[data-vl-search-empty]", panel);
    var bannerMsg = $("[data-vl-search-empty-msg]", panel);
    if (banner) {
      banner.hidden = !fallback;
      if (fallback && bannerMsg) bannerMsg.textContent = "No matches for " + quoted(parseQuery(query).raw) + ". Here are ongoing ways to help.";
    }
    var highlightList = [];
    if (searchOn() && !fallback) {
      $$(".vl-card", panel).forEach(function (c) { if (!c.hidden) highlightList.push(c); });
      applyHighlights(highlightList);
    }
    var st = $("[data-vl-status]", panel);
    if (st) {
      var tn = town === "all" ? "all three towns" : CITIES[town];
      var ty = type === "all" ? "" : " in " + TYPES[type];
      var extra = (town === "all" && type === "all") ? "" : " for " + tn + ty;
      if (fallback) {
        st.textContent = "";
      } else if (searchOn()) {
        st.textContent = total + (total === 1 ? " opportunity matches " : " opportunities match ") +
          quoted(parseQuery(query).raw) +
          (dateFilterOn() ? " on " + shortRange(rangeFromTo().from, rangeFromTo().to) : "") +
          extra + ".";
      } else if (dateFilterOn()) {
        var r = rangeFromTo();
        st.textContent = "Showing " + datedMatched + (datedMatched === 1 ? " opportunity" : " opportunities") +
          " on " + shortRange(r.from, r.to) + extra +
          ", plus " + ongoingMatched + " ongoing, any time.";
      } else {
        st.textContent = "Showing " + total + (total === 1 ? " opportunity" : " opportunities") + " for " + tn + ty + ".";
      }
    }
  }
  function press(attr, val) {
    $$("[" + attr + "]", panel).forEach(function (b) { b.setAttribute("aria-pressed", b.getAttribute(attr) === val ? "true" : "false"); });
  }
  function readDateFields() {
    var fi = $("[data-vl-from]", panel), ti = $("[data-vl-to]", panel);
    var a = clampDay(fi && fi.value), b = clampDay(ti && ti.value);
    if (a && !b) b = a;
    if (!a && b) a = b;
    setRange(a, b, "");
    expanded = false;
    apply();
  }
  function initDates() {
    var fi = $("[data-vl-from]", panel), ti = $("[data-vl-to]", panel);
    setRange("", "", "");
    if (fi) fi.addEventListener("change", readDateFields);
    if (ti) ti.addEventListener("change", readDateFields);
    $$("[data-vl-quick]", panel).forEach(function (b) {
      b.addEventListener("click", function () {
        var today = centralToday(), kind = b.getAttribute("data-vl-quick"), r;
        if (kind === "weekend") r = weekendRange(today);
        else if (kind === "7days") r = sevenRange(today);
        else r = monthRange(today);
        setRange(r.from, r.to, kind);
        expanded = false;
        apply();
      });
    });
    var clr = $("[data-vl-date-clear]", panel);
    if (clr) clr.addEventListener("click", function () { setRange("", "", ""); expanded = false; apply(); });
  }

  /* ---------- form ---------- */
  function setError(form, msg) {
    var e = $(".nb-form__error", form);
    if (!e) return;
    e.textContent = msg || ""; e.hidden = !msg;
    if (msg && e.scrollIntoView) e.scrollIntoView({ block: "center" });
  }
  function initForm() {
    var form = $("[data-vl-form]", panel);
    if (!form) return;
    var started = $('input[name="started"]', form);
    if (started) started.value = String(Date.now());
    var kind = $("[data-vl-kind]", form), dateRow = $("[data-vl-datefields]", form), dateIn = $('input[name="event_date"]', form);
    function syncKind() {
      var on = kind.value === "date";
      dateRow.hidden = !on;
      if (dateIn) { dateIn.required = on; }
    }
    if (dateIn) {
      var t = centralToday();
      dateIn.min = t;
      dateIn.max = farMax();
    }
    if (kind) { kind.addEventListener("change", syncKind); syncKind(); }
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
          if (!d || !d.ok) { setError(form, (d && (d.message || d.error)) || "Your post could not be saved. Please try again."); return; }
          var box = $(".vl-thanks", panel);
          $("[data-vl-thanks-label]", box).textContent = d.state === "held" ? "Received" : "Thank You";
          $("[data-vl-thanks-msg]", box).textContent = d.message || "";
          form.reset(); syncKind();
          var wrap = form.parentNode; if (wrap && wrap.tagName === "DETAILS") wrap.open = false;
          box.hidden = false; if (box.focus) box.focus();
          if (started) started.value = String(Date.now());
        })
        .catch(function () { if (btn) btn.disabled = false; setError(form, "We could not reach the site. Please check your connection and try again."); });
    });
    var close = $("[data-vl-close]", panel);
    if (close) close.addEventListener("click", function () { $(".vl-thanks", panel).hidden = true; });
  }
  function openFormFromHash() {
    var h = (location.hash || "").replace(/^#/, "");
    if (h === "post-volunteer-need") {
      var d = document.getElementById(h);
      if (d && d.tagName === "DETAILS") { d.open = true; setTimeout(function () { d.scrollIntoView({ block: "start" }); }, 40); }
    }
  }

  function load() {
    if (!window.fetch) return;
    fetch("/data/volunteer-community.json?t=" + Date.now(), { cache: "no-store" })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d || !d.items) return;
        comm = d.items.filter(function (it) { return it && it.id && it.org; });
        mergeCommunity(); sortDated(); apply();
      })
      .catch(function () {});
  }

  function init() {
    panel = document.getElementById("volunteer");
    if (!panel) return;
    $$("[data-vl-town]", panel).forEach(function (b) {
      b.addEventListener("click", function () { town = b.getAttribute("data-vl-town"); press("data-vl-town", town); expanded = false; apply(); });
    });
    $$("[data-vl-type]", panel).forEach(function (b) {
      b.addEventListener("click", function () { type = b.getAttribute("data-vl-type"); press("data-vl-type", type); expanded = false; apply(); });
    });
    var more = $("[data-vl-more]", panel);
    if (more) more.addEventListener("click", function () { expanded = !expanded; apply(); });
    initDates();
    initSearch();
    initForm();
    sortDated(); apply();
    openFormFromHash();
    window.addEventListener("hashchange", openFormFromHash);
    setInterval(function () { dropPast(); apply(); }, 30000);
    load();
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
