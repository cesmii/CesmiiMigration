/**
 * app.js — Client-side interactivity for the site chrome.
 *
 * Handles: mobile nav toggle, dropdown open/close, scroll effect on header.
 * The nav and footer HTML are server-rendered — nothing is injected here.
 */

document.addEventListener('DOMContentLoaded', () => {
  initDebug();
  initDevMode();
  initNavToggle();
  initDropdowns();
  initScrollEffect();
  initHubSpotLinkRewrite();
});

/**
 * Debug mode: ?debug=true in the query string outlines proxied HubSpot content
 * and labels it with the URL it was fetched from (data-source on .content-proxy),
 * so it is obvious what is content and what is site framework. Links whose href
 * the proxy rewrote carry data-hs-original; in debug mode they get a dotted red
 * underline and a tooltip showing the original URL.
 *
 * The query string is the only switch: no parameter, no debug mode. So that it
 * survives clicking through the site, same-site links get ?debug=true appended
 * at click time. Add further debug-only behaviour here.
 */
function initDebug() {
  if (new URLSearchParams(location.search).get('debug') !== 'true') return;

  document.documentElement.classList.add('debug');
  document.querySelectorAll('a[data-hs-original]').forEach(debugLabelLink);
  carryFlag('debug', 'true');
}

/**
 * Dev mode: ?devMode=on makes the server fetch each page live from HubSpot instead
 * of its 5-minute cache (HS_DEV_MODE_PARAM in proxy.php), so HubSpot edits show on
 * reload. A corner badge says it is on. Like debug mode, it follows you around.
 */
function initDevMode() {
  if (new URLSearchParams(location.search).get('devMode') !== 'on') return;

  document.documentElement.classList.add('dev-mode');
  carryFlag('devMode', 'on');
}

// Carry a query flag onto the next page: same-site links get it appended at click
// time. Runs in the capture phase, before the HubSpot link handler below, which
// preserves the query string when it turns a HubSpot-domain link into a local one.
function carryFlag(name, value) {
  document.addEventListener('click', function (e) {
    var a = e.target.closest('a[href]');
    if (!a || a.target === '_blank') return;
    try {
      var url = new URL(a.getAttribute('href'), location.href);
      if (url.origin !== location.origin && url.hostname !== '43818189.hs-sites.com') return;
      if (url.searchParams.get(name) === value) return;
      url.searchParams.set(name, value);
      a.setAttribute('href', url.toString());
    } catch (_) {}
  }, true);
}

// Tooltip on a rewritten link showing where it originally pointed (debug mode only).
function debugLabelLink(a) {
  if (!document.documentElement.classList.contains('debug')) return;
  var orig = a.getAttribute('data-hs-original');
  if (!orig || a.getAttribute('data-hs-labelled')) return;
  a.setAttribute('data-hs-labelled', '1');
  a.title = 'Original: ' + orig + (a.title ? '\n' + a.title : '');
}

function initNavToggle() {
  const toggle = document.querySelector('.nav-toggle');
  const navLinks = document.getElementById('nav-links');
  if (!toggle || !navLinks) return;

  toggle.addEventListener('click', () => {
    const isOpen = navLinks.classList.toggle('open');
    toggle.setAttribute('aria-expanded', String(isOpen));
    toggle.setAttribute('aria-label', isOpen ? 'Close navigation' : 'Open navigation');
  });

  // Close nav when clicking outside
  document.addEventListener('click', (e) => {
    if (!toggle.contains(e.target) && !navLinks.contains(e.target)) {
      navLinks.classList.remove('open');
      toggle.setAttribute('aria-expanded', 'false');
      toggle.setAttribute('aria-label', 'Open navigation');
    }
  });
}

function initDropdowns() {
  document.querySelectorAll('.nav-dropdown > .nav-dropdown-btn').forEach((btn) => {
    btn.addEventListener('click', (e) => {
      // On mobile (nav-links is flex column), toggle open state
      if (window.getComputedStyle(document.getElementById('nav-links')).flexDirection === 'column') {
        e.preventDefault();
        const li = btn.parentElement;
        const isOpen = li.classList.toggle('open');
        btn.setAttribute('aria-expanded', String(isOpen));

        // Close other open dropdowns
        document.querySelectorAll('.nav-dropdown.open').forEach((other) => {
          if (other !== li) {
            other.classList.remove('open');
            const otherBtn = other.querySelector('.nav-dropdown-btn');
            if (otherBtn) otherBtn.setAttribute('aria-expanded', 'false');
          }
        });
      }
    });
  });
}

