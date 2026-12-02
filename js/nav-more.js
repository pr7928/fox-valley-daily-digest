/* Fox Valley Daily Digest: header "More" menu (site_nav.py builds the markup).
   Opens on click/tap, on hover with a mouse, and from the keyboard
   (Enter/Space/Down). Esc, an outside click, or tabbing away closes it.
   On phones the menu is part of the flat hamburger list, so this stays idle. */
(function () {
  "use strict";
  var doc = document.documentElement;
  doc.className += (doc.className ? " " : "") + "fv-nav-js";
  function init() {
    var more = document.querySelector(".nav__more");
    if (!more) return;
    var btn = more.querySelector(".nav__more-btn");
    var menu = more.querySelector(".nav__menu");
    if (!btn || !menu) return;
    var timer = null, hoverAt = 0;
    function phone() { return btn.offsetParent === null; } // button hidden in the hamburger list
    function items() {
      return Array.prototype.filter.call(menu.querySelectorAll("a"), function (a) { return a.offsetParent !== null; });
    }
    function setOpen(open) {
      clearTimeout(timer);
      if (open === more.classList.contains("is-open")) return;
      more.classList.toggle("is-open", open);
      btn.setAttribute("aria-expanded", open ? "true" : "false");
    }
    btn.addEventListener("click", function (e) {
      e.preventDefault();
      // A click right after hover-open keeps the menu open instead of closing it.
      if (more.classList.contains("is-open") && Date.now() - hoverAt < 600) return;
      setOpen(!more.classList.contains("is-open"));
    });
    btn.addEventListener("keydown", function (e) {
      if (e.key === "ArrowDown" || e.key === "Down") {
        e.preventDefault();
        setOpen(true);
        var list = items();
        if (list[0]) list[0].focus();
      }
    });
    menu.addEventListener("keydown", function (e) {
      var list = items(), i = list.indexOf(document.activeElement);
      if (e.key === "ArrowDown" || e.key === "Down") { e.preventDefault(); if (list.length) list[(i + 1) % list.length].focus(); }
      else if (e.key === "ArrowUp" || e.key === "Up") { e.preventDefault(); if (i <= 0) btn.focus(); else list[i - 1].focus(); }
      else if (e.key === "Home") { e.preventDefault(); if (list[0]) list[0].focus(); }
      else if (e.key === "End") { e.preventDefault(); if (list.length) list[list.length - 1].focus(); }
    });
    document.addEventListener("keydown", function (e) {
      if ((e.key === "Escape" || e.key === "Esc") && more.classList.contains("is-open")) {
        setOpen(false);
        btn.focus();
      }
    });
    document.addEventListener("click", function (e) {
      if (!more.contains(e.target)) setOpen(false);
    });
    more.addEventListener("focusout", function (e) {
      var to = e.relatedTarget;
      if (to && !more.contains(to)) setOpen(false);
    });
    // Hover opens on mouse-driven desktops only; touch taps use the click above.
    var hover = window.matchMedia && window.matchMedia("(hover: hover) and (pointer: fine)");
    more.addEventListener("mouseenter", function () {
      if (hover && hover.matches && !phone()) {
        clearTimeout(timer);
        if (!more.classList.contains("is-open")) hoverAt = Date.now();
        setOpen(true);
      }
    });
    more.addEventListener("mouseleave", function () {
      if (hover && hover.matches && !phone()) {
        clearTimeout(timer);
        timer = setTimeout(function () { setOpen(false); }, 220);
      }
    });
    menu.addEventListener("click", function (e) {
      if (e.target.closest && e.target.closest("a")) setOpen(false);
    });
    window.addEventListener("resize", function () { if (phone()) setOpen(false); });
  }
  // Standalone pages (newsletter signup/archive) have no section.js, so run the
  // phone hamburger here. Regular pages are left to section.js / main.js.
  function standaloneToggle() {
    var toggle = document.querySelector(".nav-toggle[data-nav-standalone]");
    var nav = toggle && toggle.closest(".nav");
    if (!nav) return;
    var close = function () { nav.classList.remove("is-open"); toggle.setAttribute("aria-expanded", "false"); };
    toggle.addEventListener("click", function () {
      var open = toggle.getAttribute("aria-expanded") === "true";
      toggle.setAttribute("aria-expanded", String(!open));
      nav.classList.toggle("is-open", !open);
    });
    document.addEventListener("keydown", function (e) { if (e.key === "Escape") close(); });
  }
  function initHeaderSearch() {
    var form = document.querySelector("[data-nav-search]");
    if (!form) return;
    var toggle = form.querySelector(".nav-search__toggle");
    var closeBtn = form.querySelector(".nav-search__close");
    var input = form.querySelector("input[name='q']");
    var ham = document.querySelector("#nav-toggle");
    function isIconMode() {
      return !!(toggle && toggle.offsetParent !== null);
    }
    function setOpen(open) {
      form.classList.toggle("is-open", open);
      if (toggle) toggle.setAttribute("aria-expanded", open ? "true" : "false");
      if (open && input) {
        try { input.focus(); } catch (e) {}
      }
    }
    if (toggle) {
      toggle.addEventListener("click", function (e) {
        e.preventDefault();
        setOpen(!form.classList.contains("is-open"));
      });
    }
    if (closeBtn) {
      closeBtn.addEventListener("click", function (e) {
        e.preventDefault();
        setOpen(false);
        if (toggle) toggle.focus();
      });
    }
    document.addEventListener("keydown", function (e) {
      if ((e.key === "Escape" || e.key === "Esc") && form.classList.contains("is-open")) {
        setOpen(false);
        if (toggle && isIconMode()) toggle.focus();
      }
    });
    document.addEventListener("click", function (e) {
      if (isIconMode() && form.classList.contains("is-open") && !form.contains(e.target)) setOpen(false);
    });
    if (ham) ham.addEventListener("click", function () { setOpen(false); });
    window.addEventListener("resize", function () { if (!isIconMode()) setOpen(false); });
  }
  function boot() { init(); standaloneToggle(); initHeaderSearch(); }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
})();
