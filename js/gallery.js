/* Fox Valley Daily Digest: Photo Gallery lightbox (progressive enhancement).
   Without JavaScript each tile is a plain link to the full photo. */
(function () {
  "use strict";
  // One entry per photo, in page order: a photo shown in the winner banner, the contest and the grid opens the same slide.
  var anchors = Array.prototype.slice.call(document.querySelectorAll(".gl-link"));
  var links = [], indexOf = {};
  anchors.forEach(function (a) {
    var k = a.getAttribute("data-key");
    if (k && !Object.prototype.hasOwnProperty.call(indexOf, k)) { indexOf[k] = links.length; links.push(a); }
  });
  if (!links.length) { return; }

  var root = document.documentElement;
  var lb, stage, figure, imgBox, info, cap, meta, count, closeBtn, prevBtn, nextBtn, live, voteHost;
  var current = -1, opener = null, hidden = [], touch = null;

  var ICONS = {
    close: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 5l14 14M19 5L5 19" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/></svg>',
    prev: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M15 4l-8 8 8 8" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    next: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M9 4l8 8-8 8" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>'
  };

  function el(tag, cls, attrs) {
    var n = document.createElement(tag);
    if (cls) { n.className = cls; }
    if (attrs) { for (var k in attrs) { if (Object.prototype.hasOwnProperty.call(attrs, k)) { n.setAttribute(k, attrs[k]); } } }
    return n;
  }

  function build() {
    if (lb) { return; }
    lb = el("div", "gl-lb", { role: "dialog", "aria-modal": "true", "aria-label": "Photo viewer", tabindex: "-1" });
    var bar = el("div", "gl-lb__bar");
    count = el("span", "gl-lb__count");
    closeBtn = el("button", "gl-lb__btn gl-lb__close", { type: "button", "aria-label": "Close photo viewer" });
    closeBtn.innerHTML = ICONS.close;
    bar.appendChild(count); bar.appendChild(closeBtn);
    stage = el("div", "gl-lb__stage");
    prevBtn = el("button", "gl-lb__btn gl-lb__nav gl-lb__nav--prev", { type: "button", "aria-label": "Previous photo" });
    prevBtn.innerHTML = ICONS.prev;
    nextBtn = el("button", "gl-lb__btn gl-lb__nav gl-lb__nav--next", { type: "button", "aria-label": "Next photo" });
    nextBtn.innerHTML = ICONS.next;
    figure = el("figure", "gl-lb__figure");
    imgBox = el("div");
    imgBox.style.display = "contents";
    figure.appendChild(imgBox);
    stage.appendChild(prevBtn); stage.appendChild(figure); stage.appendChild(nextBtn);
    info = el("div", "gl-lb__info");
    cap = el("p", "gl-lb__cap");
    meta = el("p", "gl-lb__meta");
    voteHost = el("div", "gl-lb__vote");
    info.appendChild(cap); info.appendChild(meta); info.appendChild(voteHost);
    live = el("p", "visually-hidden", { "aria-live": "polite", role: "status" });
    lb.appendChild(bar); lb.appendChild(stage); lb.appendChild(info); lb.appendChild(live);
    document.body.appendChild(lb);

    closeBtn.addEventListener("click", close);
    prevBtn.addEventListener("click", function () { go(-1); });
    nextBtn.addEventListener("click", function () { go(1); });
    // Backdrop click: the dark area around the photo, caption, and buttons closes the viewer.
    lb.addEventListener("click", function (e) {
      var t = e.target;
      if (t && t.closest && t.closest(".gl-vote, .gl-vote-msg, .gl-lb__vote")) { return; }
      if (t === lb || t === stage || t === figure || t === info) { close(); }
    });
    lb.addEventListener("keydown", onKey);
    stage.addEventListener("touchstart", function (e) {
      if (e.touches.length !== 1) { touch = null; return; }
      touch = { x: e.touches[0].clientX, y: e.touches[0].clientY, t: Date.now() };
    }, { passive: true });
    stage.addEventListener("touchend", function (e) {
      if (!touch || !e.changedTouches.length) { return; }
      var dx = e.changedTouches[0].clientX - touch.x, dy = e.changedTouches[0].clientY - touch.y;
      var fast = Date.now() - touch.t < 700;
      touch = null;
      if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.4 && fast) { go(dx < 0 ? 1 : -1); }
    }, { passive: true });
  }

  function focusables() {
    var list = lb.querySelectorAll("button, a[href]");
    return Array.prototype.filter.call(list, function (n) { return !n.disabled && n.offsetParent !== null; });
  }

  function onKey(e) {
    var k = e.key || e.keyCode;
    if (k === "Escape" || k === "Esc" || k === 27) { e.preventDefault(); close(); }
    else if (k === "ArrowLeft" || k === "Left" || k === 37) { e.preventDefault(); go(-1); }
    else if (k === "ArrowRight" || k === "Right" || k === 39) { e.preventDefault(); go(1); }
    else if (k === "Tab" || k === 9) {
      var f = focusables();
      if (!f.length) { e.preventDefault(); return; }
      var first = f[0], last = f[f.length - 1], a = document.activeElement;
      if (e.shiftKey && (a === first || a === lb)) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && a === last) { e.preventDefault(); first.focus(); }
      else if (f.indexOf(a) === -1) { e.preventDefault(); first.focus(); }
    }
  }

  function show(i) {
    var a = links[i];
    current = i;
    var d = a.dataset || {};
    function g(n) { return a.getAttribute("data-" + n) || ""; }
    imgBox.innerHTML = "";
    var pic = document.createElement("picture");
    var src = el("source", "", { type: "image/webp", srcset: g("webp") });
    var img = el("img", "gl-lb__img", { src: a.getAttribute("href"), alt: g("alt") || g("caption") });
    img.addEventListener("load", function () { img.classList.add("is-ready"); });
    img.addEventListener("error", function () { img.classList.add("is-ready"); });
    img.draggable = false;
    pic.appendChild(src); pic.appendChild(img);
    imgBox.appendChild(pic);
    if (img.complete) { img.classList.add("is-ready"); }
    cap.textContent = g("caption");
    meta.textContent = "";
    var creditLabel = g("credit-label") || "Photo by";
    var creditLead = (g("town") ? g("town") + " · " : "") + creditLabel + " ";
    if (g("source-url")) {
      meta.appendChild(document.createTextNode(creditLead));
      var creditA = el("a", "", { href: g("source-url"), target: "_blank", rel: "noopener noreferrer" });
      creditA.textContent = g("credit");
      var srcSr = el("span", "visually-hidden"); srcSr.textContent = " (opens in a new tab)";
      creditA.appendChild(srcSr);
      meta.appendChild(creditA);
    } else {
      meta.appendChild(document.createTextNode(creditLead + g("credit")));
    }
    if (g("handle")) {
      meta.appendChild(document.createTextNode(" "));
      if (g("handle-url")) {
        var h = el("a", "", { href: g("handle-url"), target: "_blank", rel: "noopener noreferrer" });
        h.textContent = g("handle");
        var sr = el("span", "visually-hidden"); sr.textContent = " (opens in a new tab)";
        h.appendChild(sr);
        meta.appendChild(h);
      } else {
        meta.appendChild(document.createTextNode(g("handle")));
      }
    }
    if (g("page")) {
      var more = el("a", "gl-lb__link", { href: g("page") });
      more.textContent = g("page-label") || "Photo Page & Voting";
      meta.appendChild(more);
    }
    if (window.FVContest && window.FVContest.mount) { window.FVContest.mount(g("key"), voteHost, a.hasAttribute("data-vote"), g("caption")); }
    count.textContent = (i + 1) + " of " + links.length;
    live.textContent = "Photo " + (i + 1) + " of " + links.length + ": " + g("caption");
    prevBtn.disabled = links.length < 2; nextBtn.disabled = links.length < 2;
    prevBtn.style.visibility = nextBtn.style.visibility = links.length < 2 ? "hidden" : "visible";
    preload(i + 1); preload(i - 1);
    if (window.history && history.replaceState) {
      try { history.replaceState(null, "", location.pathname + location.search + "#photo-" + g("key")); } catch (err) { /* ignore */ }
    }
  }

  function preload(i) {
    if (links.length < 2) { return; }
    var a = links[(i + links.length) % links.length];
    var im = new Image();
    im.src = a.getAttribute("href");
  }

  function go(step) {
    if (current < 0 || links.length < 2) { return; }
    show((current + step + links.length) % links.length);
  }

  // Keys still work when focus is somewhere else on the page (a deep link opens the viewer before focus settles).
  document.addEventListener("keydown", function (e) {
    if (lb && lb.classList.contains("is-open") && !lb.contains(e.target)) {
      var k = e.key || e.keyCode;
      if (k === "Escape" || k === "Esc" || k === 27 || k === "ArrowLeft" || k === "Left" || k === 37 || k === "ArrowRight" || k === "Right" || k === 39) { onKey(e); }
    }
  });

  function open(i, from) {
    build();
    opener = from || null;
    hidden = [];
    var sib = document.body.children;
    for (var n = 0; n < sib.length; n++) {
      var s = sib[n];
      if (s === lb || s.tagName === "SCRIPT") { continue; }
      hidden.push([s, s.getAttribute("aria-hidden")]);
      s.setAttribute("aria-hidden", "true");
    }
    root.classList.add("gl-lock");
    lb.classList.add("is-open");
    show(i);
    closeBtn.focus();
    window.setTimeout(function () { if (lb.classList.contains("is-open") && !lb.contains(document.activeElement)) { closeBtn.focus(); } }, 120);
  }

  function close() {
    if (!lb || !lb.classList.contains("is-open")) { return; }
    lb.classList.remove("is-open");
    root.classList.remove("gl-lock");
    hidden.forEach(function (p) { if (p[1] === null) { p[0].removeAttribute("aria-hidden"); } else { p[0].setAttribute("aria-hidden", p[1]); } });
    hidden = [];
    imgBox.innerHTML = "";
    current = -1;
    if (window.history && history.replaceState) {
      try { history.replaceState(null, "", location.pathname + location.search.replace(/([?&])open=[^&]*&?/, "$1").replace(/[?&]$/, "")); } catch (err) { /* ignore */ }
    }
    if (opener && document.body.contains(opener)) { opener.focus(); }
    opener = null;
  }

  anchors.forEach(function (a) {
    a.addEventListener("click", function (e) {
      // Let modified clicks (new tab, etc.) behave like normal links.
      if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button > 0) { return; }
      e.preventDefault();
      open(indexOf[a.getAttribute("data-key")], a);
    });
  });

  // Buttons elsewhere on the page (the contest list) open a photo by key.
  Array.prototype.forEach.call(document.querySelectorAll("[data-gl-open]"), function (b) {
    b.addEventListener("click", function () {
      var k = b.getAttribute("data-gl-open");
      if (Object.prototype.hasOwnProperty.call(indexOf, k)) { open(indexOf[k], b); }
    });
  });


  // Gallery filters: category chips (All, Landscapes, Pets, People) plus the Location menu.
  // Only the gallery grid is filtered; the voting tabs above always show every entry.
  (function enhanceFilter() {
    var sel = document.getElementById("gl-filter-city");
    var chips = Array.prototype.slice.call(document.querySelectorAll("[data-gl-cat]"));
    if (!sel && !chips.length) return;
    var scope = document.getElementById("gallery") || document;
    var empty = scope.querySelector("[data-gl-empty]");
    var cat = "";
    function apply() {
      var v = sel ? sel.value : "";
      var shown = 0;
      Array.prototype.forEach.call(scope.querySelectorAll(".gl-item"), function (item) {
        var hide = !!(v && (item.getAttribute("data-city") || "") !== v) ||
                   !!(cat && (item.getAttribute("data-category") || "landscapes") !== cat);
        item.hidden = hide;
        if (!hide) shown += 1;
      });
      Array.prototype.forEach.call(scope.querySelectorAll(".gl-month"), function (sec) {
        sec.hidden = !sec.querySelector(".gl-item:not([hidden])");
      });
      if (empty) empty.hidden = shown !== 0;
      var jump = scope.querySelector(".gl-jump");
      if (jump) {
        Array.prototype.forEach.call(jump.querySelectorAll("a[href^='#']"), function (a) {
          var id = (a.getAttribute("href") || "").slice(1);
          var target = id && document.getElementById(id);
          if (target && target.classList.contains("gl-month")) a.hidden = !!target.hidden;
        });
      }
    }
    chips.forEach(function (c) {
      c.addEventListener("click", function () {
        cat = c.getAttribute("data-gl-cat") || "";
        chips.forEach(function (o) { o.setAttribute("aria-pressed", o === c ? "true" : "false"); });
        apply();
      });
    });
    if (sel) sel.addEventListener("change", apply);
    apply();
  })();

  // Deep links: /photos/#photo-KEY, /photos/#KEY and /photos/?open=KEY scroll to the photo and open it.
  // Month anchors (#2026-12), the contest, and the winner banner are ordinary page jumps.
  var rawHash = (location.hash || "").replace(/^#/, "");
  var pageJump = /^\d{4}-\d{2}$/.test(rawHash) || /^(contest|contest-[a-z]+|winners|gallery|past-winners|photo-of-the-month)$/.test(rawHash);
  var key = pageJump ? "" : rawHash.replace(/^photo-/, "");
  var qm = /[?&]open=([^&#]+)/.exec(location.search || "");
  if (!key && qm) { try { key = decodeURIComponent(qm[1]).replace(/^photo-/, ""); } catch (err) { key = ""; } }
  if (key && Object.prototype.hasOwnProperty.call(indexOf, key)) {
    var tile = document.getElementById("photo-" + key);
    if (tile && tile.scrollIntoView) {
      try { tile.scrollIntoView({ block: "center", behavior: "auto" }); } catch (err) { tile.scrollIntoView(); }
    }
    open(indexOf[key], (tile && tile.querySelector(".gl-link")) || links[indexOf[key]]);
  }
})();
