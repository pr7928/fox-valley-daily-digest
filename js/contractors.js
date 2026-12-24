/* Fox Valley Daily Digest — Local Contractors directory, filters, and submission form.
   The form works without this file (plain POST to /api/contractors.php).
   renderItem() must stay in step with card_html() in fox-valley-digest/contractors.py. */
(function () {
  "use strict";
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var TRADES = {
    "carpentry": "Carpentry",
    "cleaning": "Cleaning",
    "concrete-masonry": "Concrete & Masonry",
    "decks-porches-pergolas": "Decks, Porches & Pergolas",
    "designers": "Designers",
    "electrical": "Electrical",
    "fencing-gates": "Fencing & Gates",
    "flooring": "Flooring",
    "foundation-waterproofing": "Foundation & Waterproofing",
    "handyman": "Handyman",
    "heating-air-conditioning": "Heating & Air Conditioning (HVAC)",
    "landscaping-snow-removal": "Landscaping & Snow Removal",
    "painting-drywall": "Painting & Drywall",
    "plumbing": "Plumbing",
    "remodeling": "Remodeling",
    "roofing-siding": "Roofing & Siding",
    "windows-doors": "Windows & Doors",
    "other": "Other"
  };
  var DESC_MAX = 500;

  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }
  function esc(s) {
    return String(s == null ? "" : s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#39;");
  }
  function hostOf(url) {
    var m = /^https:\/\/([^\/?#:]+)/i.exec(String(url || "").trim());
    return m ? m[1].toLowerCase() : "";
  }
  function isYelp(url) {
    var h = hostOf(url);
    return h === "yelp.com" || /\.yelp\.com$/.test(h);
  }
  function isGoogle(url) {
    var h = hostOf(url);
    return h === "google.com" || /\.google\.com$/.test(h) || /^maps\.google\.[a-z]{2,3}(\.[a-z]{2})?$/.test(h) || h === "g.page" || h === "maps.app.goo.gl";
  }
  function isBbb(url) {
    var h = hostOf(url);
    return h === "bbb.org" || /\.bbb\.org$/.test(h);
  }
  var BBB_RATINGS = ["A+", "A", "A-", "B+", "B", "B-", "C+", "C", "C-", "D+", "D", "D-", "F", "NR"];
  function safeWeb(url) {
    url = String(url || "").trim();
    return /^https?:\/\/[^\s"'<>]+$/i.test(url) ? url : "";
  }
  function sinceText(year) {
    year = parseInt(year, 10);
    if (!year) return "";
    var yrs = new Date().getFullYear() - year;
    var span = yrs < 1 ? "less than a year" : (yrs === 1 ? "1 year" : yrs + " years");
    return "In business since " + year + " (" + span + ")";
  }

  function renderItem(item) {
    var city = CITIES[item.city] || "";
    var trades = (item.trades || []).map(aliasTrade).filter(function (t) { return TRADES[t]; });
    var chips = "";
    if (city) chips += '<span class="cm-chip cm-chip--city">' + esc(city) + "</span> ";
    trades.forEach(function (t) { chips += '<span class="cm-chip">' + esc(TRADES[t]) + "</span> "; });
    var since = sinceText(item.year);
    var lic = '<p class="ctr-card__lic">Licensed &amp; Insured: <strong>' + (item.licensed ? "Yes" : "No") + "</strong> <span>(self-reported)</span></p>";
    var contact = [];
    var phone = String(item.phone || "").trim();
    if (/^\(\d{3}\) \d{3}-\d{4}$/.test(phone)) {
      contact.push('<a href="tel:+1' + phone.replace(/\D/g, "") + '">' + esc(phone) + "</a>");
    }
    var site = safeWeb(item.website);
    if (site) {
      contact.push('<a href="' + esc(site) + '" target="_blank" rel="noopener noreferrer nofollow ugc">Website</a>');
    }
    var yelp = isYelp(item.yelp) ? item.yelp : "";
    var google = isGoogle(item.google) ? item.google : "";
    var reviews = "";
    if (yelp) reviews += '<a class="ctr-btn ctr-btn--yelp" href="' + esc(yelp) + '" target="_blank" rel="noopener noreferrer nofollow ugc">See Reviews on Yelp</a>';
    if (google) reviews += '<a class="ctr-btn ctr-btn--google" href="' + esc(google) + '" target="_blank" rel="noopener noreferrer nofollow ugc">See Reviews on Google</a>';
    var bbb = "";
    var bbbAttr = "";
    if (item.bbb && BBB_RATINGS.indexOf(item.bbb.rating) !== -1 && item.bbb.rating !== "NR" && isBbb(item.bbb.url)) {
      bbb = '<p class="ctr-card__bbb"><a class="ctr-bbb" href="' + esc(item.bbb.url) + '" target="_blank" rel="noopener noreferrer nofollow ugc">BBB Rated ' + esc(item.bbb.rating) + "</a></p>";
      // data-bbb mirrors the rendered badge, but "NR" (not rated) counts as no rating for the BBB filter.
      if (item.bbb.rating !== "NR") bbbAttr = item.bbb.rating;
    }
    var id = esc(item.id);
    return (
      '<article class="cn-card ctr-card" data-id="' + id + '" data-city="' + esc(item.city || "") + '" data-trades="' + esc(trades.join(" ")) + '" data-bbb="' + esc(bbbAttr) + '">' +
      (chips ? '<p class="cn-card__chips">' + chips.trim() + "</p>" : "") +
      '<h3 class="cn-card__title">' + esc(item.name || "") + "</h3>" +
      (since ? '<p class="ctr-card__since">' + esc(since) + "</p>" : "") +
      lic + bbb +
      (item.description ? '<p class="cn-card__desc">' + esc(item.description) + "</p>" : "") +
      (contact.length ? '<p class="ctr-card__contact">' + contact.join(' <span aria-hidden="true">·</span> ') + "</p>" : "") +
      (reviews ? '<p class="ctr-card__reviews">' + reviews + "</p>" : '<p class="ctr-card__noreviews">No review links added yet.</p>') +
      '<div class="cn-card__actions"><form class="cn-report" method="post" action="/api/contractors.php">' +
      '<input type="hidden" name="report_id" value="' + id + '">' +
      '<button type="submit" class="cn-report__btn">Report this listing</button></form></div>' +
      '<p class="cn-report__done" hidden>Thanks. We’ll take a look.</p>' +
      "</article>"
    );
  }

  var cur = { city: "all", trade: "all", bbb: "all" };
  var BBB_FILTERS = { "all": "All ratings", "a-plus": "A+ rated only", "a-range": "A range (A+, A, A-)", "any": "Any BBB rating" };
  var BBB_RATED = ["A+", "A", "A-", "B+", "B", "B-", "C+", "C", "C-", "D+", "D", "D-", "F"];
  function validBbb(v) {
    v = String(v || "").toLowerCase();
    return Object.prototype.hasOwnProperty.call(BBB_FILTERS, v) ? v : "all";
  }
  function bbbMatches(filter, rating) {
    rating = String(rating || "");
    var rated = rating !== "" && rating !== "NR" && BBB_RATED.indexOf(rating) !== -1;
    if (filter === "a-plus") return rated && rating === "A+";
    if (filter === "a-range") return rated && (rating === "A+" || rating === "A" || rating === "A-");
    if (filter === "any") return rated;
    return true;
  }

  var TRADE_ALIASES = {"roofing":"roofing-siding","landscaping-snow":"landscaping-snow-removal","painting":"painting-drywall","hvac":"heating-air-conditioning"};
  function aliasTrade(t) {
    t = String(t || "").toLowerCase();
    return TRADE_ALIASES[t] || t;
  }
  function validCat(slug) {
    slug = aliasTrade(slug);
    return TRADES[slug] ? slug : "all";
  }
  function validCity(slug) {
    slug = String(slug || "").toLowerCase();
    return CITIES[slug] ? slug : "all";
  }
  function state() { return cur; }

  function applyFilter() {
    var s = state();
    var cards = document.querySelectorAll("#ctr-board .ctr-card");
    var shown = 0;
    var inCat = 0;
    for (var i = 0; i < cards.length; i++) {
      var okCity = s.city === "all" || cards[i].getAttribute("data-city") === s.city;
      var tr = " " + (cards[i].getAttribute("data-trades") || "") + " ";
      var okTrade = s.trade === "all" || tr.indexOf(" " + s.trade + " ") !== -1;
      var okBbb = bbbMatches(s.bbb, cards[i].getAttribute("data-bbb"));
      if (okTrade) inCat++;
      var ok = okCity && okTrade && okBbb;
      cards[i].hidden = !ok;
      if (ok) shown++;
    }
    var none = document.querySelector(".ctr-empty");
    var emptyFilter = document.querySelector(".ctr-empty-filter");
    var count = document.getElementById("ctr-count");
    var sideCount = document.getElementById("ctr-cat-count");
    var sideEmpty = document.getElementById("ctr-cat-empty");
    var active = s.city !== "all" || s.trade !== "all" || s.bbb !== "all";
    var catEmpty = s.trade !== "all" && inCat === 0;
    if (sideCount) {
      var showCount = active && !catEmpty;
      sideCount.hidden = !showCount;
      if (showCount) {
        var where = s.trade !== "all" ? TRADES[s.trade] : "";
        if (s.city !== "all") where += (where ? " in " : "") + CITIES[s.city];
        var bbbWhere = s.bbb === "a-plus" ? "BBB A+ rated" : (s.bbb === "a-range" ? "BBB A range" : (s.bbb === "any" ? "BBB rated" : ""));
        if (where) sideCount.textContent = shown + (shown === 1 ? " contractor in " : " contractors in ") + where + (bbbWhere ? " (" + bbbWhere + ")" : "");
        else sideCount.textContent = shown + (shown === 1 ? " contractor" : " contractors") + (bbbWhere ? ", " + bbbWhere : "");
      }
    }
    if (sideEmpty) sideEmpty.hidden = !catEmpty;
    if (emptyFilter) {
      emptyFilter.textContent = catEmpty
        ? "No contractors in this category yet. Add your business below!"
        : "No contractors match those filters yet. Try All Towns, All Trades, or All ratings, or add your business.";
    }
    if (none) none.hidden = cards.length > 0;
    if (emptyFilter) emptyFilter.hidden = !(cards.length && shown === 0) && !(catEmpty && cards.length);
    if (count) {
      count.hidden = !cards.length;
      count.textContent = "Showing " + shown + " of " + cards.length + (cards.length === 1 ? " contractor" : " contractors");
    }
  }

  // One filter state, two sets of controls: the main-column Town buttons and Trade dropdown, and the sidebar
  // "Filter Contractors" box. ?town=geneva&cat=plumbing&bbb=a-plus deep links; Clear Filters resets all three.
  function syncControls() {
    var s = cur, i, on;
    var towns = document.querySelectorAll(".ctr-town-btn");
    for (i = 0; i < towns.length; i++) {
      towns[i].setAttribute("aria-pressed", (towns[i].getAttribute("data-city") || "all") === s.city ? "true" : "false");
    }
    var sel = document.getElementById("ctr-trade-filter");
    if (sel) sel.value = s.trade;
    var bsel = document.getElementById("ctr-bbb-filter");
    if (bsel) bsel.value = s.bbb;
    var links = document.querySelectorAll(".ctr-town-list a, .ctr-cat-list a, .ctr-bbb-list a, a[data-bbb]");
    var seen = [];
    for (i = 0; i < links.length; i++) {
      if (seen.indexOf(links[i]) !== -1) continue;
      seen.push(links[i]);
      if (links[i].hasAttribute("data-bbb")) on = validBbb(links[i].getAttribute("data-bbb")) === s.bbb;
      else if (links[i].hasAttribute("data-town")) on = (links[i].getAttribute("data-town") || "all") === s.city;
      else on = (links[i].getAttribute("data-cat") || "all") === s.trade;
      if (on) links[i].setAttribute("aria-current", "true");
      else links[i].removeAttribute("aria-current");
    }
    var clear = document.getElementById("ctr-clear");
    if (clear) clear.hidden = s.city === "all" && s.trade === "all" && s.bbb === "all";
  }

  function writeUrl(mode) {
    try {
      var url = new URL(window.location.href);
      if (cur.city === "all") url.searchParams.delete("town");
      else url.searchParams.set("town", cur.city);
      if (cur.trade === "all") url.searchParams.delete("cat");
      else url.searchParams.set("cat", cur.trade);
      if (cur.bbb === "all") url.searchParams.delete("bbb");
      else url.searchParams.set("bbb", cur.bbb);
      var next = url.pathname + (url.search || "") + url.hash;
      if (mode === "push") history.pushState({ town: cur.city, cat: cur.trade, bbb: cur.bbb }, "", next);
      else history.replaceState({ town: cur.city, cat: cur.trade, bbb: cur.bbb }, "", next);
    } catch (e) {}
  }

  function setFilters(city, trade, mode, bbb) {
    cur.city = validCity(city);
    cur.trade = validCat(trade);
    cur.bbb = validBbb(bbb === undefined ? cur.bbb : bbb);
    syncControls();
    if (mode) writeUrl(mode);
    applyFilter();
  }

  function readUrl() {
    var t = /[?&]town=([a-z-]+)/.exec(window.location.search);
    var c = /[?&]cat=([a-z-]+)/.exec(window.location.search);
    var b = /[?&]bbb=([^&#]*)/.exec(window.location.search);
    var bv = "all";
    try { bv = b ? decodeURIComponent(b[1]) : "all"; } catch (e) { bv = "all"; }
    setFilters(t ? t[1] : "all", c ? c[1] : "all", "", bv);
  }

  function renderBoard(items) {
    var list = document.querySelector("#ctr-board .ctr-list");
    if (!list) return;
    list.innerHTML = (items || []).map(renderItem).join("");
    applyFilter();
    bindReports(document.getElementById("ctr-board"));
  }

  function bindReports(root) {
    var forms = (root || document).querySelectorAll(".cn-report");
    for (var i = 0; i < forms.length; i++) {
      if (forms[i].getAttribute("data-bound")) continue;
      forms[i].setAttribute("data-bound", "1");
      forms[i].addEventListener("submit", function (event) {
        event.preventDefault();
        var form = event.currentTarget;
        if (!window.confirm("Report this listing for review? It will come down until we can take a look.")) return;
        var btn = form.querySelector("[type='submit']");
        if (btn) btn.disabled = true;
        fetch(form.getAttribute("action") || "/api/contractors.php", {
          method: "POST",
          body: new FormData(form),
          credentials: "same-origin",
          headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
        })
          .then(function (res) { return res.json().then(function (data) { return { ok: res.ok && data && data.ok, data: data || {} }; }); })
          .then(function (r) {
            var card = form.closest(".ctr-card");
            if (r.ok && card) {
              var done = card.querySelector(".cn-report__done");
              form.hidden = true;
              if (done) done.hidden = false;
              window.setTimeout(function () { card.remove(); applyFilter(); }, 1200);
            } else if (btn) {
              btn.disabled = false;
            }
          })
          .catch(function () { form.submit(); });
      });
    }
  }

  function loadBoard() {
    fetch("/data/contractors.json", { credentials: "same-origin", cache: "no-store" })
      .then(function (res) { return res.ok ? res.json() : null; })
      .then(function (data) {
        if (!data || !Array.isArray(data.items)) { applyFilter(); return; }
        renderBoard(data.items);
      })
      .catch(function () { applyFilter(); });
  }

  ready(function () {
    bindReports(document.getElementById("ctr-board"));
    var towns = document.querySelectorAll(".ctr-town-btn");
    for (var f = 0; f < towns.length; f++) {
      towns[f].addEventListener("click", function () {
        setFilters(this.getAttribute("data-city") || "all", cur.trade, "push", cur.bbb);
      });
    }
    var sel = document.getElementById("ctr-trade-filter");
    if (sel) sel.addEventListener("change", function () { setFilters(cur.city, sel.value, "replace", cur.bbb); });
    var bsel = document.getElementById("ctr-bbb-filter");
    if (bsel) bsel.addEventListener("change", function () { setFilters(cur.city, cur.trade, "replace", bsel.value); });
    var sideLinks = document.querySelectorAll(".ctr-town-list a, .ctr-cat-list a, .ctr-bbb-list a, a[data-bbb]");
    var bound = [];
    for (var cl = 0; cl < sideLinks.length; cl++) {
      if (bound.indexOf(sideLinks[cl]) !== -1) continue;
      bound.push(sideLinks[cl]);
      sideLinks[cl].addEventListener("click", function (event) {
        event.preventDefault();
        if (this.hasAttribute("data-bbb")) setFilters(cur.city, cur.trade, "push", this.getAttribute("data-bbb") || "all");
        else if (this.hasAttribute("data-town")) setFilters(this.getAttribute("data-town") || "all", cur.trade, "push", cur.bbb);
        else setFilters(cur.city, this.getAttribute("data-cat") || "all", "push", cur.bbb);
      });
    }
    var clear = document.getElementById("ctr-clear");
    if (clear) clear.addEventListener("click", function () { setFilters("all", "all", "push", "all"); });
    window.addEventListener("popstate", readUrl);
    readUrl();
    applyFilter();
    loadBoard();

    var form = document.getElementById("contractors-form");
    if (!form) return;
    var thanks = document.querySelector(".submit-thanks");
    var err = form.querySelector(".submit-error");
    var desc = form.querySelector("[name='description']");
    var count = form.querySelector("[data-desc-count]");
    if (desc && count) {
      var upd = function () { count.textContent = String((desc.value || "").length); };
      desc.addEventListener("input", upd);
      upd();
    }
    var trades = form.querySelectorAll("[name='trades[]']");
    function checkedTrades() {
      var n = 0;
      for (var i = 0; i < trades.length; i++) if (trades[i].checked) n++;
      return n;
    }

    function showError(msg, field) {
      err.hidden = false;
      err.textContent = msg;
      if (field && field.focus) field.focus();
      else err.scrollIntoView({ block: "center" });
    }

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      err.hidden = true;
      var agree = form.querySelector(".legal-agree__input[name='legal_agree']");
      if (agree && !agree.checked) {
        showError("Please confirm you have read and agree to the Legal Statements.", agree);
        return;
      }
      if (!checkedTrades()) {
        showError("Please choose at least one trade.", trades[0]);
        return;
      }
      if (checkedTrades() > 4) {
        showError("Please choose no more than 4 trades.", trades[0]);
        return;
      }
      var year = form.querySelector("[name='year_established']");
      var y = parseInt(year.value, 10);
      if (!/^\d{4}$/.test(year.value.trim()) || y < 1900 || y > new Date().getFullYear()) {
        showError("Please enter the year your business started, as four digits (for example 2008).", year);
        return;
      }
      var email = form.querySelector("[name='email']");
      if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
        showError("Please enter a valid email address. It stays private and is never shown.", email);
        return;
      }
      var yelp = form.querySelector("[name='yelp_url']");
      if (yelp && yelp.value.trim() && !isYelp(/^https?:\/\//i.test(yelp.value.trim()) ? yelp.value.trim().replace(/^http:/i, "https:") : "https://" + yelp.value.trim())) {
        showError("The Yelp link must be a web address on yelp.com.", yelp);
        return;
      }
      var google = form.querySelector("[name='google_url']");
      if (google && google.value.trim() && !isGoogle(/^https?:\/\//i.test(google.value.trim()) ? google.value.trim().replace(/^http:/i, "https:") : "https://" + google.value.trim())) {
        showError("The Google link must be a Google Maps or Google reviews address (google.com, maps.google, g.page or maps.app.goo.gl).", google);
        return;
      }
      var bbbIn = form.querySelector("[name='bbb_profile_url']");
      if (bbbIn && bbbIn.value.trim() && !isBbb(/^https?:\/\//i.test(bbbIn.value.trim()) ? bbbIn.value.trim().replace(/^http:/i, "https:") : "https://" + bbbIn.value.trim())) {
        showError("The BBB link must be a web address on bbb.org.", bbbIn);
        return;
      }
      if (!form.checkValidity()) {
        form.reportValidity();
        return;
      }
      var btn = form.querySelector("[type='submit']");
      var prev = btn.textContent;
      btn.disabled = true;
      btn.textContent = "Sending…";
      fetch(form.getAttribute("action") || "/api/contractors.php", {
        method: "POST",
        body: new FormData(form),
        credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
      })
        .then(function (res) {
          return res.json().then(function (data) { return { ok: res.ok && data && data.ok, data: data || {} }; });
        })
        .then(function (r) {
          if (!r.ok) {
            btn.disabled = false;
            btn.textContent = prev;
            showError(r.data.message || "Something went wrong. Please try again.");
            return;
          }
          form.hidden = true;
          thanks.hidden = false;
          var msg = thanks.querySelector("[data-thanks-message]");
          if (msg) msg.textContent = r.data.message || "";
          thanks.focus();
          thanks.scrollIntoView({ block: "start" });
        })
        .catch(function () {
          btn.disabled = false;
          btn.textContent = prev;
          form.submit();
        });
    });
  });
})();
