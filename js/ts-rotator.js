/* Homepage Today's Top Stories — Bottom-2 Rotating Feature Cards
 * Config: data/top-stories-rotating.json (with inline #ts-rotator-config fallback)
 * Guardrails: 9s interval, 4.5s stagger on Card 4, smooth subtle fade, fixed height (0 CLS),
 * auto-pause on hover, keyboard focus, touch, and hidden tab. With prefers-reduced-motion: reduce,
 * cards still auto-rotate every 9s (4.5s stagger on Card 4) using a plain instant swap instead of a fade.
 */
(function () {
  "use strict";

  var CONFIG_URL = "data/top-stories-rotating.json?v=20261223-tsrotate";
  var DEFAULT_INTERVAL = 9000;
  var TOUCH_PAUSE_MS = 12000;
  var FADE_SWAP_MS = 170;

  var cards = Array.prototype.slice.call(
    document.querySelectorAll(".top-stories .ts-card--rotating[data-ts-rotator]")
  );
  if (!cards.length) return;

  var reducedMotionMql = window.matchMedia
    ? window.matchMedia("(prefers-reduced-motion: reduce)")
    : null;

  function isReducedMotion() {
    return !!(reducedMotionMql && reducedMotionMql.matches);
  }

  function readInlineConfig() {
    var el = document.getElementById("ts-rotator-config");
    if (!el) return null;
    try {
      return JSON.parse(el.textContent || "");
    } catch (_) {
      return null;
    }
  }

  function preloadImages(slides) {
    for (var i = 1; i < slides.length; i++) {
      if (slides[i] && slides[i].image) {
        var img = new Image();
        img.src = slides[i].image;
      }
    }
  }

  function renderSlideIntoCard(card, slide, idx) {
    card.setAttribute("data-ts-index", String(idx));
    var slideHold = Number(slide.holdMs);
    if (slideHold > 0) card.setAttribute("data-hold-ms", String(slideHold));
    else card.removeAttribute("data-hold-ms");
    card.style.setProperty("--city", slide.cityColor || "#0B3D5C");
    card.style.setProperty("--accent", slide.accent || "#E8762D");

    var img = card.querySelector(".ts-card__media img");
    if (img) {
      img.src = slide.image;
      img.alt = slide.imageAlt || "";
    }

    var cityEl = card.querySelector(".ts-card__city");
    if (cityEl) cityEl.textContent = slide.city || "Fox Valley";

    var secEl = card.querySelector(".ts-card__section");
    if (secEl) secEl.textContent = slide.section || "";

    var linkEl = card.querySelector(".ts-card__link");
    if (linkEl) {
      linkEl.setAttribute("href", slide.href);
      linkEl.textContent = slide.title;
    }

    var foot = card.querySelector(".ts-card__foot");
    if (foot) {
      foot.innerHTML = "";
      if (slide.dateIso) {
        var t = document.createElement("time");
        t.setAttribute("datetime", slide.dateIso);
        t.textContent = slide.dateLabel || slide.dateIso;
        foot.appendChild(t);
      } else if (slide.dateLabel) {
        var span = document.createElement("span");
        span.className = "ts-card__evergreen";
        span.textContent = slide.dateLabel;
        foot.appendChild(span);
      }

      var more = document.createElement("a");
      more.className = "ts-card__more";
      more.setAttribute("href", slide.href);
      more.textContent = slide.ctaLabel || "Full story";
      foot.appendChild(more);

      if (slide.creditLabel && slide.creditHref) {
        var cred = document.createElement("a");
        cred.className = "ts-card__credit";
        cred.setAttribute("href", slide.creditHref);
        cred.setAttribute("rel", "noopener noreferrer");
        cred.setAttribute("target", "_blank");
        cred.textContent = slide.creditLabel;
        foot.appendChild(cred);
      }
    }

    var dots = card.querySelectorAll(".ts-rotator__dot");
    for (var d = 0; d < dots.length; d++) {
      var active = d === idx;
      if (active) {
        dots[d].setAttribute("aria-current", "true");
        dots[d].setAttribute("aria-selected", "true");
      } else {
        dots[d].removeAttribute("aria-current");
        dots[d].setAttribute("aria-selected", "false");
      }
    }
  }

  function initCard(card, slotCfg, intervalMs) {
    var slides = (slotCfg && slotCfg.slides) || [];
    if (slides.length < 2) return;

    var idx = 0;
    var timer = null;
    var fadeTimer = null;
    var touchTimer = null;
    var hasAdvancedOnce = false;
    var staggerMs =
      typeof slotCfg.staggerMs === "number"
        ? slotCfg.staggerMs
        : Number(card.getAttribute("data-ts-stagger")) || 0;

    var state = {
      hover: false,
      focus: false,
      touch: false,
      hidden: !!document.hidden,
      reduced: isReducedMotion(),
    };

    function isPaused() {
      return state.hover || state.focus || state.touch || state.hidden;
    }

    function syncPausedAttr() {
      card.setAttribute("data-ts-paused", isPaused() ? "true" : "false");
    }

    function clearAdvanceTimer() {
      if (timer !== null) {
        clearTimeout(timer);
        timer = null;
      }
    }

    // Optional per-slide hold (Dec 26, 2026): a slide may set "holdMs" in
    // data/top-stories-rotating.json. While that slide is showing, the card waits holdMs
    // before auto-advancing (e.g. the Town History infographics slide holds 30 s).
    // Slides without holdMs keep the normal interval / first-advance stagger.
    function activeHoldMs() {
      var s = slides[idx] || {};
      var h = Number(s.holdMs);
      return h > 0 ? h : 0;
    }

    function syncHoldAttr() {
      var h = activeHoldMs();
      if (h > 0) card.setAttribute("data-hold-ms", String(h));
      else card.removeAttribute("data-hold-ms");
    }

    function scheduleNext(customDelay) {
      clearAdvanceTimer();
      syncPausedAttr();
      syncHoldAttr();
      if (isPaused()) return;
      var hold = activeHoldMs();
      var delay =
        hold > 0
          ? hold
          : typeof customDelay === "number"
          ? customDelay
          : !hasAdvancedOnce && staggerMs > 0
          ? staggerMs
          : intervalMs;
      timer = setTimeout(function () {
        timer = null;
        hasAdvancedOnce = true;
        if (isPaused()) {
          syncPausedAttr();
          return;
        }
        goTo((idx + 1) % slides.length, false);
        scheduleNext();
      }, delay);
    }

    function goTo(nextIdx, fromUser) {
      nextIdx = ((nextIdx % slides.length) + slides.length) % slides.length;
      if (nextIdx === idx) return;
      idx = nextIdx;
      if (fadeTimer !== null) {
        clearTimeout(fadeTimer);
        fadeTimer = null;
      }
      if (state.reduced) {
        card.classList.remove("is-fading");
        renderSlideIntoCard(card, slides[idx], idx);
      } else {
        card.classList.add("is-fading");
        fadeTimer = setTimeout(function () {
          fadeTimer = null;
          renderSlideIntoCard(card, slides[idx], idx);
          requestAnimationFrame(function () {
            card.classList.remove("is-fading");
          });
        }, FADE_SWAP_MS);
      }
      if (fromUser) {
        hasAdvancedOnce = true;
        scheduleNext(intervalMs);
      }
    }

    // Wire prev/next arrows and dots with stopPropagation + preventDefault
    var prevBtn = card.querySelector("[data-ts-prev]");
    var nextBtn = card.querySelector("[data-ts-next]");
    var dotBtns = card.querySelectorAll(".ts-rotator__dot");

    if (prevBtn) {
      prevBtn.addEventListener("click", function (e) {
        e.preventDefault();
        e.stopPropagation();
        goTo(idx - 1, true);
      });
    }
    if (nextBtn) {
      nextBtn.addEventListener("click", function (e) {
        e.preventDefault();
        e.stopPropagation();
        goTo(idx + 1, true);
      });
    }
    for (var i = 0; i < dotBtns.length; i++) {
      (function (dotIndex) {
        dotBtns[dotIndex].addEventListener("click", function (e) {
          e.preventDefault();
          e.stopPropagation();
          goTo(dotIndex, true);
        });
      })(i);
    }

    // Guardrail 1: Pause on mouse hover
    card.addEventListener("mouseenter", function () {
      state.hover = true;
      clearAdvanceTimer();
      syncPausedAttr();
    });
    card.addEventListener("mouseleave", function () {
      state.hover = false;
      scheduleNext(intervalMs);
    });

    // Guardrail 2: Pause on keyboard focus inside card
    card.addEventListener("focusin", function () {
      state.focus = true;
      clearAdvanceTimer();
      syncPausedAttr();
    });
    card.addEventListener("focusout", function (e) {
      if (e.relatedTarget && card.contains(e.relatedTarget)) return;
      state.focus = false;
      scheduleNext(intervalMs);
    });

    // Guardrail 3: Pause on touch interaction
    card.addEventListener(
      "touchstart",
      function () {
        state.touch = true;
        clearAdvanceTimer();
        syncPausedAttr();
        if (touchTimer !== null) clearTimeout(touchTimer);
        touchTimer = setTimeout(function () {
          touchTimer = null;
          state.touch = false;
          scheduleNext(intervalMs);
        }, TOUCH_PAUSE_MS);
      },
      { passive: true }
    );
    document.addEventListener(
      "touchstart",
      function (e) {
        if (!state.touch) return;
        if (!card.contains(e.target)) {
          if (touchTimer !== null) {
            clearTimeout(touchTimer);
            touchTimer = null;
          }
          state.touch = false;
          scheduleNext(intervalMs);
        }
      },
      { passive: true }
    );

    // Guardrail 4: Pause when tab is hidden
    document.addEventListener("visibilitychange", function () {
      state.hidden = !!document.hidden;
      if (state.hidden) {
        clearAdvanceTimer();
        syncPausedAttr();
      } else {
        scheduleNext(intervalMs);
      }
    });

    // Guardrail 5: Respect prefers-reduced-motion dynamically
    if (reducedMotionMql) {
      var onMotionChange = function () {
        state.reduced = isReducedMotion();
        // Reduced motion keeps auto-rotation; only the fade is dropped (goTo does an instant swap).
        if (state.reduced) card.classList.remove("is-fading");
        if (timer === null && !isPaused()) scheduleNext(intervalMs);
        syncPausedAttr();
      };
      if (reducedMotionMql.addEventListener) {
        reducedMotionMql.addEventListener("change", onMotionChange);
      } else if (reducedMotionMql.addListener) {
        reducedMotionMql.addListener(onMotionChange);
      }
    }

    card.setAttribute("data-ts-index", "0");
    preloadImages(slides);
    scheduleNext();
  }

  function boot(cfg) {
    if (!cfg || !cfg.slots) return;
    var intervalMs = Number(cfg.intervalMs) || DEFAULT_INTERVAL;
    for (var i = 0; i < cards.length; i++) {
      var key = cards[i].getAttribute("data-ts-rotator");
      if (key && cfg.slots[key]) {
        initCard(cards[i], cfg.slots[key], intervalMs);
      }
    }
  }

  if (typeof fetch === "function") {
    fetch(CONFIG_URL, { credentials: "same-origin" })
      .then(function (r) {
        if (!r.ok) throw new Error("HTTP " + r.status);
        return r.json();
      })
      .then(boot)
      .catch(function () {
        var fallback = readInlineConfig();
        if (fallback) boot(fallback);
      });
  } else {
    var fallback = readInlineConfig();
    if (fallback) boot(fallback);
  }
})();
