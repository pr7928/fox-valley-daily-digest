/* Website Design, Photo/Video, and Website Care inquiry forms. ES5 for older iOS Safari.
   Talks to /api/webdesign.php only. The form needs a signed token that is at least a few
   seconds old (bot check), so we fetch it on load. Photo/Video forms set a hidden
   service=photo-video field and omit the website questions. Website Care forms set
   service=website-care and require a website address. */
(function () {
  "use strict";
  var API = "/api/webdesign.php";
  var MIN_AGE = 6000;

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

  function bindForm(form) {
    var wrap = form.parentNode;
    var errBox = $(".submit-error", form);
    var thanks = wrap ? $("[data-wd-thanks]", wrap) : $("[data-wd-thanks]");
    var tok = { value: "", at: 0 };

    function warm(cb) {
      var x = new XMLHttpRequest();
      x.open("GET", API + "?action=token&_=" + Date.now(), true);
      x.onreadystatechange = function () {
        if (x.readyState !== 4) return;
        try { var j = JSON.parse(x.responseText); tok = { value: j.token || "", at: Date.now() }; } catch (e) { tok = { value: "", at: 0 }; }
        if (cb) cb();
      };
      x.send();
    }
    warm();

    function showError(msg, field) {
      errBox.textContent = msg;
      errBox.hidden = false;
      try { errBox.scrollIntoView({ block: "center", behavior: "smooth" }); } catch (e) { errBox.scrollIntoView(); }
      if (field) { try { field.focus({ preventScroll: true }); } catch (e) { field.focus(); } }
    }
    function clearError() { errBox.textContent = ""; errBox.hidden = true; }

    var siteBox = $("[data-wd-site]", form);
    function syncSite() {
      if (!form.elements.has_site || !siteBox) return;
      var yes = form.elements.has_site.value === "yes";
      siteBox.hidden = !yes;
      if (form.elements.site_url) form.elements.site_url.required = false;
      if (!yes && form.elements.site_url) form.elements.site_url.value = "";
    }
    $all('input[name="has_site"]', form).forEach(function (r) { r.addEventListener("change", syncSite); });
    syncSite();

    var phoneStar = $("[data-wd-phone-opt]", form);
    function syncPhone() {
      var m = form.elements.contact_method.value;
      if (phoneStar) phoneStar.textContent = (m === "phone" || m === "text") ? "(needed for this choice)" : "(optional)";
    }
    $all('input[name="contact_method"]', form).forEach(function (r) { r.addEventListener("change", syncPhone); });
    syncPhone();

    function val(name) {
      var el = form.elements[name];
      if (!el) return "";
      return (el.value || "").replace(/^\s+|\s+$/g, "");
    }
    function emailOk(v) { return /^[^\s@,;<>]+@[^\s@,;<>]+\.[^\s@,;<>]+$/.test(v) && v.length <= 254; }

    function send(fields, cb) {
      var parts = [];
      Object.keys(fields).forEach(function (k) {
        var v = fields[k];
        if (v instanceof Array) { v.forEach(function (i) { parts.push(encodeURIComponent(k + "[]") + "=" + encodeURIComponent(i)); }); }
        else { parts.push(encodeURIComponent(k) + "=" + encodeURIComponent(v)); }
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

    var btn = $("button[type=submit]", form);
    function busy(on) { btn.disabled = on; btn.textContent = on ? "Sending…" : "Send My Note"; }

    form.addEventListener("submit", function (e) {
      e.preventDefault();
      clearError();
      var f = form.elements;
      var service = (f.service && f.service.value) || "web-design";
      if (!val("name")) return showError("Please enter your name.", f.name);
      if (!val("business")) return showError(service === "photo-video" ? "Please enter your business or event name." : "Please enter your business name.", f.business);
      if (!emailOk(val("email"))) return showError("Please enter a valid email address.", f.email);
      if (val("phone") && val("phone").replace(/\D/g, "").length < 10) return showError("Please enter a 10-digit phone number, or leave it blank.", f.phone);
      if (!val("town")) return showError("Please choose your town.", f.town);
      if (service === "website-care" || service === "health-check" || service === "monthly-watch") {
        if (!val("site_url")) return showError("Please enter your website address, like yourshop.com.", f.site_url);
      }
      if (f.has_site && !f.has_site.value) return showError("Please tell us whether your business has a website.", $('input[name="has_site"]', form));
      var needs = $all('input[name="needs[]"]:checked', form).map(function (i) { return i.value; });
      if (!needs.length) return showError("Please choose at least one thing you need help with.", $('input[name="needs[]"]', form));
      if (!f.contact_method.value) return showError("Please choose how you would like to be reached.", $('input[name="contact_method"]', form));
      var cm = f.contact_method.value;
      if ((cm === "phone" || cm === "text") && val("phone").replace(/\D/g, "").length < 10) return showError("Please add a phone number so we can reach you that way, or pick email.", f.phone);
      busy(true);
      var go = function () {
        send({
          action: "inquiry", form_token: tok.value, legal_agree: "1", service: service,
          name: val("name"), business: val("business"), email: val("email"), phone: val("phone"), town: val("town"),
          has_site: f.has_site ? f.has_site.value : (val("site_url") ? "yes" : "no"),
          site_url: f.site_url ? val("site_url") : "", needs: needs, budget: f.budget ? val("budget") : "",
          contact_method: cm, best_time: val("best_time"), message: (f.message && f.message.value ? f.message.value : "").replace(/^\s+|\s+$/g, ""),
          hp_web: f.hp_web ? f.hp_web.value : ""
        }, function (j) {
          busy(false);
          if (j.ok) {
            var who = thanks ? $("[data-wd-thanks-name]", thanks) : null;
            if (who) who.textContent = val("name").split(" ")[0];
            form.hidden = true;
            if (thanks) {
              thanks.hidden = false;
              try { thanks.scrollIntoView({ block: "start", behavior: "smooth" }); } catch (er) { thanks.scrollIntoView(); }
              thanks.focus();
            }
            form.reset();
            syncSite(); syncPhone();
            tok = { value: "", at: 0 };
          } else {
            showError(j.error || j.message || "Something went wrong. Please try again.");
            warm();
          }
        });
      };
      var age = tok.at ? Date.now() - tok.at : 0;
      if (!tok.value) { warm(function () { setTimeout(go, MIN_AGE); }); }
      else if (age < MIN_AGE) { setTimeout(go, MIN_AGE - age); }
      else { go(); }
    });

    var again = thanks ? $("[data-wd-again]", thanks) : null;
    if (again) again.addEventListener("click", function () {
      thanks.hidden = true;
      form.hidden = false;
      warm();
      try { form.scrollIntoView({ block: "start", behavior: "smooth" }); } catch (e) { form.scrollIntoView(); }
    });
  }

  $all("[data-wd-form]").forEach(bindForm);
})();
