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
})();
