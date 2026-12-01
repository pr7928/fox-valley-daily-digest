/* Fox Valley Daily Digest — progressive enhancement for Ask the Digest.
   The form already works without this file (POST + redirect). */
(function () {
  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }

  function enhance(form) {
    var area = form.querySelector("[name='question']");
    // Compact sidebar card: city / name / email stay tucked away until the reader
    // focuses or types in the question. Without this script they always show.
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
      fetch(form.getAttribute("action") || "/api/ask.php", {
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
          if (msg && result.message) msg.textContent = result.message;
        })
        .catch(function () {
          form.submit();
        });
    });
  }

  ready(function () {
    var forms = document.querySelectorAll(".ask-form");
    for (var i = 0; i < forms.length; i++) enhance(forms[i]);
    if (/[?&]asked=1(?:&|$)/.test(location.search)) {
      var boxes = document.querySelectorAll(".side-card--ask");
      for (var j = 0; j < boxes.length; j++) {
        var form = boxes[j].querySelector(".ask-form");
        var thanks = boxes[j].querySelector(".ask-thanks");
        if (form && thanks) {
          form.hidden = true;
          thanks.hidden = false;
        }
      }
    }
  });
})();
