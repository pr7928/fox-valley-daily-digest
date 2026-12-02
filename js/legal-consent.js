/* Legal Statements clickwrap: block a submission unless the agreement
   checkbox is checked, and show a visible, accessible error. Capture-phase
   so fetch-based form handlers cannot skip it. ES5 for older iOS Safari. */
(function () {
  "use strict";

  function wrap(form) {
    return form.querySelector(".legal-agree");
  }
  function inputOf(form) {
    return form.querySelector('.legal-agree__input[name="legal_agree"]');
  }
  function errorOf(form) {
    var w = wrap(form);
    return w ? w.querySelector(".legal-agree__error") : null;
  }
  function setError(form, on) {
    var w = wrap(form);
    var err = errorOf(form);
    var inp = inputOf(form);
    if (!w) return;
    if (on) {
      w.classList.add("is-error");
      if (err) err.hidden = false;
      if (inp) {
        inp.setAttribute("aria-invalid", "true");
        try { inp.focus(); } catch (e) {}
      }
    } else {
      w.classList.remove("is-error");
      if (err) err.hidden = true;
      if (inp) inp.removeAttribute("aria-invalid");
    }
  }

  document.addEventListener("change", function (e) {
    var t = e.target;
    if (!t || !t.classList || !t.classList.contains("legal-agree__input")) return;
    if (t.checked && t.form) setError(t.form, false);
  }, true);

  document.addEventListener("submit", function (e) {
    var form = e.target;
    if (!form || !form.querySelector) return;
    if (!inputOf(form)) return;
    var inp = inputOf(form);
    if (inp.checked) {
      setError(form, false);
      return;
    }
    e.preventDefault();
    if (e.stopImmediatePropagation) e.stopImmediatePropagation();
    setError(form, true);
  }, true);
})();
