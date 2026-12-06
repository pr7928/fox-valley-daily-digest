/* Advertise With Us inquiry form. ES5 for older iOS Safari.
   Posts to /api/advertise.php. In-page scrolls are instant. */
(function () {
  "use strict";
  var API = "/api/advertise.php";

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

  function scrollToEl(el, block) {
    if (!el) return;
    try { el.scrollIntoView({ block: block || "start", behavior: "auto" }); } catch (e) { el.scrollIntoView(); }
  }

  function bindJumps() {
    $all('a[href^="#"]').forEach(function (a) {
      var id = (a.getAttribute("href") || "").slice(1);
      if (!id || id === "top" || id === "main") return;
      a.addEventListener("click", function (e) {
        var t = document.getElementById(id);
        if (!t) return;
        e.preventDefault();
        scrollToEl(t, "start");
        try { history.replaceState(null, "", "#" + id); } catch (err) {}
      });
    });
  }

  function bindForm(form) {
    var wrap = form.parentNode;
    var errBox = $(".submit-error", form);
    var thanks = wrap ? $("[data-adv-thanks]", wrap) : $("[data-adv-thanks]");
    var btn = $("button[type=submit]", form);

    function showError(msg, field) {
      if (!errBox) return;
      errBox.textContent = msg;
      errBox.hidden = false;
      scrollToEl(errBox, "center");
      if (field) { try { field.focus({ preventScroll: true }); } catch (e) { field.focus(); } }
    }
    function clearError() {
      if (!errBox) return;
      errBox.textContent = "";
      errBox.hidden = true;
    }
    function val(name) {
      var el = form.elements[name];
      if (!el) return "";
      return (el.value || "").replace(/^\s+|\s+$/g, "");
    }
    function emailOk(v) { return /^[^\s@,;<>]+@[^\s@,;<>]+\.[^\s@,;<>]+$/.test(v) && v.length <= 254; }
    function interests() {
      return $all('input[name="interests[]"]:checked', form).map(function (el) { return el.value; });
    }
    function busy(on) {
      if (!btn) return;
      btn.disabled = on;
      btn.textContent = on ? "Sending…" : "Send Inquiry";
    }

    function send(fields, cb) {
      var parts = [];
      Object.keys(fields).forEach(function (k) {
        var v = fields[k];
        if (v instanceof Array) {
          v.forEach(function (i) { parts.push(encodeURIComponent(k + "[]") + "=" + encodeURIComponent(i)); });
        } else {
          parts.push(encodeURIComponent(k) + "=" + encodeURIComponent(v));
        }
      });
      var x = new XMLHttpRequest();
      x.open("POST", API, true);
      x.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");
      x.setRequestHeader("X-Requested-With", "XMLHttpRequest");
      x.setRequestHeader("Accept", "application/json");
      x.onreadystatechange = function () {
        if (x.readyState !== 4) return;
        var j = null;
        try { j = JSON.parse(x.responseText); } catch (e) { j = null; }
        cb(j || { ok: false, error: "We could not reach the server. Please try again." });
      };
      x.send(parts.join("&"));
    }

    form.addEventListener("submit", function (e) {
      e.preventDefault();
      clearError();
      var name = val("name");
      var business = val("business");
      var email = val("email");
      var phone = val("phone");
      var message = val("message");
      var legal = form.elements.legal_agree && form.elements.legal_agree.checked;
      if (!name) return showError("Please enter your name.", form.elements.name);
      if (!business) return showError("Please enter your business name.", form.elements.business);
      if (!emailOk(email)) return showError("Please enter a valid email address.", form.elements.email);
      if (!message) return showError("Please add a short message.", form.elements.message);
      if (!legal) return showError("Please confirm you have read and agree to the Legal Statements.", form.elements.legal_agree);
      busy(true);
      send({
        name: name,
        business: business,
        email: email,
        phone: phone,
        message: message,
        legal_agree: "1",
        fax: form.elements.fax ? form.elements.fax.value : "",
        interests: interests()
      }, function (j) {
        busy(false);
        if (!j || !j.ok) {
          showError((j && j.error) ? j.error : "We could not send that just now. Please try again.");
          return;
        }
        form.hidden = true;
        if (thanks) {
          thanks.hidden = false;
          scrollToEl(thanks, "start");
          thanks.focus();
        }
      });
    });

    var again = thanks ? $("[data-adv-again]", thanks) : null;
    if (again) again.addEventListener("click", function () {
      form.reset();
      clearError();
      form.hidden = false;
      if (thanks) thanks.hidden = true;
      busy(false);
      scrollToEl(form, "start");
      if (form.elements.name) form.elements.name.focus();
    });
  }

  function init() {
    bindJumps();
    $all("[data-adv-form]").forEach(bindForm);
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
