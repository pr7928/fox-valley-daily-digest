/* Words to Live By: tap an earlier speech to replay it in the featured player (same page, clip bounds kept). */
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

  function on(id) { return feature.querySelector(id); }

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
    var status = feature.querySelector("[data-wl-status]");
    if (status) status.textContent = "Now playing: " + (s.title || s.name);
    renderArchive(s.id);
  }

  function cardHTML(s) {
    var label = "Play " + (s.name || s.title) + (s.date ? ", " + s.date : "");
    var date = s.iso
      ? '<time class="wl-card__date" datetime="' + escapeAttr(s.iso) + '">' + escapeHtml(s.date_short) + "</time>"
      : "";
    var thumb = s.thumb
      ? '<img src="' + escapeAttr(s.thumb) + '" alt="" loading="lazy" width="640" height="360">'
      : '<span class="wl-thumb__fallback" aria-hidden="true">' + escapeHtml(s.platform || "") + "</span>";
    thumb += '<span class="wl-play" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22"><path d="M8 5v14l11-7z" fill="currentColor"></path></svg></span>';
    return '<li><a class="wl-card" href="' + escapeAttr(s.href) + '" data-wl-id="' + escapeAttr(s.id) +
      '" aria-label="' + escapeAttr(label) + '"><span class="wl-thumb">' + thumb +
      '</span><span class="wl-card__caption"><span class="wl-card__name">' + escapeHtml(s.name || s.title) +
      "</span>" + date + "</span></a></li>";
  }

  function renderArchive(currentId) {
    var others = speeches.filter(function (s) { return s.id !== currentId; })
      .slice()
      .sort(function (a, b) { return (b.iso || "").localeCompare(a.iso || ""); });
    var section = document.querySelector(".wl-archive");
    if (!others.length) {
      if (section) section.hidden = true;
      return;
    }
    if (!section) {
      section = document.createElement("section");
      section.className = "wl-archive";
      section.setAttribute("aria-labelledby", "wl-archive-title");
      section.innerHTML = '<h2 class="wl-section" id="wl-archive-title">Earlier Speeches</h2><ul class="wl-grid" data-wl-grid></ul>';
      var rights = document.querySelector(".wl-rights");
      if (rights) rights.parentNode.insertBefore(section, rights);
      else feature.parentNode.appendChild(section);
    }
    section.hidden = false;
    var grid = section.querySelector("[data-wl-grid]") || section.querySelector(".wl-grid");
    grid.innerHTML = others.map(cardHTML).join("");
  }

  function onActivate(ev) {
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

  function escapeHtml(str) {
    return String(str == null ? "" : str)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function escapeAttr(str) { return escapeHtml(str); }
})();
