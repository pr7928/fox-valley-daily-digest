/* Mid-day refresh of Fox River gauges and NWS flood alerts from data/river.json.
   Trail notices stay with the morning build. Leaves the server-rendered values
   in place if the file cannot be read. */
(function () {
  var root = document.getElementById("fox-river-trail-conditions");
  if (!root) return;

  function fmtFt(v) {
    if (typeof v !== "number" || !isFinite(v)) return null;
    return v.toFixed(2) + " ft";
  }
  function fmtCfs(v) {
    if (typeof v !== "number" || !isFinite(v)) return null;
    return Math.round(v).toLocaleString("en-US") + " cfs";
  }
  function trendText(g) {
    var label = g.trend || "Trend unavailable";
    if (g.change_ft == null || !g.hours) return label;
    var sign = g.change_ft > 0 ? "+" : "";
    return label + " (" + sign + Number(g.change_ft).toFixed(2) + " ft over " + g.hours + " hours)";
  }
  function floodText(g) {
    var bits = [];
    if (g.category_label) bits.push(g.category_label);
    if (g.below_action_ft != null && g.action_ft != null) {
      if (g.below_action_ft >= 0) {
        bits.push(g.below_action_ft.toFixed(2) + " ft below action stage (" + fmtFt(g.action_ft) + ")");
      } else {
        bits.push(Math.abs(g.below_action_ft).toFixed(2) + " ft above action stage (" + fmtFt(g.action_ft) + ")");
      }
    }
    return bits.join(" · ");
  }
  function setField(card, name, text) {
    var el = card.querySelector('[data-river-field="' + name + '"]');
    if (el && text) el.textContent = text;
  }
  function catSlug(cat) {
    return String(cat || "unknown").toLowerCase().replace(/[^a-z]+/g, "-").slice(0, 24) || "unknown";
  }

  function updateGauges(gauges) {
    (gauges || []).forEach(function (g) {
      var card = root.querySelector('[data-river-gauge="' + g.usgs + '"]');
      if (!card || g.stage_ft == null) return;
      setField(card, "stage", fmtFt(g.stage_ft));
      var flow = card.querySelector('[data-river-field="flow"]');
      if (flow && g.flow_cfs != null) flow.textContent = fmtCfs(g.flow_cfs);
      setField(card, "trend", trendText(g));
      var flood = floodText(g);
      if (flood) {
        var existing = card.querySelector('[data-river-field="flood"]');
        if (existing) {
          // Keep the NWS flood-stage list that was rendered this morning; replace the leading category/margin text.
          var rest = existing.textContent.split("NWS flood stages:");
          existing.textContent = rest.length > 1 ? flood + " · NWS flood stages:" + rest[1] : flood;
        }
      }
      var badge = card.querySelector('[data-river-field="category"]');
      if (badge && g.category_label) {
        badge.textContent = g.category_label;
        badge.className = "river-gauge__badge river-gauge__badge--" + catSlug(g.category);
      }
      if (g.stage_label) {
        var when = card.querySelector(".river-gauge__when");
        if (when) when.textContent = "As of " + g.stage_label + ".";
      }
    });
  }

  function updateFloods(block) {
    var host = root.querySelector("[data-river-floods]");
    if (!host || !block || !block.ok) return;
    var kicker = host.querySelector(".river__kicker");
    var items = block.items || [];
    var html = kicker ? kicker.outerHTML : '<p class="river__kicker">Flood watches, warnings, and advisories</p>';
    if (!items.length) {
      html += '<p class="river-guide">No NWS flood watches, warnings, or advisories are in effect for Kane County.</p>';
      html += '<p class="river-meta"><a href="https://forecast.weather.gov/showsigwx.php?warnzone=ILZ012&warncounty=ILC089" rel="noopener noreferrer" target="_blank">NWS Chicago forecasts and alerts</a>.</p>';
    } else {
      html += "<ul class=\"river-alerts\">" + items.map(function (a) {
        var url = a.url || "https://forecast.weather.gov/showsigwx.php?warnzone=ILZ012&warncounty=ILC089";
        return '<li><a class="river-alert" href="' + url + '" rel="noopener noreferrer" target="_blank">' +
          '<span class="river-gauge__badge river-gauge__badge--alert">' + (a.event || "Flood alert") + "</span>" +
          "<span>" + (a.headline || a.event || "") + "</span></a></li>";
      }).join("") + "</ul>";
    }
    host.innerHTML = html;
  }

  var url = new URL("../data/river.json", window.location.href);
  fetch(url.href, { cache: "no-store" })
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (data) {
      if (!data) return;
      updateGauges(data.gauges);
      updateFloods(data.flood_alerts);
    })
    .catch(function () { /* keep the morning build */ });
})();
