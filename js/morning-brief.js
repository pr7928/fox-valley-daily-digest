/* 60-Second Morning Brief + Friday 60-Second Weekend Preview player (GB-505, GB-506). Progressive enhancement for [data-mb-player]. */
(function () {
  'use strict';
  var SPEEDS = [1, 1.25, 1.5, 0.75];
  var counted = {};

  function fmt(t) {
    if (!isFinite(t) || t < 0) return '--:--';
    t = Math.floor(t);
    var m = Math.floor(t / 60), s = t % 60;
    return m + ':' + (s < 10 ? '0' : '') + s;
  }

  function ga(name, p) {
    try {
      if (typeof window.gtag === 'function') {
        window.gtag('event', name, { episode_date: p.date, episode_title: p.title, placement: p.placement });
      }
    } catch (e) { /* analytics must never break playback */ }
  }

  function beacon(p, kind) {
    try {
      var body = JSON.stringify({ date: p.date, event: kind, placement: p.placement });
      var url = p.endpoint;
      if (navigator.sendBeacon) {
        navigator.sendBeacon(url, new Blob([body], { type: 'application/json' }));
      } else if (window.fetch) {
        fetch(url, { method: 'POST', body: body, headers: { 'Content-Type': 'application/json' }, keepalive: true }).catch(function () {});
      }
    } catch (e) { /* counting is best-effort */ }
  }

  function setup(box) {
    var audio = box.querySelector('audio');
    var btn = box.querySelector('[data-mb-toggle]');
    var seek = box.querySelector('[data-mb-seek]');
    var cur = box.querySelector('[data-mb-cur]');
    var dur = box.querySelector('[data-mb-dur]');
    var status = box.querySelector('[data-mb-status]');
    if (!audio || !btn) return;
    var series = box.getAttribute('data-mb-series') === 'weekend_preview' ? 'weekend_preview' : 'morning_brief';
    var p = { date: box.getAttribute('data-episode') || '', title: box.getAttribute('data-title') || '',
              placement: box.getAttribute('data-placement') || 'archive', series: series,
              endpoint: box.getAttribute('data-mb-endpoint') || (series === 'weekend_preview' ? '/api/weekend-preview-play.php' : '/api/morning-brief-play.php') };
    var playLabel = btn.getAttribute('aria-label') || 'Play';

    function say(msg) { if (status) status.textContent = msg; }
    function paint() {
      var d = audio.duration;
      if (isFinite(d) && d > 0) {
        Array.prototype.forEach.call(box.querySelectorAll('[data-mb-dur]'), function (el) { el.textContent = fmt(d); });
        var pct = Math.min(100, (audio.currentTime / d) * 100);
        if (seek) { seek.value = String(Math.round(pct * 10)); seek.style.setProperty('--mb-pct', pct + '%'); seek.setAttribute('aria-valuetext', fmt(audio.currentTime) + ' of ' + fmt(d)); }
      }
      if (cur) cur.textContent = fmt(audio.currentTime || 0);
    }
    function state() {
      var playing = !audio.paused && !audio.ended;
      box.classList.toggle('is-playing', playing);
      btn.setAttribute('aria-label', playing ? 'Pause the Morning Brief' : playLabel);
    }
    // GB-510: slim homepage audio bar. Mark a player "engaged" from its first Play until it ends,
    // so the seek/time strip stays visible while playing or paused mid-episode and collapses when finished.
    function engage() {
      var pair = box.closest ? box.closest('.ab-pair') : null;
      if (!pair) return;
      Array.prototype.forEach.call(pair.querySelectorAll('[data-mb-player].is-engaged'), function (o) {
        if (o !== box) o.classList.remove('is-engaged');
      });
      box.classList.add('is-engaged');
    }

    btn.addEventListener('click', function () {
      if (audio.paused || audio.ended) {
        // pause any other brief that is playing
        Array.prototype.forEach.call(document.querySelectorAll('[data-mb-player] audio'), function (a) { if (a !== audio && !a.paused) a.pause(); });
        var r = audio.play();
        if (r && r.catch) r.catch(function () { box.classList.add('is-error'); say('Audio unavailable right now.'); });
      } else {
        audio.pause();
      }
    });
    audio.addEventListener('play', function () {
      state(); engage(); say('Playing');
      var key = p.series + '|' + p.placement + '|' + p.date;
      if (!counted[key]) { counted[key] = true; ga(p.series + '_play', p); beacon(p, 'play'); }
    });
    audio.addEventListener('pause', function () { state(); });
    audio.addEventListener('ended', function () {
      state(); box.classList.remove('is-engaged'); say('Finished');
      ga(p.series + '_complete', p); beacon(p, 'complete');
      if (seek) { seek.value = '0'; seek.style.setProperty('--mb-pct', '0%'); }
    });
    audio.addEventListener('loadedmetadata', paint);
    audio.addEventListener('durationchange', paint);
    audio.addEventListener('timeupdate', paint);
    audio.addEventListener('error', function () { box.classList.add('is-error'); });
    if (seek) {
      seek.addEventListener('input', function () {
        var d = audio.duration;
        if (isFinite(d) && d > 0) { audio.currentTime = (parseInt(seek.value, 10) / 1000) * d; paint(); }
      });
    }
    var speed = box.querySelector('[data-mb-speed]');
    if (speed) {
      var idx = 0;
      speed.addEventListener('click', function () {
        idx = (idx + 1) % SPEEDS.length;
        audio.playbackRate = SPEEDS[idx];
        speed.textContent = SPEEDS[idx] + 'x';
        speed.setAttribute('aria-label', 'Playback speed ' + SPEEDS[idx] + 'x');
      });
    }
    var copy = box.querySelector('[data-mb-copy]');
    if (copy) {
      copy.addEventListener('click', function () {
        var link = box.getAttribute('data-link') || location.href;
        var done = function () { var old = copy.textContent; copy.textContent = 'Link copied'; setTimeout(function () { copy.textContent = old; }, 1800); };
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(link).then(done, function () { window.prompt('Copy this link:', link); });
        } else { window.prompt('Copy this link:', link); }
      });
    }
    state();
    paint();
  }

  function openHash() {
    var id = (location.hash || '').slice(1);
    if (!/^\d{4}-\d{2}-\d{2}$/.test(id)) return;
    var el = document.getElementById(id);
    if (!el) return;
    var det = el.querySelector('details');
    if (det) det.open = true;
  }

  function init() {
    Array.prototype.forEach.call(document.querySelectorAll('[data-mb-player]'), setup);
    openHash();
    window.addEventListener('hashchange', openHash);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
