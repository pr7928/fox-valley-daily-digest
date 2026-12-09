/* Fox Valley Scratch & Explore: scratch cards, daily limit, My Adventures tracker, badges, share.
   Everything lives in this browser (localStorage). No accounts, no tracking, no personal data. */
(function () {
  "use strict";
  var F = window.FVSE;
  if (!F) return;
  var KEY = "fvse:v1";
  var TOTAL = F.adv.length;
  var BY_ID = {};
  F.adv.forEach(function (a) { BY_ID[a.id] = a; });
  var TOWN = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles", all: "All three towns" };
  var reduceMotion = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; }); }

  /* ---------- storage ---------- */
  function load() {
    try {
      var s = JSON.parse(localStorage.getItem(KEY) || "null");
      if (s && s.v === 1) return s;
    } catch (e) {}
    return { v: 1, cards: {}, done: {}, last: null };
  }
  var mem = null;
  function state() { return mem || (mem = load()); }
  function save() { try { localStorage.setItem(KEY, JSON.stringify(state())); } catch (e) {} }

  /* ---------- Central-time day (the site runs on America/Chicago) ---------- */
  function central() {
    var p = {};
    new Intl.DateTimeFormat("en-US", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit", second: "2-digit", hourCycle: "h23" })
      .formatToParts(new Date()).forEach(function (x) { p[x.type] = x.value; });
    return { date: p.year + "-" + p.month + "-" + p.day, secs: (+p.hour) * 3600 + (+p.minute) * 60 + (+p.second) };
  }
  function today() { return central().date; }
  function secsToNext() { return 86400 - central().secs; }
  function canDraw() { var l = state().last; return !l || l.date !== today(); }
  function drawnIds() { return Object.keys(state().cards).map(Number); }
  function todaysCard() { var l = state().last; return l && l.date === today() ? l.id : null; }
  function draw(id) {
    var st = state();
    if (!canDraw() || !BY_ID[id] || st.cards[id]) return false;
    st.cards[id] = { drawn: today(), revealed: false };
    st.last = { date: today(), id: id };
    save();
    return true;
  }
  function randomUndrawn() {
    var left = F.adv.filter(function (a) { return !state().cards[a.id]; });
    if (!left.length) return null;
    return left[Math.floor(Math.random() * left.length)].id;
  }
  function markRevealed(id) { var c = state().cards[id]; if (c) { c.revealed = true; save(); } }
  function isDone(id) { return !!state().done[id]; }
  function setDone(id, v) { var st = state(); if (v) st.done[id] = today(); else delete st.done[id]; save(); }
  function fmtCountdown(s) {
    var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), x = s % 60;
    return (h < 10 ? "0" : "") + h + ":" + (m < 10 ? "0" : "") + m + ":" + (x < 10 ? "0" : "") + x;
  }

  /* ---------- badges ---------- */
  var WATER = { river: 1, paddle: 1, boat: 1, bridge: 1, island: 1 };
  var CULTURE = { museum: 1, library: 1, history: 1, art: 1, theater: 1 };
  var OUTDOOR = { nature: 1, trail: 1, park: 1, farm: 1, garden: 1, dog: 1, sled: 1, skate: 1, windmill: 1 };
  function doneList() { return Object.keys(state().done).map(function (k) { return BY_ID[+k]; }).filter(Boolean); }
  function countBy(fn) { return doneList().filter(fn).length; }
  var BADGES = [
    { id: "first", name: "First Steps", need: "Complete 1 adventure", test: function () { return doneList().length >= 1; } },
    { id: "five", name: "Explorer", need: "Complete 5 adventures", test: function () { return doneList().length >= 5; } },
    { id: "ten", name: "10 Adventures", need: "Complete 10 adventures", test: function () { return doneList().length >= 10; } },
    { id: "twentyfive", name: "Halfway There", need: "Complete 25 adventures", test: function () { return doneList().length >= 25; } },
    { id: "fifty", name: "Valley Legend", need: "Complete all 50 adventures", test: function () { return doneList().length >= TOTAL; } },
    { id: "three", name: "All Three Towns", need: "Complete at least one adventure in Batavia, Geneva and St. Charles", test: function () { return countBy(function (a) { return a.town === "batavia"; }) > 0 && countBy(function (a) { return a.town === "geneva"; }) > 0 && countBy(function (a) { return a.town === "st-charles"; }) > 0; } },
    { id: "batavia", name: "Batavia Booster", need: "Complete 5 Batavia adventures", test: function () { return countBy(function (a) { return a.town === "batavia"; }) >= 5; } },
    { id: "geneva", name: "Geneva Guide", need: "Complete 5 Geneva adventures", test: function () { return countBy(function (a) { return a.town === "geneva"; }) >= 5; } },
    { id: "stc", name: "St. Charles Scout", need: "Complete 5 St. Charles adventures", test: function () { return countBy(function (a) { return a.town === "st-charles"; }) >= 5; } },
    { id: "water", name: "River Rambler", need: "Complete 3 river, bridge or paddling adventures", test: function () { return countBy(function (a) { return WATER[a.cat]; }) >= 3; } },
    { id: "culture", name: "History Buff", need: "Complete 3 museum, library, history or arts adventures", test: function () { return countBy(function (a) { return CULTURE[a.cat]; }) >= 3; } },
    { id: "outdoor", name: "Trail Blazer", need: "Complete 3 nature, trail, park or farm adventures", test: function () { return countBy(function (a) { return OUTDOOR[a.cat]; }) >= 3; } },
    { id: "libs", name: "Library Hat Trick", need: "Complete the Batavia, Geneva and St. Charles library quests", test: function () { return ["batavia-library-quest", "geneva-library-quest", "st-charles-library-quest"].every(function (s) { return doneList().some(function (a) { return a.slug === s; }); }); } }
  ];
  function medal(b, on) {
    return '<svg viewBox="0 0 64 64" width="64" height="64" aria-hidden="true"><defs><linearGradient id="g-' + b.id + '" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="' + (on ? "#F1D77A" : "#d8d8d8") + '"/><stop offset="1" stop-color="' + (on ? "#B8901C" : "#9a9a9a") + '"/></linearGradient></defs><path d="M20 4h10l4 14-9 2zM44 4H34l-4 14 9 2z" fill="' + (on ? "#D9692B" : "#b5b5b5") + '"/><circle cx="32" cy="38" r="20" fill="url(#g-' + b.id + ')" stroke="' + (on ? "#0B3D5C" : "#8a8a8a") + '" stroke-width="2.5"/><circle cx="32" cy="38" r="14" fill="none" stroke="' + (on ? "#0B3D5C" : "#8a8a8a") + '" stroke-width="1.5" stroke-dasharray="2 3"/><text x="32" y="44" text-anchor="middle" font-family="Outfit,Arial,sans-serif" font-weight="700" font-size="18" fill="' + (on ? "#0B3D5C" : "#6f6f6f") + '">' + (on ? "★" : "?") + "</text></svg>";
  }
  function earned() { return BADGES.filter(function (b) { return b.test(); }); }

  /* ---------- share (no personal data) ---------- */
  function gameUrl() { return location.origin + F.base; }
  function shareText(kind, a) {
    if (kind === "adv" && a) return "I just found a Fox Valley adventure: " + a.title + " in " + (TOWN[a.town]) + "! Try Fox Valley Scratch & Explore, 50 free local adventures in Batavia, Geneva and St. Charles.";
    var n = doneList().length;
    return "I've completed " + n + " of " + TOTAL + " adventures in Fox Valley Scratch & Explore, with free things to do in Batavia, Geneva and St. Charles. Can you find them all?";
  }
  function share(kind, a, statusEl) {
    var text = shareText(kind, a), url = gameUrl();
    function say(m) { if (statusEl) { statusEl.textContent = m; } }
    if (navigator.share) {
      navigator.share({ title: F.name, text: text, url: url }).catch(function () {});
      return;
    }
    var full = text + " " + url;
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(full).then(function () { say("Copied! Paste it anywhere to share."); }, function () { say(full); });
    } else { say(full); }
  }

  /* ---------- art ---------- */
  function artHtml(a) { return F.art[a.cat] ? '<svg class="fvse-art-svg" viewBox="0 0 64 64" aria-hidden="true" focusable="false">' + F.art[a.cat] + "</svg>" : ""; }

  /* ---------- scratch card ---------- */
  function ScratchCard(host, a, opts) {
    opts = opts || {};
    var revealedAlready = !!(state().cards[a.id] && state().cards[a.id].revealed);
    host.innerHTML =
      '<div class="sc town-' + a.town + '" data-state="' + (revealedAlready ? "revealed" : "coated") + '">' +
      '<div class="sc-under"' + (revealedAlready ? "" : ' aria-hidden="true" inert') + ">" +
      '<p class="sc-num">Adventure card ' + a.id + " of " + TOTAL + '</p>' +
      '<div class="sc-art">' + artHtml(a) + "</div>" +
      '<p class="sc-town"><span class="fvse-chip town-' + a.town + '">' + esc(TOWN[a.town]) + "</span></p>" +
      '<h3 class="sc-title">' + esc(a.title) + "</h3>" +
      '<p class="sc-teaser">' + esc(a.teaser) + "</p>" +
      '<div class="sc-go-phone"><a class="fvse-btn fvse-btn--gold sc-go" href="' + a.url + '">Open this adventure</a></div>' +
      '<div class="sc-go-desktop"><div class="sc-qr"><img src="' + a.qr + '" width="140" height="140" alt="QR code that opens the adventure page: ' + esc(a.title) + '"></div>' +
      '<p class="sc-qr-note">Scan with your phone to take this adventure with you.</p>' +
      '<p><a class="sc-link" href="' + a.url + '">Or open the adventure page</a></p></div>' +
      "</div>" +
      (revealedAlready ? "" : '<canvas class="sc-canvas" tabindex="0" role="img" aria-label="Silver scratch-off coating. Scratch it with your finger or mouse, or use the Reveal button below, to see your adventure."></canvas>') +
      '<canvas class="sc-confetti" aria-hidden="true"></canvas>' +
      "</div>" +
      '<div class="sc-tools">' +
      (revealedAlready ? "" : '<button type="button" class="fvse-btn fvse-btn--ghost" data-reveal>Reveal without scratching</button>') +
      '<span class="sc-progress" role="status" aria-live="polite">' + (revealedAlready ? "Adventure revealed." : "Scratch the silver coating. 0% cleared.") + "</span>" +
      "</div>";
    var root = $(".sc", host), under = $(".sc-under", host), cv = $(".sc-canvas", host), conf = $(".sc-confetti", host), prog = $(".sc-progress", host);
    if (!cv) return { root: root };
    var ctx = cv.getContext("2d", { willReadFrequently: true });
    var W = 0, H = 0, dpr = 1, drawing = false, lx = 0, ly = 0, lastCheck = 0, done = false, cleared = 0;

    function paintCoating() {
      var r = root.getBoundingClientRect();
      W = Math.max(1, Math.round(r.width)); H = Math.max(1, Math.round(r.height));
      dpr = Math.min(window.devicePixelRatio || 1, 2);
      cv.width = Math.round(W * dpr); cv.height = Math.round(H * dpr);
      cv.style.width = W + "px"; cv.style.height = H + "px";
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      ctx.globalCompositeOperation = "source-over";
      var g = ctx.createLinearGradient(0, 0, W, H);
      g.addColorStop(0, "#b9bfc6"); g.addColorStop(0.22, "#eceff2"); g.addColorStop(0.5, "#aeb4bb"); g.addColorStop(0.78, "#e6e9ec"); g.addColorStop(1, "#a9afb6");
      ctx.fillStyle = g; ctx.fillRect(0, 0, W, H);
      /* brushed-metal streaks */
      for (var i = 0; i < 520; i++) {
        var y = Math.random() * H, x = Math.random() * W, len = 20 + Math.random() * 120;
        ctx.strokeStyle = Math.random() < 0.5 ? "rgba(255,255,255," + (0.05 + Math.random() * 0.12) + ")" : "rgba(60,70,80," + (0.03 + Math.random() * 0.07) + ")";
        ctx.lineWidth = 0.5 + Math.random() * 1.2;
        ctx.beginPath(); ctx.moveTo(x, y); ctx.lineTo(x + len, y + (Math.random() - 0.5) * 3); ctx.stroke();
      }
      /* speckle grain */
      var img = ctx.getImageData(0, 0, cv.width, cv.height), d = img.data;
      for (var p = 0; p < d.length; p += 4) {
        var n = (Math.random() - 0.5) * 34;
        d[p] += n; d[p + 1] += n; d[p + 2] += n;
      }
      ctx.putImageData(img, 0, 0);
      /* subtle diagonal sparkle bands */
      ctx.save();
      ctx.globalAlpha = 0.18; ctx.fillStyle = "#fff";
      for (var k = -H; k < W; k += 46) { ctx.beginPath(); ctx.moveTo(k, 0); ctx.lineTo(k + 14, 0); ctx.lineTo(k + 14 + H * 0.55, H); ctx.lineTo(k + H * 0.55, H); ctx.closePath(); ctx.fill(); }
      ctx.restore();
      /* inner frame and label */
      ctx.strokeStyle = "rgba(11,61,92,.55)"; ctx.lineWidth = 2; ctx.strokeRect(10, 10, W - 20, H - 20);
      ctx.strokeStyle = "rgba(201,162,39,.8)"; ctx.lineWidth = 1.5; ctx.strokeRect(16, 16, W - 32, H - 32);
      ctx.textAlign = "center"; ctx.fillStyle = "rgba(11,61,92,.78)";
      ctx.font = "700 " + Math.max(20, Math.min(34, W * 0.075)) + 'px Outfit, "Arial Narrow", Arial, sans-serif';
      ctx.fillText("SCRATCH HERE", W / 2, H / 2 - 6);
      ctx.font = "600 " + Math.max(12, Math.min(16, W * 0.04)) + "px Outfit, Arial, sans-serif";
      ctx.fillStyle = "rgba(11,61,92,.7)";
      ctx.fillText("Fox Valley Scratch & Explore  \u00B7  No. " + a.id, W / 2, H / 2 + 24);
      /* tiny windmill hint */
      ctx.save(); ctx.translate(W / 2, H / 2 - 64); ctx.strokeStyle = "rgba(217,105,43,.9)"; ctx.lineWidth = 4; ctx.lineCap = "round";
      for (var b = 0; b < 4; b++) { ctx.rotate(Math.PI / 2); ctx.beginPath(); ctx.moveTo(0, 0); ctx.lineTo(0, -22); ctx.stroke(); }
      ctx.restore();
      ctx.globalCompositeOperation = "destination-out";
    }
    paintCoating();
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(function () { if (!done && cleared === 0) paintCoating(); });

    function pos(e) { var r = cv.getBoundingClientRect(); return [(e.clientX - r.left) * (W / r.width), (e.clientY - r.top) * (H / r.height)]; }
    function stroke(x0, y0, x1, y1) {
      ctx.globalCompositeOperation = "destination-out";
      ctx.lineCap = "round"; ctx.lineJoin = "round";
      var base = W < 360 ? 26 : 32;
      ctx.lineWidth = base; ctx.beginPath(); ctx.moveTo(x0, y0); ctx.lineTo(x1, y1); ctx.stroke();
      for (var i = 0; i < 4; i++) { /* ragged scratched edge */
        var jx = (Math.random() - 0.5) * base * 0.9, jy = (Math.random() - 0.5) * base * 0.9;
        ctx.lineWidth = 3 + Math.random() * 7; ctx.beginPath(); ctx.moveTo(x0 + jx, y0 + jy); ctx.lineTo(x1 + jx, y1 + jy); ctx.stroke();
      }
    }
    function measure() {
      var sw = 40, sh = Math.max(8, Math.round(40 * H / W));
      var t = document.createElement("canvas"); t.width = sw; t.height = sh;
      var tc = t.getContext("2d", { willReadFrequently: true }); tc.drawImage(cv, 0, 0, sw, sh);
      var d = tc.getImageData(0, 0, sw, sh).data, clear = 0;
      for (var i = 3; i < d.length; i += 4) if (d[i] < 140) clear++;
      return clear / (sw * sh);
    }
    function check(force) {
      var now = Date.now();
      if (!force && now - lastCheck < 120) return;
      lastCheck = now;
      cleared = measure();
      prog.textContent = "Scratch the silver coating. " + Math.round(Math.min(cleared / 0.6, 1) * 100) + "% of the way there.";
      if (cleared >= 0.6 && !done) finish("scratched");
    }
    root.setAttribute("data-progress", "0");
    cv.addEventListener("pointerdown", function (e) {
      if (done) return;
      drawing = true; var p = pos(e); lx = p[0]; ly = p[1];
      try { cv.setPointerCapture(e.pointerId); } catch (x) {}
      stroke(lx, ly, lx + 0.1, ly + 0.1); e.preventDefault();
    });
    cv.addEventListener("pointermove", function (e) {
      if (!drawing || done) return;
      var evs = e.getCoalescedEvents ? e.getCoalescedEvents() : [e];
      if (!evs.length) evs = [e];
      evs.forEach(function (ev) { var p = pos(ev); stroke(lx, ly, p[0], p[1]); lx = p[0]; ly = p[1]; });
      check(false); root.setAttribute("data-progress", String(Math.round(cleared * 100)));
      e.preventDefault();
    });
    function up(e) { if (!drawing) return; drawing = false; check(true); root.setAttribute("data-progress", String(Math.round(cleared * 100))); }
    cv.addEventListener("pointerup", up); cv.addEventListener("pointercancel", up); cv.addEventListener("lostpointercapture", up);
    cv.addEventListener("keydown", function (e) { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); finish("button"); } });
    var rb = $("[data-reveal]", host.parentNode || host);
    if (rb) rb.addEventListener("click", function () { finish("button"); });
    host.addEventListener("click", function (e) { var b = e.target.closest && e.target.closest("[data-reveal]"); if (b) finish("button"); });
    window.addEventListener("resize", onResize);
    var lastW = W;
    function onResize() { if (done) return; var r = root.getBoundingClientRect(); if (Math.abs(r.width - lastW) > 40 && cleared === 0) { lastW = r.width; paintCoating(); } }

    function confetti() {
      if (reduceMotion) return;
      var r = root.getBoundingClientRect();
      conf.width = Math.round(r.width); conf.height = Math.round(r.height);
      conf.style.width = r.width + "px"; conf.style.height = r.height + "px";
      var c = conf.getContext("2d"), parts = [], cols = ["#D9692B", "#C9A227", "#0B3D5C", "#F1D77A", "#1A6B7A", "#ffffff"];
      for (var i = 0; i < 90; i++) parts.push({ x: r.width / 2, y: r.height * 0.45, vx: (Math.random() - 0.5) * 9, vy: -Math.random() * 9 - 2, s: 4 + Math.random() * 5, c: cols[i % cols.length], r: Math.random() * 6, vr: (Math.random() - 0.5) * 0.4, life: 1 });
      var t0 = performance.now();
      (function frame(t) {
        var dt = t - t0; c.clearRect(0, 0, conf.width, conf.height);
        parts.forEach(function (p) { p.vy += 0.28; p.x += p.vx; p.y += p.vy; p.r += p.vr; c.save(); c.translate(p.x, p.y); c.rotate(p.r); c.globalAlpha = Math.max(0, 1 - dt / 1600); c.fillStyle = p.c; c.fillRect(-p.s / 2, -p.s / 3, p.s, p.s * 0.6); c.restore(); });
        if (dt < 1600) requestAnimationFrame(frame); else c.clearRect(0, 0, conf.width, conf.height);
      })(t0);
    }
    function finish(how) {
      if (done) return; done = true;
      markRevealed(a.id);
      root.setAttribute("data-state", "revealed"); root.setAttribute("data-how", how);
      under.removeAttribute("aria-hidden"); under.removeAttribute("inert");
      if (reduceMotion) { cv.style.display = "none"; } else { cv.classList.add("is-fading"); setTimeout(function () { cv.style.display = "none"; }, 650); }
      cv.removeAttribute("tabindex");
      if (how === "scratched") confetti();
      prog.textContent = "Adventure revealed: " + a.title + ".";
      var rbtn = $("[data-reveal]", host.parentNode || host); if (rbtn) rbtn.hidden = true;
      if (opts.onReveal) opts.onReveal(a);
    }
    return { root: root, finish: finish };
  }

  /* ---------- page: home ---------- */
  function initHome() {
    var stage = $("#fvse-stage"), grid = $("#fvse-grid"), cd = $("#fvse-countdown"), msg = $("#fvse-stage-msg"), surprise = $("#fvse-surprise");
    var shownId = null, sc = null;
    function showCard(id) {
      shownId = id;
      var holder = $("#fvse-card-holder"); holder.hidden = false;
      var host = $("#fvse-card"); sc = ScratchCard(host, BY_ID[id], { onReveal: function () { renderGrid(); renderMsg(); } });
      renderMsg();
    }
    function renderMsg() {
      var t = todaysCard(), left = TOTAL - drawnIds().length;
      var allDrawn = left === 0;
      if (t) {
        var c = state().cards[t];
        msg.innerHTML = '<p class="fvse-note"><strong>Today\u2019s card is ' + (c && c.revealed ? "revealed" : "ready to scratch") + '.</strong> Your next new card unlocks in <span class="fvse-countdown" id="fvse-cd">' + fmtCountdown(secsToNext()) + '</span> (midnight Central time).</p>';
        surprise.hidden = true;
      } else if (allDrawn) {
        msg.innerHTML = '<p class="fvse-note"><strong>You have drawn all ' + TOTAL + ' cards.</strong> Head to My Adventures to finish checking them off.</p>'; surprise.hidden = true;
      } else {
        msg.innerHTML = '<p class="fvse-note"><strong>You can draw one new card today.</strong> Pick any face-down card below, or let us surprise you.</p>'; surprise.hidden = false;
      }
      if (cd) cd.hidden = true;
      $("#fvse-count-left").textContent = String(left);
    }
    function renderGrid() {
      var can = canDraw(), st = state();
      grid.innerHTML = F.adv.map(function (a) {
        var c = st.cards[a.id];
        if (c) {
          return '<li><button type="button" class="fvse-tile is-drawn town-' + a.town + '" data-id="' + a.id + '" aria-label="Card ' + a.id + ', ' + esc(a.title) + (isDone(a.id) ? ", completed" : "") + '"><span class="fvse-tile-n">' + a.id + '</span><span class="fvse-tile-t">' + esc(a.title) + "</span>" + (isDone(a.id) ? '<span class="fvse-tile-done" aria-hidden="true">\u2713</span>' : "") + "</button></li>";
        }
        return '<li><button type="button" class="fvse-tile"' + (can ? "" : " disabled") + ' data-id="' + a.id + '" aria-label="Card ' + a.id + ', face down' + (can ? "" : ", locked until tomorrow") + '"><span class="fvse-tile-n">' + a.id + '</span><span class="fvse-tile-t">Scratch &amp; explore</span></button></li>';
      }).join("");
    }
    grid.addEventListener("click", function (e) {
      var b = e.target.closest("button[data-id]"); if (!b || b.disabled) return;
      var id = +b.getAttribute("data-id");
      if (state().cards[id]) { showCard(id); $("#fvse-card-holder").scrollIntoView({ block: "start" }); return; }
      if (draw(id)) { renderGrid(); showCard(id); $("#fvse-card-holder").scrollIntoView({ block: "start" }); }
    });
    surprise.addEventListener("click", function () {
      var id = randomUndrawn(); if (id && draw(id)) { renderGrid(); showCard(id); $("#fvse-card-holder").scrollIntoView({ block: "start" }); }
    });
    var tools = $("#fvse-reviewer");
    if (tools) {
      $("[data-rv-more]", tools).addEventListener("click", function () { var st = state(); st.last = null; save(); renderGrid(); renderMsg(); });
      $("[data-rv-reset]", tools).addEventListener("click", function () { mem = { v: 1, cards: {}, done: {}, last: null }; save(); location.reload(); });
    }
    renderGrid();
    var t = todaysCard();
    if (t) showCard(t); else { $("#fvse-card-holder").hidden = true; renderMsg(); }
    setInterval(function () {
      var el = $("#fvse-cd"); if (el) el.textContent = fmtCountdown(secsToNext());
      if (secsToNext() > 86395) { renderGrid(); renderMsg(); }
    }, 1000);
  }

  /* ---------- page: adventure ---------- */
  function initAdventure() {
    var id = +document.body.getAttribute("data-adv"), a = BY_ID[id];
    var btn = $("#fvse-done"), status = $("#fvse-share-status");
    function sync() {
      var d = isDone(id);
      btn.setAttribute("aria-pressed", d ? "true" : "false");
      btn.textContent = d ? "\u2713 Completed. Tap to undo" : "Mark as Completed";
      btn.classList.toggle("is-on", d);
      var n = doneList().length;
      $("#fvse-done-count").textContent = n + " of " + TOTAL + " adventures completed";
    }
    btn.addEventListener("click", function () { setDone(id, !isDone(id)); sync(); });
    $("#fvse-share").addEventListener("click", function () { share("adv", a, status); });
    sync();
    var el = document.getElementById("fvse-map");
    if (el && window.L && F.pts) {
      var pts = F.pts[id];
      var map = L.map(el, { scrollWheelZoom: false, dragging: !L.Browser.mobile, tap: !L.Browser.mobile, zoomControl: true });
      L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", { maxZoom: 18, attribution: "&copy; OpenStreetMap contributors" }).addTo(map);
      var latlngs = [];
      pts.forEach(function (p) {
        latlngs.push([p.lat, p.lng]);
        L.marker([p.lat, p.lng], { title: p.name, alt: p.name }).addTo(map).bindPopup(esc(p.name));
      });
      if (latlngs.length === 1) map.setView(latlngs[0], 15); else map.fitBounds(latlngs, { padding: [30, 30], maxZoom: 14 });
      if (window.FVDDMapCtrlZoom) window.FVDDMapCtrlZoom(map, el);
      window.FVSE_MAP = map;
      setTimeout(function () { map.invalidateSize(); }, 200);
    }
  }

  /* ---------- page: my adventures ---------- */
  function initMy() {
    var list = $("#fvse-my-list"), badges = $("#fvse-badges"), bar = $("#fvse-bar"), sum = $("#fvse-sum"), status = $("#fvse-share-status");
    function render() {
      var st = state(), d = doneList().length, drawn = drawnIds().length;
      sum.textContent = d + " of " + TOTAL + " completed. " + drawn + " of " + TOTAL + " cards discovered.";
      bar.style.width = Math.round(d / TOTAL * 100) + "%"; bar.parentNode.setAttribute("aria-valuenow", String(d));
      var groups = [["batavia", "Batavia"], ["geneva", "Geneva"], ["st-charles", "St. Charles"], ["all", "Across all three towns"]];
      list.innerHTML = groups.map(function (g) {
        var items = F.adv.filter(function (a) { return a.town === g[0]; });
        var doneN = items.filter(function (a) { return isDone(a.id); }).length;
        return '<section class="fvse-grp town-' + g[0] + '"><h3>' + g[1] + ' <span>' + doneN + " of " + items.length + " completed</span></h3><ul>" + items.map(function (a) {
          var c = st.cards[a.id];
          if (!c && !isDone(a.id)) return '<li class="is-locked"><span class="fvse-lock" aria-hidden="true">?</span><span class="fvse-my-t">Card ' + a.id + ", not discovered yet</span></li>";
          return '<li><label class="fvse-check"><input type="checkbox" data-id="' + a.id + '"' + (isDone(a.id) ? " checked" : "") + '><span class="fvse-my-t"><a href="' + a.url + '">' + esc(a.title) + '</a><small>Card ' + a.id + "</small></span></label></li>";
        }).join("") + "</ul></section>";
      }).join("");
      var have = earned().map(function (b) { return b.id; });
      badges.innerHTML = BADGES.map(function (b) {
        var on = have.indexOf(b.id) >= 0;
        return '<li class="fvse-badge ' + (on ? "is-on" : "") + '">' + medal(b, on) + '<strong>' + esc(b.name) + '</strong><span>' + (on ? "Earned!" : esc(b.need)) + "</span></li>";
      }).join("");
      $("#fvse-badge-count").textContent = have.length + " of " + BADGES.length + " badges earned";
    }
    list.addEventListener("change", function (e) { var i = e.target.closest("input[data-id]"); if (i) { setDone(+i.getAttribute("data-id"), i.checked); render(); } });
    $("#fvse-share").addEventListener("click", function () { share("progress", null, status); });
    $("#fvse-erase").addEventListener("click", function () {
      if (confirm("Erase your cards, completed adventures and badges from this device?")) { mem = { v: 1, cards: {}, done: {}, last: null }; save(); render(); }
    });
    render();
  }

  var page = document.body.getAttribute("data-fvse");
  if (page === "home") initHome();
  else if (page === "adventure") initAdventure();
  else if (page === "my") initMy();
  window.FVSE_API = { state: state, today: today, canDraw: canDraw, BADGES: BADGES };
})();
