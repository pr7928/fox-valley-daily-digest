/* Ask a Local on /visit/: instant questions, answers, upvotes, and reports. */
(function () {
  "use strict";
  var API = "/api/askalocal.php";

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $$(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
  function esc(s) {
    return String(s == null ? "" : s)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function when(iso) {
    if (!iso) return "";
    var d = new Date(iso.replace(" ", "T") + "Z");
    if (isNaN(d.getTime())) d = new Date(iso);
    if (isNaN(d.getTime())) return "";
    try {
      return d.toLocaleString("en-US", { timeZone: "America/Chicago", month: "short", day: "numeric", hour: "numeric", minute: "2-digit" });
    } catch (e) { return iso; }
  }

  function isOfficial(a) {
    return !!(a && (a.is_official === true || a.is_official === 1 || a.is_official === "1"));
  }

  function polishOfficialHtml(html) {
    // Stored answers may still contain markdown ** around names inside links.
    html = String(html || "").replace(/\*\*([\s\S]+?)\*\*/g, "<strong>$1</strong>");
    return html.replace(/\*\*/g, "");
  }

  function officialBody(a) {
    // Server sanitizes official HTML (bold, links, short lists only).
    if (a && (a.body_format === "html" || isOfficial(a))) return polishOfficialHtml(a.body || "");
    return esc(a && a.body);
  }

  function sortAnswers(answers) {
    var list = (answers || []).slice();
    list.sort(function (a, b) {
      var ao = isOfficial(a) ? 1 : 0;
      var bo = isOfficial(b) ? 1 : 0;
      if (ao !== bo) return bo - ao;
      var uv = (b.upvotes || 0) - (a.upvotes || 0);
      if (uv) return uv;
      return String(b.created_at || "").localeCompare(String(a.created_at || ""));
    });
    return list;
  }

  function answerHTML(a, isBest) {
    if (isOfficial(a)) {
      return (
        '<li class="aal-a aal-a--official" data-answer-id="' + esc(a.id) + '" data-official="1">' +
        '<p class="aal-a__badge">Answered by the Digest</p>' +
        '<div class="aal-a__body aal-a__body--official">' + officialBody(a) + "</div>" +
        '<p class="aal-a__disclaimer">Recommendations based on public ratings and reviews. Please verify hours before visiting.</p>' +
        '<div class="aal-tools">' +
        '<form class="aal-vote" method="post" action="' + API + '">' +
        '<input type="hidden" name="action" value="upvote">' +
        '<input type="hidden" name="id" value="' + esc(a.id) + '">' +
        '<button type="submit">Helpful (' + esc(a.upvotes || 0) + ")</button></form>" +
        '<form class="aal-report" method="post" action="' + API + '">' +
        '<input type="hidden" name="action" value="report">' +
        '<input type="hidden" name="target_type" value="answer">' +
        '<input type="hidden" name="id" value="' + esc(a.id) + '">' +
        '<button type="submit">Report</button></form>' +
        "</div></li>"
      );
    }
    var best = isBest ? ' aal-a--best' : "";
    var badge = isBest ? '<p class="aal-a__best">Best Answer</p>' : "";
    return (
      '<li class="aal-a' + best + '" data-answer-id="' + esc(a.id) + '">' +
      badge +
      '<p class="aal-a__meta">' + esc(a.display_name) + " · " + esc(a.town_label || a.town) +
      (a.created_at ? " · " + esc(when(a.created_at)) : "") + "</p>" +
      '<p class="aal-a__body">' + esc(a.body) + "</p>" +
      '<div class="aal-tools">' +
      '<form class="aal-vote" method="post" action="' + API + '">' +
      '<input type="hidden" name="action" value="upvote">' +
      '<input type="hidden" name="id" value="' + esc(a.id) + '">' +
      '<button type="submit">Helpful (' + esc(a.upvotes || 0) + ")</button></form>" +
      '<form class="aal-report" method="post" action="' + API + '">' +
      '<input type="hidden" name="action" value="report">' +
      '<input type="hidden" name="target_type" value="answer">' +
      '<input type="hidden" name="id" value="' + esc(a.id) + '">' +
      '<button type="submit">Report</button></form>' +
      "</div></li>"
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
      '<form class="aal-ans" method="post" action="' + API + '" data-question-id="' + esc(qid) + '">' +
      '<input type="hidden" name="action" value="answer">' +
      '<input type="hidden" name="question_id" value="' + esc(qid) + '">' +
      '<input type="hidden" name="started" value="">' +
      '<div class="visit-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>' +
      '<div class="row"><label>Display Name <input name="display_name" maxlength="80" required></label></div>' +
      '<div class="row"><label>Your Town <select name="town" required>' +
      '<option value="">Choose one</option>' +
      '<option value="batavia">Batavia</option><option value="geneva">Geneva</option>' +
      '<option value="st-charles">St. Charles</option><option value="other">Other</option>' +
      "</select></label></div>" +
      '<div class="row"><label>Your Answer <textarea name="body" minlength="10" maxlength="800" required></textarea></label>' +
      '<p class="visit-form__meta"><span data-count>0</span> / 800</p></div>' +
      '<p class="visit-form__error" role="alert" hidden></p>' +
      '<p class="visit-form__ok" role="status" hidden></p>' +
      legalAgreeBox("aal-ans-" + esc(qid)) +
      '<button class="btn btn--gold" type="submit">Post an Answer</button></form>'
    );
  }

  function threadHTML(t) {
    var q = t.question || {};
    var answers = sortAnswers(t.answers || []);
    var hasOfficial = answers.some(isOfficial);
    var bestId = 0;
    answers.forEach(function (a) {
      if (!isOfficial(a) && (a.upvotes || 0) > 0 && !bestId) bestId = a.id;
    });
    var lis = answers.map(function (a) { return answerHTML(a, a.id === bestId); }).join("");
    var from = q.visiting_from ? "visiting from " + q.visiting_from : "";
    var invite = hasOfficial
      ? '<p class="aal-invite">Live here? Add your local tip.</p>'
      : "";
    var empty = answers.length
      ? '<ul class="aal-answers">' + lis + "</ul>"
      : '<p class="visit-empty">No answers yet. Be the first local to help.</p>';
    return (
      '<article class="aal-thread' + (hasOfficial ? " aal-thread--official" : "") +
      '" data-question-id="' + esc(q.id) + '" id="aal-q-' + esc(q.id) + '"' +
      (hasOfficial ? ' data-open-form="1"' : "") + ">" +
      '<p class="aal-q__meta">' + esc(q.display_name || "") +
      (from ? " · " + esc(from) : "") +
      (q.town_label ? " · Asking about " + esc(q.town_label) : "") +
      (q.created_at ? " · " + esc(when(q.created_at)) : "") + "</p>" +
      '<p class="aal-q__body"><span class="aal-q__label">Question:</span>\u00A0<span class="aal-q__text">' + esc(q.body || "") + "</span></p>" +
      '<div class="aal-tools">' +
      '<button type="button" class="aal-toggle">' +
      (hasOfficial ? "Add your local tip" : "Answer this question") + "</button>" +
      '<form class="aal-report" method="post" action="' + API + '">' +
      '<input type="hidden" name="action" value="report">' +
      '<input type="hidden" name="target_type" value="question">' +
      '<input type="hidden" name="id" value="' + esc(q.id) + '">' +
      '<button type="submit">Report</button></form></div>' +
      empty + invite +
      answerFormHTML(q.id) +
      "</article>"
    );
  }

  function setCount() {
    var board = $("#aal-board");
    var n = board ? $$(".aal-thread", board).length : 0;
    var el = $("#aal-count");
    if (el) el.textContent = n === 0 ? "No Questions Yet" : (n === 1 ? "1 Question" : n + " Questions");
    var empty = $("#aal-empty");
    if (empty) empty.hidden = n > 0;
  }

  function post(form) {
    var fd = new FormData(form);
    return fetch(form.getAttribute("action") || API, {
      method: "POST",
      body: fd,
      credentials: "same-origin",
      headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
    }).then(function (r) {
      return r.json().then(function (j) { return { http: r.status, body: j }; });
    });
  }

  function showMsg(form, ok, msg) {
    var err = form.querySelector(".visit-form__error");
    var good = form.querySelector(".visit-form__ok");
    if (err) { err.hidden = !!ok || !msg; err.textContent = ok ? "" : (msg || ""); }
    if (good) { good.hidden = !ok || !msg; good.textContent = ok ? (msg || "") : ""; }
  }

  function stamp(form) {
    var started = form.querySelector('input[name="started"]');
    if (started) started.value = String(Date.now());
  }

  function bindCounts(root) {
    $$(root ? "textarea[name='body']" : ".visit-form textarea, .aal-ans textarea", root || document).forEach(function (ta) {
      var meta = ta.parentNode && ta.parentNode.querySelector("[data-count]");
      if (!meta || ta.getAttribute("data-count-bound")) return;
      ta.setAttribute("data-count-bound", "1");
      var max = ta.getAttribute("maxlength") || "500";
      var upd = function () { meta.textContent = String((ta.value || "").length); };
      ta.addEventListener("input", upd);
      upd();
      meta.parentNode && meta.parentNode.textContent === undefined;
    });
  }

  function bindReports(root) {
    $$(".aal-report", root || document).forEach(function (form) {
      if (form.getAttribute("data-bound")) return;
      form.setAttribute("data-bound", "1");
      form.addEventListener("submit", function (ev) {
        ev.preventDefault();
        post(form).then(function (res) {
          var data = res.body || {};
          var btn = form.querySelector("button");
          if (btn) { btn.disabled = true; btn.textContent = "Reported"; }
          if (data.hidden) loadThreads();
        }).catch(function () { form.submit(); });
      });
    });
  }

  function bindVotes(root) {
    $$(".aal-vote", root || document).forEach(function (form) {
      if (form.getAttribute("data-bound")) return;
      form.setAttribute("data-bound", "1");
      form.addEventListener("submit", function (ev) {
        ev.preventDefault();
        post(form).then(function (res) {
          var data = res.body || {};
          var btn = form.querySelector("button");
          if (btn && data.ok) {
            btn.textContent = "Helpful (" + (data.upvotes != null ? data.upvotes : "✓") + ")";
            if (data.already || data.state === "voted") btn.disabled = true;
          }
        }).catch(function () { form.submit(); });
      });
    });
  }

  function bindAnswerForms(root) {
    $$(".aal-ans", root || document).forEach(function (form) {
      if (form.getAttribute("data-bound")) return;
      form.setAttribute("data-bound", "1");
      stamp(form);
      var thread = form.closest(".aal-thread");
      // Threads with an official Digest answer stay open: the form is visible
      // so neighbors can still add a local tip.
      form.hidden = !(thread && thread.getAttribute("data-open-form") === "1");
      bindCounts(form);
      form.addEventListener("submit", function (ev) {
        ev.preventDefault();
        showMsg(form, false, "");
        var fd = new FormData(form);
        var name = String(fd.get("display_name") || "").trim();
        var town = String(fd.get("town") || "");
        var text = String(fd.get("body") || "").trim();
        if (name.length < 1) return showMsg(form, false, "Please enter a first name or display name.");
        if (!town) return showMsg(form, false, "Please choose a town.");
        if (text.length < 10 || text.length > 800) return showMsg(form, false, "Please write an answer of 10 to 800 characters.");
        var btn = form.querySelector('button[type="submit"]');
        if (btn) btn.disabled = true;
        post(form).then(function (res) {
          if (btn) btn.disabled = false;
          var data = res.body || {};
          if (!data.ok) return showMsg(form, false, data.message || data.error || "Please check your answer and try again.");
          if (data.state === "published" && data.answer) {
            var thread = form.closest(".aal-thread");
            var list = thread && thread.querySelector(".aal-answers");
            var empty = thread && thread.querySelector(".visit-empty");
            if (!list && thread) {
              list = document.createElement("ul");
              list.className = "aal-answers";
              thread.insertBefore(list, form);
            }
            if (empty) empty.remove();
            if (list) {
              list.insertAdjacentHTML("beforeend", answerHTML(data.answer, false));
              bindVotes(list);
              bindReports(list);
            }
            if (thread && thread.getAttribute("data-open-form") === "1") {
              form.hidden = false;
            }
            form.reset();
            stamp(form);
            bindCounts(form);
            showMsg(form, true, "Thanks. Your answer is on the page.");
          } else {
            showMsg(form, true, data.message || "Thanks. We received your answer.");
            form.reset();
            stamp(form);
          }
        }).catch(function () { form.submit(); });
      });
    });
    $$(".aal-toggle", root || document).forEach(function (btn) {
      if (btn.getAttribute("data-bound")) return;
      btn.setAttribute("data-bound", "1");
      btn.addEventListener("click", function () {
        var thread = btn.closest(".aal-thread");
        var form = thread && thread.querySelector(".aal-ans");
        if (!form) return;
        form.hidden = !form.hidden;
        if (!form.hidden) {
          var field = form.querySelector("textarea, input");
          if (field) field.focus();
        }
      });
    });
  }

  function bindQuestionForm() {
    var form = $("#aal-q-form");
    if (!form) return;
    stamp(form);
    bindCounts(form);
    form.addEventListener("submit", function (ev) {
      ev.preventDefault();
      showMsg(form, false, "");
      var fd = new FormData(form);
      var name = String(fd.get("display_name") || "").trim();
      var from = String(fd.get("visiting_from") || "").trim();
      var town = String(fd.get("town") || "");
      var text = String(fd.get("body") || "").trim();
      if (name.length < 1) return showMsg(form, false, "Please enter a first name or display name.");
      if (from.length < 1) return showMsg(form, false, "Please tell us where you are visiting from.");
      if (!town) return showMsg(form, false, "Please choose a town.");
      if (text.length < 15 || text.length > 500) return showMsg(form, false, "Please write a question of 15 to 500 characters.");
      var btn = form.querySelector('button[type="submit"]');
      if (btn) btn.disabled = true;
      post(form).then(function (res) {
        if (btn) btn.disabled = false;
        var data = res.body || {};
        if (!data.ok) return showMsg(form, false, data.message || data.error || "Please check your question and try again.");
        if (data.state === "published" && data.question) {
          var board = $("#aal-board");
          if (board) {
            board.insertAdjacentHTML("afterbegin", threadHTML({ question: data.question, answers: [] }));
            var art = board.querySelector(".aal-thread");
            bindReports(art);
            bindVotes(art);
            bindAnswerForms(art);
          }
          form.reset();
          stamp(form);
          setCount();
          showMsg(form, true, "Thanks. Your question is on the page.");
        } else {
          showMsg(form, true, data.message || "Thanks. We received your question.");
          form.reset();
          stamp(form);
        }
      }).catch(function () { form.submit(); });
    });
  }

  function renderThreads(threads) {
    var board = $("#aal-board");
    if (!board) return;
    board.innerHTML = (threads || []).map(threadHTML).join("");
    bindReports(board);
    bindVotes(board);
    bindAnswerForms(board);
    setCount();
  }

  function loadThreads() {
    fetch(API, { credentials: "same-origin", headers: { Accept: "application/json" }, cache: "no-store" })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (data && data.ok && data.threads) renderThreads(data.threads);
      })
      .catch(function () { /* keep baked-in threads */ });
  }

  document.addEventListener("DOMContentLoaded", function () {
    bindQuestionForm();
    bindReports(document);
    bindVotes(document);
    bindAnswerForms(document);
    bindCounts(document);
    setCount();
    loadThreads();
  });
})();


