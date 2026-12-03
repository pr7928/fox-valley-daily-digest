/* Live NWS radar: cache-bust the loop every 5 minutes; load the large image only when opened. */
(function () {
  "use strict";
  var LOOP = "https://radar.weather.gov/ridge/standard/KLOT_loop.gif";
  var INTERVAL = 5 * 60 * 1000;
  var dialog = document.getElementById("wx-radar-dialog");
  if (!dialog) return;

  var big = dialog.querySelector("[data-radar-large]");
  var lastFocus = null;
  var loaded = false;
  var scrollY = 0;

  function baseUrl(url) {
    return String(url || LOOP).split("?")[0];
  }
  function bust(url) {
    return baseUrl(url) + "?t=" + Math.floor(Date.now() / INTERVAL);
  }
  function thumbs() {
    return document.querySelectorAll("img[data-radar-src]");
  }
  function refresh() {
    thumbs().forEach(function (img) {
      img.src = bust(img.getAttribute("data-radar-src") || LOOP);
    });
    if (loaded && big) big.src = bust(LOOP);
  }
  function focusables() {
    return Array.prototype.filter.call(
      dialog.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'),
      function (el) { return !el.disabled && el.getClientRects().length; }
    );
  }
  function lockScroll() {
    scrollY = window.scrollY || window.pageYOffset || 0;
    document.documentElement.classList.add("wx-radar-lock");
    document.body.classList.add("wx-radar-lock");
    document.body.style.top = "-" + scrollY + "px";
  }
  function unlockScroll() {
    document.documentElement.classList.remove("wx-radar-lock");
    document.body.classList.remove("wx-radar-lock");
    document.body.style.top = "";
    window.scrollTo(0, scrollY);
  }
  function openRadar() {
    lastFocus = document.activeElement;
    if (big) {
      big.src = bust(LOOP);
      loaded = true;
    }
    lockScroll();
    if (typeof dialog.showModal === "function") dialog.showModal();
    else dialog.setAttribute("open", "");
    var closeBtn = dialog.querySelector("[data-radar-close]");
    if (closeBtn) closeBtn.focus();
  }
  function closeRadar() {
    if (dialog.open && typeof dialog.close === "function") dialog.close();
    else dialog.removeAttribute("open");
    unlockScroll();
    if (lastFocus && typeof lastFocus.focus === "function") {
      try { lastFocus.focus(); } catch (e) {}
    }
  }

  refresh();
  setInterval(refresh, INTERVAL);

  document.addEventListener("click", function (e) {
    var openBtn = e.target.closest("[data-radar-open]");
    if (openBtn) {
      e.preventDefault();
      openRadar();
      return;
    }
    if (e.target.closest("[data-radar-close]")) {
      e.preventDefault();
      closeRadar();
    }
  });
  dialog.addEventListener("click", function (e) {
    if (e.target === dialog) closeRadar();
  });
  dialog.addEventListener("cancel", function (e) {
    e.preventDefault();
    closeRadar();
  });
  dialog.addEventListener("keydown", function (e) {
    if (e.key === "Escape" || e.key === "Esc") {
      e.preventDefault();
      closeRadar();
      return;
    }
    if (e.key !== "Tab") return;
    var list = focusables();
    if (!list.length) return;
    var first = list[0], last = list[list.length - 1];
    if (e.shiftKey && document.activeElement === first) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && document.activeElement === last) {
      e.preventDefault();
      first.focus();
    }
  });
})();
