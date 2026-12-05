/* Fox Valley Daily Digest — progressive enhancement for /submit/.
   The form works without this file (plain POST to /api/submit.php). */
(function () {
  "use strict";
  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }
  function pad(n) { return (n < 10 ? "0" : "") + n; }

  ready(function () {
    var form = document.getElementById("submit-form");
    if (!form) return;
    var thanks = document.querySelector(".submit-thanks");
    var err = form.querySelector(".submit-error");
    var when = form.querySelector("[name='starts']");
    var whenOpt = form.querySelector("[data-when-opt]");
    var section = form.querySelector("[name='section']");
    var desc = form.querySelector("[name='description']");
    var count = form.querySelector("[data-desc-count]");
    var sectionTouched = false;

    // Preselect a section from ?section=slug (links on section pages).
    var m = /[?&]section=([a-z-]+)/.exec(location.search);
    if (m && section) {
      for (var i = 0; i < section.options.length; i++) {
        if (section.options[i].value === m[1]) { section.value = m[1]; sectionTouched = true; }
      }
    }
    if (section) section.addEventListener("change", function () { sectionTouched = true; });

    // Earliest selectable date: today.
    if (when) {
      var d = new Date();
      when.min = d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate()) + "T00:00";
    }

    function kind() {
      var r = form.querySelector("[name='kind']:checked");
      return r ? r.value : "event";
    }
    function syncKind() {
      var k = kind();
      if (when) when.required = k !== "tip";
      if (whenOpt) whenOpt.textContent = k === "tip" ? "(optional)" : "(required for events and fundraisers)";
      if (section && !sectionTouched) section.value = k === "tip" ? "trending-news" : "city-events";
    }
    var radios = form.querySelectorAll("[name='kind']");
    for (var j = 0; j < radios.length; j++) radios[j].addEventListener("change", syncKind);
    syncKind();

    if (desc && count) {
      var upd = function () { count.textContent = String((desc.value || "").length); };
      desc.addEventListener("input", upd);
      upd();
    }

    function showError(msg, field) {
      err.hidden = false;
      err.textContent = msg;
      if (field && field.focus) field.focus();
      else err.scrollIntoView({ block: "center" });
    }

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      err.hidden = true;
      // Friendly client-side checks (the server re-checks everything).
      var fields = form.querySelectorAll("input[required], select[required], textarea[required]");
      for (var f = 0; f < fields.length; f++) {
        var el = fields[f];
        if (el.type === "radio") continue;
        if (!String(el.value || "").trim()) {
          var lab = form.querySelector("label[for='" + el.id + "']");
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
      if (when && when.value && when.min && when.value < when.min) {
        showError("That date has already passed. Please pick an upcoming date.", when);
        return;
      }
      var btn = form.querySelector("[type='submit']");
      var prev = btn.textContent;
      btn.disabled = true;
      btn.textContent = "Sending…";
      fetch(form.getAttribute("action") || "/api/submit.php", {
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
          var msg = thanks.querySelector("[data-thanks-message]");
          var link = thanks.querySelector("[data-thanks-link]");
          var published = r.data.state === "published";
          label.textContent = published ? "Posted" : "Received";
          msg.textContent = r.data.message || "";
          var sectionLink = thanks.querySelector("[data-thanks-section]");
          if (sectionLink) sectionLink.hidden = true;
          if (published && r.data.map_url) {
            link.hidden = false;
            link.setAttribute("href", r.data.map_url);
            link.textContent = "See it on the Events Map";
            if (r.data.section_url) {
              if (!sectionLink) {
                sectionLink = document.createElement("a");
                sectionLink.className = "btn btn--gold";
                sectionLink.setAttribute("data-thanks-section", "");
                link.parentNode.insertBefore(document.createTextNode(" "), link.nextSibling);
                link.parentNode.insertBefore(sectionLink, link.nextSibling.nextSibling || link.nextSibling);
              }
              sectionLink.hidden = false;
              sectionLink.setAttribute("href", r.data.section_url + "#community");
              sectionLink.textContent = "See it on " + (r.data.section_title || "the section page");
            }
          } else if (published && r.data.section_url) {
            link.hidden = false;
            link.setAttribute("href", r.data.section_url + "#community");
            link.textContent = "See it on " + (r.data.section_title || "the section page");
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
