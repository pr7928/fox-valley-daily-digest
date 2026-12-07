/* Higher or Lower: Home Edition. Reads /data/property-sales.json (weekly MyDec build).
   Eligible: single-family or condo/townhome; no REO/short/auction/court/foreclosure tags;
   not a quit-claim, sheriff's, or judge's deed; prices $100,000–$2,000,000.
   Pairs must differ by more than 3% of the lower price. */
(function () {
  "use strict";

  var JSON_URL = "../../data/property-sales.json";
  var SALES_URL = "/real-estate/sales/";
  var SHARE_URL = "https://foxvalleydailydigest.com/games/higher-lower/";
  var BEST_KEY = "fvdd-hl-home-best";
  var MIN_PRICE = 100000;
  var MAX_PRICE = 2000000;
  var MIN_DIFF = 0.03;
  var HOME_TYPES = { "single-family": 1, "condo-townhome": 1 };
  var SKIP_TAGS = { reo: 1, short: 1, auction: 1, court: 1, foreclosure: 1 };
  var SKIP_DEEDS = { "Quit Claim Deed": 1, "Sheriff's Deed": 1, "Judge's Deed": 1 };
  var TOWNS = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var TYPES = { "single-family": "Single-family", "condo-townhome": "Condo / townhome" };
  var MONTHS = ["January", "February", "March", "April", "May", "June",
    "July", "August", "September", "October", "November", "December"];
  var OSM_ATTR = '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a>';

  var DATA = null;
  var pool = [];
  var townFilter = "";
  var streak = 0;
  var best = 0;
  var used = Object.create(null);
  var usedCount = 0;
  var current = null;
  var locked = false;
  var maps = [];
  var reduceMotion = false;
  var celeTimer = null;
  var CHEERS = ["Nice!", "You got it!", "That's right!", "Well done!", "Yes!"];
  var CONFETTI_COLORS = ["#0B3D5C", "#E87722", "#C9A227"];

  function $(id) { return document.getElementById(id); }
  function esc(s) {
    return String(s == null ? "" : s)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function money(n) {
    return "$" + Math.round(n).toLocaleString("en-US");
  }
  function relDiff(a, b) {
    var lo = Math.min(a, b);
    return lo > 0 ? (Math.max(a, b) - lo) / lo : 1;
  }
  function loadBest() {
    try {
      var n = parseInt(localStorage.getItem(BEST_KEY) || "0", 10);
      return isFinite(n) && n > 0 ? n : 0;
    } catch (e) { return 0; }
  }
  function saveBest(n) {
    try { localStorage.setItem(BEST_KEY, String(n)); } catch (e) { /* private mode */ }
  }
  function setStatus(msg, kind) {
    var el = $("hl-status");
    el.textContent = msg || "";
    el.className = "hl-status" + (kind ? " is-" + kind : "");
  }
  function updateStats() {
    $("hl-streak").textContent = String(streak);
    $("hl-best").textContent = String(best);
  }

  function eligible(s) {
    if (!s || !s.id || !s.a || !s.p) return false;
    if (!HOME_TYPES[s.ty]) return false;
    if (s.p < MIN_PRICE || s.p > MAX_PRICE) return false;
    if (SKIP_DEEDS[s.deed]) return false;
    var tags = s.tags || [];
    for (var i = 0; i < tags.length; i++) if (SKIP_TAGS[tags[i]]) return false;
    return true;
  }

  function townLabel(s) {
    var name = TOWNS[s.t] || s.t;
    if (s.lim === "out") {
      if (s.m) return s.m + " · " + name + " area";
      return name + " area";
    }
    return name;
  }

  function monthLabel(iso) {
    if (!iso || iso.length < 7) return "";
    var y = iso.slice(0, 4);
    var m = parseInt(iso.slice(5, 7), 10);
    if (!m || m < 1 || m > 12) return "";
    return "Sold " + MONTHS[m - 1] + " " + y;
  }

  function recencyWeight(s) {
    var t = Date.parse((s.d || "") + "T12:00:00");
    if (!isFinite(t)) return 1;
    var days = (Date.now() - t) / 86400000;
    if (days < 60) return 4;
    if (days < 180) return 2;
    return 1;
  }

  function rebuildPool() {
    var all = (DATA && DATA.sales) || [];
    pool = [];
    for (var i = 0; i < all.length; i++) {
      var s = all[i];
      if (!eligible(s)) continue;
      if (townFilter && s.t !== townFilter) continue;
      pool.push(s);
    }
  }

  function weightedPick(list, rand) {
    var total = 0, i, r, w;
    var weights = [];
    for (i = 0; i < list.length; i++) {
      w = recencyWeight(list[i]);
      weights.push(w);
      total += w;
    }
    r = rand() * total;
    for (i = 0; i < list.length; i++) {
      r -= weights[i];
      if (r <= 0) return list[i];
    }
    return list[list.length - 1];
  }

  function pickPair(rand) {
    if (pool.length < 2) return null;
    var fresh = [];
    var recycle = [];
    var i, a, b, d, band, cands, prefer;
    for (i = 0; i < pool.length; i++) {
      if (used[pool[i].id]) recycle.push(pool[i]);
      else fresh.push(pool[i]);
    }
    var primary = fresh.length ? fresh : pool;
    var tries = Math.min(12, primary.length);
    for (var t = 0; t < tries; t++) {
      a = weightedPick(primary, rand);
      var roll = rand();
      if (roll < 0.4) { band = [MIN_DIFF, 0.12]; }
      else if (roll < 0.75) { band = [0.12, 0.35]; }
      else { band = [0.35, 20]; }
      cands = [];
      prefer = [];
      var source = fresh.length > 1 ? fresh : pool;
      for (i = 0; i < source.length; i++) {
        b = source[i];
        if (b.id === a.id) continue;
        if ((b.a || "") === (a.a || "") && b.t === a.t) continue;
        d = relDiff(a.p, b.p);
        if (d <= MIN_DIFF) continue;
        cands.push(b);
        if (d >= band[0] && d < band[1]) prefer.push(b);
      }
      if (!cands.length) continue;
      b = (prefer.length ? prefer : cands)[Math.floor(rand() * (prefer.length ? prefer.length : cands.length))];
      if (rand() < 0.5) return [a, b];
      return [b, a];
    }
    // Last resort: any two eligible with enough spread
    for (i = 0; i < pool.length; i++) {
      for (var j = i + 1; j < pool.length; j++) {
        if (relDiff(pool[i].p, pool[j].p) > MIN_DIFF) {
          return rand() < 0.5 ? [pool[i], pool[j]] : [pool[j], pool[i]];
        }
      }
    }
    return null;
  }

  function destroyMaps() {
    for (var i = 0; i < maps.length; i++) {
      try { maps[i].remove(); } catch (e) { /* already gone */ }
    }
    maps = [];
  }

  function bindMap(el, s) {
    if (!el || s.lat == null || s.lon == null || !window.L) {
      if (el) {
        el.innerHTML = '<div class="hl-map-fallback">' + esc(townLabel(s)) + "</div>";
      }
      return;
    }
    var map = L.map(el, {
      scrollWheelZoom: false, zoomControl: false, attributionControl: false,
      dragging: true, tap: false, keyboard: false, zoomSnap: 0.5
    });
    L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
      maxZoom: 19, attribution: OSM_ATTR
    }).addTo(map);
    L.marker([s.lat, s.lon]).addTo(map);
    map.setView([s.lat, s.lon], 16);
    if (typeof window.FVDDMapCtrlZoom === "function") {
      window.FVDDMapCtrlZoom(map, map.getContainer());
    }
    map.whenReady(function () { map.invalidateSize(); });
    setTimeout(function () { try { map.invalidateSize(); } catch (e) {} }, 80);
    maps.push(map);
  }

  function cardHtml(s, slot) {
    var bits = [esc(townLabel(s)), esc(TYPES[s.ty] || s.ty)];
    var sub = [];
    if (s.sub) sub.push(esc(s.sub));
    var sold = monthLabel(s.d);
    if (sold) sub.push(esc(sold));
    return (
      '<article class="hl-card" data-slot="' + slot + '" id="hl-card-' + slot + '">' +
        '<div class="hl-map" id="hl-map-' + slot + '" role="img" aria-label="Map of ' + esc(s.a) + '"></div>' +
        '<div class="hl-card__body">' +
          '<h2 class="hl-addr">' + esc(s.a) + "</h2>" +
          '<p class="hl-meta">' + bits.join(" · ") + "</p>" +
          (sub.length ? '<p class="hl-sub">' + sub.join(" · ") + "</p>" : "") +
          '<p class="hl-price is-hidden" id="hl-price-' + slot + '" aria-hidden="true">?</p>' +
          '<button type="button" class="btn btn--gold hl-pick" data-pick="' + slot + '">This one sold for more</button>' +
          '<a class="hl-sale-link" id="hl-link-' + slot + '" href="' + SALES_URL + "#sale-" + encodeURIComponent(s.id) + '" hidden>See this sale</a>' +
        "</div>" +
      "</article>"
    );
  }

  function renderPair(pair) {
    destroyMaps();
    var board = $("hl-board");
    board.innerHTML =
      '<div class="hl-pair">' +
        cardHtml(pair[0], 0) +
        '<p class="hl-vs" aria-hidden="true">or</p>' +
        cardHtml(pair[1], 1) +
      "</div>";
    bindMap($("hl-map-0"), pair[0]);
    bindMap($("hl-map-1"), pair[1]);
    board.querySelectorAll("[data-pick]").forEach(function (btn) {
      btn.addEventListener("click", function () { onPick(parseInt(btn.getAttribute("data-pick"), 10)); });
    });
    var first = board.querySelector("[data-pick]");
    if (first) first.focus();
  }

  function animatePrice(el, value) {
    el.classList.remove("is-hidden");
    el.removeAttribute("aria-hidden");
    if (reduceMotion) {
      el.textContent = money(value);
      el.classList.add("is-pop");
      return;
    }
    var start = performance.now();
    var ms = 700;
    function frame(t) {
      var p = Math.min(1, (t - start) / ms);
      var eased = 1 - Math.pow(1 - p, 3);
      el.textContent = money(Math.round(value * eased));
      if (p < 1) requestAnimationFrame(frame);
      else el.classList.add("is-pop");
    }
    requestAnimationFrame(frame);
  }

  function reveal(pair, picked, correct) {
    for (var i = 0; i < 2; i++) {
      var card = $("hl-card-" + i);
      var price = $("hl-price-" + i);
      var link = $("hl-link-" + i);
      animatePrice(price, pair[i].p);
      if (link) link.hidden = false;
      if (pair[i].p === Math.max(pair[0].p, pair[1].p)) card.classList.add("is-winner");
      else card.classList.add("is-miss");
      if (!correct && i === picked) card.classList.add("is-shake");
    }
    $("hl-board").querySelectorAll("[data-pick]").forEach(function (btn) { btn.disabled = true; });
  }

  function shareText() {
    var line = streak === 1
      ? "I scored 1 in a row on Higher or Lower: Home Edition from the Fox Valley Daily Digest."
      : "I scored " + streak + " in a row on Higher or Lower: Home Edition from the Fox Valley Daily Digest.";
    if (best > streak) line += " My best is " + best + ".";
    return line + "\nBeat my streak: " + SHARE_URL;
  }

  function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
    return Promise.reject();
  }

  function showResult(correct, pair, picked) {
    var box = $("hl-result");
    var higher = pair[0].p >= pair[1].p ? pair[0] : pair[1];
    var title, body, actions;
    if (correct) {
      title = streak === 1 ? "Nice one!" : "That's " + streak + " in a row!";
      body = esc(higher.a) + " sold for " + money(higher.p) + ". Keep going?";
      actions = '<button type="button" class="btn btn--gold" id="hl-next">Next pair</button>';
      setStatus("Correct — " + money(pair[picked].p) + " was the higher sale.", "ok");
    } else {
      title = "Game over";
      var run = streak === 0 ? "You didn't get any this time."
        : (streak === 1 ? "You got 1 in a row." : "You got " + streak + " in a row.");
      body = "The other home sold for more. " + run +
        (best ? " Best so far: " + best + "." : "");
      actions =
        '<button type="button" class="btn btn--gold" id="hl-again">Play again</button>' +
        '<button type="button" class="btn" id="hl-share">Share my streak</button>';
      setStatus("The other home sold for more.", "error");
    }
    box.hidden = false;
    box.innerHTML =
      '<p class="hl-result__title">' + title + "</p>" +
      '<p class="hl-result__body">' + body + "</p>" +
      '<div class="hl-result__actions">' + actions + "</div>" +
      '<p class="hl-share-note" id="hl-share-note"></p>' +
      '<textarea class="hl-share-text" id="hl-share-text" hidden readonly></textarea>';
    var next = $("hl-next");
    var again = $("hl-again");
    var share = $("hl-share");
    if (next) { next.addEventListener("click", nextRound); next.focus(); }
    if (again) { again.addEventListener("click", restart); again.focus(); }
    if (share) share.addEventListener("click", onShare);
  }

  function onShare() {
    var text = shareText();
    var note = $("hl-share-note");
    var ta = $("hl-share-text");
    var btn = $("hl-share");
    function fallback() {
      ta.hidden = false;
      ta.value = text;
      ta.focus();
      ta.select();
      note.textContent = "Copy this text to share your streak.";
    }
    if (navigator.share) {
      navigator.share({ text: text, url: SHARE_URL }).then(function () {
        note.textContent = "Thanks for sharing!";
      }, function (e) {
        if (e && e.name === "AbortError") return;
        copyText(text).then(function () {
          note.textContent = "Copied!";
          if (btn) btn.textContent = "Copied!";
        }, fallback);
      });
      return;
    }
    copyText(text).then(function () {
      note.textContent = "Copied!";
      if (btn) {
        btn.textContent = "Copied!";
        setTimeout(function () { btn.textContent = "Share my streak"; }, 2500);
      }
    }, fallback);
  }


  function clearCelebrate() {
    if (celeTimer) { clearTimeout(celeTimer); celeTimer = null; }
    var root = $("hl-celebrate");
    if (!root) return;
    root.hidden = true;
    root.innerHTML = "";
    var wrap = document.querySelector(".hl-wrap");
    if (wrap) wrap.classList.remove("is-flash");
  }

  function celebrate() {
    var root = $("hl-celebrate");
    if (!root) return;
    clearCelebrate();
    var msg = CHEERS[Math.floor(Math.random() * CHEERS.length)];
    var html = '<p class="hl-celebrate__msg">' + esc(msg) + "</p>";
    if (!reduceMotion) {
      var bits = [];
      var n = 42;
      for (var i = 0; i < n; i++) {
        var left = (Math.random() * 100).toFixed(2);
        var dx = (Math.random() * 140 - 70).toFixed(1);
        var delay = (Math.random() * 0.22).toFixed(2);
        var dur = (1.55 + Math.random() * 0.45).toFixed(2);
        var w = (6 + Math.random() * 7).toFixed(1);
        var h = (w * (1.15 + Math.random() * 0.5)).toFixed(1);
        var color = CONFETTI_COLORS[i % CONFETTI_COLORS.length];
        var r0 = (Math.random() * 360).toFixed(0);
        var r1 = (360 + Math.random() * 480).toFixed(0);
        bits.push(
          '<span class="hl-confetti" style="left:' + left + "%;width:" + w + "px;height:" + h +
          "px;background:" + color + ";animation-delay:" + delay + "s;animation-duration:" + dur +
          "s;--hl-dx:" + dx + "px;--hl-r0:" + r0 + "deg;--hl-r1:" + r1 + 'deg"></span>'
        );
      }
      html += bits.join("");
    } else {
      var wrap = document.querySelector(".hl-wrap");
      if (wrap) wrap.classList.add("is-flash");
    }
    root.innerHTML = html;
    root.hidden = false;
    celeTimer = setTimeout(clearCelebrate, 2000);
  }

  function markUsed(pair) {
    for (var i = 0; i < pair.length; i++) {
      if (!used[pair[i].id]) { used[pair[i].id] = 1; usedCount += 1; }
    }
    if (usedCount > 80) {
      used = Object.create(null);
      usedCount = 0;
    }
  }

  function nextRound() {
    clearCelebrate();
    locked = false;
    $("hl-result").hidden = true;
    $("hl-result").innerHTML = "";
    setStatus("");
    var pair = pickPair(Math.random);
    if (!pair) {
      $("hl-board").innerHTML = "";
      destroyMaps();
      setStatus("Not enough recent sales to make a new pair. Try another town, or check back after the weekly update.", "error");
      current = null;
      return;
    }
    current = pair;
    markUsed(pair);
    renderPair(pair);
  }

  function restart() {
    streak = 0;
    updateStats();
    nextRound();
  }

  function onPick(slot) {
    if (locked || !current) return;
    locked = true;
    var pair = current;
    var picked = pair[slot];
    var other = pair[slot === 0 ? 1 : 0];
    var correct = picked.p >= other.p;
    if (correct) {
      streak += 1;
      if (streak > best) { best = streak; saveBest(best); }
    }
    updateStats();
    reveal(pair, slot, correct);
    showResult(correct, pair, slot);
    if (correct) celebrate();
  }

  function onTown(next) {
    if (next === townFilter) return;
    townFilter = next;
    document.querySelectorAll(".hl-chip").forEach(function (btn) {
      btn.setAttribute("aria-pressed", btn.getAttribute("data-town") === townFilter ? "true" : "false");
    });
    rebuildPool();
    streak = 0;
    updateStats();
    clearCelebrate();
    if (pool.length < 2) {
      destroyMaps();
      $("hl-board").innerHTML = "";
      $("hl-result").hidden = true;
      setStatus("Not enough recent sales in that town to play. Try All towns.", "error");
      current = null;
      locked = false;
      return;
    }
    nextRound();
    setStatus("Town changed — starting a new run.");
  }

  function bindTowns() {
    document.querySelectorAll(".hl-chip").forEach(function (btn) {
      btn.addEventListener("click", function () { onTown(btn.getAttribute("data-town") || ""); });
    });
  }

  function start(data) {
    DATA = data;
    rebuildPool();
    if (pool.length < 2) {
      setStatus("Home sales could not be loaded for the game. Please try again in a little while.", "error");
      return;
    }
    nextRound();
  }

  function init() {
    reduceMotion = !!(window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches);
    best = loadBest();
    updateStats();
    bindTowns();
    setStatus("Loading recent home sales…");
    fetch(JSON_URL, { credentials: "same-origin" }).then(function (r) {
      if (!r.ok) throw new Error("sales " + r.status);
      return r.json();
    }).then(start).catch(function () {
      setStatus("The sales list could not be loaded. Please refresh the page.", "error");
    });
  }

  // Exported only for tests
  window.FVDDHigherLower = { eligible: eligible, relDiff: relDiff, pickPair: pickPair, rebuildPool: function (data, town) {
    DATA = data; townFilter = town || ""; rebuildPool(); return pool;
  }, MIN_DIFF: MIN_DIFF };

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