/* Visitor Guest Book on /visit/: submit a story, show published cards, load more. */
(function () {
  "use strict";
  var API = "/api/guestbook.php";
  var PAGE = 6;
  var all = [];
  var shown = 0;

  function $(sel, root) { return (root || document).querySelector(sel); }
  function esc(s) {
    return String(s == null ? "" : s)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function when(iso) {
    if (!iso) return "";
    var d = new Date(String(iso).replace(" ", "T") + "Z");
    if (isNaN(d.getTime())) d = new Date(iso);
    if (isNaN(d.getTime())) return "";
    try {
      return d.toLocaleString("en-US", { timeZone: "America/Chicago", month: "short", day: "numeric", year: "numeric" });
    } catch (e) { return iso; }
  }
  function nl(s) {
    return esc(s).replace(/\n/g, "<br>");
  }
  function stars(n) {
    n = parseInt(n, 10);
    if (!n || n < 1) return "";
    if (n > 5) n = 5;
    var filled = "", i;
    for (i = 1; i <= 5; i++) filled += i <= n ? "★" : "☆";
    return '<p class="gb-card__stars" aria-label="' + n + ' out of 5 stars">' + filled + '</p>';
  }
  function tags(labels, slugs) {
    labels = labels || [];
    slugs = slugs || [];
    if (!labels.length && slugs.length) labels = slugs;
    var html = "";
    for (var i = 0; i < labels.length; i++) {
      var slug = slugs[i] || String(labels[i] || "").toLowerCase().replace(/\s+/g, "-");
      html += '<li class="gb-tag gb-tag--' + esc(slug) + '">' + esc(labels[i]) + "</li>";
    }
    return html ? '<ul class="gb-tags">' + html + "</ul>" : "";
  }
  function cardHTML(e) {
    var from = e.hometown ? " · " + e.hometown : "";
    var place = "";
    if (e.country) {
      var reg = e.region ? e.region + ", " : "";
      place = '<p class="gb-card__country">' + (e.country_flag ? '<span aria-hidden="true">' + esc(e.country_flag) + "</span> " : "") +
        esc(e.country === "US" ? (e.region ? e.region + ", United States" : "United States") : reg + (e.country_name || e.country)) + "</p>";
    }
    var month = e.visit_month_label ? " · Visited " + e.visit_month_label : "";
    var date = e.created_at ? when(e.created_at) : "";
    return (
      '<article class="gb-card" id="gb-' + esc(e.id) + '">' +
      tags(e.town_labels, e.towns) +
      stars(e.rating) +
      "<h3 class=\"gb-card__title\">" + esc(e.title || "") + "</h3>" +
      '<p class="gb-card__meta">' + esc(e.name || "A visitor") + esc(from) + esc(month) +
      (date ? " · " + esc(date) : "") + "</p>" + place +
      '<p class="gb-card__body">' + nl(e.body || "") + "</p>" +
      "</article>"
    );
  }
  function setCount(n) {
    var el = $("#gb-count");
    if (el) el.textContent = n === 0 ? "No Stories Yet" : (n === 1 ? "1 Story" : n + " Stories");
    var empty = $("#gb-empty");
    if (empty) empty.hidden = n > 0;
  }
  function setWorld(list) {
    var box = $("#gb-world");
    if (!box) return;
    list = list || [];
    box.hidden = !list.length;
    if (!list.length) return;
    var total = 0;
    list.forEach(function (c) { total += c.count; });
    $("#gb-world-sum").textContent = list.length + (list.length === 1 ? " Country" : " Countries") + " · " + total + (total === 1 ? " Visitor" : " Visitors");
    $("#gb-world-list").innerHTML = list.map(function (c) {
      return '<li><span aria-hidden="true">' + esc(c.flag) + "</span> " + esc(c.name) + ' <b>' + esc(c.count) + "</b></li>";
    }).join("");
  }
  function bindCountry() {
    var sel = $("#gb-country"), box = $("#gb-country-filter");
    if (!sel || !box) return;
    var opts = Array.prototype.map.call(sel.options, function (o) { return [o.value, o.text]; });
    box.hidden = false;
    box.addEventListener("input", function () {
      var q = box.value.trim().toLowerCase(), cur = sel.value;
      var keep = opts.filter(function (o) { return !q || !o[0] || o[1].toLowerCase().indexOf(q) !== -1 || o[0].toLowerCase() === q; });
      sel.innerHTML = keep.map(function (o) { return '<option value="' + esc(o[0]) + '">' + esc(o[1]) + "</option>"; }).join("");
      var hit = keep.filter(function (o) { return o[0] === cur; }).length ? cur : (keep[1] ? keep[1][0] : "");
      sel.value = q ? hit : cur;
    });
    sel.form && sel.form.addEventListener("reset", function () {
      setTimeout(function () { box.value = ""; box.dispatchEvent(new Event("input")); sel.value = "US"; }, 0);
    });
  }
  function setMore() {
    var wrap = $("#gb-more-wrap");
    if (wrap) wrap.hidden = shown >= all.length;
  }
  function renderMore() {
    var board = $("#gb-board");
    if (!board) return;
    var next = all.slice(shown, shown + PAGE);
    board.insertAdjacentHTML("beforeend", next.map(cardHTML).join(""));
    shown += next.length;
    setCount(all.length);
    setMore();
  }
  function showMsg(form, ok, msg) {
    var err = form.querySelector(".visit-form__error");
    var good = form.querySelector(".visit-form__ok");
    if (err) { err.hidden = !!ok || !msg; err.textContent = ok ? "" : (msg || ""); }
    if (good) { good.hidden = !ok || !msg; good.textContent = ok ? (msg || "") : ""; }
  }
  function stamp(form) {
    var started = form.querySelector('input[name="started"]');
    if (started) started.value = String(Date.now());
  }
  function bindStars() {
    var row = $(".gb-stars__row");
    if (!row) return;
    function sync() {
      var checked = row.querySelector("input:checked");
      row.setAttribute("data-rating", checked ? checked.value : "0");
    }
    row.addEventListener("change", sync);
    sync();
  }
  function bindForm() {
    var form = $("#gb-form");
    if (!form) return;
    stamp(form);
    form.addEventListener("submit", function (ev) {
      ev.preventDefault();
      showMsg(form, false, "");
      var fd = new FormData(form);
      var name = String(fd.get("display_name") || "").trim();
      var title = String(fd.get("title") || "").trim();
      var text = String(fd.get("body") || "").trim();
      var towns = fd.getAll("towns[]");
      var month = String(fd.get("visit_month") || "");
      var year = String(fd.get("visit_year") || "");
      if (name.length < 1) return showMsg(form, false, "Please enter your name or initials.");
      if (!towns.length) return showMsg(form, false, "Please choose at least one town you visited.");
      if ((month && !year) || (!month && year)) return showMsg(form, false, "Please choose both a month and a year, or leave both blank.");
      if (title.length < 5 || title.length > 80) return showMsg(form, false, "Please add a title of 5 to 80 characters.");
      if (text.length < 50 || text.length > 1500) return showMsg(form, false, "Please write a story or review of 50 to 1,500 characters.");
      var btn = form.querySelector('button[type="submit"]');
      if (btn) btn.disabled = true;
      fetch(form.getAttribute("action") || API, {
        method: "POST",
        body: fd,
        credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
      }).then(function (r) {
        return r.json().then(function (j) { return { http: r.status, body: j }; });
      }).then(function (res) {
        if (btn) btn.disabled = false;
        var data = res.body || {};
        if (!data.ok) return showMsg(form, false, data.message || data.error || "Please check your story and try again.");
        showMsg(form, true, data.message || "Thanks! Your story usually appears within minutes after a quick check.");
        form.reset();
        stamp(form);
        bindStars();
        var meta = form.querySelector("[data-count]");
        if (meta) meta.textContent = "0";
      }).catch(function () {
        if (btn) btn.disabled = false;
        form.submit();
      });
    });
  }
  function bindMore() {
    var btn = $("#gb-more");
    if (!btn) return;
    btn.addEventListener("click", function () { renderMore(); });
  }
  function revealHash() {
    var id = (location.hash || "").replace(/^#/, "");
    if (!id) return;
    if (id.indexOf("gb-") === 0) {
      while (shown < all.length && !document.getElementById(id)) renderMore();
    }
    var el = document.getElementById(id);
    if (el && (id === "guest-book" || id.indexOf("gb-") === 0)) {
      el.scrollIntoView({ block: "start", behavior: "auto" });
    }
  }
  function loadEntries() {
    fetch(API, { credentials: "same-origin", headers: { Accept: "application/json" }, cache: "no-store" })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data || !data.ok) return;
        all = data.entries || [];
        setWorld(data.countries);
        shown = 0;
        var board = $("#gb-board");
        if (board) board.innerHTML = "";
        renderMore();
        revealHash();
      })
      .catch(function () { revealHash(); });
  }

  document.addEventListener("DOMContentLoaded", function () {
    bindStars();
    bindCountry();
    bindForm();
    bindMore();
    loadEntries();
    window.addEventListener("hashchange", revealHash);
    document.querySelectorAll('a[href="#guest-book"]').forEach(function (a) {
      a.addEventListener("click", function () {
        setTimeout(revealHash, 50);
        setTimeout(revealHash, 600);
      });
    });
    // Ask a Local threads can grow the page after the first hash scroll.
    setTimeout(revealHash, 800);
    setTimeout(revealHash, 2000);
  });
})();

