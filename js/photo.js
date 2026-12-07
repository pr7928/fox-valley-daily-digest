/* Fox Valley Daily Digest — Reader Photo submit form and share buttons (progressive enhancement).
   The form works without this file: POST to /api/photo.php, then /photo/?sent=1#thanks.
   Picture of the Week voting is retired; #potw redirects to /photos/#contest. */
(function () {
  var MAX = 10 * 1024 * 1024;
  // Retired Picture of the Week (#potw and old newsletter campaign) → Photo of the Month.
  if (location.hash === "#potw" || /(?:^|[?&])utm_campaign=picture-of-the-week(?:&|$)/.test(location.search)) {
    location.replace("/photos/#contest");
    return;
  }
  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }
  function showThanks(form, thanks, message) {
    form.hidden = true;
    thanks.classList.add("is-shown");
    if (message) {
      var m = thanks.querySelector("[data-rp-message]");
      if (m) m.textContent = message;
    }
    try { thanks.focus({ preventScroll: false }); } catch (e) { thanks.focus(); }
  }
  function enhanceForm(form) {
    var wrap = form.closest(".rp-form-wrap");
    var thanks = wrap && wrap.querySelector(".rp-thanks");
    var err = form.querySelector(".rp-error");
    var file = form.querySelector("input[type=file]");
    var preview = form.querySelector(".rp-preview");
    var url = null;
    // People & Community needs the consent box; the other categories hide it.
    var catSel = form.querySelector("#rp-category");
    var consent = form.querySelector("[data-people-consent]");
    if (catSel && consent) {
      var box = consent.querySelector("input[type=checkbox]");
      var syncConsent = function () {
        var people = catSel.value === "people";
        consent.hidden = !people;
        if (box) { box.required = people; if (!people) box.checked = false; }
      };
      catSel.addEventListener("change", syncConsent);
      syncConsent();
    }
    function fail(msg) {
      err.hidden = false;
      err.textContent = msg;
      err.scrollIntoView({ block: "center", behavior: "auto" });
    }
    if (file) {
      file.addEventListener("change", function () {
        err.hidden = true;
        var f = file.files && file.files[0];
        if (!f) { preview.hidden = true; return; }
        if (f.size > MAX) { fail("That photo is larger than 10 MB. Please choose a smaller one."); file.value = ""; preview.hidden = true; return; }
        if (f.type && !/^image\//.test(f.type)) { fail("That file isn’t a photo. Please choose a JPEG, PNG, or HEIC image."); file.value = ""; return; }
        if (url && window.URL) URL.revokeObjectURL(url);
        if (window.URL && /jpe?g|png|webp|gif/i.test(f.type || "")) {
          url = URL.createObjectURL(f);
          preview.querySelector("img").src = url;
          preview.hidden = false;
        } else {
          preview.hidden = true; // HEIC usually can't be previewed in the browser; the server converts it
        }
      });
    }
    if (/[?&]sent=1(?:&|$)/.test(location.search) && thanks) {
      showThanks(form, thanks);
    }
    if (!window.fetch || !window.FormData || !thanks) return;
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      err.hidden = true;
      if (!form.checkValidity || form.checkValidity()) {
        var f = file && file.files && file.files[0];
        if (f && f.size > MAX) { fail("That photo is larger than 10 MB. Please choose a smaller one."); return; }
      } else {
        if (form.reportValidity) form.reportValidity();
        return;
      }
      var btn = form.querySelector("[type=submit]");
      var label = btn.textContent;
      btn.disabled = true;
      btn.textContent = "Submitting…";
      fetch(form.getAttribute("action"), {
        method: "POST",
        body: new FormData(form),
        credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
      })
        .then(function (res) {
          return res.json().then(function (d) { return { ok: res.ok && d && d.ok, message: (d && d.message) || "" }; },
            function () { return { ok: false, message: res.status === 413 ? "That photo is too large. Please send one under 10 MB." : "" }; });
        })
        .then(function (r) {
          if (r.ok) { form.reset(); if (preview) preview.hidden = true; showThanks(form, thanks, r.message); return; }
          btn.disabled = false;
          btn.textContent = label;
          fail(r.message || "Something went wrong. Please try again.");
        })
        .catch(function () {
          btn.disabled = false;
          btn.textContent = label;
          fail("We couldn’t reach the server. Check your connection and try again.");
        });
    });
  }

  function enhanceShare() {
    var native = document.querySelectorAll("[data-share-url]");
    for (var i = 0; i < native.length; i++) {
      (function (b) {
        if (!navigator.share) return;
        b.hidden = false;
        b.addEventListener("click", function () {
          navigator.share({ title: document.title, text: b.getAttribute("data-share-text"), url: b.getAttribute("data-share-url") }).catch(function () {});
        });
      })(native[i]);
    }
    var copies = document.querySelectorAll("[data-copy-url]");
    for (var j = 0; j < copies.length; j++) {
      (function (b) {
        b.addEventListener("click", function () {
          var u = b.getAttribute("data-copy-url");
          var msg = b.parentNode.querySelector(".rp-share__msg");
          function done() { if (msg) msg.textContent = "Link copied"; }
          if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(u).then(done, function () { window.prompt("Copy this link:", u); });
          else window.prompt("Copy this link:", u);
        });
      })(copies[j]);
    }
  }
  ready(function () {
    var forms = document.querySelectorAll(".rp-form");
    for (var i = 0; i < forms.length; i++) enhanceForm(forms[i]);
    enhanceShare();
  });
})();

