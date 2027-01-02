/* analytics.js — the site's one analytics loader. Every public page includes this file:
 *   <script src="assets/analytics.js" defer></script>   (adjust ../ for pages in subfolders)
 *
 * Runs Umami and Google Analytics 4 side by side while we compare them; drop either by blanking its ID.
 * - Umami sets no cookies, so it runs on every visit.
 * - Google Analytics sets cookies, so NOTHING is requested from Google Analytics until the visitor presses Accept in the
 *   cookie notice. Blanking GA_ID also turns the notice off.
 * - The choice is kept in localStorage (CONSENT_KEY) for 180 days, then we ask again.
 * - Any element with  data-cookie-settings  re-opens the notice;  data-cookie-status  shows the current choice.
 * - Never blocks the page: Umami is tiny and deferred; GA starts only after the page has fully loaded and gone idle.
 * - On localhost the notice works but no tracker is loaded (events are logged to the console instead).
 * - Pages send custom events with  window.track('event_name', { key: value })  — safe to call any time,
 *   even before the trackers have loaded or when they're blocked.
 */
(function () {
  'use strict';

  var UMAMI_ID = 'a95ca758-29c2-4a8c-ae3c-3e2d35505735';
  var GA_ID = 'G-CCV4JTG0H0';   // GA4 Measurement ID (public, not a secret). Empty = GA off.

  var CONSENT_KEY = 'satoshiFaucet.cookieConsent';
  var CONSENT_MAX_AGE_MS = 180 * 24 * 60 * 60 * 1000;
  var self = document.currentScript;
  var PRIVACY_URL = new URL('../privacy-policy', self ? self.src : location.href).href;   // right from any folder

  var gaOn = false;       // visitor accepted
  var gaLoaded = false;   // gtag.js already requested on this page

  var host = location.hostname;
  var isLocal = host === 'localhost' || host === '127.0.0.1' || host === '[::1]' || host === '' || /\.(localhost|test)$/.test(host);

  // Events sent before Umami has loaded wait here.
  var umamiQueue = [];
  function flushUmami() {
    if (!window.umami || typeof window.umami.track !== 'function') return;
    while (umamiQueue.length) { var e = umamiQueue.shift(); try { window.umami.track(e[0], e[1]); } catch (_) {} }
  }

  window.track = function (name, data) {
    if (!name) return;
    data = data || {};
    if (isLocal) { try { console.info('[analytics]', name, data); } catch (_) {} return; }
    if (UMAMI_ID) { umamiQueue.push([name, data]); flushUmami(); }
    if (gaOn && typeof window.gtag === 'function') { try { window.gtag('event', name, data); } catch (_) {} }
  };

  // --- Umami (about 2 KB, no cookies) ---
  if (UMAMI_ID && !isLocal) {
    var u = document.createElement('script');
    u.defer = true;
    u.src = 'https://cloud.umami.is/script.js';
    u.setAttribute('data-website-id', UMAMI_ID);
    u.onload = flushUmami;
    document.head.appendChild(u);
  }

  if (!GA_ID) return;

  // --- Google Analytics 4 (only after Accept) ---
  function startGa() {
    gaOn = true;
    window['ga-disable-' + GA_ID] = false;
    if (isLocal) { try { console.info('[analytics] Google Analytics would start here'); } catch (_) {} return; }
    if (gaLoaded) return;
    gaLoaded = true;

    // gtag() works straight away: calls queue in dataLayer until gtag.js arrives.
    window.dataLayer = window.dataLayer || [];
    window.gtag = function () { window.dataLayer.push(arguments); };
    window.gtag('js', new Date());
    window.gtag('config', GA_ID);

    var loadGa = function () {
      if (!gaOn) { gaLoaded = false; return; }   // declined again before it loaded
      var g = document.createElement('script');
      g.async = true;
      g.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(GA_ID);
      document.head.appendChild(g);
    };
    var whenIdle = function () {
      if ('requestIdleCallback' in window) window.requestIdleCallback(loadGa, { timeout: 3000 });
      else setTimeout(loadGa, 1);
    };
    if (document.readyState === 'complete') whenIdle();
    else window.addEventListener('load', whenIdle, { once: true });
  }

  // Stops GA and removes its cookies (also the ones set before this notice existed).
  function stopGa() {
    gaOn = false;
    window['ga-disable-' + GA_ID] = true;
    var parts = location.hostname.split('.');
    var domains = [''];
    for (var i = 0; i < parts.length; i++) domains.push('; domain=.' + parts.slice(i).join('.'));
    document.cookie.split(';').forEach(function (c) {
      var name = c.split('=')[0].trim();
      if (name !== '_ga' && name.indexOf('_ga_') !== 0) return;
      domains.forEach(function (d) { document.cookie = name + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/' + d; });
    });
  }

  // --- Cookie notice ---
  var banner = null;
  var opener = null;

  function readChoice() {
    try {
      var saved = JSON.parse(localStorage.getItem(CONSENT_KEY));
      var age = saved ? Date.now() - saved.at : NaN;
      if (age >= 0 && age < CONSENT_MAX_AGE_MS && (saved.choice === 'accepted' || saved.choice === 'declined')) return saved.choice;
    } catch (_) { /* storage blocked or damaged: treat as "not chosen yet" */ }
    return null;
  }

  function addStyles() {
    if (document.getElementById('tsf-consent-css')) return;
    var font = '-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif';
    var style = document.createElement('style');
    style.id = 'tsf-consent-css';
    style.textContent =
      '#tsf-consent{position:fixed;inset-inline:16px;bottom:16px;z-index:2147483000;box-sizing:border-box;max-width:760px;margin:0 auto;padding:16px 20px;display:flex;align-items:center;gap:18px;background:#16213e;color:#e6eaf2;border:1px solid #45557d;border-radius:10px;box-shadow:0 12px 40px rgba(0,0,0,.45);font:400 14px/1.55 ' + font + ';text-align:start;pointer-events:auto}' +
      '#tsf-consent *{box-sizing:border-box}' +
      '#tsf-consent:focus{outline:none}' +
      '#tsf-consent p{flex:1 1 auto;min-width:0;margin:0;padding:0;color:#e6eaf2;font-size:14px;line-height:1.55}' +
      '#tsf-consent strong{color:#fff}' +
      '#tsf-consent a{color:#ffb454;text-decoration:underline;text-underline-offset:3px}' +
      '#tsf-consent .tsf-actions{display:flex;gap:10px;flex:none}' +
      '#tsf-consent button{width:auto;min-width:104px;min-height:44px;margin:0;padding:10px 16px;border:1px solid #7e8fb8;border-radius:8px;background:#25335a;color:#fff;font:700 14px/1.2 ' + font + ';text-transform:none;letter-spacing:normal;box-shadow:none;cursor:pointer}' +
      '#tsf-consent button:hover{background:#34467a;border-color:#aab8dc}' +
      '#tsf-consent button:focus-visible,#tsf-consent a:focus-visible{outline:2px solid #ffb454;outline-offset:3px}' +
      '@media(max-width:600px){#tsf-consent{inset-inline:10px;bottom:10px;padding:14px;flex-direction:column;align-items:stretch;gap:12px}#tsf-consent button{flex:1 1 0}}' +
      '@media print{#tsf-consent{display:none}}';
    document.head.appendChild(style);
  }

  function closeBanner() {
    if (!banner) return;
    banner.remove();
    banner = null;
    if (opener) { opener.focus(); opener = null; }
  }

  function showStatus(choice) {
    var text = choice === 'accepted' ? 'Analytics cookies are on.'
      : choice === 'declined' ? 'Analytics cookies are off.'
      : 'You have not chosen yet, so analytics cookies are off.';
    document.querySelectorAll('[data-cookie-status]').forEach(function (el) { el.textContent = text; });
  }

  function choose(choice) {
    try { localStorage.setItem(CONSENT_KEY, JSON.stringify({ choice: choice, at: Date.now() })); }
    catch (_) { /* storage blocked: the choice lasts for this page only */ }
    if (choice === 'accepted') startGa(); else stopGa();
    closeBanner();
    showStatus(choice);
  }

  function openBanner() {
    if (banner) return;
    addStyles();
    banner = document.createElement('div');
    banner.id = 'tsf-consent';
    banner.setAttribute('role', 'region');
    banner.setAttribute('aria-label', 'Cookie notice');
    banner.tabIndex = -1;
    banner.innerHTML =
      '<p><strong>Can we use analytics cookies?</strong> They let Google Analytics show us how people find and use the faucet. ' +
      'Claims and games work the same if you decline. <a>Privacy policy</a></p>' +
      '<div class="tsf-actions"><button type="button" data-choice="declined">Decline</button>' +
      '<button type="button" data-choice="accepted">Accept</button></div>';
    banner.querySelector('a').href = PRIVACY_URL;
    banner.addEventListener('click', function (e) {
      var b = e.target.closest('button[data-choice]');
      if (b) choose(b.getAttribute('data-choice'));
    });
    // The games listen for keys and taps on the whole page; keep the notice's own ones to itself.
    ['keydown', 'keyup', 'pointerdown', 'mousedown', 'touchstart'].forEach(function (t) {
      banner.addEventListener(t, function (e) { e.stopPropagation(); }, { passive: true });
    });
    document.body.appendChild(banner);
  }

  var choice = readChoice();
  if (choice === 'accepted') startGa(); else stopGa();

  function ready() {
    document.addEventListener('click', function (e) {
      var link = e.target.closest && e.target.closest('[data-cookie-settings]');
      if (!link) return;
      e.preventDefault();
      openBanner();
      opener = link;
      banner.focus();
    });
    showStatus(choice);
    if (!choice) openBanner();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ready);
  else ready();
})();
