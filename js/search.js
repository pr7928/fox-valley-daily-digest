/* /search/: client-side search over /data/search-index.json (built daily). */
(function () {
  var list = document.getElementById("search-results");
  var status = document.getElementById("search-status");
  if (!list || !status) return;

  function norm(s) {
    return String(s || "")
      .toLowerCase()
      .replace(/[\u2018\u2019\u201A\u2032]/g, "'")
      .replace(/[\u201C\u201D\u201E\u2033]/g, '"')
      .replace(/[\u2013\u2014\u2212]/g, "-")
      .normalize("NFKD")
      .replace(/[\u0300-\u036f]/g, "")
      .replace(/[^\w\s'-]+/g, " ")
      .replace(/\s+/g, " ")
      .trim();
  }
  function esc(s) {
    return String(s).replace(/[&<>"]/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c];
    });
  }
  function asRows(data) {
    if (Array.isArray(data)) return data;
    if (data && Array.isArray(data.items)) return data.items;
    return [];
  }

  var qRaw = (new URLSearchParams(location.search).get("q") || "").trim().slice(0, 80);
  document.querySelectorAll("#site-search-q, #search-page-q").forEach(function (el) { el.value = qRaw; });
  if (!qRaw) return;

  var q = norm(qRaw);
  var terms = q.split(/\s+/).filter(Boolean);
  if (!terms.length) return;
  status.textContent = "Searching…";

  function scoreRows(rows) {
    return rows.map(function (r) {
      var title = norm(r.t || r.title || "");
      var hay = [r.t, r.s, r.c, r.x, r.d, r.title, r.summary, r.city, r.section].map(norm).join(" ");
      if (!hay) return null;
      var score = 0;
      for (var i = 0; i < terms.length; i++) {
        // Partial-word: "parad" matches "parade"; every term must appear (AND).
        if (hay.indexOf(terms[i]) < 0) return null;
        score += title.indexOf(terms[i]) >= 0 ? 5 : 1;
        if (title === q || title.indexOf(q) >= 0) score += 8;
      }
      return { r: r, s: score };
    }).filter(Boolean).sort(function (a, b) { return b.s - a.s; }).slice(0, 80);
  }

  function render(hits) {
    var label = hits.length ? (hits.length + (hits.length === 1 ? " result" : " results") + " for “" + qRaw + "”")
      : ("No results for “" + qRaw + "”. Try a shorter word.");
    status.textContent = label;
    list.innerHTML = hits.map(function (h) {
      var r = h.r;
      var title = r.t || r.title || "Untitled";
      var url = r.u || r.url || "";
      var href = url ? (url.charAt(0) === "/" ? url : "../" + url) : "#";
      var meta = [r.c || r.city, r.x || r.section, r.d || r.date].filter(Boolean).map(esc).join(" · ");
      var sum = r.s || r.summary || "";
      return '<li class="search-result"><a class="search-result__title" href="' + esc(href) + '">' + esc(title) + "</a>" +
        (meta ? '<p class="search-result__meta">' + meta + "</p>" : "") +
        (sum ? '<p class="search-result__summary">' + esc(sum) + "</p>" : "") + "</li>";
    }).join("");
  }

  function load(url) {
    return fetch(url, { cache: "no-store", credentials: "same-origin" }).then(function (res) {
      if (!res.ok) throw new Error("index " + res.status);
      return res.json();
    });
  }

  // Prefer the site-root index so this works from /search/ or /search/index.html.
  load("/data/search-index.json")
    .catch(function () { return load("../data/search-index.json"); })
    .then(function (data) { render(scoreRows(asRows(data))); })
    .catch(function () { status.textContent = "Search is unavailable right now. Please try again."; });
})();
