/* Words to Live By: replay earlier speeches in a featured player, and filter the archive by category or name. */
(function () {
  "use strict";
  var dataEl = document.getElementById("wl-speeches");
  var features = document.querySelectorAll(".wl-feature");
  if (!dataEl || !features.length) return;
  var speeches;
  try { speeches = JSON.parse(dataEl.textContent); } catch (e) { return; }
  if (!Array.isArray(speeches) || !speeches.length) return;
  var byId = {};
  speeches.forEach(function (s) { if (s && s.id) byId[s.id] = s; });
  var filterCat = "";
  var filterQ = "";
  var lastSlot = features[1] || features[0];


  /* ---- Player guard (Dec 9, 2026) ------------------------------------------------------------
     YouTube's embed can fail for one visitor and not another (blockers, privacy settings, a missing
     Referer, a video that is blocked or limited for that visitor). The player reports its own error
     code to the page over postMessage (enablejsapi=1). When it does, we (1) retry once on the other
     YouTube embed domain, then (2) swap the broken box for a thumbnail card that opens the video on
     YouTube, and (3) tell the site (api/video-health.php) so the morning check and the auto-swap see
     what real visitors see. Nothing here runs unless an embed reports a failure. */
  var guardSeq = 0;
  var FAIL_CODES = { 2: 1, 5: 1, 100: 1, 101: 1, 150: 1, 152: 1, 153: 1 };

  function videoIdOf(src) {
    var m = /\/embed\/([\w-]{11})/.exec(src || "");
    return m ? m[1] : "";
  }

  function report(kind, iframe, code, extra) {
    try {
      var art = iframe.closest ? iframe.closest(".wl-feature") : null;
      var body = JSON.stringify({
        kind: kind,
        video: videoIdOf(iframe.getAttribute("src")),
        lesson: art ? (art.getAttribute("data-wl-current") || "") : "",
        code: code == null ? 0 : code,
        domain: /youtube-nocookie\.com/.test(iframe.getAttribute("src") || "") ? "nocookie" : "youtube",
        page: location.pathname,
        extra: extra || "",
        ref: document.referrer ? "yes" : "no",
        ua: String(navigator.userAgent || "").slice(0, 180)
      });
      var url = "/api/video-health.php";
      if (navigator.sendBeacon) {
        navigator.sendBeacon(url, new Blob([body], { type: "application/json" }));
      } else if (window.fetch) {
        fetch(url, { method: "POST", headers: { "Content-Type": "application/json" }, body: body, keepalive: true });
      }
    } catch (e) { /* reporting must never break the page */ }
  }

  function showLinkCard(iframe) {
    var art = iframe.closest ? iframe.closest(".wl-feature") : null;
    if (!art) return;
    var s = byId[art.getAttribute("data-wl-current")];
    var frame = art.querySelector("[data-wl-frame], .wl-frame");
    if (!s || !s.watch || !frame) return;
    var tmp = document.createElement("div");
    var embedKeep = s.embed;
    s.embed = "";                      // frameHTML's no-embed branch = thumbnail card that opens YouTube
    try { tmp.innerHTML = frameHTML(s, false); } finally { s.embed = embedKeep; }
    if (tmp.firstElementChild) frame.replaceWith(tmp.firstElementChild);
    var fb = art.querySelector(".wl-fallback");
    if (fb) {
      fb.hidden = false;
      fb.innerHTML = 'This video can\u2019t play in your browser right now. <a href="' + escapeAttr(s.watch) +
        '" target="_blank" rel="noopener noreferrer">Watch it on YouTube</a>.';
    }
  }

  function guardIframe(iframe) {
    if (!iframe || iframe.__wlGuard || !/youtube(-nocookie)?\.com\/embed\//.test(iframe.getAttribute("src") || "")) return;
    iframe.__wlGuard = true;
    var id = "wlg" + (++guardSeq);
    var swapped = false;
    var ready = false;
    var done = false;
    var poll = null, t25 = null, t12 = null, tRec = null;
    var clipStart = parseInt(iframe.getAttribute("data-wl-seek") || "0", 10);
    var clipSeeked = false;

    function stop() {
      done = true;
      if (poll) clearInterval(poll);
      if (t25) clearTimeout(t25);
      if (t12) clearTimeout(t12);
      if (tRec) clearTimeout(tRec);
      window.removeEventListener("message", onMsg);
    }
    function listen() {
      try { iframe.contentWindow.postMessage(JSON.stringify({ event: "listening", id: id, channel: "widget" }), "*"); } catch (e) {}
    }
    function markReady() {
      ready = true;
      if (poll) { clearInterval(poll); poll = null; }
      if (t25) { clearTimeout(t25); t25 = null; }
      if (t12) { clearTimeout(t12); t12 = null; }
    }
    function arm() {
      // The player can answer before the frame's load event fires; a player that already answered is not "silent".
      if (done || ready) return;
      if (poll) clearInterval(poll);
      if (t25) clearTimeout(t25);
      if (t12) clearTimeout(t12);
      listen();
      poll = setInterval(function () { if (!ready && !done) listen(); }, 700);
      t12 = setTimeout(function () { if (!ready && !done) report("no_response", iframe, 0, "12s"); }, 12000);
      // A silent player is only reported, never replaced: a working video must not be taken away from a visitor
      // whose browser or extension blocks the player's messages. Real errors (onError) do get the link card.
    }
    function fail(code) {
      if (done) return;
      if (tRec) { clearTimeout(tRec); tRec = null; }
      report("error", iframe, code, swapped ? "after_domain_retry" : "");
      var src = iframe.getAttribute("src") || "";
      if (!swapped && code !== 100 && /youtube-nocookie\.com/.test(src)) {
        swapped = true;
        clipSeeked = false;                 // second chance on the standard YouTube domain
        ready = false;
        iframe.addEventListener("load", arm, { once: true });
        iframe.setAttribute("src", src.replace("www.youtube-nocookie.com", "www.youtube.com"));
        return;
      }
      stop();
      showLinkCard(iframe);
    }
    function onMsg(ev) {
      if (done || !iframe.contentWindow || ev.source !== iframe.contentWindow) return;
      var d = ev.data;
      if (typeof d === "string") { try { d = JSON.parse(d); } catch (e) { return; } }
      if (!d || !d.event) return;
      if (clipStart > 0) {
        var clipState = d.event === "onStateChange" ? d.info :
          ((d.event === "infoDelivery" || d.event === "initialDelivery") && d.info ? d.info.playerState : null);
        if (clipState === 0) {
          clipSeeked = false;         // a replay starts again at the beginning of the clip
        } else if (clipState === 1 && !clipSeeked) {
          clipSeeked = true;
          try {
            iframe.contentWindow.postMessage(JSON.stringify({ event: "command", func: "seekTo", args: [clipStart, true], id: id, channel: "widget" }), "*");
          } catch (e) {}
        }
      }
      if (d.event === "onError") {
        var c = parseInt(d.info, 10);
        if (FAIL_CODES[c] || c > 0) fail(c);
      } else if (d.event === "onReady" || d.event === "initialDelivery" || d.event === "alreadyInitialized") {
        markReady();
        if (swapped && !done && !tRec) {
          // Only a video that stays error-free for 6s counts as recovered.
          tRec = setTimeout(function () { if (!done) report("recovered_on_youtube_domain", iframe, 0, ""); }, 6000);
        }
      } else if (d.event === "infoDelivery" && d.info && d.info.playerState === 1) {
        markReady();
      }
    }
    window.addEventListener("message", onMsg);
    // The fallback timers start when the frame has loaded (a lazy frame below the fold must not time out).
    iframe.addEventListener("load", arm);
    // Early listening poll: covers a frame whose load event fired before this script ran.
    var early = 0;
    var earlyPoll = setInterval(function () {
      early += 1;
      if (done || ready || early > 40) { clearInterval(earlyPoll); return; }
      listen();
    }, 1000);
  }

  function guardFrames(root) {
    var list = (root || document).querySelectorAll(".wl-feature iframe");
    for (var i = 0; i < list.length; i++) guardIframe(list[i]);
  }

  function frameHTML(s, autoplay) {
    var title = escapeAttr(s.title || "");
    var pid = "wl-player-" + (s.id || "current");
    if (s.embed) {
      var src = s.embed + (autoplay ? (s.embed.indexOf("?") >= 0 ? "&" : "?") + "autoplay=1" : "");
      return '<iframe id="' + escapeAttr(pid) + '" src="' + escapeAttr(src) + '"' +
        (s.seek ? ' data-wl-seek="' + escapeAttr(String(s.seek)) + '"' : '') + ' title="' + title +
        '" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" ' +
        'referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe>';
    }
    var thumb = s.thumb
      ? '<img src="' + escapeAttr(s.thumb) + '" alt="" width="640" height="360">' +
        '<span class="wl-play" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22"><path d="M8 5v14l11-7z" fill="currentColor"></path></svg></span>'
      : '<span class="wl-thumb__fallback" aria-hidden="true">' + escapeHtml(s.platform || "") + "</span>";
    return '<a class="wl-frame wl-frame--link" href="' + escapeAttr(s.watch) +
      '" target="_blank" rel="noopener noreferrer" aria-label="Watch ' + title +
      " on " + escapeAttr(s.platform || "") + ' (opens in a new tab)">' + thumb +
      '<span class="wl-frame__cta">Watch on ' + escapeHtml(s.platform || "") +
      ' <span aria-hidden="true">\u2197</span></span></a>';
  }

  function metaHTML(s) {
    var parts = [];
    if (s.date) parts.push("<span>Shared " + escapeHtml(s.date) + "</span>");
    if (s.credit) parts.push("<span>Credit: " + escapeHtml(s.credit) + "</span>");
    if (s.source) {
      parts.push('<span>Source: <a href="' + escapeAttr(s.source) +
        '" target="_blank" rel="noopener noreferrer">' +
        escapeHtml(s.source_label || s.platform || "") + "</a></span>");
    }
    return parts.join(' <span aria-hidden="true">\u00b7</span> ');
  }

  function setCategoryLabel(article, s) {
    var el = article.querySelector("[data-wl-cat-label]");
    if (!el) return;
    if (s.category) {
      el.removeAttribute("hidden");
      el.removeAttribute("aria-hidden");
      el.textContent = s.category;
    } else {
      el.removeAttribute("hidden");
      el.setAttribute("aria-hidden", "true");
      el.textContent = "";
    }
  }

  function playingIds() {
    var ids = [], i, id;
    features = document.querySelectorAll(".wl-feature");
    for (i = 0; i < features.length; i++) {
      id = features[i].getAttribute("data-wl-current");
      if (id) ids.push(id);
    }
    return ids;
  }

  function pickSlot(s) {
    features = document.querySelectorAll(".wl-feature");
    if (features.length === 1) return features[0];
    var i, cur, article;
    for (i = 0; i < features.length; i++) {
      article = features[i];
      cur = byId[article.getAttribute("data-wl-current")];
      if (cur && s.category && cur.category === s.category) return article;
    }
    if (lastSlot && document.contains(lastSlot)) return lastSlot;
    return features[1] || features[0];
  }

  function show(id, autoplay, article) {
    var s = byId[id];
    if (!s) return;
    article = article || pickSlot(s);
    if (!article) return;
    lastSlot = article;
    article.setAttribute("data-wl-current", s.id);
    var frame = article.querySelector("[data-wl-frame], .wl-frame");
    if (frame) {
      var tmp = document.createElement("div");
      if (s.embed) {
        tmp.innerHTML = '<div class="wl-frame" data-wl-frame>' + frameHTML(s, autoplay) + "</div>";
      } else {
        tmp.innerHTML = frameHTML(s, autoplay);
      }
      frame.replaceWith(tmp.firstElementChild);
      guardFrames(article);
    }
    var leftover = article.querySelector(".wl-clip");
    if (leftover) leftover.remove();
    var media = article.querySelector(".wl-media");
    var fallback = article.querySelector(".wl-fallback");
    if (s.embed) {
      if (!fallback) {
        fallback = document.createElement("p");
        fallback.className = "wl-fallback";
        if (media) media.appendChild(fallback);
        else {
          var hook = article.querySelector(".wl-frame, [data-wl-frame]");
          if (hook && hook.nextSibling) hook.parentNode.insertBefore(fallback, hook.nextSibling);
          else article.appendChild(fallback);
        }
      }
      fallback.hidden = false;
      fallback.innerHTML = 'Video not showing? <a href="' + escapeAttr(s.watch) +
        '" target="_blank" rel="noopener noreferrer">Watch it on ' +
        escapeHtml(s.platform || "the original site") + "</a>.";
    } else if (fallback) {
      fallback.hidden = true;
    }
    var title = article.querySelector("[data-wl-title]");
    if (title) title.textContent = s.title;
    setLanguageBadge(article, s);
    var meta = article.querySelector("[data-wl-meta]");
    if (meta) meta.innerHTML = metaHTML(s);
    var lesson = article.querySelector("[data-wl-lesson]");
    if (lesson) lesson.textContent = s.lesson;
    setCategoryLabel(article, s);
    var status = article.querySelector("[data-wl-status]");
    if (status) status.textContent = "Now playing: " + (s.title || s.name);
    renderArchive();
    equalizeTakeaways();
  }

  function setLanguageBadge(article, s) {
    var heading = article.querySelector("h2.wl-title");
    if (!heading) return;
    var badge = heading.querySelector(".wl-lang");
    if (s.language === "strong") {
      if (!badge) {
        badge = document.createElement("span");
        badge.className = "wl-lang";
        badge.setAttribute("aria-label", "Strong language warning");
        badge.textContent = "Strong Language";
        heading.appendChild(badge);
      }
    } else if (badge) {
      badge.remove();
    }
  }

  function cardHTML(s) {
    var label = "Play " + (s.name || s.title) + (s.date ? ", " + s.date : "");
    if (s.category) label += ", " + s.category;
    if (s.language === "strong") label += ". Strong Language";
    var date = s.iso
      ? '<time class="wl-card__date" datetime="' + escapeAttr(s.iso) + '">' + escapeHtml(s.date_short) + "</time>"
      : "";
    var thumb = s.thumb
      ? '<img src="' + escapeAttr(s.thumb) + '" alt="" loading="lazy" width="640" height="360">'
      : '<span class="wl-thumb__fallback" aria-hidden="true">' + escapeHtml(s.platform || "") + "</span>";
    thumb += '<span class="wl-play" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22"><path d="M8 5v14l11-7z" fill="currentColor"></path></svg></span>';
    if (s.category) thumb += '<span class="wl-cat-tag">' + escapeHtml(s.category) + "</span>";
    if (s.language === "strong") thumb += '<span class="wl-lang wl-lang--card" title="Strong Language" aria-hidden="true">Strong Language</span>';
    var titleAttr = s.language === "strong" ? ' title="Strong Language"' : "";
    return '<li><a class="wl-card" href="' + escapeAttr(s.href) + '" data-wl-id="' + escapeAttr(s.id) +
      '" data-wl-cat="' + escapeAttr(s.category || "") + '" aria-label="' + escapeAttr(label) + '"' + titleAttr +
      '><span class="wl-thumb">' + thumb +
      '</span><span class="wl-card__caption"><span class="wl-card__name">' + escapeHtml(s.name || s.title) +
      "</span>" + date + "</span></a></li>";
  }

  function matchesFilter(s) {
    if (filterCat && (s.category || "") !== filterCat) return false;
    if (filterQ) {
      var hay = ((s.name || "") + " " + (s.title || "")).toLowerCase();
      if (hay.indexOf(filterQ) < 0) return false;
    }
    return true;
  }

  function liveCount(cat) {
    var n = 0, i;
    for (i = 0; i < speeches.length; i++) {
      if (!cat || (speeches[i].category || "") === cat) n += 1;
    }
    return n;
  }

  function updateCountLine() {
    var el = document.getElementById("wl-cat-count");
    if (!el) return;
    if (!filterCat) {
      el.hidden = true;
      el.textContent = "";
      return;
    }
    var n = liveCount(filterCat);
    var noun = n === 1 ? "speech" : "speeches";
    el.hidden = false;
    el.textContent = n === 0
      ? filterCat + ": 0 speeches. More coming soon."
      : filterCat + ": " + n + " " + noun;
  }

  function applyFilter() {
    var section = document.querySelector(".wl-archive");
    var cards = section ? section.querySelectorAll(".wl-card") : [];
    var shown = 0;
    for (var i = 0; i < cards.length; i++) {
      var id = cards[i].getAttribute("data-wl-id");
      var ok = byId[id] ? matchesFilter(byId[id]) : false;
      var li = cards[i].closest("li") || cards[i];
      li.hidden = !ok;
      if (ok) shown += 1;
    }
    var empty = section && section.querySelector("[data-wl-empty]");
    if (empty) {
      var showSearchEmpty = !!(!filterCat && filterQ && shown === 0 && cards.length);
      empty.hidden = !showSearchEmpty;
      if (showSearchEmpty) empty.textContent = "No earlier speeches match that search.";
    }
    var filtering = !!filterCat;
    if (section) { section.hidden = shown === 0 && !filtering; section.classList.toggle("wl-archive--filtered", filtering); }
    if (filtering && empty) {
      empty.hidden = shown !== 0;
      if (shown === 0) empty.textContent = "No other " + filterCat + " speeches yet. More coming soon.";
    }
    var head = document.getElementById("wl-archive-title");
    if (head) head.textContent = filtering ? "Earlier Speeches: " + filterCat : "Earlier Speeches";
    updateBanner(shown);
    updateShowAll();
    updateCountLine();
  }

  /* Paul, Dec 15, 2026 (fourth pass): while a category is chosen, an "All N Videos" button sits directly under the
     filtered list (a small text link like Back to Top). N is the live number of speeches (the same total as the sidebar's All (N)); clicking it does what
     the sidebar All does: clears the filter, shows every speech, and moves the highlight back to All. */
  function updateShowAll() {
    var section = document.querySelector(".wl-archive");
    if (!section) return;
    var box = section.querySelector("[data-wl-showall]");
    if (!box) {
      box = document.createElement("p");
      box.className = "wl-showall to-top";
      box.setAttribute("data-wl-showall", "");
      box.hidden = true;
      box.innerHTML = '<a href="#" class="wl-showall__link" data-wl-reset data-wl-showall-btn></a>';
      section.appendChild(box);
    }
    var n = liveCount("");
    var btn = box.querySelector("[data-wl-showall-btn]");
    if (btn) btn.textContent = "\u2190 All " + n + (n === 1 ? " video" : " videos");
    box.hidden = !filterCat;
  }

  /* Paul, Dec 15, 2026 (third pass): the two featured players NEVER change when a category is chosen. Only the
     Earlier Speeches list below them filters; a "Showing: <category>" bar with a Show all button sits right above
     that list so the change is obvious, and the pressed category button stays highlighted. */
  function updateBanner(shown) {
    var section = document.querySelector(".wl-archive");
    var banner = document.querySelector("[data-wl-banner]");
    if (banner && section && banner.parentNode !== section) { banner.remove(); banner = null; }
    if (!banner && section) {
      banner = document.createElement("div");
      banner.className = "wl-banner";
      banner.setAttribute("data-wl-banner", "");
      banner.setAttribute("role", "status");
      banner.hidden = true;
      banner.innerHTML = '<p class="wl-banner__text" data-wl-banner-text></p>' +
        '<button type="button" class="wl-banner__reset" data-wl-reset>Show all speeches</button>';
      section.insertBefore(banner, section.firstChild);
    }
    if (!banner) return;
    banner.hidden = !filterCat;
    if (filterCat) {
      var n = typeof shown === "number" ? shown : 0;
      var t = banner.querySelector("[data-wl-banner-text]");
      if (t) t.innerHTML = 'Showing: <strong>' + escapeHtml(filterCat) + "</strong> · " + n + (n === 1 ? " earlier speech" : " earlier speeches");
    }
  }

  function setCategory(cat) {
    filterCat = cat || "";
    var pills = document.querySelectorAll(".wl-pill");
    for (var i = 0; i < pills.length; i++) {
      pills[i].setAttribute("aria-pressed", (pills[i].getAttribute("data-wl-cat") || "") === filterCat ? "true" : "false");
    }
    renderArchive();
    applyFilter();
  }

  /* Paul, Dec 15, 2026: clicking a category used to filter the list far below the fold, so it looked like nothing
     happened. Now the page jumps (instantly) to the filtered results; the heading's scroll-margin-top keeps it clear
     of the fixed menu bar. If the category's only speech is one of the two featured players, jump to that player. */
  function jumpToResults() {
    var target = (filterCat && document.querySelector("[data-wl-banner]")) || document.querySelector(".wl-archive");
    if (!target) return;
    try { target.scrollIntoView({ block: "start", behavior: "instant" }); }
    catch (e) { target.scrollIntoView(true); }
  }

  function renderArchive() {
    var current = playingIds();
    var others = speeches.filter(function (s) { return current.indexOf(s.id) < 0; })
      .slice()
      .sort(function (a, b) { return (b.iso || "").localeCompare(a.iso || ""); });
    var section = document.querySelector(".wl-archive");
    var host = document.querySelector("[data-wl-features]") || features[0];
    if (!others.length) {
      if (section) {
        var grid = section.querySelector("[data-wl-grid]");
        if (grid) grid.innerHTML = "";
        section.hidden = true;
      }
      updateCountLine();
      return;
    }
    if (!section) {
      section = document.createElement("section");
      section.className = "wl-archive";
      section.setAttribute("aria-labelledby", "wl-archive-title");
      section.innerHTML = '<h2 class="wl-section" id="wl-archive-title">Earlier Speeches</h2>' +
        '<ul class="wl-grid" data-wl-grid></ul>' +
        '<p class="wl-filter-empty" data-wl-empty hidden>No earlier speeches in this category.</p>';
      var rights = document.querySelector(".wl-rights");
      if (rights) rights.parentNode.insertBefore(section, rights);
      else if (host && host.parentNode) host.parentNode.appendChild(section);
    }
    section.hidden = false;
    var gridEl = section.querySelector("[data-wl-grid]") || section.querySelector(".wl-grid");
    gridEl.innerHTML = others.map(cardHTML).join("");
    applyFilter();
  }

  function onActivate(ev) {
    if (ev.target.closest && ev.target.closest(".wl-pill")) {
      ev.preventDefault();
      setCategory(ev.target.closest(".wl-pill").getAttribute("data-wl-cat") || "");
      jumpToResults();
      return;
    }
    if (ev.target.closest && ev.target.closest("[data-wl-reset]")) {
      ev.preventDefault();
      setCategory("");
      jumpToResults();
      return;
    }
    var card = ev.target.closest && ev.target.closest("a.wl-card[data-wl-id]");
    if (!card || !card.closest(".wl-archive")) return;
    var id = card.getAttribute("data-wl-id");
    if (!id || !byId[id]) return;
    ev.preventDefault();
    var wasFiltering = !!filterCat;
    var article = pickSlot(byId[id]);
    show(id, true, article);
    if (wasFiltering && article) {
      try { article.scrollIntoView({ block: "start", behavior: "instant" }); } catch (e) { article.scrollIntoView(true); }
    }
    var t = article && article.querySelector("[data-wl-title]");
    if (t && t.focus) t.setAttribute("tabindex", "-1"), t.focus({ preventScroll: true });
  }

  document.addEventListener("click", onActivate);

  var search = document.getElementById("wl-q");
  if (search) {
    var onQ = function () {
      filterQ = (search.value || "").trim().toLowerCase();
      applyFilter();
    };
    search.addEventListener("input", onQ);
    search.addEventListener("search", onQ);
  }

  function equalizeTakeaways() {
    var wrap = document.querySelector(".wl-features--pair");
    var boxes = wrap ? wrap.querySelectorAll(".wl-lesson") : [];
    var i, max = 0, stacked;
    for (i = 0; i < boxes.length; i++) boxes[i].style.minHeight = "";
    if (boxes.length < 2) return;
    stacked = window.matchMedia("(max-width: 639px)").matches;
    if (stacked) return;
    if (typeof CSS !== "undefined" && CSS.supports && CSS.supports("grid-template-rows", "subgrid")) return;
    for (i = 0; i < boxes.length; i++) max = Math.max(max, boxes[i].offsetHeight);
    for (i = 0; i < boxes.length; i++) boxes[i].style.minHeight = max + "px";
  }
  equalizeTakeaways();
  window.addEventListener("resize", equalizeTakeaways);
  guardFrames(document);

  function escapeHtml(str) {
    return String(str == null ? "" : str)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function escapeAttr(str) { return escapeHtml(str); }
})();
