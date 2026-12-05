/* Around the Valley: town filters, lite YouTube, map pins. Jumps are instant (no smooth scroll). */
(function () {
  "use strict";
  var root = document.querySelector("[data-around-town]");
  if (!root) return;

  var dataEl = document.getElementById("at-data");
  var data = { videos: [], shorts: [] };
  try { data = JSON.parse(dataEl ? dataEl.textContent : "{}") || data; } catch (e) { /* keep empty */ }
  var videos = Array.isArray(data.videos) ? data.videos : [];
  var shorts = Array.isArray(data.shorts) ? data.shorts : [];

  var town = "";
  var currentId = (root.getAttribute("data-featured") || "");
  var map, markers = [];

  function byTown(list) {
    if (!town) return list;
    return list.filter(function (v) { return (v.town || "") === town; });
  }
  function videoById(id) {
    for (var i = 0; i < videos.length; i++) if (videos[i].id === id) return videos[i];
    return null;
  }
  function jump(id) {
    var el = document.getElementById(id);
    if (!el) return;
    document.documentElement.style.setProperty("scroll-behavior", "auto", "important");
    if (el.scrollIntoView) el.scrollIntoView({ behavior: "auto", block: "start" });
  }

  function liteMount(host, id, title, autoplay) {
    if (!host || !id) return;
    if (autoplay) {
      host.innerHTML = "";
      var iframe = document.createElement("iframe");
      iframe.src = "https://www.youtube-nocookie.com/embed/" + encodeURIComponent(id) +
        "?autoplay=1&rel=0&modestbranding=1&playsinline=1";
      iframe.title = title || "YouTube video";
      iframe.allow = "accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share";
      iframe.allowFullscreen = true;
      iframe.setAttribute("loading", "eager");
      host.appendChild(iframe);
      return;
    }
    var btn = document.createElement("button");
    btn.type = "button";
    btn.className = "at-lite";
    btn.setAttribute("aria-label", "Play " + (title || "video"));
    btn.innerHTML = '<img src="https://i.ytimg.com/vi/' + encodeURIComponent(id) +
      '/hqdefault.jpg" alt="" width="480" height="360" loading="lazy"><span class="at-lite__play" aria-hidden="true"></span>';
    btn.addEventListener("click", function () { liteMount(host, id, title, true); });
    host.innerHTML = "";
    host.appendChild(btn);
  }

  function setFeatured(v, play) {
    var slot = document.getElementById("at-featured");
    var player = document.getElementById("at-player");
    var meta = document.getElementById("at-feature-meta");
    if (!slot || !player || !v) return;
    currentId = v.id;
    root.setAttribute("data-featured", v.id);
    liteMount(player, v.youtube_id, v.title, !!play);
    if (meta) {
      var tags = '<ul class="at-meta">' +
        (v.town ? '<li class="at-tag at-tag--' + cssTown(v.town) + '">' + esc(v.town) + "</li>" : "") +
        (v.season ? '<li class="at-tag at-tag--season">' + esc(v.season) + "</li>" : "") +
        (v.duration ? '<li class="at-tag at-tag--duration">' + esc(v.duration) + "</li>" : "") +
        (v.date_label ? '<li class="at-tag at-tag--date">' + esc(v.date_label) + "</li>" : "") +
        "</ul>";
      var desc = v.description ? '<p class="at-desc">' + esc(v.description) + "</p>" : "";
      var ch = "";
      if (v.chapters && v.chapters.length) {
        ch = '<div class="at-chapters"><h3>Chapters</h3><ul>' + v.chapters.map(function (c) {
          var href = "https://www.youtube.com/watch?v=" + encodeURIComponent(v.youtube_id) +
            (c.seconds ? "&t=" + c.seconds + "s" : "");
          return '<li><a href="' + href + '" target="_blank" rel="noopener noreferrer"><time>' +
            esc(c.time || "") + "</time> " + esc(c.title || "") + "</a></li>";
        }).join("") + "</ul></div>";
      }
      meta.innerHTML = "<h2>" + esc(v.title) + "</h2>" + tags + desc + ch;
    }
    document.querySelectorAll(".at-card[data-id]").forEach(function (card) {
      var on = card.getAttribute("data-id") === v.id;
      card.classList.toggle("is-current", on);
      if (on) card.setAttribute("aria-current", "true");
      else card.removeAttribute("aria-current");
    });
  }

  function cssTown(t) {
    return String(t || "").toLowerCase().replace(/\./g, "").replace(/\s+/g, "-");
  }
  function esc(s) {
    return String(s == null ? "" : s)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }

  function applyFilter() {
    var shown = byTown(videos);
    var cards = document.querySelectorAll(".at-card[data-town]");
    var visible = 0;
    cards.forEach(function (card) {
      var ok = !town || card.getAttribute("data-town") === town;
      card.closest("li").classList.toggle("at-hidden", !ok);
      if (ok) visible += 1;
    });
    var empty = document.getElementById("at-grid-empty");
    if (empty) empty.classList.toggle("at-hidden", visible !== 0 || videos.length === 0);
    document.querySelectorAll(".at-filter").forEach(function (btn) {
      var on = (btn.getAttribute("data-town") || "") === town;
      btn.setAttribute("aria-pressed", on ? "true" : "false");
    });
    var shortsWrap = document.getElementById("at-shorts");
    if (shortsWrap) {
      var shortCards = shortsWrap.querySelectorAll("[data-town]");
      var any = 0;
      shortCards.forEach(function (el) {
        var ok = !town || el.getAttribute("data-town") === town || !el.getAttribute("data-town");
        el.classList.toggle("at-hidden", !ok);
        if (ok) any += 1;
      });
      var shortSection = document.getElementById("at-shorts-wrap");
      if (shortSection && shorts.length) shortSection.classList.toggle("at-hidden", any === 0);
    }
    if (shown.length && (!currentId || !shown.some(function (v) { return v.id === currentId; }))) {
      setFeatured(shown[0], false);
    } else if (shown.length && currentId) {
      var cur = videoById(currentId);
      if (cur) setFeatured(cur, false);
    }
    syncMap();
  }

  document.querySelectorAll(".at-filter").forEach(function (btn) {
    btn.addEventListener("click", function () {
      town = btn.getAttribute("data-town") || "";
      applyFilter();
    });
  });

  document.querySelectorAll(".at-card[data-id]").forEach(function (card) {
    card.addEventListener("click", function () {
      var v = videoById(card.getAttribute("data-id"));
      if (!v) return;
      setFeatured(v, true);
      jump("at-featured");
    });
  });

  document.querySelectorAll("[data-lite-yt]").forEach(function (el) {
    liteMount(el, el.getAttribute("data-lite-yt"), el.getAttribute("data-lite-title") || "", false);
  });

  function syncMap() {
    if (!map || typeof L === "undefined") return;
    markers.forEach(function (m) { map.removeLayer(m); });
    markers = [];
    var shown = byTown(videos).filter(function (v) {
      return typeof v.lat === "number" && typeof v.lng === "number";
    });
    shown.forEach(function (v) {
      var icon = L.divIcon({
        className: "",
        html: '<span class="at-pin at-pin--' + cssTown(v.town) + '" aria-hidden="true"></span>',
        iconSize: [18, 18],
        iconAnchor: [9, 9]
      });
      var m = L.marker([v.lat, v.lng], { icon: icon, title: v.title || "" });
      m.bindPopup(
        '<p class="at-pop__title">' + esc(v.title) + "</p>" +
        '<p class="at-pop__meta">' + esc([v.location || "", v.town, v.season].filter(Boolean).join(" · ")) + "</p>"
      );
      m.on("click", function () {
        setFeatured(v, false);
      });
      m.addTo(map);
      markers.push(m);
    });
    if (shown.length === 1) {
      map.setView([shown[0].lat, shown[0].lng], 14, { animate: false });
    } else if (shown.length > 1) {
      var b = L.latLngBounds(shown.map(function (v) { return [v.lat, v.lng]; }));
      map.fitBounds(b, { padding: [28, 28], maxZoom: 14, animate: false });
    } else {
      map.setView([41.887, -88.308], 12, { animate: false });
    }
  }

  function initMap() {
    var el = document.getElementById("at-map");
    if (!el || typeof L === "undefined") return;
    map = L.map(el, { scrollWheelZoom: false, zoomSnap: 0.5, tap: false, keyboard: true, zoomAnimation: false });
    L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
      maxZoom: 19,
      attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
    }).addTo(map);
    map.setView([41.887, -88.308], 12, { animate: false });
    el.addEventListener("click", function () { map.scrollWheelZoom.enable(); });
    el.addEventListener("mouseleave", function () { map.scrollWheelZoom.disable(); });
    syncMap();
  }

  if (document.readyState === "complete") initMap();
  else window.addEventListener("load", initMap);
})();
