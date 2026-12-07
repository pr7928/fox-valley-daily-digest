/* Shared Ctrl (or Cmd) + mouse-wheel zoom for every Leaflet map.
   A plain wheel keeps scrolling the page and shows a short overlay hint.
   After L.map(...), call: FVDDMapCtrlZoom(map, map.getContainer())
*/
(function (w) {
  "use strict";
  var HINT = "Hold Ctrl and scroll to zoom the map";

  function FVDDMapCtrlZoom(map, el) {
    if (!map || !el) return;
    if (map.scrollWheelZoom && map.scrollWheelZoom.enabled()) {
      map.scrollWheelZoom.disable();
    }
    if (el.getAttribute("data-fvdd-ctrl-zoom") === "1") return;
    el.setAttribute("data-fvdd-ctrl-zoom", "1");
    try {
      if (w.getComputedStyle(el).position === "static") el.style.position = "relative";
    } catch (err) {}
    var hint = document.createElement("div");
    hint.className = "fvdd-zoomhint";
    hint.setAttribute("aria-hidden", "true");
    hint.textContent = HINT;
    el.appendChild(hint);
    var hintTimer = null;
    el.addEventListener("wheel", function (e) {
      if (e.ctrlKey || e.metaKey) {
        e.preventDefault();
        var pt = map.mouseEventToContainerPoint(e);
        var dz = e.deltaY < 0 ? 1 : -1;
        map.setZoomAround(pt, map.getZoom() + dz * (Math.abs(e.deltaY) < 20 ? 0.5 : 1));
        hint.classList.remove("is-on");
      } else {
        hint.classList.add("is-on");
        clearTimeout(hintTimer);
        hintTimer = setTimeout(function () { hint.classList.remove("is-on"); }, 1200);
      }
    }, { passive: false });
  }

  w.FVDDMapCtrlZoom = FVDDMapCtrlZoom;
})(window);
