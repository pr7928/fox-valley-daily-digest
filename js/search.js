/* /search/: client-side search over /data/search-index.json (built daily).
   Loads the manifest first so the index URL is cache-busted. */
(function () {
  var list = document.getElementById("search-results");
  var status = document.getElementById("search-status");
  if (!list || !status) return;

  var STOP = { a: 1, an: 1, the: 1, of: 1, in: 1, on: 1, to: 1, for: 1, and: 1, or: 1, at: 1 };

  function norm(s) {
    return String(s || "")
      .toLowerCase()
      .replace(/[\u2018\u2019\u201A\u2032]/g, "'")
      .replace(/[\u201C\u201D\u201E\u2033]/g, '"')
      .replace(/[\u2013\u2014\u2212]/g, "-")
      .normalize("NFKD")
      .replace(/[\u0300-\u036f]/g, "")
      .replace(/'/g, "")
      .replace(/[^\w\s-]+/g, " ")
      .replace(/\s+/g, " ")
      .trim();
  }
  function esc(s) {
    return String(s).replace(/[&<>"]/g, function (c) {
      return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" }[c];
    });
  }
  function words(s) {
    return norm(s).split(/[\s-]+/).filter(Boolean);
  }
  function asRows(data) {
    if (Array.isArray(data)) return data;
    if (data && Array.isArray(data.items)) return data.items;
    return [];
  }
  function termMatches(term, wordList, hay) {
    if (!term) return true;
    if (term.length <= 2) {
      for (var i = 0; i < wordList.length; i++) {
        if (wordList[i] === term || wordList[i].indexOf(term) === 0) return true;
      }
      return false;
    }
    if (term.length === 3) {
      for (var j = 0; j < wordList.length; j++) {
        if (wordList[j] === term || wordList[j].indexOf(term) === 0) return true;
      }
      return false;
    }
    if (hay.indexOf(term) >= 0) return true;
    for (var k = 0; k < wordList.length; k++) {
      if (wordList[k].indexOf(term) === 0) return true;
    }
    return false;
  }

  var qRaw = (new URLSearchParams(location.search).get("q") || "").trim().slice(0, 80);
  document.querySelectorAll("#site-search-q, #side-search-q, #search-page-q").forEach(function (el) { el.value = qRaw; });
  if (!qRaw) return;

  var q = norm(qRaw);
  var terms = q.split(/\s+/).filter(function (t) { return t && !STOP[t]; });
  if (!terms.length) terms = q.split(/\s+/).filter(Boolean);
  if (!terms.length) return;
  status.textContent = "Searching…";

  function scoreRows(rows) {
    return rows.map(function (r) {
      var title = r.t || r.title || "";
      var summary = r.s || r.summary || "";
      var body = r.b || r.body || "";
      var titleN = norm(title);
      var hay = [title, summary, r.c || r.city, r.x || r.section, r.d || r.date, body].map(norm).join(" ");
      if (!hay) return null;
      var titleWords = words(title);
      var hayWords = words(hay);
      var score = 0;
      var phrase = hay.indexOf(q) >= 0;
      for (var i = 0; i < terms.length; i++) {
        var term = terms[i];
        if (!termMatches(term, hayWords, hay)) return null;
        if (titleN === q) score += 16;
        else if (titleN.indexOf(q) >= 0) score += 10;
        else if (termMatches(term, titleWords, titleN)) {
          score += 5;
          for (var w = 0; w < titleWords.length; w++) {
            if (titleWords[w].indexOf(term) === 0) { score += 3; break; }
          }
        } else {
          score += 1;
        }
      }
      if (phrase) score += 6;
      if (r.kind === "page") score -= 1;
      return { r: r, s: score, title: title, summary: summary, body: body };
    }).filter(Boolean).sort(function (a, b) { return b.s - a.s; }).slice(0, 80);
  }

  function highlight(text, termsToMark) {
    var src = String(text || "");
    if (!src || !termsToMark.length) return esc(src);
    var parts = termsToMark.slice().sort(function (a, b) { return b.length - a.length; }).map(function (t) {
      return t.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
    });
    if (!parts.length) return esc(src);
    var loose = new RegExp("(" + parts.join("|") + ")", "gi");
    return esc(src).replace(loose, "<mark>$1</mark>");
  }

  function snippetOf(hit) {
    var text = hit.summary || "";
    var blob = (hit.summary || "") + " " + (hit.body || "");
    var hay = norm(blob);
    var at = -1;
    for (var i = 0; i < terms.length; i++) {
      at = hay.indexOf(terms[i]);
      if (at >= 0) break;
    }
    if (!text && hit.body) {
      // Pull a window around the first match from the body.
      var raw = hit.body;
      var start = 0;
      if (at > 40) start = Math.max(0, at - 40);
      text = raw.slice(start, start + 240);
      if (start > 0) text = "…" + text;
      if (start + 240 < raw.length) text += "…";
    }
    return text;
  }

  function ensureSuggestBox() {
    var box = document.getElementById("search-suggestions");
    if (box) return box;
    box = document.createElement("div");
    box.id = "search-suggestions";
    box.className = "search-suggestions";
    list.parentNode.insertBefore(box, list.nextSibling);
    return box;
  }

  function render(hits, rows) {
    var suggest = ensureSuggestBox();
    suggest.innerHTML = "";
    suggest.hidden = true;
    if (hits.length) {
      status.textContent = hits.length + (hits.length === 1 ? " result" : " results") + " for “" + qRaw + "”";
      list.innerHTML = hits.map(function (h) {
        var r = h.r;
        var title = h.title || "Untitled";
        var url = r.u || r.url || "";
        var href = url ? (url.charAt(0) === "/" ? url : "../" + url) : "#";
        var meta = [r.c || r.city, r.x || r.section, r.d || r.date].filter(Boolean).map(esc).join(" · ");
        var sum = snippetOf(h);
        return '<li class="search-result"><a class="search-result__title" href="' + esc(href) + '">' + highlight(title, terms) + "</a>" +
          (meta ? '<p class="search-result__meta">' + meta + "</p>" : "") +
          (sum ? '<p class="search-result__summary">' + highlight(sum, terms) + "</p>" : "") + "</li>";
      }).join("");
      return;
    }
    status.textContent = "No results for “" + qRaw + "”.";
    list.innerHTML = '<li class="search-empty"><p>Nothing in the Digest matched that search. Try a town name, a place, or a shorter word.</p></li>';
    var tips = suggestions(rows);
    if (tips.length) {
      suggest.hidden = false;
      suggest.removeAttribute("hidden");
      suggest.innerHTML = '<p class="search-suggestions__label">Try one of these:</p><ul class="search-suggestions__list">' +
        tips.map(function (t) {
          return '<li><a class="search-suggestions__chip" href="./?q=' + encodeURIComponent(t) + '">' + esc(t) + "</a></li>";
        }).join("") + "</ul>";
    }
  }

  function suggestions(rows) {
    var found = [];
    var seen = {};
    function add(s) {
      var k = norm(s);
      if (!k || seen[k] || k === q) return;
      seen[k] = 1;
      found.push(s);
    }
    var first = terms[0] || "";
    (rows || []).some(function (r) {
      var title = r.t || r.title || "";
      var tw = words(title);
      for (var i = 0; i < tw.length; i++) {
        if (first && tw[i].indexOf(first) === 0 && tw[i] !== first) {
          add(title);
          break;
        }
      }
      return found.length >= 6;
    });
    ["Geneva", "Batavia", "St. Charles", "library", "Metra", "City Events", "Fox River Trail"].forEach(function (s) {
      if (found.length < 6) add(s);
    });
    return found.slice(0, 6);
  }

  function load(url) {
    return fetch(url, { cache: "no-store", credentials: "same-origin" }).then(function (res) {
      if (!res.ok) throw new Error("index " + res.status);
      return res.json();
    });
  }

  function indexUrls() {
    var fromDom = list.getAttribute("data-index");
    return load("/data/search-manifest.json")
      .then(function (m) {
        if (m && m.index_url) return [m.index_url, fromDom, "/data/search-index.json"].filter(Boolean);
        return [fromDom, "/data/search-index.json"].filter(Boolean);
      })
      .catch(function () { return [fromDom, "/data/search-index.json"].filter(Boolean); });
  }

  function loadFirst(urls) {
    var first = urls[0];
    if (!first) return Promise.reject(new Error("no index"));
    return load(first).catch(function () { return loadFirst(urls.slice(1)); });
  }

  indexUrls()
    .then(loadFirst)
    .then(function (data) {
      var rows = asRows(data);
      /* Live community posts (event/tip submissions) are searchable the minute they publish, not after the next daily build. */
      return load("/data/community.json?t=" + Math.floor(Date.now() / 30000)).then(function (cj) {
        var seen = {};
        rows.forEach(function (r) { if (r.kind === "community") seen[String(r.t || "").toLowerCase() + "|" + (r.u || "")] = 1; });
        ((cj && cj.items) || []).forEach(function (it) {
          if (!it || !it.title || !it.section) return;
          var u = "sections/" + it.section + ".html#community";
          if (seen[String(it.title).toLowerCase() + "|" + u]) return;
          var city = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles", all: "Batavia, Geneva, St. Charles" }[it.city] || "";
          var body = [it.description, it.location, it.org ? "Submitted by " + it.org : ""].filter(Boolean).join(" · ");
          rows.push({ t: String(it.title), s: body, c: city, x: "From the community", d: String(it.starts || it.posted || "").slice(0, 10), u: u, kind: "community" });
        });
        return rows;
      }, function () { return rows; });
    })
    .then(function (rows) {
      render(scoreRows(rows), rows);
    })
    .catch(function () { status.textContent = "Search is unavailable right now. Please try again."; });
})();
