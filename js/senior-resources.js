/* Fox Valley Daily Digest: Senior & Family Resources. Town + category filters; jumps stay instant (no smooth scroll). */
(function () {
  "use strict";
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var root = $("[data-sr-page]"); if (!root) return;
  var town = "all", cat = "all";
  var sections = $$("[data-sr-section]", root), status = $("[data-sr-status]", root);
  function run() {
    var seen = {}, total = 0;
    sections.forEach(function (s) {
      var catOk = cat === "all" || s.getAttribute("data-sr-section") === cat, n = 0;
      $$("[data-sr-card]", s).forEach(function (c) {
        var t = c.getAttribute("data-town");
        var ok = town === "all" || t === town || t === "area";
        c.hidden = !ok; if (ok) { n++; if (catOk) seen[c.getAttribute("data-sr-id")] = 1; }
      });
      s.hidden = !catOk;
      var e = $("[data-sr-empty]", s); if (e) e.hidden = n > 0;
    });
    if (status) status.textContent = "Showing " + (total = Object.keys(seen).length) + " listing" + (total === 1 ? "" : "s") + (town === "all" ? "." : " for " + $("[data-sr-town-btn=\"" + town + "\"]", root).textContent + " (area-wide resources included).");
  }
  function wire(attr, set) {
    $$("[" + attr + "]", root).forEach(function (b) {
      b.addEventListener("click", function () {
        set(b.getAttribute(attr));
        $$("[" + attr + "]", root).forEach(function (x) { x.setAttribute("aria-pressed", x === b ? "true" : "false"); });
        run();
      });
    });
  }
  wire("data-sr-town-btn", function (v) { town = v; });
  wire("data-sr-cat-btn", function (v) { cat = v; });
  /* A jump button for a hidden section resets the category filter so the target shows. */
  $$(".sr-jump a", root).forEach(function (a) {
    a.addEventListener("click", function () {
      var id = (a.getAttribute("href") || "").replace("#", ""), s = document.getElementById(id);
      if (s && s.hidden) {
        cat = "all";
        $$("[data-sr-cat-btn]", root).forEach(function (x) { x.setAttribute("aria-pressed", x.getAttribute("data-sr-cat-btn") === "all" ? "true" : "false"); });
        run();
      }
    });
  });
})();
