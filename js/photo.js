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
    function fail(msg) {
      err.hidden = false;
      err.textContent = msg;
      err.scrollIntoView({ block: "center", behavior: "smooth" });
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
      btn.textContent = "Uploading…";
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

/* Homepage Reader Snapshots: cycle through every approved gallery photo.
   Metadata is embedded; images are loaded only when a slide is shown. */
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

  function shuffleTail(items) {
    var i, j, t;
    for (i = items.length - 1; i > 0; i--) {
      j = 1 + Math.floor(Math.random() * i);
      t = items[i];
      items[i] = items[j];
      items[j] = t;
    }
    return items;
  }

  function orderFrom(photos, startIso) {
    var start = null;
    var rest = [];
    var i;
    for (i = 0; i < photos.length; i++) {
      if (!start && photos[i].iso === startIso) start = photos[i];
      else rest.push(photos[i]);
    }
    shuffleTail(rest);
    return start ? [start].concat(rest) : rest;
  }

  function pictureHTML(p) {
    var iso = esc(p.iso);
    return '<picture><source type="image/webp" srcset="images/reader/' + iso + '-960.webp 960w" sizes="' + SIZES + '">'
      + '<img src="images/reader/' + iso + '-1600.jpg" srcset="images/reader/' + iso + '-480.jpg 480w, images/reader/' + iso + '-1600.jpg 1600w" sizes="' + SIZES + '" '
      + 'width="' + (p.w || 1600) + '" height="' + (p.h || 1067) + '" alt="' + esc(p.alt || p.caption || "") + '" decoding="async"></picture>';
  }

  function preload(p) {
    if (!p || !p.iso) return;
    var webp = new Image();
    webp.src = "images/reader/" + p.iso + "-960.webp";
    var jpg = new Image();
    jpg.src = "images/reader/" + p.iso + "-1600.jpg";
  }

  function enhanceRotator(section) {
    var dataEl = section.querySelector("#rp-home-data");
    var figure = section.querySelector("[data-rp-figure]");
    var media = section.querySelector(".rp-card__media");
    var prevBtn = section.querySelector(".rp-home__prev");
    var nextBtn = section.querySelector(".rp-home__next");
    var toggle = section.querySelector(".rp-home__toggle");
    var status = section.querySelector(".rp-home__status");
    var meta = section.querySelector(".rp-card__meta time") || section.querySelector(".rp-card__meta");
    var caption = section.querySelector(".rp-card__caption");
    var credit = section.querySelector(".rp-card__credit");
    if (!dataEl || !figure || !media || !prevBtn || !nextBtn) return;
    var photos;
    try { photos = JSON.parse(dataEl.textContent || "[]"); } catch (e) { return; }
    if (!photos || photos.length < 2) return;

    var currentIso = (media.getAttribute("href") || "").replace(/^.*#photo-/, "");
    var slides = orderFrom(photos, currentIso);
    var index = 0;
    var timer = null;
    var manualPause = false;
    var holdPause = false;
    var quiet = reduceMotion();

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
      index = (i + slides.length) % slides.length;
      var p = slides[index];
      var html = pictureHTML(p);
      function apply() {
        media.innerHTML = html;
        media.setAttribute("href", p.href || ("photos/#photo-" + p.iso));
        media.setAttribute("aria-label", "Open the photo in the Photo Gallery: " + (p.caption || ""));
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
        preload(slides[(index + 1) % slides.length]);
      }
      if (!user && !quiet && media.classList) {
        media.classList.add("is-swap");
        window.setTimeout(apply, 160);
      } else {
        apply();
      }
    }

    function stop() {
      if (timer) { window.clearInterval(timer); timer = null; }
    }

    function start() {
      stop();
      if (quiet || manualPause || holdPause || slides.length < 2) return;
      timer = window.setInterval(function () {
        var next = index + 1;
        if (next >= slides.length) {
          slides = orderFrom(photos, slides[index].iso);
          show(1, false);
        } else {
          show(next, false);
        }
      }, INTERVAL);
    }

    function hold(on) {
      holdPause = !!on;
      if (holdPause) stop();
      else start();
    }

    prevBtn.addEventListener("click", function () { show(index - 1, true); start(); });
    nextBtn.addEventListener("click", function () { show(index + 1, true); start(); });
    if (toggle) {
      toggle.addEventListener("click", function () {
        manualPause = !manualPause;
        setToggle(manualPause);
        if (manualPause) stop();
        else start();
      });
    }
    section.addEventListener("mouseenter", function () { hold(true); });
    section.addEventListener("mouseleave", function () { hold(false); });
    section.addEventListener("focusin", function () { hold(true); });
    section.addEventListener("focusout", function (event) {
      if (!section.contains(event.relatedTarget)) hold(false);
    });
    section.addEventListener("touchstart", function () { hold(true); }, { passive: true });
    section.addEventListener("touchend", function () {
      window.setTimeout(function () { hold(false); }, 1500);
    }, { passive: true });
    section.addEventListener("keydown", function (event) {
      if (event.key === "ArrowLeft") { event.preventDefault(); show(index - 1, true); start(); }
      else if (event.key === "ArrowRight") { event.preventDefault(); show(index + 1, true); start(); }
    });
    if (window.matchMedia) {
      var mq = window.matchMedia("(prefers-reduced-motion: reduce)");
      var onChange = function () {
        quiet = !!mq.matches;
        if (quiet) { stop(); setToggle(true); }
        else if (!manualPause) { setToggle(false); start(); }
      };
      if (mq.addEventListener) mq.addEventListener("change", onChange);
      else if (mq.addListener) mq.addListener(onChange);
    }
    setToggle(quiet || manualPause);
    preload(slides[1]);
    if (!quiet) start();
  }

  ready(function () {
    var section = document.querySelector(".rp-home[data-rp-rotator]");
    if (section) enhanceRotator(section);
  });
})();
