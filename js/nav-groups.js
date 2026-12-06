/* Grouped "More" menu (site_nav.NAV_STYLE = "grouped"); replaces js/nav-more.js.
   Instant open and close. Desktop (>= 900px): the More button toggles the column panel.
   Phone (< 900px): the hamburger (js/main.js or section.js) shows fold-out groups, one open at a time.
   Esc, an outside click or tabbing away closes the panel; focus returns to the button. Also runs the
   header Search the Digest control and the hamburger for standalone pages, as nav-more.js did. */
(function () {
  "use strict";
  var doc = document.documentElement;
  if (doc.className.indexOf("fv-nav-js") === -1) doc.className += (doc.className ? " " : "") + "fv-nav-js";
  var mq = window.matchMedia ? window.matchMedia("(max-width: 899.98px)") : null;
  function phone() { return !!(mq && mq.matches); }

  function groups() { return Array.prototype.slice.call(document.querySelectorAll(".nav__group")); }
  function setGroup(g, open) {
    var b = g.querySelector(".nav__group-btn");
    g.classList.toggle("is-open", open);
    if (b) b.setAttribute("aria-expanded", open ? "true" : "false");
  }
  function collapseGroups(except) { groups().forEach(function (g) { if (g !== except) setGroup(g, false); }); }
  // Desktop: every list is visible and the headings are plain labels (not buttons). Phone: headings are buttons.
  function syncGroups() {
    var onPhone = phone();
    groups().forEach(function (g) {
      var b = g.querySelector(".nav__group-btn");
      if (!b) return;
      if (onPhone) {
        b.removeAttribute("aria-disabled"); b.removeAttribute("tabindex");
        b.setAttribute("aria-expanded", g.classList.contains("is-open") ? "true" : "false");
      } else {
        b.setAttribute("aria-disabled", "true"); b.setAttribute("tabindex", "-1"); b.removeAttribute("aria-expanded");
      }
    });
  }

  function initMore() {
    var more = document.querySelector(".nav__more");
    if (!more) return;
    var btn = more.querySelector(".nav__more-btn");
    var menu = more.querySelector(".nav__menu--groups");
    if (!btn || !menu) return;
    var timer = null, hoverAt = 0;
    var hover = window.matchMedia && window.matchMedia("(hover: hover) and (pointer: fine)");
    function links() {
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
      if (phone()) return;
      if (more.classList.contains("is-open") && Date.now() - hoverAt < 600) return;
      setOpen(!more.classList.contains("is-open"));
    });
    btn.addEventListener("keydown", function (e) {
      if ((e.key === "ArrowDown" || e.key === "Down") && !phone()) {
        e.preventDefault(); setOpen(true);
        var l = links(); if (l[0]) l[0].focus();
      }
    });
    menu.addEventListener("keydown", function (e) {
      if (phone()) return;
      var l = links(), i = l.indexOf(document.activeElement);
      if (e.key === "ArrowDown" || e.key === "Down") { e.preventDefault(); if (l.length) l[(i + 1) % l.length].focus(); }
      else if (e.key === "ArrowUp" || e.key === "Up") { e.preventDefault(); if (i <= 0) btn.focus(); else l[i - 1].focus(); }
      else if (e.key === "Home") { e.preventDefault(); if (l[0]) l[0].focus(); }
      else if (e.key === "End") { e.preventDefault(); if (l.length) l[l.length - 1].focus(); }
    });
    document.addEventListener("keydown", function (e) {
      if ((e.key === "Escape" || e.key === "Esc") && more.classList.contains("is-open")) { setOpen(false); if (!phone()) btn.focus(); }
    });
    document.addEventListener("click", function (e) { if (!phone() && !more.contains(e.target)) setOpen(false); });
    more.addEventListener("focusout", function (e) {
      var to = e.relatedTarget;
      if (!phone() && to && !more.contains(to)) setOpen(false);
    });
    more.addEventListener("mouseenter", function () {
      if (hover && hover.matches && !phone()) { clearTimeout(timer); if (!more.classList.contains("is-open")) hoverAt = Date.now(); setOpen(true); }
    });
    more.addEventListener("mouseleave", function () {
      if (hover && hover.matches && !phone()) { clearTimeout(timer); timer = setTimeout(function () { setOpen(false); }, 120); }
    });
    menu.addEventListener("click", function (e) { if (e.target.closest && e.target.closest("a")) setOpen(false); });
    window.addEventListener("resize", function () { if (phone()) setOpen(false); syncGroups(); });
  }

  function initGroups() {
    groups().forEach(function (g) {
      var b = g.querySelector(".nav__group-btn");
      if (!b) return;
      b.addEventListener("click", function (e) {
        if (!phone()) return;
        e.preventDefault();
        var open = !g.classList.contains("is-open");
        collapseGroups(open ? g : null);
        setGroup(g, open);
      });
    });
    // Phone: the group holding the current page starts open.
    var cur = document.querySelector(".nav__group--current");
    if (cur && phone()) setGroup(cur, true);
    syncGroups();
    // Phone: each time the hamburger opens, only the current page's group (if any) starts open.
    var ham = document.querySelector("#nav-toggle");
    if (ham) ham.addEventListener("click", function () {
      setTimeout(function () {
        if (!phone() || ham.getAttribute("aria-expanded") !== "true") return;
        var c = document.querySelector(".nav__group--current");
        if (c) { collapseGroups(c); setGroup(c, true); } else collapseGroups(null);
      }, 0);
    });
  }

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
    function isIconMode() { return !!(toggle && toggle.offsetParent !== null); }
    function setOpen(open) {
      form.classList.toggle("is-open", open);
      if (toggle) toggle.setAttribute("aria-expanded", open ? "true" : "false");
      if (open && input) { try { input.focus(); } catch (e) {} }
    }
    if (toggle) toggle.addEventListener("click", function (e) { e.preventDefault(); setOpen(!form.classList.contains("is-open")); });
    if (closeBtn) closeBtn.addEventListener("click", function (e) { e.preventDefault(); setOpen(false); if (toggle) toggle.focus(); });
    document.addEventListener("keydown", function (e) {
      if ((e.key === "Escape" || e.key === "Esc") && form.classList.contains("is-open")) { setOpen(false); if (toggle && isIconMode()) toggle.focus(); }
    });
    document.addEventListener("click", function (e) {
      if (isIconMode() && form.classList.contains("is-open") && !form.contains(e.target)) setOpen(false);
    });
    if (ham) ham.addEventListener("click", function () { setOpen(false); });
    window.addEventListener("resize", function () { if (!isIconMode()) setOpen(false); });
  }

  function boot() { initMore(); initGroups(); standaloneToggle(); initHeaderSearch(); }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot); else boot();
})();
