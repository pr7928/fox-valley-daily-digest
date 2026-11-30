/* Fox Valley Daily Digest — progressive enhancement for the weekly poll.
   The form already works without this file (POST + redirect). */
(function () {
  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }

  function cookieValue(name) {
    var parts = document.cookie.split(";");
    for (var i = 0; i < parts.length; i++) {
      var p = parts[i].trim();
      if (p.indexOf(name + "=") === 0) return decodeURIComponent(p.slice(name.length + 1));
    }
    return "";
  }

  function labelFor(form, choice) {
    var buttons = form.querySelectorAll("button[name='choice']");
    for (var i = 0; i < buttons.length; i++) {
      if (buttons[i].value === choice) return buttons[i].textContent.trim();
    }
    return choice;
  }

  function showThanks(card, choiceLabel) {
    var body = card.querySelector(".poll-card__body");
    if (!body) return;
    var meta = card.querySelector(".poll-card__meta");
    if (meta) meta.textContent = "You voted · Results Monday morning";
    body.innerHTML =
      '<div class="poll-thanks">' +
      '<p class="poll-thanks__label">Thanks for voting</p>' +
      "<h3>We’ll publish the results Monday morning.</h3>" +
      "<p>Your vote was recorded. Live percentages stay hidden until the poll closes Sunday at 11:59&nbsp;PM CT.</p>" +
      (choiceLabel ? '<p class="poll-choice">You chose ' + choiceLabel.replace(/</g, "&lt;") + "</p>" : "") +
      "<p>Come back Monday for the official tally, a shareable graphic, and a recap in Friday’s weekend newsletter.</p>" +
      '<p class="poll-card__links"><a href="' + (card.getAttribute("data-archive") || "/polls/") + '">Past polls</a></p>' +
      "</div>";
    card.setAttribute("data-poll-state", "voted");
  }

  function cookieName(pollId) {
    return "fvdd_poll_" + pollId;
  }

  ready(function () {
    var cards = document.querySelectorAll(".side-card--poll[data-poll-id]");
    for (var c = 0; c < cards.length; c++) {
      enhance(cards[c]);
    }
  });

  function enhance(card) {
    var pollId = card.getAttribute("data-poll-id");
    var state = card.getAttribute("data-poll-state");
    if (!pollId) return;
    var form = card.querySelector(".poll-form");
    var already = cookieValue(cookieName(pollId));
    if (already && state === "open" && form) {
      showThanks(card, labelFor(form, already));
      return;
    }
    if (!form || state !== "open") return;

    form.addEventListener("submit", function (event) {
      var submitter = event.submitter;
      if (!submitter || submitter.name !== "choice") return;
      event.preventDefault();
      var choice = submitter.value;
      var data = new FormData(form);
      data.set("choice", choice);
      var buttons = form.querySelectorAll("button");
      for (var i = 0; i < buttons.length; i++) buttons[i].disabled = true;
      fetch(form.getAttribute("action") || "/api/vote.php", {
        method: "POST",
        body: data,
        credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
      })
        .then(function (res) {
          return res.json().then(function (json) {
            return { ok: res.ok && json && json.ok, json: json };
          });
        })
        .then(function (result) {
          if (result.ok) {
            showThanks(card, labelFor(form, result.json.choice || choice));
            return;
          }
          for (var i = 0; i < buttons.length; i++) buttons[i].disabled = false;
          var note = card.querySelector(".poll-card__note") || form;
          var msg = document.createElement("p");
          msg.className = "poll-card__error";
          msg.setAttribute("role", "alert");
          msg.textContent = (result.json && result.json.message) || "The vote could not be saved. Please try again.";
          note.parentNode.insertBefore(msg, note);
        })
        .catch(function () {
          // Fall back to a normal form POST if fetch fails.
          form.submit();
        });
    });
  }
})();
