(function () {
  /* Land at the top of /sponsor/ when there is no #hash (Paul, Dec. 4, 2026).
     Placement query params still pre-check the form; they must not scroll or focus. */
  if (!window.location.hash) {
    if ("scrollRestoration" in history) history.scrollRestoration = "manual";
    window.scrollTo(0, 0);
  }

  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }

  ready(function () {
    var form = document.getElementById("sponsor-form");
    if (!form) return;
    var thanks = document.querySelector(".submit-thanks");
    var err = form.querySelector(".submit-error");
    var sectionsWrap = form.querySelector("[data-section-picks]");
    var sectionToggle = form.querySelector("[name='placements[]'][value='sections']");
    var msg = form.querySelector("[name='message']");
    var count = form.querySelector("[data-msg-count]");
    var file = form.querySelector("[name='logo']");
    var fileName = form.querySelector("[data-file-name]");

    function sectionChecked() {
      var boxes = form.querySelectorAll("[name='sections[]']");
      for (var i = 0; i < boxes.length; i++) if (boxes[i].checked) return true;
      return false;
    }
    function syncSections() {
      if (!sectionsWrap) return;
      var on = (sectionToggle && sectionToggle.checked) || sectionChecked();
      sectionsWrap.hidden = !on;
      var boxes = form.querySelectorAll("[name='sections[]']");
      for (var i = 0; i < boxes.length; i++) boxes[i].required = on && sectionToggle && sectionToggle.checked;
    }
    if (sectionToggle) sectionToggle.addEventListener("change", syncSections);
    var sectionBoxes = form.querySelectorAll("[name='sections[]']");
    for (var s = 0; s < sectionBoxes.length; s++) sectionBoxes[s].addEventListener("change", syncSections);
    syncSections();

    /* Pre-check placement boxes from ?placement=connect or ?placement=event,connect.
       Keep the boxes checked so the inquiry form is prefilled. Do not scroll
       or focus on load — Learn More should open this page at the very top. */
    (function preselectPlacements() {
      var params = new URLSearchParams(window.location.search);
      var values = [];
      params.getAll("placement").forEach(function (raw) {
        String(raw).split(",").forEach(function (v) {
          v = (v || "").trim();
          if (v) values.push(v);
        });
      });
      if (!values.length) return;
      var aliases = {
        sidebar: ["sidebar-square"],
        banner: ["event"],
        newsletter_batavia: ["newsletter"],
        newsletter_geneva: ["newsletter"],
        newsletter_stcharles: ["newsletter"],
        /* From /paid-services/ "See Ad Packages": open at the top, do not pre-check a box. */
        "paid-services": []
      };
      var boxes = form.querySelectorAll("[name='placements[]']");
      var any = false;
      values.forEach(function (v) {
        var want = [v].concat(aliases[v] || []);
        for (var i = 0; i < boxes.length; i++) {
          if (want.indexOf(boxes[i].value) !== -1) {
            boxes[i].checked = true;
            any = true;
          }
        }
      });
      if (!any) return;
      syncSections();
    })();

    if (msg && count) {
      var upd = function () { count.textContent = String((msg.value || "").length); };
      msg.addEventListener("input", upd);
      upd();
    }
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
        if (el.type === "checkbox" || el.type === "radio") continue;
        if (el.type === "file") continue;
        if (!String(el.value || "").trim()) {
          var lab = el.id ? form.querySelector("label[for='" + el.id + "']") : null;
          var name = lab ? lab.childNodes[0].textContent.trim() : "This field";
          showError("Please fill in: " + name + ".", el);
          return;
        }
      }
      var places = form.querySelectorAll("[name='placements[]']:checked");
      if (!places.length) {
        showError("Please choose at least one placement you are interested in.");
        return;
      }
      if (sectionToggle && sectionToggle.checked && !sectionChecked()) {
        showError("Please choose at least one section page, or uncheck Specific Section Page(s).");
        return;
      }
      var email = form.querySelector("[name='email']");
      if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
        showError("Please enter a valid email address. It stays private.", email);
        return;
      }
      if (file && file.files && file.files[0] && file.files[0].size > 2097152) {
        showError("Please keep the logo under 2 MB.", file);
        return;
      }
      if (msg && msg.value.length > 120) {
        showError("Please keep the sponsor message to 120 characters or fewer.", msg);
        return;
      }
      var guidelines = form.querySelector("[name='guidelines']");
      var ack = form.querySelector("[name='inquiry_ack']");
      if (guidelines && !guidelines.checked) {
        showError("Please confirm the content guidelines before sending your inquiry.", guidelines);
        return;
      }
      if (ack && !ack.checked) {
        showError("Please confirm that this form is an inquiry, not a commitment.", ack);
        return;
      }
      var btn = form.querySelector("[type='submit']");
      var prev = btn.textContent;
      btn.disabled = true;
      btn.textContent = "Sending…";
      fetch(form.getAttribute("action") || "/api/sponsors.php", {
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
          var label = thanks.querySelector("[data-thanks-label]");
          var text = thanks.querySelector("[data-thanks-message]");
          if (label) label.textContent = "Inquiry Received";
          if (text) {
            text.textContent = r.data.message || "Thank you. We received your sponsorship inquiry and will reach out within 2 business days.";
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