/* Homepage Reader Snapshots and /photo/ featured slideshow: cycle through
   every approved gallery photo in gallery order, once every 6.5 seconds,
   then wrap to the first. Metadata is embedded; images are loaded only
   when a slide is shown.

   Autoplay ALWAYS runs from page load: one steady 6.5 second tick that is
   never cleared. At each tick the slideshow advances unless the reader
   pressed Pause, the tab is hidden, or the photo is completely off screen
   (checked live with getBoundingClientRect, so it does not depend on
   IntersectionObserver, scrolling, focus or pageshow events firing).
   prefers-reduced-motion (Reduce Motion on iPhone/Mac) does NOT stop the
   slideshow (Paul wants it to keep rotating); it only swaps the picture
   instantly instead of with a short fade. */
(function () {
  var INTERVAL = 6500;
  var SIZES = "(max-width: 1023px) 94vw, 816px";

  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }

  function reduceMotion() {
    return !!(window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches);
  }

  function esc(value) {
    return String(value == null ? "" : value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function pictureHTML(p, base, sizes) {
    var stem = esc(p.img || p.iso);
    var dir = base + "images/reader/";
    var q = p.v ? "?v=" + esc(p.v) : "";
    return '<picture><source type="image/webp" srcset="' + dir + stem + '-960.webp' + q + ' 960w" sizes="' + sizes + '">'
      + '<img src="' + dir + stem + '-1600.jpg' + q + '" srcset="' + dir + stem + '-480.jpg' + q + ' 480w, ' + dir + stem + '-1600.jpg' + q + ' 1600w" sizes="' + sizes + '" '
      + 'width="' + (p.w || 1600) + '" height="' + (p.h || 1067) + '" alt="' + esc(p.alt || p.caption || "") + '" decoding="async"></picture>';
  }

  function preload(p, base) {
    if (!p || !(p.img || p.iso)) return;
    var stem = p.img || p.iso;
    var q = p.v ? "?v=" + p.v : "";
    var webp = new Image();
    webp.src = base + "images/reader/" + stem + "-960.webp" + q;
    var jpg = new Image();
    jpg.src = base + "images/reader/" + stem + "-1600.jpg" + q;
  }

  function updateShare(section, p) {
    if (!p.url) return;
    var u = encodeURIComponent(p.url), t = encodeURIComponent(p.share_text || p.caption || "");
    var btns = section.querySelectorAll(".rp-share__btn");
    for (var k = 0; k < btns.length; k++) {
      var b = btns[k];
      if (b.hasAttribute("data-share-url")) { b.setAttribute("data-share-url", p.url); b.setAttribute("data-share-text", p.share_text || ""); }
      if (b.hasAttribute("data-copy-url")) b.setAttribute("data-copy-url", p.url);
      var h = b.getAttribute("href") || "";
      if (h.indexOf("facebook.com/sharer") > -1) b.setAttribute("href", "https://www.facebook.com/sharer/sharer.php?u=" + u);
      else if (h.indexOf("twitter.com/intent") > -1) b.setAttribute("href", "https://twitter.com/intent/tweet?url=" + u + "&text=" + t);
    }
  }

  function anyPixelVisible(el) {
    if (!el || !el.getBoundingClientRect) return false;
    var r = el.getBoundingClientRect();
    if (!r || r.width <= 0 || r.height <= 0) return false;
    var vh = window.innerHeight || document.documentElement.clientHeight || 0;
    var vw = window.innerWidth || document.documentElement.clientWidth || 0;
    return r.bottom > 0 && r.right > 0 && r.top < vh && r.left < vw;
  }

  function enhanceRotator(section) {
    var dataEl = section.querySelector("#rp-home-data, [data-rp-slides]");
    var figure = section.querySelector("[data-rp-figure]");
    var media = section.querySelector(".rp-card__media, .rp-feature__media");
    var base = section.getAttribute("data-rp-base") || "";
    var sizes = section.getAttribute("data-rp-sizes") || SIZES;
    var isLink = media && media.tagName === "A";
    var prevBtn = section.querySelector(".rp-home__prev");
    var nextBtn = section.querySelector(".rp-home__next");
    var toggle = section.querySelector(".rp-home__toggle");
    var status = section.querySelector(".rp-home__status");
    var meta = section.querySelector(".rp-card__meta time") || section.querySelector(".rp-card__meta");
    var caption = section.querySelector(".rp-card__caption, .rp-feature__caption");
    var credit = section.querySelector(".rp-card__credit");
    if (!dataEl || !figure || !media || !prevBtn || !nextBtn) return;
    var photos;
    try { photos = JSON.parse(dataEl.textContent || "[]"); } catch (e) { return; }
    if (!photos || photos.length < 2) return;

    var currentIso = isLink ? (media.getAttribute("href") || "").replace(/^.*#photo-/, "") : (figure.id || "").replace(/^photo-/, "");
    var slides = photos.slice();
    var index = 0;
    var i;
    for (i = 0; i < slides.length; i++) {
      if (slides[i].iso === currentIso) { index = i; break; }
    }
    var timer = null;
    var fadeTimer = null;
    var manualPause = false;
    var quiet = reduceMotion(); // only removes the fade; never stops autoplay

    function setToggle(paused) {
      if (!toggle) return;
      var pauseIcon = toggle.querySelector(".rp-home__icon-pause");
      var playIcon = toggle.querySelector(".rp-home__icon-play");
      toggle.setAttribute("aria-pressed", paused ? "true" : "false");
      toggle.setAttribute("aria-label", paused ? "Play slideshow" : "Pause slideshow");
      if (pauseIcon) pauseIcon.hidden = !!paused;
      if (playIcon) playIcon.hidden = !paused;
    }

    function show(i, user) {
      if (fadeTimer) { window.clearTimeout(fadeTimer); fadeTimer = null; }
      index = (i + slides.length) % slides.length;
      var p = slides[index];
      var html = pictureHTML(p, base, sizes);
      function apply() {
        fadeTimer = null;
        media.innerHTML = html;
        if (isLink) {
          media.setAttribute("href", p.href || ("photos/#photo-" + p.iso));
          media.setAttribute("aria-label", "Open the photo in the Photo Gallery: " + (p.caption || ""));
        }
        updateShare(section, p);
        figure.classList.toggle("rp-portrait", !!p.portrait);
        if (meta) {
          if (meta.tagName === "TIME") {
            if (p.day) meta.setAttribute("datetime", p.day);
            meta.textContent = p.meta || "";
          } else {
            meta.innerHTML = p.day ? '<time datetime="' + esc(p.day) + '">' + esc(p.meta || "") + "</time>" : esc(p.meta || "");
          }
        }
        if (caption) caption.textContent = p.caption || "";
        if (credit) credit.innerHTML = p.credit_html || "";
        if (status) status.textContent = "Photo " + (index + 1) + " of " + slides.length;
        media.classList.remove("is-swap");
        preload(slides[(index + 1) % slides.length], base);
      }
      if (!user && !quiet && media.classList) {
        media.classList.add("is-swap");
        fadeTimer = window.setTimeout(apply, 160);
      } else {
        apply();
      }
    }

    // One steady interval for the life of the page. Never cleared, so no event
    // quirk (IntersectionObserver, bfcache, focus, reduced motion) can leave it stopped.
    function tick() {
      if (manualPause || document.hidden || slides.length < 2) return;
      if (!anyPixelVisible(media) && !anyPixelVisible(section)) return;
      show(index + 1, false);
    }
    function start() {
      if (!timer) timer = window.setInterval(tick, INTERVAL);
    }
    function syncView() { start(); }

    prevBtn.addEventListener("click", function () { show(index - 1, true); start(); });
    nextBtn.addEventListener("click", function () { show(index + 1, true); start(); });
    if (toggle) {
      toggle.addEventListener("click", function () {
        manualPause = !manualPause;
        setToggle(manualPause);
        start();
      });
    }
    section.addEventListener("keydown", function (event) {
      if (event.key === "ArrowLeft") { event.preventDefault(); show(index - 1, true); start(); }
      else if (event.key === "ArrowRight") { event.preventDefault(); show(index + 1, true); start(); }
    });
    if (window.matchMedia) {
      var mq = window.matchMedia("(prefers-reduced-motion: reduce)");
      var onChange = function () { quiet = !!mq.matches; };
      if (mq.addEventListener) mq.addEventListener("change", onChange);
      else if (mq.addListener) mq.addListener(onChange);
    }
    document.addEventListener("visibilitychange", function () {
      if (!document.hidden) syncView();
    });
    window.addEventListener("pageshow", function () { syncView(); });
    window.addEventListener("focus", function () { syncView(); });
    setToggle(manualPause);
    preload(slides[(index + 1) % slides.length], base);
    syncView();
  }

  ready(function () {
    var sections = document.querySelectorAll("[data-rp-rotator]");
    for (var n = 0; n < sections.length; n++) {
      try { enhanceRotator(sections[n]); }
      catch (err) {
        if (window.console && console.warn) console.warn("photo rotator failed to start", err);
      }
    }
  });
})();