/* GB-578 (Dec. 29, 2026): keep "This Weekend for Visitors" (#this-weekend) on the
   current or upcoming weekend even when the baked HTML is stale. Reads the same
   data/visit-weekend.json the sidebar This Weekend card uses, drops events whose
   days are all past, and never shows a weekend that has already ended. */
(function () {
  "use strict";
  var section = document.getElementById("this-weekend");
  if (!section || typeof fetch !== "function") return;
  var CITIES = ["Batavia", "Geneva", "St. Charles"];
  var KIND = { community: "Around Town", theater: "Theater & Shows" };
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];

  function chicagoToday() {
    return new Date().toLocaleDateString("en-CA", { timeZone: "America/Chicago" });
  }
  function addDays(iso, n) {
    var p = iso.split("-").map(Number);
    var d = new Date(Date.UTC(p[0], p[1] - 1, p[2] + n));
    return d.toISOString().slice(0, 10);
  }
  function weekday(iso) { // Mon=0 .. Sun=6
    var p = iso.split("-").map(Number);
    return (new Date(Date.UTC(p[0], p[1] - 1, p[2])).getUTCDay() + 6) % 7;
  }
  function upcomingFriday(today) {
    var wd = weekday(today);
    return wd <= 4 ? addDays(today, 4 - wd) : addDays(today, -(wd - 4));
  }
  function prettyRange(friday) {
    var sun = addDays(friday, 2);
    var f = friday.split("-").map(Number), s = sun.split("-").map(Number);
    if (f[1] === s[1]) return MONTHS[f[1] - 1] + " " + f[2] + "\u2013" + s[2] + ", " + s[0];
    return MONTHS[f[1] - 1] + " " + f[2] + " \u2013 " + MONTHS[s[1] - 1] + " " + s[2] + ", " + s[0];
  }
  function esc(s) {
    return String(s == null ? "" : s)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function bakedRange() {
    var lead = section.querySelector(".visit-block__lead");
    return lead ? lead.textContent.replace(/\s+in Batavia, Geneva, and St\. Charles\.\s*$/, "").trim() : "";
  }
  function stillOn(ev, today) {
    var dates = (ev && ev.dates) || [];
    if (!dates.length) return true;
    for (var i = 0; i < dates.length; i++) if (dates[i] >= today) return true;
    return false;
  }
  function card(ev) {
    var title = ev.title || "Event";
    var url = String(ev.url || "").trim();
    var name = /^https?:/.test(url)
      ? '<a href="' + esc(url) + '" rel="noopener noreferrer" target="_blank">' + esc(title) + "</a>"
      : esc(title);
    var kind = KIND[ev.kind || ""] || "";
    return '<article class="visit-event">' +
      '<p class="visit-event__when">' + esc(ev.when || "") + (kind ? " \u00b7 " + esc(kind) : "") + "</p>" +
      '<p class="visit-event__title">' + name + "</p>" +
      (ev.venue ? '<p class="visit-event__venue">' + esc(ev.venue) + "</p>" : "") +
      "</article>";
  }
  function render(data, today, friday) {
    var cols = [], total = 0;
    CITIES.forEach(function (city) {
      var rows = ((data.events || {})[city] || []).filter(function (e) {
        return e && e.kind !== "school" && stillOn(e, today);
      });
      var shows = rows.filter(function (e) { return e.kind === "theater"; }).slice(0, 2);
      var around = rows.filter(function (e) { return e.kind !== "theater"; });
      rows = around.slice(0, 6 - shows.length).concat(shows);
      total += rows.length;
      var body = rows.map(card).join("") ||
        '<p class="visit-empty">No public events listed yet for this weekend in ' + esc(city) + ".</p>";
      cols.push('<div class="visit-wk"><h3>' + esc(city) + "</h3>" + body + "</div>");
    });
    var lead = section.querySelector(".visit-block__lead");
    if (lead) lead.textContent = prettyRange(friday) + " in Batavia, Geneva, and St. Charles.";
    var grid = section.querySelector(".visit-weekend");
    if (grid) grid.innerHTML = cols.join("");
    var empty = section.querySelector("[data-wk-empty]");
    if (!total && !empty && grid) {
      empty = document.createElement("p");
      empty.className = "visit-empty";
      empty.setAttribute("data-wk-empty", "");
      empty.innerHTML = 'We do not have public events for this weekend yet. Check back, or browse <a href="https://foxvalleydailydigest.com/sections/city-events.html" rel="noopener noreferrer" target="_blank">City Events</a>.';
      grid.parentNode.insertBefore(empty, grid);
    } else if (total && empty) {
      empty.remove();
    }
  }
  function hideStale(today, friday) {
    // Data unavailable: at least never leave a weekend that has already ended on screen.
    var baked = bakedRange();
    if (baked && baked !== prettyRange(friday)) {
      var lead = section.querySelector(".visit-block__lead");
      if (lead) lead.textContent = prettyRange(friday) + " in Batavia, Geneva, and St. Charles.";
      var grid = section.querySelector(".visit-weekend");
      if (grid) grid.innerHTML = CITIES.map(function (c) {
        return '<div class="visit-wk"><h3>' + esc(c) + '</h3><p class="visit-empty">No public events listed yet for this weekend in ' + esc(c) + ".</p></div>";
      }).join("");
    }
  }
  var today = chicagoToday();
  if (!/^\d{4}-\d{2}-\d{2}$/.test(today)) return;
  var friday = upcomingFriday(today);
  fetch("/data/visit-weekend.json", { cache: "no-store", credentials: "same-origin" })
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (d) {
      if (d && d.events && d.friday === friday) render(d, today, friday);
      else hideStale(today, friday);
    })
    .catch(function () { hideStale(today, friday); });
})();
