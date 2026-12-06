/* Holiday Lights sidebar box: hides itself the day after the season ends (Central time). The daily build adds or
   removes the box and refreshes its count. No smooth scroll, text only. */
(function () {
  "use strict";
  var boxes = document.querySelectorAll("[data-hl-box]");
  if (!boxes.length) return;
  function today() {
    try {
      var p = {};
      new Intl.DateTimeFormat("en-US", { timeZone: "America/Chicago", year: "numeric", month: "2-digit", day: "2-digit" }).formatToParts(new Date())
        .forEach(function (x) { p[x.type] = x.value; });
      return p.year + "-" + p.month + "-" + p.day;
    } catch (e) { return ""; }
  }
  var t = today();
  Array.prototype.forEach.call(boxes, function (b) {
    var until = b.getAttribute("data-hl-until");
    if (t && until && t > until) b.hidden = true;
  });
})();
