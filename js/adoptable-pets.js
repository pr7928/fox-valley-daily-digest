/* Adoptable Pet of the Week: renders this week's dog and cat and Recently Featured from /api/pets-feed.php, and posts the partner form.
   ES5, no smooth scroll, text is always set with textContent (never innerHTML). */
(function () {
  "use strict";
  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }
  var SIZE = { small: "Small", medium: "Medium", large: "Large", xlarge: "Extra large" };
  var SEX = { male: "Male", female: "Female" };
  var GOOD = { yes: "Yes", no: "No", unknown: "Not sure" };
  var SP = { dog: "Dog", cat: "Cat" };
  var MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
  function weekLabel(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || ""); if (!m) return "";
    return "Week of " + MONTHS[parseInt(m[2], 10) - 1] + " " + parseInt(m[3], 10);
  }
  function safeUrl(u) { return /^https?:\/\/[^\s"'<>]+$/i.test(u || "") ? u : ""; }

  function card(p) {
    var a = el("article", "ap-card"); a.id = "pet-" + (p.sample ? "sample-" : "") + p.species;
    var media = el("div", "ap-card__media");
    var photos = p.photos || [];
    var shot = el("div", "ap-card__shot");
    var main = el("img", "ap-card__photo");
    main.alt = "Photo of " + p.name + ", " + (p.breed || SP[p.species].toLowerCase());
    main.loading = "lazy"; main.decoding = "async";
    main.width = 1000; main.height = 1000;
    main.src = photos.length ? photos[0].src : "";
    shot.appendChild(main);
    if (p.sample) {
      var badge = el("span", "ap-ph", "Placeholder photo, real adoptable pets coming soon");
      shot.appendChild(badge);
    }
    media.appendChild(shot);
    if (photos.length > 1) {
      var tw = el("div", "ap-thumbs"); tw.setAttribute("role", "group"); tw.setAttribute("aria-label", "More photos of " + p.name);
      photos.forEach(function (ph, i) {
        var b = el("button", "ap-thumb"); b.type = "button"; b.setAttribute("aria-pressed", i === 0 ? "true" : "false"); b.setAttribute("aria-label", "Show photo " + (i + 1));
        var im = el("img"); im.src = ph.thumb || ph.src; im.alt = ""; im.loading = "lazy"; b.appendChild(im);
        b.addEventListener("click", function () { main.src = ph.src; $$(".ap-thumb", tw).forEach(function (x) { x.setAttribute("aria-pressed", "false"); }); b.setAttribute("aria-pressed", "true"); });
        tw.appendChild(b);
      });
      media.appendChild(tw);
    }
    var body = el("div", "ap-card__body");
    var chips = el("p", "ap-chips");
    chips.appendChild(el("span", "ap-chip", SP[p.species]));
    if (p.sample) chips.appendChild(el("span", "ap-chip ap-chip--sample", "Sample"));
    else if (!p.adopted) chips.appendChild(el("span", "ap-chip ap-chip--week", "Pet of the Week"));
    if (p.adopted) chips.appendChild(el("span", "ap-chip ap-chip--adopted", "Adopted!"));
    body.appendChild(chips);
    body.appendChild(el("h3", "ap-card__name", p.name));
    var dl = el("dl", "ap-facts");
    [["Age", p.age], ["Breed", p.breed], ["Sex", SEX[p.sex] || p.sex], ["Size", SIZE[p.size] || p.size]].forEach(function (kv) {
      var d = el("div"); d.appendChild(el("dt", null, kv[0])); d.appendChild(el("dd", null, kv[1])); dl.appendChild(d);
    });
    body.appendChild(dl);
    var good = el("p", "ap-good"); good.setAttribute("aria-label", "Good with");
    [["Kids", p.good_kids], ["Dogs", p.good_dogs], ["Cats", p.good_cats]].forEach(function (kv) {
      var v = kv[1] || "unknown"; good.appendChild(el("span", v === "yes" ? "is-yes" : (v === "no" ? "is-no" : ""), kv[0] + ": " + (GOOD[v] || "Not sure")));
    });
    body.appendChild(good);
    body.appendChild(el("p", "ap-bio", p.bio));
    var org = el("p", "ap-org"); org.appendChild(document.createTextNode("From ")); org.appendChild(el("strong", null, p.org));
    if (p.org_town) org.appendChild(document.createTextNode(" \u00b7 " + p.org_town));
    body.appendChild(org);
    if (p.fee) body.appendChild(el("p", "ap-fee", "Adoption fee: " + p.fee));
    var cta = el("p", "ap-cta"); var link = safeUrl(p.adopt_url);
    var btn = el("a", "btn btn--gold", "Meet " + p.name);
    if (link && !p.sample) { btn.href = link; btn.target = "_blank"; btn.rel = "noopener noreferrer nofollow"; var sr = el("span", "vl-sr", " (opens the shelter\u2019s page in a new tab)"); btn.appendChild(sr); }
    else { btn.href = "#shelters"; if (p.sample) btn.setAttribute("aria-disabled", "true"); }
    cta.appendChild(btn); body.appendChild(cta);
    a.appendChild(media); a.appendChild(body);
    return a;
  }

  function archiveItem(p) {
    var li = el("li", "ap-arch");
    var shot = el("div", "ap-arch__shot");
    var im = el("img"); im.alt = "Photo of " + p.name; im.loading = "lazy"; im.decoding = "async";
    im.width = 1000; im.height = 1000;
    im.src = p.photos && p.photos.length ? (p.photos[0].thumb || p.photos[0].src) : "";
    shot.appendChild(im);
    if (p.sample) shot.appendChild(el("span", "ap-ph ap-ph--thumb", "Placeholder"));
    li.appendChild(shot);
    var d = el("div");
    var h = el("p", "ap-arch__name", p.name + " "); if (p.adopted) h.appendChild(el("span", "ap-chip ap-chip--adopted", "Adopted!")); if (p.sample) h.appendChild(el("span", "ap-chip ap-chip--sample", "Sample"));
    d.appendChild(h);
    d.appendChild(el("p", "ap-arch__meta", [SP[p.species], p.breed, p.org, weekLabel(p.week)].filter(Boolean).join(" \u00b7 ")));
    var l = safeUrl(p.adopt_url);
    if (l && !p.adopted && !p.sample) { var a = el("a", "ap-arch__link", "Meet " + p.name); a.href = l; a.target = "_blank"; a.rel = "noopener noreferrer nofollow"; d.appendChild(a); }
    li.appendChild(d); return li;
  }

  function render(feed, samples) {
    var week = $("[data-ap-week]"), arch = $("[data-ap-archive]"), archEmpty = $("[data-ap-archive-empty]"), note = $("[data-ap-sample-note]");
    var any = false, usedSample = false;
    week.textContent = "";
    ["dog", "cat"].forEach(function (sp) {
      var p = feed && feed.featured && feed.featured[sp];
      if (p) { week.appendChild(card(p)); any = true; }
      else {
        var s = samples && samples.featured && samples.featured[sp];
        if (s) { s.sample = true; week.appendChild(card(s)); usedSample = true; }
        else week.appendChild(el("p", "ap-empty", "No " + sp + " is featured this week yet. Check back Monday."));
      }
    });
    if (note) note.hidden = !usedSample;
    arch.textContent = "";
    var items = (feed && feed.archive) || [];
    if (items.length) { items.forEach(function (p) { arch.appendChild(archiveItem(p)); }); if (archEmpty) archEmpty.hidden = true; }
    else if (samples && samples.archive && samples.archive.length) { samples.archive.forEach(function (p) { p.sample = true; arch.appendChild(archiveItem(p)); }); if (archEmpty) archEmpty.hidden = true; }
    else if (archEmpty) archEmpty.hidden = false;
  }

  function load() {
    var root = $("[data-ap-root]"); if (!root) return;
    var samples = null; try { samples = JSON.parse($("#ap-samples").textContent); } catch (e) {}
    var url = root.getAttribute("data-feed") || "/api/pets-feed.php", pk = root.getAttribute("data-pk") || "";
    if (pk) url += (url.indexOf("?") < 0 ? "?" : "&") + "pk=" + encodeURIComponent(pk);
    if (!window.fetch) { render(null, samples); return; }
    fetch(url, { credentials: "same-origin", headers: { Accept: "application/json" } })
      .then(function (r) { return r.json(); })
      .then(function (d) { render(d && d.ok ? d : null, samples); })
      .catch(function () { render(null, samples); });
  }

  function setError(form, msg) {
    var e = $(".nb-form__error", form); if (!e) return;
    e.textContent = msg || ""; e.hidden = !msg;
    if (msg && e.scrollIntoView) e.scrollIntoView({ block: "center" });
  }
  function initForm() {
    var form = $("[data-ap-form]"); if (!form) return;
    var started = $('input[name="started"]', form); if (started) started.value = String(Date.now());
    function send() {
      setError(form, "");
      var btn = $(".nb-submit", form); if (btn) btn.disabled = true;
      fetch(form.getAttribute("action"), { method: "POST", body: new FormData(form), credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
        .then(function (r) { return r.json().catch(function () { return {}; }); })
        .then(function (d) {
          if (btn) btn.disabled = false;
          if (!d || !d.ok) { setError(form, (d && (d.message || d.error)) || "That could not be saved. Please try again."); return; }
          var box = $("[data-ap-thanks]"), msg = $("[data-ap-thanks-msg]", box); if (msg) msg.textContent = d.message || "Thank you!";
          var pk = $('input[name="pk"]', form), pkv = pk ? pk.value : ""; form.reset(); if (pk) pk.value = pkv;
          form.hidden = true; box.hidden = false; if (box.focus) box.focus();
          if (started) started.value = String(Date.now());
        })
        .catch(function () { if (btn) btn.disabled = false; setError(form, "We could not reach the site. Please check your connection and try again."); });
    }
    form.addEventListener("submit", function (e) {
      if (!window.fetch || !window.FormData) return;
      e.preventDefault();
      if (!form.checkValidity()) { setError(form, "Please fill in each required field and tick the boxes at the bottom."); if (form.reportValidity) form.reportValidity(); return; }
      var pf = $("[data-ap-photos]", form), files = pf && pf.files ? pf.files : [];
      if (files.length < 1) { setError(form, "Please add at least one photo of the animal."); return; }
      if (files.length > 3) { setError(form, "Please choose up to 3 photos."); return; }
      for (var i = 0; i < files.length; i++) if (files[i].size > 8 * 1024 * 1024) { setError(form, "One of the photos is larger than 8 MB. Please choose smaller ones."); return; }
      send();
    });
    var back = $("[data-ap-thanks] a");
    if (back) back.addEventListener("click", function () { form.hidden = false; $("[data-ap-thanks]").hidden = true; });
  }
  function init() { load(); initForm(); }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init); else init();
})();
