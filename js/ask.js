/* Fox Valley Daily Digest — Ask the Digest form + live Q&A board.
   The form already works without this file (POST + redirect). */
(function () {
  var API = "/api/ask.php";
  var THANKS = "Thanks. Your question is in. Answers usually arrive within minutes and appear on the Ask the Digest page.";
  var DISCLAIMER = "Recommendations based on public ratings and reviews. Please verify hours before visiting.";
  var INVITE = "Live here? Add your local tip.";

  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }

  function esc(s) {
    return String(s == null ? "" : s)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function polishOfficialHtml(html) {
    html = String(html || "").replace(/\*\*([\s\S]+?)\*\*/g, "<strong>$1</strong>");
    return html.replace(/\*\*/g, "");
  }

  function isOfficial(a) {
    return !!(a && (a.is_official || a.body_format === "html"));
  }

  function officialBody(a) {
    if (a && (a.body_format === "html" || isOfficial(a))) return polishOfficialHtml(a.body || "");
    return esc(a && a.body);
  }

  function when(iso) {
    if (!iso) return "";
    var d = new Date(String(iso).replace(" ", "T"));
    if (isNaN(d.getTime())) return "";
    return d.toLocaleString("en-US", {
      timeZone: "America/Chicago",
      month: "short",
      day: "numeric",
      hour: "numeric",
      minute: "2-digit"
    });
  }

  function questionLabel() {
    return '<span class="ask-q__label">Question:</span>\u00A0';
  }

  function sortAnswers(answers) {
    var list = (answers || []).slice();
    list.sort(function (a, b) {
      var ao = isOfficial(a) ? 1 : 0;
      var bo = isOfficial(b) ? 1 : 0;
      if (ao !== bo) return bo - ao;
      var uv = (b.upvotes || 0) - (a.upvotes || 0);
      if (uv) return uv;
      return String(a.created_at || "").localeCompare(String(b.created_at || ""));
    });
    return list;
  }

  function answerHTML(a) {
    if (isOfficial(a)) {
      return (
        '<li class="ask-a ask-a--official" data-answer-id="' + esc(a.id) + '" data-official="1">' +
        '<p class="ask-a__badge">Answered by the Digest</p>' +
        '<div class="ask-a__body ask-a__body--official">' + officialBody(a) + "</div>" +
        '<p class="ask-a__disclaimer">' + esc(DISCLAIMER) + "</p>" +
        "</li>"
      );
    }
    var credit = esc(a.display_name || "Anonymous");
    if (a.town_label) credit += ", " + esc(a.town_label);
    return (
      '<li class="ask-a" data-answer-id="' + esc(a.id) + '">' +
      '<p class="ask-a__meta">' + credit +
      (a.created_at ? " · " + esc(when(a.created_at)) : "") + "</p>" +
      '<p class="ask-a__body">' + esc(a.body || "") + "</p>" +
      '<form class="ask-vote" method="post" action="' + API + '">' +
      '<input type="hidden" name="action" value="upvote">' +
      '<input type="hidden" name="id" value="' + esc(a.id) + '">' +
      '<button type="submit">Helpful' +
      ((a.upvotes || 0) ? " (" + esc(a.upvotes) + ")" : "") +
      "</button></form></li>"
    );
  }


  function legalAgreeBox(id) {
    return (
      '<div class="legal-agree">' +
      '<label class="legal-agree__label" for="legal-agree-' + id + '">' +
      '<input class="legal-agree__input" type="checkbox" id="legal-agree-' + id + '" name="legal_agree" value="1" required aria-describedby="legal-agree-' + id + '-error">' +
      '<span class="legal-agree__text">I have read and agree to the <a href="/legal/" target="_blank" rel="noopener">Legal Statements</a>.</span>' +
      "</label>" +
      '<p class="legal-agree__error" id="legal-agree-' + id + '-error" hidden role="alert">Please confirm you have read and agree to the Legal Statements.</p>' +
      "</div>"
    );
  }

  function answerFormHTML(qid) {
    return (
      '<form class="ask-ans" method="post" action="' + API + '">' +
      '<input type="hidden" name="action" value="answer">' +
      '<input type="hidden" name="question_id" value="' + esc(qid) + '">' +
      '<label for="ask-tip-body-' + esc(qid) + '">Your local tip</label>' +
      '<textarea id="ask-tip-body-' + esc(qid) + '" name="body" required maxlength="800" rows="4"></textarea>' +
      '<label for="ask-tip-name-' + esc(qid) + '">Name or initials <span class="ask-optional">(optional)</span></label>' +
      '<input id="ask-tip-name-' + esc(qid) + '" name="name" type="text" maxlength="80" autocomplete="nickname">' +
      '<label for="ask-tip-city-' + esc(qid) + '">City</label>' +
      '<select id="ask-tip-city-' + esc(qid) + '" name="city">' +
      '<option value="">Same as the question</option>' +
      '<option value="batavia">Batavia</option>' +
      '<option value="geneva">Geneva</option>' +
      '<option value="st-charles">St. Charles</option>' +
      "</select>" +
      legalAgreeBox("ask-ans-" + esc(qid)) +
      '<button class="btn btn--gold" type="submit">Post tip</button>' +
      '<p class="ask-error" hidden role="alert"></p>' +
      "</form>"
    );
  }

  function threadHTML(t) {
    var q = t.question || {};
    var answers = sortAnswers(t.answers || []);
    var hasOfficial = answers.some(isOfficial);
    var lis = answers.map(answerHTML).join("");
    var credit = esc(q.display_name || "Anonymous");
    if (q.town_label) credit += ", " + esc(q.town_label);
    var cat = q.category || "";
    var catLabel = q.category_label || "";
    var catTag = cat && catLabel ? '<span class="ask-cat">' + esc(catLabel) + "</span>" : "";
    var invite = hasOfficial ? '<p class="ask-invite">' + esc(INVITE) + "</p>" : "";
    var empty = answers.length
      ? '<ul class="ask-answers">' + lis + "</ul>"
      : '<p class="ask-empty-live">The Digest usually answers within minutes. Live here? You can add a tip too.</p>';
    return (
      '<article class="ask-thread' + (hasOfficial ? " ask-thread--official" : "") +
      '" data-question-id="' + esc(q.id) + '" id="ask-live-' + esc(q.id) + '"' +
      (cat ? ' data-category="' + esc(cat) + '"' : "") +
      (hasOfficial ? ' data-open-form="1"' : "") + ">" +
      '<p class="ask-q__meta">' + credit +
      (q.created_at ? " · " + esc(when(q.created_at)) : "") +
      (catTag ? " " + catTag : "") + "</p>" +
      '<p class="ask-q__body">' + questionLabel() +
      '<span class="ask-q__text">' + esc(q.body || "") + "</span></p>" +
      '<div class="ask-tools-row">' +
      '<button type="button" class="ask-toggle">' +
      (hasOfficial ? "Add your local tip" : "Answer this question") + "</button>" +
      "</div>" +
      empty + invite +
      answerFormHTML(q.id) +
      "</article>"
    );
  }

  function enhanceForm(form) {
    var area = form.querySelector("[name='question']");
    var more = form.querySelector(".ask-more");
    if (more && area && form.classList.contains("ask-form--compact")) {
      form.classList.add("ask-form--js");
      var open = function () { form.classList.add("is-open"); };
      area.addEventListener("focus", open);
      area.addEventListener("input", open);
      if (area.value) open();
      form.addEventListener("invalid", open, true);
    }
    var count = form.querySelector("[data-ask-count]");
    if (area && count) {
      var update = function () {
        count.textContent = String((area.value || "").length);
      };
      area.addEventListener("input", update);
      update();
    }
    if (area && area.hasAttribute("data-ask-grow") && !form.classList.contains("ask-form--compact")) {
      var grow = function () {
        area.style.height = "auto";
        area.style.height = Math.max(area.scrollHeight, 48) + "px";
      };
      area.addEventListener("input", grow);
      grow();
    }

    var box = form.closest(".side-card--ask, .ask-panel");
    var thanks = box && box.querySelector(".ask-thanks");
    if (!thanks) return;

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      var btn = form.querySelector("[type='submit']");
      var prev = btn ? btn.textContent : "";
      if (btn) {
        btn.disabled = true;
        btn.textContent = "Sending…";
      }
      fetch(form.getAttribute("action") || API, {
        method: "POST",
        body: new FormData(form),
        credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
      })
        .then(function (res) {
          return res.json().then(function (data) {
            return { ok: res.ok && data && data.ok, message: (data && data.message) || "" };
          });
        })
        .then(function (result) {
          if (!result.ok) {
            var err = form.querySelector(".ask-error");
            if (err) {
              err.hidden = false;
              err.textContent = result.message || "Something went wrong. Please try again.";
            }
            if (btn) {
              btn.disabled = false;
              btn.textContent = prev;
            }
            return;
          }
          form.hidden = true;
          thanks.hidden = false;
          var msg = thanks.querySelector("[data-ask-message]");
          if (msg) msg.textContent = result.message || THANKS;
        })
        .catch(function () {
          form.submit();
        });
    });
  }

  function bindThread(root) {
    root.addEventListener("click", function (event) {
      var toggle = event.target.closest(".ask-toggle");
      if (!toggle || !root.contains(toggle)) return;
      var article = toggle.closest("[data-question-id]");
      if (!article) return;
      var form = article.querySelector(".ask-ans");
      if (!form) return;
      var open = article.getAttribute("data-open-form") === "1" || form.classList.contains("is-open");
      if (open && !article.hasAttribute("data-keep-open")) {
        article.removeAttribute("data-open-form");
        form.classList.remove("is-open");
      } else {
        article.setAttribute("data-open-form", "1");
        form.classList.add("is-open");
      }
    });
    root.addEventListener("submit", function (event) {
      var form = event.target.closest(".ask-ans, .ask-vote");
      if (!form || !root.contains(form)) return;
      event.preventDefault();
      var data = new FormData(form);
      fetch(form.getAttribute("action") || API, {
        method: "POST",
        body: data,
        credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
      })
        .then(function (res) { return res.json(); })
        .then(function (result) {
          if (!result || !result.ok) {
            var err = form.querySelector(".ask-error");
            if (err) {
              err.hidden = false;
              err.textContent = (result && result.message) || "Something went wrong. Please try again.";
            }
            return;
          }
          loadBoard();
        })
        .catch(function () {
          form.submit();
        });
    });
  }

  function archiveIds() {
    var ids = {};
    var nodes = document.querySelectorAll(".ask-qa .ask-answer[data-question-id], .ask-qa .ask-answer[id^='ask-']");
    for (var i = 0; i < nodes.length; i++) {
      var id = nodes[i].getAttribute("data-question-id");
      if (!id) {
        var raw = nodes[i].id || "";
        var m = raw.match(/^ask-(\d+)$/);
        if (m) id = m[1];
      }
      if (id) ids[String(id)] = nodes[i];
    }
    return ids;
  }

  function enhanceArchive(threadsById) {
    var map = archiveIds();
    Object.keys(map).forEach(function (id) {
      var article = map[id];
      article.setAttribute("data-question-id", id);
      if (!article.classList.contains("ask-answer--official")) {
        article.classList.add("ask-answer--official");
      }
      if (!article.querySelector(".ask-a__badge")) {
        var credit = article.querySelector(".ask-answer__credit");
        var badge = document.createElement("p");
        badge.className = "ask-a__badge";
        badge.textContent = "Answered by the Digest";
        if (credit && credit.parentNode) {
          credit.parentNode.insertBefore(badge, credit.nextSibling);
        } else {
          article.insertBefore(badge, article.firstChild);
        }
      }
      if (!article.querySelector(".ask-a__disclaimer")) {
        var body = article.querySelector(".ask-answer__body");
        if (body) {
          var note = document.createElement("p");
          note.className = "ask-a__disclaimer";
          note.textContent = DISCLAIMER;
          body.parentNode.insertBefore(note, body.nextSibling);
        }
      }
      if (!article.querySelector(".ask-invite")) {
        var invite = document.createElement("p");
        invite.className = "ask-invite";
        invite.textContent = INVITE;
        article.appendChild(invite);
      }
      var replies = article.querySelector(".ask-archive-replies");
      if (!replies) {
        replies = document.createElement("div");
        replies.className = "ask-archive-replies";
        article.appendChild(replies);
      }
      var thread = threadsById[id];
      var extra = thread ? sortAnswers(thread.answers || []).filter(function (a) { return !isOfficial(a); }) : [];
      var html = extra.length ? '<ul class="ask-answers">' + extra.map(answerHTML).join("") + "</ul>" : "";
      if (!article.querySelector(".ask-ans")) {
        html += '<div class="ask-tools-row"><button type="button" class="ask-toggle">Add your local tip</button></div>';
        html += answerFormHTML(id);
        article.setAttribute("data-open-form", "1");
      }
      replies.innerHTML = html;
    });
  }

  function ensureLiveMount() {
    var mount = document.getElementById("ask-live");
    if (mount) return mount;
    var answers = document.getElementById("answers");
    if (!answers) return null;
    mount = document.createElement("div");
    mount.id = "ask-live";
    mount.className = "ask-live";
    answers.insertBefore(mount, answers.firstChild);
    return mount;
  }

  function loadBoard() {
    var mount = ensureLiveMount();
    if (!mount) return;
    fetch(API + "?threads=1", {
      credentials: "same-origin",
      headers: { Accept: "application/json" }
    })
      .then(function (res) { return res.json(); })
      .then(function (data) {
        var threads = (data && data.ok && data.threads) || [];
        var byId = {};
        var archived = archiveIds();
        var live = [];
        threads.forEach(function (t) {
          var q = t.question || {};
          var id = String(q.id || "");
          if (!id) return;
          byId[id] = t;
          if (!archived[id]) live.push(t);
        });
        enhanceArchive(byId);
        if (!live.length) {
          if (mount.getAttribute("data-built") === "1" || threads.length) {
            mount.innerHTML = "";
            mount.hidden = true;
          }
          return;
        }
        mount.hidden = false;
        mount.setAttribute("data-built", "1");
        mount.innerHTML =
          '<h2 class="ask-live__title">Latest questions</h2>' +
          '<div class="ask-live__list">' + live.map(threadHTML).join("") + "</div>";
      })
      .catch(function () {
        // The baked archive still works if the live board cannot load.
      })
      .then(function () {
        fillRecentFromBoard();
        applyCategoryFilter(currentCategory(), false);
      });
  }

  function currentCategory() {
    try {
      var params = new URLSearchParams(window.location.search);
      return (params.get("cat") || "").toLowerCase();
    } catch (e) {
      return "";
    }
  }

  function setCategoryUrl(slug, push) {
    try {
      var url = new URL(window.location.href);
      if (slug) url.searchParams.set("cat", slug);
      else url.searchParams.delete("cat");
      var next = url.pathname + url.search + url.hash;
      if (push) history.pushState({ cat: slug || "" }, "", next);
      else history.replaceState({ cat: slug || "" }, "", next);
    } catch (e) {}
  }

  function fillRecentFromBoard() {
    var list = document.getElementById("ask-recent-list");
    if (!list) return;
    var threads = document.querySelectorAll("#ask-live .ask-thread, .ask-qa .ask-answer");
    var have = {};
    var links = list.querySelectorAll("a[href]");
    for (var i = 0; i < links.length; i++) {
      var href = links[i].getAttribute("href") || "";
      var m = href.match(/#ask-(?:live-)?(\d+)/);
      if (m) have[m[1]] = true;
    }
    threads.forEach(function (el) {
      var id = el.getAttribute("data-question-id") || "";
      if (!id || have[id]) return;
      var cat = el.getAttribute("data-category") || "";
      var qEl = el.querySelector(".ask-q__text, .ask-q");
      var q = "";
      if (qEl) {
        q = (qEl.textContent || "").replace(/^Question:\s*/i, "").trim();
      }
      if (!q) return;
      var cityEl = el.querySelector(".ask-q__meta, .ask-answer__credit");
      var city = "";
      if (cityEl) {
        var bits = (cityEl.textContent || "").split("·")[0].split(",");
        if (bits.length > 1) city = bits[bits.length - 1].trim();
      }
      var tagEl = el.querySelector(".ask-cat");
      var li = document.createElement("li");
      if (cat) li.setAttribute("data-category", cat);
      var a = document.createElement("a");
      a.href = el.id ? "#" + el.id : "#ask-" + id;
      a.appendChild(document.createTextNode(q));
      if (city) {
        var meta = document.createElement("span");
        meta.className = "ask-side-card__meta";
        meta.textContent = city;
        a.appendChild(meta);
      }
      if (tagEl) {
        var tag = document.createElement("span");
        tag.className = "ask-cat";
        tag.textContent = tagEl.textContent;
        a.appendChild(tag);
      }
      li.appendChild(a);
      list.appendChild(li);
      have[id] = true;
    });
  }

  function applyCategoryFilter(slug, updateUrl) {
    slug = (slug || "").toLowerCase();
    var filter = document.getElementById("ask-cat-filter");
    if (filter && filter.value !== slug) {
      var has = false;
      for (var i = 0; i < filter.options.length; i++) {
        if (filter.options[i].value === slug) has = true;
      }
      if (has || slug === "") filter.value = slug;
    }
    var nodes = document.querySelectorAll(
      "#ask-recent-list > li, #ask-live .ask-thread, .ask-qa .ask-answer"
    );
    var shown = 0;
    var recentShown = 0;
    var liveShown = 0;
    nodes.forEach(function (el) {
      var cat = (el.getAttribute("data-category") || "").toLowerCase();
      var match = !slug || cat === slug;
      el.classList.toggle("is-cat-hidden", !match);
      if (match) {
        shown += 1;
        if (el.closest && el.closest("#ask-recent-list")) recentShown += 1;
        if (el.classList.contains("ask-thread")) liveShown += 1;
      }
    });
    var empty = document.getElementById("ask-recent-empty");
    var list = document.getElementById("ask-recent-list");
    var recentTotal = list ? list.querySelectorAll("li").length : 0;
    if (empty) {
      if (slug && recentShown === 0) {
        empty.hidden = false;
        empty.textContent = "No answers in this category yet. Ask one above!";
      } else if (!slug && recentTotal === 0) {
        empty.hidden = false;
        empty.textContent = "No questions have been answered yet. Use the form to send one.";
      } else {
        empty.hidden = true;
      }
    }
    var countEl = document.getElementById("ask-recent-count");
    if (countEl) {
      if (!slug || recentShown === 0) {
        countEl.hidden = true;
        countEl.textContent = "";
      } else {
        var label = "";
        if (filter && filter.selectedIndex >= 0) {
          label = (filter.options[filter.selectedIndex].textContent || "").trim();
        }
        countEl.hidden = false;
        countEl.textContent = recentShown === 1
          ? "1 answer in " + label
          : recentShown + " answers in " + label;
      }
    }
    var live = document.getElementById("ask-live");
    if (live) {
      var liveTotal = live.querySelectorAll(".ask-thread").length;
      live.classList.toggle("is-cat-empty", !!(slug && liveTotal && liveShown === 0));
    }
    if (updateUrl) setCategoryUrl(slug, false);
  }

  function bindCategoryFilter() {
    var filter = document.getElementById("ask-cat-filter");
    if (!filter) return;
    filter.setAttribute("aria-controls", "ask-recent-list ask-live answers");
    filter.addEventListener("change", function () {
      applyCategoryFilter(filter.value || "", true);
    });
    window.addEventListener("popstate", function () {
      applyCategoryFilter(currentCategory(), false);
    });
    applyCategoryFilter(currentCategory(), false);
  }

  ready(function () {
    var forms = document.querySelectorAll(".ask-form");
    for (var i = 0; i < forms.length; i++) enhanceForm(forms[i]);
    if (/[?&]asked=1(?:&|$)/.test(location.search)) {
      var boxes = document.querySelectorAll(".side-card--ask");
      for (var j = 0; j < boxes.length; j++) {
        var form = boxes[j].querySelector(".ask-form");
        var thanks = boxes[j].querySelector(".ask-thanks");
        if (form && thanks) {
          form.hidden = true;
          thanks.hidden = false;
          var msg = thanks.querySelector("[data-ask-message]");
          if (msg) msg.textContent = THANKS;
        }
      }
    }
    var page = document.querySelector(".ask-page");
    if (page) {
      bindThread(page);
      bindCategoryFilter();
      loadBoard();
    }
  });
})();
