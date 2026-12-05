/* Section pages: header shadow and mobile menu only. The page content is
   static HTML and works without this script. */
(() => {
  "use strict";

  /* External links open in a new tab; same-site, relative, hash, and PDF links stay here. */
  function isExternalHref(href) {
    if (!href) return false;
    const value = String(href).trim();
    if (/^(#|mailto:|tel:|javascript:)/i.test(value)) return false;
    let url;
    try {
      url = new URL(value, window.location.href);
    } catch (_) {
      return false;
    }
    if (url.protocol !== "http:" && url.protocol !== "https:") return false;
    const host = url.hostname.replace(/^www\./i, "").toLowerCase();
    const here = window.location.hostname.replace(/^www\./i, "").toLowerCase();
    return host !== here;
  }

  function markExternalLinks(root) {
    const scope = root && root.querySelectorAll ? root : document;
    const nodes = [];
    if (root && root.nodeType === 1 && root.matches && root.matches("a[href]")) nodes.push(root);
    scope.querySelectorAll("a[href]").forEach((a) => nodes.push(a));
    nodes.forEach((a) => {
      if (!isExternalHref(a.getAttribute("href"))) return;
      a.setAttribute("target", "_blank");
      const rel = new Set((a.getAttribute("rel") || "").split(/\s+/).filter(Boolean));
      rel.add("noopener");
      rel.add("noreferrer");
      a.setAttribute("rel", Array.from(rel).join(" "));
    });
  }

  markExternalLinks(document);
  if (typeof MutationObserver === "function") {
    const mo = new MutationObserver((mutations) => {
      mutations.forEach((m) => {
        m.addedNodes.forEach((n) => {
          if (n.nodeType !== 1) return;
          markExternalLinks(n);
        });
      });
    });
    mo.observe(document.documentElement, { childList: true, subtree: true });
  }

  const header = document.querySelector(".site-header");
  const nav = document.querySelector(".nav");
  const toggle = document.querySelector(".nav-toggle");
  const onScroll = () => {
    if (header) header.classList.toggle("is-scrolled", window.scrollY > 24);
  };
  onScroll();
  window.addEventListener("scroll", onScroll, { passive: true });
  if (!toggle || !nav) return;
  const close = () => {
    nav.classList.remove("is-open");
    toggle.setAttribute("aria-expanded", "false");
  };
  toggle.addEventListener("click", () => {
    const open = toggle.getAttribute("aria-expanded") === "true";
    toggle.setAttribute("aria-expanded", String(!open));
    nav.classList.toggle("is-open", !open);
  });
  nav.querySelectorAll("a").forEach((a) => a.addEventListener("click", close));
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") close();
  });

  /* Re-align #hash targets after load and late layout shifts (Paul, Dec. 4, 2026).
     scroll-margin-top keeps the target just below the sticky header and city tabs.
     Pulse and road fetches can expand content above the target after the first
     scroll, so keep re-pinning for a short window. Stop if the reader scrolls. */
  var pinUntil = 0;
  var userMoved = false;
  function pinHashTarget() {
    var id = (location.hash || "").replace(/^#/, "");
    if (!id) return;
    var el = document.getElementById(id);
    if (!el || typeof el.scrollIntoView !== "function") return;
    el.scrollIntoView({ block: "start", behavior: "auto" });
  }
  function pinIfFresh() {
    if (!location.hash || userMoved || Date.now() > pinUntil) return;
    pinHashTarget();
  }
  function pinHashSoon() {
    userMoved = false;
    pinUntil = Date.now() + 2800;
    pinHashTarget();
    setTimeout(pinIfFresh, 200);
    setTimeout(pinIfFresh, 800);
    setTimeout(pinIfFresh, 1600);
    setTimeout(pinIfFresh, 2400);
  }
  function markUserMoved() { userMoved = true; }
  window.addEventListener("wheel", markUserMoved, { passive: true });
  window.addEventListener("touchmove", markUserMoved, { passive: true });
  window.addEventListener("keydown", function (e) {
    var k = e.key;
    if (k === "ArrowDown" || k === "ArrowUp" || k === "PageDown" || k === "PageUp" || k === "Home" || k === "End" || k === " ") markUserMoved();
  });
  if (typeof ResizeObserver === "function") {
    var resizeTimer = null;
    var ro = new ResizeObserver(function () {
      if (!location.hash || userMoved || Date.now() > pinUntil) return;
      clearTimeout(resizeTimer);
      resizeTimer = setTimeout(pinIfFresh, 50);
    });
    if (document.documentElement) ro.observe(document.documentElement);
  }
  if (document.readyState === "complete") pinHashSoon();
  else window.addEventListener("load", pinHashSoon);
  window.addEventListener("hashchange", function () {
    requestAnimationFrame(pinHashSoon);
  });
})();
