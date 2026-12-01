(function () {
  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }
  ready(function () {
    var form = document.getElementById("spl-form");
    if (!form) return;
    var thanks = document.querySelector(".spl-thanks");
    var err = form.querySelector(".spl-form__error");
    var why = form.querySelector("[name='why']");
    var count = form.querySelector("[data-why-count]");
    var started = form.querySelector("[name='started']");
    if (started) started.value = String(Date.now());
    if (why && count) {
      var upd = function () { count.textContent = String((why.value || "").length); };
      why.addEventListener("input", upd);
      upd();
    }
    function showError(text, field) {
      err.hidden = false;
      err.textContent = text;
      if (field && field.focus) field.focus();
      else err.scrollIntoView({ block: "center" });
    }
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      err.hidden = true;
      var biz = form.querySelector("[name='business_name']");
      var town = form.querySelector("[name='town']");
      var email = form.querySelector("[name='nominator_email']");
      if (!biz.value.trim() || biz.value.trim().length < 2) { showError("Please enter the business name.", biz); return; }
      if (!town.value) { showError("Please choose a town.", town); return; }
      var len = why.value.trim().length;
      if (len < 20) { showError("Please tell us a little more, at least 20 characters, about why they should be featured.", why); return; }
      if (len > 600) { showError("Please keep your reason to 600 characters or fewer.", why); return; }
      if (email && email.value.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
        showError("Please enter a valid email address, or leave it blank.", email); return;
      }
      var btn = form.querySelector("[type='submit']");
      var prev = btn.textContent;
      btn.disabled = true;
      btn.textContent = "Sending…";
      fetch(form.getAttribute("action") || "/api/spotlight.php", {
        method: "POST",
        body: new FormData(form),
        credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
      })
        .then(function (res) {
          return res.json().then(function (data) { return { ok: res.ok && data && data.ok, data: data || {} }; });
        })
        .then(function (r) {
          btn.disabled = false;
          btn.textContent = prev;
          if (!r.ok) { showError(r.data.message || "Something went wrong. Please try again."); return; }
          form.hidden = true;
          thanks.hidden = false;
          var msg = thanks.querySelector("[data-thanks-message]");
          if (msg && r.data.message) msg.textContent = r.data.message;
          thanks.focus();
          thanks.scrollIntoView({ block: "center" });
        })
        .catch(function () {
          btn.disabled = false;
          btn.textContent = prev;
          form.submit();
        });
    });
    var again = document.querySelector(".spl-again");
    if (again) again.addEventListener("click", function (e) {
      e.preventDefault();
      form.reset();
      if (started) started.value = String(Date.now());
      if (count) count.textContent = "0";
      thanks.hidden = true;
      form.hidden = false;
      form.querySelector("[name='business_name']").focus();
    });
  });
})();