/**
 * Rewrite links pointing to the HubSpot CMS domain so users stay on-site.
 *
 * Two mechanisms:
 * 1. MutationObserver rewrites href attributes as HubSpot's JS inserts
 *    search results into the DOM — links are fixed before the user clicks.
 * 2. Capturing-phase click handler as a fallback for anything the observer
 *    misses (e.g. links built from concatenated strings in JS).
 */
function initHubSpotLinkRewrite() {
  var HS_HOST = '43818189.hs-sites.com';

  // Files (PDFs, images, downloads) and HubSpot's own paths (CTA redirects) live on
  // HubSpot and must keep their HubSpot URL; only pages have a local equivalent.
  // Same rule as HS_UPSTREAM_PATHS in proxy.php.
  function isFile(url) {
    return /^\/(hubfs|hs-fs|hs|cs\/c)\//.test(url.pathname) || /\.[a-z0-9]{2,5}$/i.test(url.pathname);
  }

  function rewriteLinks(root) {
    var anchors = root.querySelectorAll
      ? root.querySelectorAll('a[href*="' + HS_HOST + '"]')
      : [];
    for (var i = 0; i < anchors.length; i++) {
      rewriteOne(anchors[i]);
    }
    if (root.matches && root.matches('a[href]')) rewriteOne(root);
  }

  function rewriteOne(a) {
    var href = a.getAttribute('href');
    if (!href) return;
    try {
      var url = new URL(href, location.origin);
      if (url.hostname === HS_HOST && !isFile(url)) {
        if (!a.hasAttribute('data-hs-original')) a.setAttribute('data-hs-original', href);
        a.setAttribute('href', url.pathname + url.search + url.hash);
        debugLabelLink(a);
      }
    } catch (_) {}
  }

  // Rewrite any HubSpot links already in the page
  rewriteLinks(document.body);

  // Watch for dynamically-added links (search results, etc.)
  var observer = new MutationObserver(function (mutations) {
    for (var i = 0; i < mutations.length; i++) {
      var added = mutations[i].addedNodes;
      for (var j = 0; j < added.length; j++) {
        if (added[j].nodeType === 1) rewriteLinks(added[j]);
      }
    }
  });
  observer.observe(document.body, { childList: true, subtree: true });

  // Capturing-phase click handler — fires before HubSpot's own handlers.
  document.addEventListener('click', function (e) {
    var a = e.target.closest('a[href]');
    if (!a) return;
    var href = a.getAttribute('href');
    if (!href) return;

    // Search result links: HubSpot's analytics script rewrites the href
    // to a tracking URL (/_hcms/analytics/search/conversion?redirect=<base64>)
    // before the click. That endpoint fails with INVALID_SIGNATURE through
    // the proxy. Detect the tracking URL, decode the redirect, and navigate
    // to the local path instead.
    if (a.closest('.hs-search-results')) {
      e.preventDefault();
      e.stopImmediatePropagation();
      var target = href;
      if (href.indexOf('/_hcms/analytics/') !== -1) {
        try {
          var params = new URLSearchParams(href.split('?')[1]);
          var redirect = params.get('redirect');
          if (redirect) {
            var decoded = atob(redirect);
            var rurl = new URL(decoded);
            target = rurl.pathname + rurl.search + rurl.hash;
          }
        } catch (_) {}
      }
      location.href = target;
      return;
    }

    // Any other link still pointing to the HubSpot domain
    try {
      var url = new URL(href, location.origin);
      if (url.hostname === HS_HOST && !isFile(url)) {
        e.preventDefault();
        e.stopImmediatePropagation();
        location.href = url.pathname + url.search + url.hash;
      }
    } catch (_) {}
  }, true);
}

function initScrollEffect() {
  const header = document.querySelector('.site-header');
  if (!header) return;

  const update = () => header.classList.toggle('scrolled', window.scrollY > 10);
  window.addEventListener('scroll', update, { passive: true });
  update();
}
