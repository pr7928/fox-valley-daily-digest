/* Fox Valley Daily Digest — Real Estate form + live board.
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
  var POSTERS = { owner: "Owner", agent: "Agent", landlord: "Landlord" };
  var MAX_PHOTOS = 3;
  var MAX_BYTES = 8 * 1024 * 1024;

  function ready(fn) {
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", fn);
    else fn();
  }
  function esc(s) {
    return String(s || "").replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function safeLink(url) {
    url = String(url || "").trim();
    return /^https?:\/\//i.test(url) ? url : "";
  }
  function safePhoto(url) {
    url = String(url || "").trim();
    return /^\/images\/real-estate\/[0-9]+-[0-9]+(?:-thumb)?\.(?:webp|jpg|jpeg)$/i.test(url) ? url : "";
  }
  function numLabel(n, singular) {
    if (n === null || n === undefined || n === "") return "";
    var v = Number(n);
    if (isNaN(v)) return "";
    var s = v % 1 === 0 ? String(v) : String(v);
    return s + " " + (v === 1 ? singular : singular + "s");
  }
  function postedLabel(iso) {
    var s = String(iso || "");
    if (!s) return "";
    var d = new Date(s.length === 10 ? s + "T12:00:00" : s.replace(" ", "T"));
    if (isNaN(d.getTime())) return "";
    var months = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
    return "Posted " + months[d.getMonth()] + " " + d.getDate();
  }
  function expiresLabel(iso) {
    var s = String(iso || "");
    if (!s) return "";
    var d = new Date(s.length === 10 ? s + "T12:00:00" : s.replace(" ", "T"));
    if (isNaN(d.getTime())) return "";
    var months = ["Jan.", "Feb.", "March", "April", "May", "June", "July", "Aug.", "Sept.", "Oct.", "Nov.", "Dec."];
    return "through " + months[d.getMonth()] + " " + d.getDate();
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
    var by = [];
    if (item.poster_name) by.push(esc(item.poster_name));
    if (item.brokerage) by.push(esc(item.brokerage));
    if (item.poster_type && POSTERS[item.poster_type]) by.push(esc(POSTERS[item.poster_type]));
    if (by.length) meta.push("<span>" + by.join(" · ") + "</span>");
    var contact = "";
    if (link) {
      contact += '<a class="cn-join re-contact" href="' + esc(link) + '" target="_blank" rel="noopener noreferrer nofollow ugc">Contact</a>';
    }
    if (phone && phoneHref.length >= 10) {
      contact += ' <a class="re-phone" href="tel:+1' + esc(phoneHref.slice(-10)) + '">' + esc(phone) + "</a>";
    }
    return (
      '<article class="cn-card re-card" data-id="' + esc(id) + '" data-city="' + esc(item.city || "") +
        '" data-kind="' + esc(item.listing_kind || "") + '" data-type="' + esc(item.property_type || "") + '">' +
        fig +
        '<div class="re-card__body">' +
          '<p class="cn-card__chips"><span class="cm-chip">' + esc(kind) + "</span>" +
          (type ? ' <span class="cm-chip">' + esc(type) + "</span>" : "") +
          (city ? ' <span class="cm-chip cm-chip--city">' + esc(city) + "</span>" : "") + "</p>" +
          '<h3 class="cn-card__title">' + title + "</h3>" +
          (price ? '<p class="re-card__price">' + price + "</p>" : "") +
          (facts.length ? '<p class="re-card__facts">' + facts.join(' <span aria-hidden="true">·</span> ') + "</p>" : "") +
          (meta.length ? '<p class="cn-card__meta">' + meta.join(' <span aria-hidden="true">·</span> ') + "</p>" : "") +
          (item.description ? '<p class="cn-card__desc">' + esc(item.description) + "</p>" : "") +
          '<p class="cn-card__actions">' + contact +
            '<form class="cn-report" method="post" action="/api/realestate.php">' +
              '<input type="hidden" name="report_id" value="' + esc(id) + '">' +
              '<button type="submit" class="cn-report__btn">Report</button>' +
            "</form></p>" +
          '<p class="cn-report__done" hidden>Thanks. We’ll take a look.</p>' +
        "</div>" +
      "</article>"
    );
  }

  function currentFilters() {
    var city = document.getElementById("re-filter-city");
    var kind = document.getElementById("re-filter-kind");
    var type = document.getElementById("re-filter-type");
    return {
      city: city ? city.value : "",
      kind: kind ? kind.value : "",
      type: type ? type.value : ""
    };
  }

  function applyFilters(items) {
    var f = currentFilters();
    return (items || []).filter(function (it) {
      if (f.city && it.city !== f.city) return false;
      if (f.kind && it.listing_kind !== f.kind) return false;
      if (f.type && it.property_type !== f.type) return false;
      return true;
    });
  }

  function renderBoard(items) {
    var board = document.getElementById("re-board");
    var empty = document.querySelector(".re-empty, .cn-empty");
    var list = document.querySelector("#re-board .cn-list, .re-list");
    if (!board || !list) return;
    var shown = applyFilters(items);
    if (!shown.length) {
      list.innerHTML = "";
      if (empty) {
        empty.hidden = false;
        empty.textContent = (items && items.length)
          ? "No listings match those filters. Try another town, type, or listing kind."
          : "No listings are posted right now. New for-sale and for-rent listings in Batavia, Geneva, and St. Charles are free to post — use the form below.";
      }
      return;
    }
    if (empty) empty.hidden = true;
    list.innerHTML = shown.map(renderItem).join("");
  }

  function bindReports(root) {
    var forms = (root || document).querySelectorAll(".cn-report");
    for (var i = 0; i < forms.length; i++) {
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
    var empty = document.querySelector(".re-empty, .cn-empty");
    if (list && empty && !list.querySelector(".cn-card")) empty.hidden = false;
  }

  var cachedItems = null;

  function loadBoard() {
    fetch("/data/realestate.json", { credentials: "same-origin", cache: "no-store" })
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

    var filterIds = ["re-filter-city", "re-filter-kind", "re-filter-type"];
    filterIds.forEach(function (id) {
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
            var ok = (!f.city || c.getAttribute("data-city") === f.city)
              && (!f.kind || c.getAttribute("data-kind") === f.kind)
              && (!f.type || c.getAttribute("data-type") === f.type);
            c.hidden = !ok;
            if (ok) shown++;
          }
          var empty = document.querySelector(".re-empty, .cn-empty");
          if (empty) empty.hidden = shown > 0;
        }
      });
    });

    if (!form) return;
    var thanks = document.querySelector(".submit-thanks");
    var err = form.querySelector(".submit-error");
    var desc = form.querySelector("[name='description']");
    var count = form.querySelector("[data-desc-count]");
    var kindRadios = form.querySelectorAll("[name='listing_kind']");
    var priceLabel = form.querySelector("[data-price-label]");
    var priceInput = form.querySelector("[name='price']");
    var typeSel = form.querySelector("[name='property_type']");
    var bedsInput = form.querySelector("[name='beds']");
    var bathsInput = form.querySelector("[name='baths']");
    var photoInput = form.querySelector("[name='photos[]']");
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

    function isResidential(t) {
      return t === "single-family" || t === "townhome-condo" || t === "multi-family" || t === "apartment";
    }
    function syncType() {
      var t = typeSel ? typeSel.value : "";
      var need = isResidential(t);
      if (bedsInput) bedsInput.required = need;
      if (bathsInput) bathsInput.required = need;
    }
    if (typeSel) typeSel.addEventListener("change", syncType);
    syncType();

    if (desc && count) {
      var upd = function () { count.textContent = String((desc.value || "").length); };
      desc.addEventListener("input", upd);
      upd();
    }

    function showPreviews() {
      if (!photoInput || !previews) return;
      var files = photoInput.files ? Array.prototype.slice.call(photoInput.files, 0) : [];
      previews.innerHTML = "";
      if (!files.length) { previews.hidden = true; return; }
      previews.hidden = false;
      files.slice(0, MAX_PHOTOS).forEach(function (file) {
        var li = document.createElement("li");
        li.textContent = file.name + " (" + Math.round(file.size / 1024) + " KB)";
        previews.appendChild(li);
      });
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

    function showError(msg, field) {
      err.hidden = false;
      err.textContent = msg;
      if (field && field.focus) field.focus();
      else err.scrollIntoView({ block: "center" });
    }

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      err.hidden = true;
      syncType();
      var fields = form.querySelectorAll("input[required], select[required], textarea[required]");
      for (var f = 0; f < fields.length; f++) {
        var el = fields[f];
        if (el.type === "radio" || el.type === "checkbox" || el.type === "file") continue;
        if (el.disabled || el.closest("[hidden]")) continue;
        if (!String(el.value || "").trim()) {
          var lab = form.querySelector("label[for='" + el.id + "']");
          var name = lab ? lab.textContent.replace(/\s+/g, " ").trim() : "This field";
          showError("Please fill in: " + name + ".", el);
          return;
        }
      }
      var kindChecked = form.querySelector("[name='listing_kind']:checked");
      if (!kindChecked) {
        showError("Please choose whether this is for sale or for rent.");
        return;
      }
      var email = form.querySelector("[name='email']");
      if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
        showError("Please enter a valid email address. It stays private.", email);
        return;
      }
      var share = form.querySelector("[name='share_phone']");
      var phone = form.querySelector("[name='phone']");
      if (share && share.checked && phone && !String(phone.value || "").trim()) {
        showError("Enter the phone number you want to share, or uncheck “Show this phone number on the listing.”", phone);
        return;
      }
      if (photoInput && photoInput.files && photoInput.files.length > MAX_PHOTOS) {
        showError("Please choose up to 3 photos.", photoInput);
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
          var link = thanks.querySelector("[data-thanks-link]");
          var published = r.data.state === "published";
          label.textContent = published ? "Posted" : "Received";
          msg.textContent = r.data.message || "";
          if (published && link) {
            link.hidden = false;
            link.setAttribute("href", "/real-estate/#board");
            link.textContent = "See it on the board";
          }
          if (published) loadBoard();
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
