/* Words to Live By: replay earlier speeches in the featured player, and filter the archive by category or name. */
(function () {
  "use strict";
  var dataEl = document.getElementById("wl-speeches");
  var feature = document.getElementById("lesson");
  if (!dataEl || !feature) return;
  var speeches;
  try { speeches = JSON.parse(dataEl.textContent); } catch (e) { return; }
  if (!Array.isArray(speeches) || !speeches.length) return;
  var byId = {};
  speeches.forEach(function (s) { if (s && s.id) byId[s.id] = s; });
  var filterCat = "";
  var filterQ = "";

  function frameHTML(s, autoplay) {
    var title = escapeAttr(s.title || "");
    if (s.embed) {
      var src = s.embed + (autoplay ? (s.embed.indexOf("?") >= 0 ? "&" : "?") + "autoplay=1" : "");
      return '<iframe id="wl-player" src="' + escapeAttr(src) + '" title="' + title +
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

  function setCategoryLabel(s) {
    var el = feature.querySelector("[data-wl-cat-label]");
    if (!el) return;
    if (s.category) {
      el.hidden = false;
      el.textContent = s.category;
    } else {
      el.hidden = true;
      el.textContent = "";
    }
  }

  function show(id, autoplay) {
    var s = byId[id];
    if (!s) return;
    feature.setAttribute("data-wl-current", s.id);
    var frame = feature.querySelector("[data-wl-frame], .wl-frame");
    if (frame) {
      var tmp = document.createElement("div");
      if (s.embed) {
        tmp.innerHTML = '<div class="wl-frame" data-wl-frame>' + frameHTML(s, autoplay) + "</div>";
      } else {
        tmp.innerHTML = frameHTML(s, autoplay);
      }
      frame.replaceWith(tmp.firstElementChild);
    }
    var clip = feature.querySelector(".wl-clip");
    if (s.clip) {
      if (!clip) {
        clip = document.createElement("p");
        clip.className = "wl-clip";
        var after = feature.querySelector(".wl-frame, [data-wl-frame]");
        if (after && after.nextSibling) after.parentNode.insertBefore(clip, after.nextSibling);
        else feature.appendChild(clip);
      }
      clip.hidden = false;
      clip.textContent = s.clip;
    } else if (clip) {
      clip.hidden = true;
      clip.textContent = "";
    }
    var fallback = feature.querySelector(".wl-fallback");
    if (s.embed) {
      if (!fallback) {
        fallback = document.createElement("p");
        fallback.className = "wl-fallback";
        var hook = feature.querySelector(".wl-clip") || feature.querySelector(".wl-frame, [data-wl-frame]");
        if (hook && hook.nextSibling) hook.parentNode.insertBefore(fallback, hook.nextSibling);
        else feature.appendChild(fallback);
      }
      fallback.hidden = false;
      fallback.innerHTML = 'Video not showing? <a href="' + escapeAttr(s.watch) +
        '" target="_blank" rel="noopener noreferrer">Watch it on ' +
        escapeHtml(s.platform || "the original site") + "</a>.";
    } else if (fallback) {
      fallback.hidden = true;
    }
    var title = feature.querySelector("[data-wl-title]");
    if (title) title.textContent = s.title;
    var meta = feature.querySelector("[data-wl-meta]");
    if (meta) meta.innerHTML = metaHTML(s);
    var lesson = feature.querySelector("[data-wl-lesson]");
    if (lesson) lesson.textContent = s.lesson;
    setCategoryLabel(s);
    var status = feature.querySelector("[data-wl-status]");
    if (status) status.textContent = "Now playing: " + (s.title || s.name);
    renderArchive(s.id);
  }

  function cardHTML(s) {
    var label = "Play " + (s.name || s.title) + (s.date ? ", " + s.date : "");
    if (s.category) label += ", " + s.category;
    var date = s.iso
      ? '<time class="wl-card__date" datetime="' + escapeAttr(s.iso) + '">' + escapeHtml(s.date_short) + "</time>"
      : "";
    var thumb = s.thumb
      ? '<img src="' + escapeAttr(s.thumb) + '" alt="" loading="lazy" width="640" height="360">'
      : '<span class="wl-thumb__fallback" aria-hidden="true">' + escapeHtml(s.platform || "") + "</span>";
    thumb += '<span class="wl-play" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22"><path d="M8 5v14l11-7z" fill="currentColor"></path></svg></span>';
    if (s.category) thumb += '<span class="wl-cat-tag">' + escapeHtml(s.category) + "</span>";
    return '<li><a class="wl-card" href="' + escapeAttr(s.href) + '" data-wl-id="' + escapeAttr(s.id) +
      '" data-wl-cat="' + escapeAttr(s.category || "") + '" aria-label="' + escapeAttr(label) +
      '"><span class="wl-thumb">' + thumb +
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
    var filtering = !!(filterCat || filterQ);
    /* Category empties are announced by the red sidebar line; keep the archive tidy. */
    if (empty) {
      var showSearchEmpty = !!(!filterCat && filterQ && shown === 0 && cards.length);
      empty.hidden = !showSearchEmpty;
      if (showSearchEmpty) empty.textContent = "No earlier speeches match that search.";
    }
    if (section) section.hidden = shown === 0;
    updateCountLine();
  }

  function renderArchive(currentId) {
    var others = speeches.filter(function (s) { return s.id !== currentId; })
      .slice()
      .sort(function (a, b) { return (b.iso || "").localeCompare(a.iso || ""); });
    var section = document.querySelector(".wl-archive");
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
      else feature.parentNode.appendChild(section);
    }
    section.hidden = false;
    var grid = section.querySelector("[data-wl-grid]") || section.querySelector(".wl-grid");
    grid.innerHTML = others.map(cardHTML).join("");
    applyFilter();
  }

  function onActivate(ev) {
    var pill = ev.target.closest && ev.target.closest(".wl-pill[data-wl-cat], .wl-pill[data-wl-cat='']");
    if (ev.target.closest && ev.target.closest(".wl-pill")) {
      ev.preventDefault();
      var btn = ev.target.closest(".wl-pill");
      filterCat = btn.getAttribute("data-wl-cat") || "";
      var pills = document.querySelectorAll(".wl-pill");
      for (var i = 0; i < pills.length; i++) {
        pills[i].setAttribute("aria-pressed", pills[i] === btn ? "true" : "false");
      }
      applyFilter();
      return;
    }
    var card = ev.target.closest && ev.target.closest("a.wl-card[data-wl-id]");
    if (!card || !feature.contains(card) && !card.closest(".wl-archive")) return;
    var id = card.getAttribute("data-wl-id");
    if (!id || !byId[id]) return;
    ev.preventDefault();
    show(id, true);
    var t = feature.querySelector("[data-wl-title]");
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

  function escapeHtml(str) {
    return String(str == null ? "" : str)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function escapeAttr(str) { return escapeHtml(str); }
})();
