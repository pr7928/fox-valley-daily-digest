(function () {
  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }

  ready(function () {
    var form = document.getElementById("deal-form");
    if (!form) return;
    var thanks = document.querySelector(".submit-thanks");
    var err = form.querySelector(".submit-error");
    var file = form.querySelector("[name='logo']");
    var fileName = form.querySelector("[data-file-name]");
    var start = form.querySelector("[name='start_date']");
    var end = form.querySelector("[name='end_date']");
    var head = form.querySelector("[name='offer_headline']");
    var details = form.querySelector("[name='offer_details']");
    var headCount = form.querySelector("[data-head-count]");
    var detCount = form.querySelector("[data-details-count]");

    function todayIso() {
      var n = new Date();
      var m = String(n.getMonth() + 1).padStart(2, "0");
      var d = String(n.getDate()).padStart(2, "0");
      return n.getFullYear() + "-" + m + "-" + d;
    }
    function addDays(iso, days) {
      var p = iso.split("-");
      var dt = new Date(Number(p[0]), Number(p[1]) - 1, Number(p[2]));
      dt.setDate(dt.getDate() + days);
      var m = String(dt.getMonth() + 1).padStart(2, "0");
      var d = String(dt.getDate()).padStart(2, "0");
      return dt.getFullYear() + "-" + m + "-" + d;
    }
    if (start) {
      start.min = todayIso();
      start.max = addDays(todayIso(), 60);
      if (!start.value) start.value = todayIso();
    }
    if (end) {
      end.min = start && start.value ? start.value : todayIso();
      end.max = start && start.value ? addDays(start.value, 29) : addDays(todayIso(), 29);
    }
    if (start && end) {
      start.addEventListener("change", function () {
        end.min = start.value || todayIso();
        end.max = addDays(end.min, 29);
        if (end.value && end.value < end.min) end.value = end.min;
        if (end.value && end.value > end.max) end.value = end.max;
      });
    }
    function bindCount(el, out) {
      if (!el || !out) return;
      var upd = function () { out.textContent = String((el.value || "").length); };
      el.addEventListener("input", upd);
      upd();
    }
    bindCount(head, headCount);
    bindCount(details, detCount);
    if (file && fileName) {
      file.addEventListener("change", function () {
        var f = file.files && file.files[0];
        fileName.textContent = f ? f.name : "No file chosen";
      });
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
      var required = form.querySelectorAll("input[required], select[required], textarea[required]");
      for (var i = 0; i < required.length; i++) {
        var el = required[i];
        if (el.disabled || el.closest("[hidden]")) continue;
        if (el.type === "checkbox" || el.type === "radio" || el.type === "file") continue;
        if (!String(el.value || "").trim()) {
          var lab = el.id ? form.querySelector("label[for='" + el.id + "']") : null;
          var name = lab ? lab.childNodes[0].textContent.trim() : "This field";
          showError("Please fill in: " + name + ".", el);
          return;
        }
      }
      var email = form.querySelector("[name='email']");
      if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
        showError("Please enter a valid email address. It stays private.", email);
        return;
      }
      if (head && head.value.trim().length > 80) {
        showError("Please keep the offer headline to 80 characters or fewer.", head);
        return;
      }
      if (details && details.value.length > 800) {
        showError("Please keep the details and fine print under 800 characters.", details);
        return;
      }
      if (start && end && start.value && end.value) {
        if (end.value < start.value) {
          showError("The end date must be on or after the start date.", end);
          return;
        }
        var a = new Date(start.value + "T00:00:00");
        var b = new Date(end.value + "T00:00:00");
        var days = Math.round((b - a) / 86400000) + 1;
        if (days > 30) {
          showError("Please keep the deal to 30 days or fewer.", end);
          return;
        }
      }
      if (file && file.files && file.files[0] && file.files[0].size > 2097152) {
        showError("Please keep the logo under 2 MB.", file);
        return;
      }
      var guidelines = form.querySelector("[name='guidelines']");
      var ack = form.querySelector("[name='review_ack']");
      if (guidelines && !guidelines.checked) {
        showError("Please confirm the content guidelines before sending your deal.", guidelines);
        return;
      }
      if (ack && !ack.checked) {
        showError("Please confirm that this deal is held for review and will not appear until it is approved.", ack);
        return;
      }
      var btn = form.querySelector("[type='submit']");
      var prev = btn.textContent;
      btn.disabled = true;
      btn.textContent = "Sending…";
      fetch(form.getAttribute("action") || "/api/deals.php", {
        method: "POST",
        body: new FormData(form),
        credentials: "same-origin",
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
      })
        .then(function (res) {
          return res.json().then(function (data) { return { ok: res.ok && data && data.ok, data: data || {} }; });
        })
        .then(function (r) {
          if (!r.ok) {
            btn.disabled = false;
            btn.textContent = prev;
            showError(r.data.message || "Something went wrong. Please try again.");
            return;
          }
          form.hidden = true;
          thanks.hidden = false;
          var text = thanks.querySelector("[data-thanks-message]");
          if (text) {
            text.textContent = r.data.message || "Thank you. We received your deal and will review it before it appears on the Local Deals wall.";
          }
          thanks.focus();
          thanks.scrollIntoView({ block: "start" });
        })
        .catch(function () {
          btn.disabled = false;
          btn.textContent = prev;
          form.submit();
        });
    });
  });
})();
