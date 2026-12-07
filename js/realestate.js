/* Fox Valley Daily Digest — Real Estate: Current Listings board + List Your Home form.
   The form works without this file (plain POST to /api/realestate.php). */
(function () {
  "use strict";
  var TYPES = {
    "single-family": "Single-family",
    "townhome-condo": "Townhome / condo",
    "multi-family": "Multi-family",
    apartment: "Apartment",
    land: "Land",
    commercial: "Commercial"
  };
  var CITIES = { batavia: "Batavia", geneva: "Geneva", "st-charles": "St. Charles" };
  var KINDS = { sale: "For sale", rent: "For rent" };
  var POSTERS = { owner: "owner", agent: "agent", landlord: "landlord" };
  var MAX_PHOTOS = 3;
  var MAX_BYTES = 8 * 1024 * 1024;
  var EMPTY_TEXT = "No agent or landlord listings are posted yet. Be the first: it takes about two minutes and it is free. In the meantime, use the search buttons above to see every home for sale right now.";

  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }
  function esc(s) {
    return String(s === null || s === undefined ? "" : s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function safeLink(url) {
    url = String(url || "").trim();
    return /^https?:\/\//i.test(url) ? url : "";
  }
  function safePhoto(url) {
    url = String(url || "").trim();
    return /^\/images\/real-estate\/[0-9]+-[0-9]+(?:-thumb)?\.(?:webp|jpg|jpeg)$/i.test(url) ? url : "";
  }
  function safeEmail(e) {
    e = String(e || "").trim();
    return /^[^\s@<>"']+@[^\s@<>"']+\.[^\s@<>"']+$/.test(e) ? e : "";
  }
  function numLabel(n, singular) {
    if (n === null || n === undefined || n === "") return "";
    var v = Number(n);
    if (isNaN(v)) return "";
    return String(v) + " " + (v === 1 ? singular : singular + "s");
  }
  var MONTHS = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
  function parseDate(iso) {
    var s = String(iso || "");
    if (!s) return null;
    var d = new Date(s.length === 10 ? s + "T12:00:00" : s.replace(" ", "T"));
    return isNaN(d.getTime()) ? null : d;
  }
  function postedLabel(iso) {
    var d = parseDate(iso);
    return d ? "Posted " + MONTHS[d.getMonth()] + " " + d.getDate() : "";
  }
  function expiresLabel(iso) {
    var d = parseDate(iso);
    return d ? "through " + MONTHS[d.getMonth()] + " " + d.getDate() : "";
  }
  // Expiry is enforced at read time too: a listing whose 60 days ended is never drawn, even from a stale feed.
  function todayIso() {
    var n = new Date();
    var m = n.getMonth() + 1, d = n.getDate();
    return n.getFullYear() + "-" + (m < 10 ? "0" : "") + m + "-" + (d < 10 ? "0" : "") + d;
  }
  function notExpired(item) {
    var e = String(item.expires || "").slice(0, 10);
    return !e || e >= todayIso();
  }

  function listedBy(item) {
    var name = String(item.poster_name || "").trim();
    var brokerage = String(item.brokerage || "").trim();
    if (!name && !brokerage) return "";
    var who = name ? esc(name) : "";
    if (brokerage) who = (who ? who + ", " : "") + esc(brokerage);
    if (item.poster_type === "owner" || item.poster_type === "landlord") who += " (" + esc(POSTERS[item.poster_type]) + ")";
    return '<p class="re-card__by">Listed by <strong>' + who + "</strong></p>";
  }

  function renderItem(item) {
    var title = esc(item.title || "Listing");
    var kind = KINDS[item.listing_kind] || "Listing";
    var type = TYPES[item.property_type] || "";
    var city = CITIES[item.city] || "";
    var price = esc(item.price_label || "");
    var link = safeLink(item.listing_link);
    var phone = String(item.phone || "").trim();
    var phoneHref = phone.replace(/[^\d+]/g, "");
    var email = safeEmail(item.agent_email);
    var id = String(item.id || "");
    var photos = Array.isArray(item.photos) ? item.photos : [];
    var fig = "";
    if (photos.length) {
      var first = photos[0] || {};
      var src = safePhoto(first.thumb || first.src);
      var full = safePhoto(first.src) || src;
      if (src) {
        fig = '<div class="re-card__media"><a class="re-card__photo" href="' + esc(full) + '" target="_blank" rel="noopener noreferrer">' +
          '<img src="' + esc(src) + '" alt="" width="' + esc(first.w || 480) + '" height="' + esc(first.h || 320) + '" loading="lazy"></a>';
        if (photos.length > 1) {
          fig += '<p class="re-card__thumbs">';
          for (var i = 1; i < photos.length && i < 3; i++) {
            var p = photos[i] || {};
            var t = safePhoto(p.thumb || p.src);
            var f = safePhoto(p.src) || t;
            if (t) fig += '<a href="' + esc(f) + '" target="_blank" rel="noopener noreferrer"><img src="' + esc(t) + '" alt="" loading="lazy"></a>';
          }
          fig += "</p>";
        }
        fig += "</div>";
      }
    }
    var facts = [];
    var beds = numLabel(item.beds, "bed");
    var baths = numLabel(item.baths, "bath");
    if (beds) facts.push(beds);
    if (baths) facts.push(baths);
    if (item.sqft) facts.push(Number(item.sqft).toLocaleString() + " sq ft");
    var meta = [];
    if (item.address) meta.push("<span>" + esc(item.address) + "</span>");
    var posted = postedLabel(item.posted);
    var until = expiresLabel(item.expires);
    if (posted) meta.push("<span>" + esc(posted) + (until ? " · " + until : "") + "</span>");
    var contact = "";
    if (link) {
      contact += '<a class="btn btn--gold re-contact" href="' + esc(link) + '" target="_blank" rel="noopener noreferrer nofollow ugc">View listing</a>';
    }
    if (phone && phoneHref.length >= 10) {
      contact += ' <a class="re-phone" href="tel:+1' + esc(phoneHref.slice(-10)) + '">' + esc(phone) + "</a>";
    }
    if (email) {
      contact += ' <a class="re-phone" href="mailto:' + esc(email) + '">Email</a>';
    }
    return (
      '<article class="cn-card re-card" data-id="' + esc(id) + '" data-city="' + esc(item.city || "") +
        '" data-kind="' + esc(item.listing_kind || "") + '" data-type="' + esc(item.property_type || "") +
        '" data-price="' + esc(item.price || 0) + '" data-beds="' + esc(item.beds === null || item.beds === undefined ? "" : item.beds) +
        '" data-expires="' + esc(item.expires || "") + '">' +
        fig +
        '<div class="re-card__body">' +
          '<p class="cn-card__chips"><span class="cm-chip">' + esc(kind) + "</span>" +
          (type ? ' <span class="cm-chip">' + esc(type) + "</span>" : "") +
          (city ? ' <span class="cm-chip cm-chip--city">' + esc(city) + "</span>" : "") + "</p>" +
          '<h3 class="cn-card__title">' + title + "</h3>" +
          (price ? '<p class="re-card__price">' + price + "</p>" : "") +
          (facts.length ? '<p class="re-card__facts">' + facts.join(' <span aria-hidden="true">·</span> ') + "</p>" : "") +
          (meta.length ? '<p class="cn-card__meta">' + meta.join(' <span aria-hidden="true">·</span> ') + "</p>" : "") +
          listedBy(item) +
          (item.description ? '<p class="cn-card__desc">' + esc(item.description) + "</p>" : "") +
          '<p class="cn-card__actions">' + contact +
            '<form class="cn-report" method="post" action="/api/realestate.php">' +
              '<input type="hidden" name="report_id" value="' + esc(id) + '">' +
              '<button type="submit" class="cn-report__btn">Report a problem</button>' +
            "</form></p>" +
          '<p class="cn-report__done" hidden>Thanks. We’ll take a look.</p>' +
        "</div>" +
      "</article>"
    );
  }

  function val(id) {
    var el = document.getElementById(id);
    return el ? el.value : "";
  }
  function currentFilters() {
    return {
      city: val("re-filter-city"),
      kind: val("re-filter-kind"),
      type: val("re-filter-type"),
      price: Number(val("re-filter-price")) || 0,
      beds: Number(val("re-filter-beds")) || 0
    };
  }
  function anyFilter(f) {
    return !!(f.city || f.kind || f.type || f.price || f.beds);
  }
  function passes(f, it) {
    if (f.city && it.city !== f.city) return false;
    if (f.kind && it.listing_kind !== f.kind) return false;
    if (f.type && it.property_type !== f.type) return false;
    if (f.price && it.listing_kind !== "rent" && Number(it.price) > f.price) return false;
    if (f.beds && (it.beds === null || it.beds === undefined || Number(it.beds) < f.beds)) return false;
    return true;
  }

  function setEmpty(empty, text) {
    if (!empty) return;
    var p = empty.querySelector("p");
    if (p) p.textContent = text;
    var cta = empty.querySelector("a");
    if (cta) cta.hidden = text !== EMPTY_TEXT;
  }

  function setCount(n, total) {
    var c = document.getElementById("re-count");
    if (!c) return;
    if (!total) { c.textContent = ""; c.hidden = true; return; }
    c.hidden = false;
    c.textContent = "Showing " + n + " of " + total + (total === 1 ? " listing" : " listings");
  }

  function renderBoard(items) {
    var board = document.getElementById("re-board");
    var empty = document.querySelector("#re-board .re-empty");
    var list = document.querySelector("#re-board .cn-list, .re-list");
    if (!board || !list) return;
    var live = (items || []).filter(notExpired);
    var f = currentFilters();
    var shown = live.filter(function (it) { return passes(f, it); });
    setCount(shown.length, live.length);
    if (!shown.length) {
      list.innerHTML = "";
      if (empty) {
        empty.hidden = false;
        setEmpty(empty, live.length && anyFilter(f)
          ? "No listings match those filters. Try another town, price, or type."
          : EMPTY_TEXT);
      }
      return;
    }
    if (empty) empty.hidden = true;
    list.innerHTML = shown.map(renderItem).join("");
  }

  function bindReports(root) {
    var forms = (root || document).querySelectorAll(".cn-report");
    for (var i = 0; i < forms.length; i++) {
      if (forms[i].getAttribute("data-bound")) continue;
      forms[i].setAttribute("data-bound", "1");
      forms[i].addEventListener("submit", function (event) {
        event.preventDefault();
        var form = event.currentTarget;
        if (!window.confirm("Report this listing for review? It will come down until we can take a look.")) return;
        var btn = form.querySelector("[type='submit']");
        if (btn) btn.disabled = true;
        fetch(form.getAttribute("action") || "/api/realestate.php", {
          method: "POST",
          body: new FormData(form),
          credentials: "same-origin",
          headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" }
        })
          .then(function (res) { return res.json().then(function (data) { return { ok: res.ok && data && data.ok, data: data || {} }; }); })
          .then(function (r) {
            var card = form.closest(".cn-card");
            if (r.ok && card) {
              var done = card.querySelector(".cn-report__done");
              form.hidden = true;
              if (done) { done.hidden = false; }
              window.setTimeout(function () { card.remove(); maybeEmpty(); }, 1200);
            } else if (btn) {
              btn.disabled = false;
            }
          })
          .catch(function () { form.submit(); });
      });
    }
  }

  function maybeEmpty() {
    var list = document.querySelector("#re-board .cn-list, .re-list");
    var empty = document.querySelector("#re-board .re-empty");
    if (list && empty && !list.querySelector(".cn-card")) {
      empty.hidden = false;
      setEmpty(empty, EMPTY_TEXT);
      setCount(0, 0);
    }
  }

  var cachedItems = null;

  function loadBoard() {
    return fetch("/data/realestate.json", { credentials: "same-origin", cache: "no-store" })
      .then(function (res) { return res.ok ? res.json() : null; })
      .then(function (data) {
        if (!data || !Array.isArray(data.items)) return;
        cachedItems = data.items;
        renderBoard(cachedItems);
        bindReports(document.getElementById("re-board"));
      })
      .catch(function () { bindReports(document.getElementById("re-board")); });
  }

  ready(function () {
    var form = document.getElementById("re-form");
    bindReports(document.getElementById("re-board"));
    loadBoard();

    ["re-filter-city", "re-filter-kind", "re-filter-type", "re-filter-price", "re-filter-beds"].forEach(function (id) {
      var el = document.getElementById(id);
      if (!el) return;
      el.addEventListener("change", function () {
        if (cachedItems) {
          renderBoard(cachedItems);
          bindReports(document.getElementById("re-board"));
        } else {
          var cards = document.querySelectorAll("#re-board .re-card");
          var f = currentFilters();
          var shown = 0;
          for (var i = 0; i < cards.length; i++) {
            var c = cards[i];
            var it = {
              city: c.getAttribute("data-city"), listing_kind: c.getAttribute("data-kind"), property_type: c.getAttribute("data-type"),
              price: c.getAttribute("data-price"), beds: c.getAttribute("data-beds") === "" ? null : c.getAttribute("data-beds")
            };
            var ok = passes(f, it);
            c.hidden = !ok;
            if (ok) shown++;
          }
          var empty = document.querySelector("#re-board .re-empty");
          if (empty) {
            empty.hidden = shown > 0;
            if (!shown) setEmpty(empty, "No listings match those filters. Try another town, price, or type.");
          }
        }
      });
    });

    if (!form) return;
    var thanks = document.querySelector("#post .submit-thanks");
    var err = form.querySelector(".submit-error");
    var desc = form.querySelector("[name='description']");
    var count = form.querySelector("[data-desc-count]");
    var kindRadios = form.querySelectorAll("[name='listing_kind']");
    var priceLabel = form.querySelector("[data-price-label]");
    var priceInput = form.querySelector("[name='price']");
    var posterSel = form.querySelector("[name='poster_type']");
    var nameLabel = form.querySelector("[data-name-label]");
    var brokerageInput = form.querySelector("[name='brokerage']");
    var photoInput = form.querySelector("[name='photos[]']");
    var rightsLabel = form.querySelector("[data-re-rights]");
    var rightsInput = form.querySelector("[name='rights_ok']");
    var previews = form.querySelector("[data-re-previews]");

    function listingKind() {
      var r = form.querySelector("[name='listing_kind']:checked");
      return r ? r.value : "sale";
    }
    function syncKind() {
      var rent = listingKind() === "rent";
      if (priceLabel) priceLabel.textContent = rent ? "Monthly rent" : "Price";
      if (priceInput) priceInput.setAttribute("placeholder", rent ? "$1,850" : "$425,000");
    }
    for (var j = 0; j < kindRadios.length; j++) kindRadios[j].addEventListener("change", syncKind);
    syncKind();

    var FSBO_FORM = "for-sale-by-owner/#list";
    function goFsbo() {
      window.location.href = FSBO_FORM;
    }
    function syncPoster() {
      var type = posterSel ? posterSel.value : "agent";
      if (type === "owner") {
        posterSel.value = "agent";
        goFsbo();
        return;
      }
      var agent = type === "agent";
      if (nameLabel) nameLabel.textContent = agent ? "Listing agent name" : "Landlord name";
      if (brokerageInput) {
        brokerageInput.required = agent;
        var wrap = brokerageInput.closest(".sf");
        if (wrap) wrap.style.display = agent ? "" : "none";
      }
      for (var k = 0; k < kindRadios.length; k++) {
        kindRadios[k].disabled = type === "landlord" && kindRadios[k].value === "sale";
      }
      if (type === "landlord") {
        var rent = form.querySelector("[name='listing_kind'][value='rent']");
        if (rent) rent.checked = true;
      }
      syncKind();
    }
    if (posterSel) posterSel.addEventListener("change", syncPoster);
    syncPoster();

    if (desc && count) {
      var upd = function () { count.textContent = String((desc.value || "").length); };
      desc.addEventListener("input", upd);
      upd();
    }

    function showPreviews() {
      if (!photoInput || !previews) return;
      var files = photoInput.files ? Array.prototype.slice.call(photoInput.files, 0) : [];
      previews.innerHTML = "";
      if (rightsLabel) rightsLabel.hidden = !files.length;
      if (rightsInput) rightsInput.required = !!files.length;
      if (!files.length) { previews.hidden = true; return; }
      previews.hidden = false;
      files.slice(0, MAX_PHOTOS).forEach(function (file) {
        var li = document.createElement("li");
        li.textContent = file.name + " (" + Math.round(file.size / 1024) + " KB)";
        previews.appendChild(li);
      });
    }
    function showError(msg, field) {
      err.hidden = false;
      err.textContent = msg;
      if (field && field.focus) field.focus();
      else err.scrollIntoView({ block: "center" });
    }
    if (photoInput) {
      photoInput.addEventListener("change", function () {
        var files = photoInput.files ? Array.prototype.slice.call(photoInput.files, 0) : [];
        if (files.length > MAX_PHOTOS) {
          showError("Please choose up to 3 photos.");
          photoInput.value = "";
          showPreviews();
          return;
        }
        for (var i = 0; i < files.length; i++) {
          if (files[i].size > MAX_BYTES) {
            showError("Each photo must be 8 MB or smaller. “" + files[i].name + "” is too large.");
            photoInput.value = "";
            showPreviews();
            return;
          }
        }
        showPreviews();
      });
    }

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      err.hidden = true;
      var fields = form.querySelectorAll("input[required], select[required], textarea[required]");
      for (var f = 0; f < fields.length; f++) {
        var el = fields[f];
        if (el.type === "radio" || el.type === "checkbox" || el.type === "file") continue;
        if (el.disabled || el.closest("[hidden]") || (el.closest(".sf") && el.closest(".sf").style.display === "none")) continue;
        if (!String(el.value || "").trim()) {
          var lab = form.querySelector("label[for='" + el.id + "']");
          var name = lab ? lab.textContent.replace(/\s*\((optional|public|private)[^)]*\)/g, "").replace(/\s+/g, " ").trim() : "This field";
          showError("Please fill in: " + name + ".", el);
          return;
        }
      }
      var email = form.querySelector("[name='email']");
      if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
        showError("Please enter a valid email address. It stays private.", email);
        return;
      }
      var pub = form.querySelector("[name='agent_email']");
      if (pub && pub.value.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(pub.value.trim())) {
        showError("Please enter a valid public contact email, or leave it blank.", pub);
        return;
      }
      var link = form.querySelector("[name='listing_link']");
      var phone = form.querySelector("[name='phone']");
      if (!(link && link.value.trim()) && !(phone && phone.value.trim()) && !(pub && pub.value.trim())) {
        showError("Please give buyers a way to reach you: add a listing link, a public phone number, or a public contact email.", link);
        return;
      }
      if (photoInput && photoInput.files && photoInput.files.length > MAX_PHOTOS) {
        showError("Please choose up to 3 photos.", photoInput);
        return;
      }
      if (photoInput && photoInput.files && photoInput.files.length && rightsInput && !rightsInput.checked) {
        showError("Please confirm you took the photo or have the right to use it.", rightsInput);
        return;
      }
      var auth = form.querySelector("[name='auth_ok']");
      if (auth && !auth.checked) {
        showError("Please confirm the listing is real and you are authorized to advertise it.", auth);
        return;
      }
      var agree = form.querySelector(".legal-agree__input[name='legal_agree']");
      if (agree && !agree.checked) {
        var ae = form.querySelector(".legal-agree__error");
        if (ae) ae.hidden = false;
        showError("Please confirm you have read and agree to the Legal Statements.", agree);
        return;
      }
      var btn = form.querySelector("[type='submit']");
      var prev = btn.textContent;
      btn.disabled = true;
      btn.textContent = "Sending…";
      fetch(form.getAttribute("action") || "/api/realestate.php", {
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
          var link2 = thanks.querySelector("[data-thanks-link]");
          var published = r.data.state === "published";
          label.textContent = published ? "Listed" : "Received";
          msg.textContent = r.data.message || "";
          var box = thanks.querySelector("[data-thanks-manage]");
          if (box && r.data.manage_url) {
            box.hidden = false;
            var inp = box.querySelector("[data-thanks-manage-url]");
            if (inp) inp.value = r.data.manage_url;
          }
          if (published && link2) {
            link2.hidden = false;
            link2.setAttribute("href", "#board");
            link2.textContent = "See it on the board";
          }
          if (published) loadBoard();
          thanks.focus();
          thanks.scrollIntoView({ block: "start" });
        })
        .catch(function () {
          btn.disabled = false;
          btn.textContent = prev;
          showError("We couldn’t reach the server. Please check your connection and try again.");
        });
    });

    var again = thanks && thanks.querySelector("[data-thanks-again]");
    if (again) {
      again.addEventListener("click", function (e) {
        e.preventDefault();
        form.reset();
        syncKind(); syncPoster(); showPreviews();
        var btn2 = form.querySelector("[type='submit']");
        btn2.disabled = false;
        btn2.textContent = "List This Home";
        thanks.hidden = true;
        var box = thanks.querySelector("[data-thanks-manage]");
        if (box) box.hidden = true;
        form.hidden = false;
        form.scrollIntoView({ block: "start" });
      });
    }

    var copy = thanks && thanks.querySelector("[data-thanks-copy]");
    if (copy) {
      copy.addEventListener("click", function () {
        var inp = thanks.querySelector("[data-thanks-manage-url]");
        if (!inp) return;
        inp.select();
        try {
          if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(inp.value);
          else document.execCommand("copy");
          copy.textContent = "Copied";
        } catch (e) { /* select-only fallback */ }
      });
    }
  });
})();
