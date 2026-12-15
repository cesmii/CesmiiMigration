<?php
/**
 * proxy.php — HubSpot content proxy (function library; not a web endpoint).
 *
 * Included by generated .php pages. Direct web access is blocked by nginx.
 * Usage in a generated page:
 *   require_once $_SERVER['DOCUMENT_ROOT'] . '/proxy.php';
 *   echo hs_fetch('https://43818189.hs-sites.com/page-slug');
 *   echo hs_fetch('https://membershiphub.cesmii.org/membership-sign-in');
 */

// Belt-and-suspenders guard — nginx blocks direct requests, but just in case.
if (__FILE__ === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(404);
    exit;
}

const HS_ALLOWED_HOSTS        = ['43818189.hs-sites.com', 'membershiphub.cesmii.org', 'connect.cesmii.org', 'go.cesmii.org'];
const HS_ALLOWED_SCRIPT_HOSTS = [               // non-HubSpot script hosts to allow through
    'unpkg.com',
    'www.buzzsprout.com',                        // Buzzsprout player embeds (script that adds the player iframe)
    'buzzsprout.com',
];
// Video and podcast players: iframes from these hosts (and their subdomains) are
// kept in proxied content. Every other iframe is stripped. Iframes with no src are
// kept too: pop-up players fill in the src from script when they open.
const HS_ALLOWED_IFRAME_HOSTS = [
    'youtube.com',
    'youtube-nocookie.com',
    'buzzsprout.com',
];
const HS_NO_REWRITE           = [
    'https://membershiphub.cesmii.org/welcome',
];
// Hosts that are this site under another name. Links to them in HubSpot content
// become local paths (the "Become a Member" bars hard-code the staging address).
const HS_SITE_ALIASES = ['migration.cesmii.net'];
// Paths HubSpot serves itself on every one of its hosts (CTA redirects, file
// manager, resized images). Links to them always go to HubSpot, never our server.
const HS_UPSTREAM_PATHS = ['/hs/', '/hs-fs/', '/hubfs/', '/cs/c/'];
// HubSpot paths that don't match the local nav hierarchy. Most of this map is now
// generated from gloomap.xml at build time (out/hs-path-map.php); see hs_path_map().
// Entries here are manual overrides and win over the generated ones. Unlike the
// generated entries (exact path only), these also remap sub-paths (/members/x).
const HS_PATH_MAP = [
    '/board-of-directors' => '/about/board-of-directors',
    '/smec'               => '/about/sm-executive-council',
    '/members'            => '/membership/members',
];
// How long a fetched HubSpot page is reused before fetching again, in seconds.
// This cache only saves HubSpot round trips: Cloudflare caches pages at the edge, so
// a HubSpot edit can take this long plus Cloudflare's TTL to show. Any build
// invalidates the cache. 0 = fetch live on every request.
const HS_CACHE_TTL           = 300;
const HS_FETCH_TIMEOUT       = 8;   // curl timeout for a whole page fetch, in seconds
const HS_CONNECT_TIMEOUT     = 3;   // ...of which connecting to HubSpot, in seconds
const HS_CSS_FETCH_TIMEOUT   = 5;   // per stylesheet: a page pulls 5-15 of them in turn
// ?devMode=on fetches this page live from HubSpot, skipping (and refreshing) the
// cache, so whoever is editing in HubSpot sees changes on the next reload. Anyone
// can use it: it costs a HubSpot fetch per request, like HS_CACHE_TTL = 0 did.
// app.js carries it onto the next page when you click a link.
const HS_DEV_MODE_PARAM = 'devMode';
const HS_DEV_MODE_VALUE = 'on';
// Query parameters that only carry tracking and never change the page. dynamic.php
// drops them before fetching, so "?utm_source=newsletter" shares the cached copy
// instead of costing a HubSpot fetch per variant.
const HS_IGNORED_QUERY_PARAMS = [
    'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id',
    'gclid', 'fbclid', 'msclkid', 'li_fat_id', 'mc_cid', 'mc_eid',
    '_hsenc', '_hsmi', '__hstc', '__hssc', '__hsfp', 'hsCtaTracking',
];

// Head tags copied from the HubSpot page into ours, so search results and link
// previews (LinkedIn, Slack, email) show the description and share image set in
// HubSpot. Exact names, or prefixes ending in ':'. og:url and the canonical link
// are not copied: hs_head_tags() writes them for our own address.
const HS_HEAD_META      = ['description', 'og:', 'twitter:'];
const HS_HEAD_META_SKIP = ['og:url', 'twitter:domain'];
// Share image for pages with none set in HubSpot (no featured / social image), so
// link previews never show a blank box. 1200x630, served from public/images/.
const HS_DEFAULT_SHARE_IMAGE = '/images/cesmii-preview.png';
// HubSpot's sitemap, the source for /sitemap.xml (hs_sitemap_xml). Search engines
// read it a few times a day, so an hour's cache is plenty.
const HS_SITEMAP_URL = 'https://43818189.hs-sites.com/sitemap.xml';
const HS_SITEMAP_TTL = 3600;

/**
 * Fetch a HubSpot page and return a clean HTML fragment.
 * Caches results on disk; serves stale cache if upstream is unreachable.
 */
function hs_fetch(string $url): string {
    $allowed = false;
    foreach (HS_ALLOWED_HOSTS as $host) {
        if (str_starts_with($url, 'https://' . $host . '/')) { $allowed = true; break; }
    }
    if (!$allowed) {
        _hs_status(400);
        return _hs_error('Disallowed URL.');
    }

    $cache_file = sys_get_temp_dir() . '/cesmii_' . md5($url) . '.html';
    $dev_mode   = ($_GET[HS_DEV_MODE_PARAM] ?? '') === HS_DEV_MODE_VALUE;

    if (!$dev_mode && _hs_cache_fresh($cache_file)) {
        $cached = file_get_contents($cache_file);
        if ($cached !== false && $cached !== '') { _hs_status(200); return $cached; }
    }

    // Expired but present: one request refetches, the rest keep serving the old copy
    // until it lands, so a popular page expiring doesn't send a burst to HubSpot.
    // The lock is released when $lock goes out of scope at return.
    $lock = null;
    if (!$dev_mode && HS_CACHE_TTL > 0 && is_file($cache_file)) {
        $lock = @fopen($cache_file . '.lock', 'c');
        if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
            $stale = file_get_contents($cache_file);
            if ($stale !== false && $stale !== '') { _hs_status(200); return $stale; }
        }
    }

    $html = _hs_curl($url, $status);

    if ($html === null) {
        // Prefer stale cache over an error page when upstream is down. Content was
        // still served, so report 200 — callers must not turn this into a 404.
        if (is_file($cache_file)) {
            $stale = file_get_contents($cache_file);
            if ($stale !== false && $stale !== '') { _hs_status(200); return $stale; }
        }
        _hs_status($status ?: 502);
        return _hs_error('Content temporarily unavailable.');
    }

    _hs_status(200);
    $fragment = _hs_extract($html, $url);
    _hs_write_atomic($cache_file, $fragment);
    return $fragment;
}

/** Write via a temp file and rename, so a concurrent reader never sees half a page. */
function _hs_write_atomic(string $file, string $data): void {
    $tmp = $file . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, $data) !== false && !@rename($tmp, $file)) @unlink($tmp);
}

/**
 * A cache file is fresh if it is younger than HS_CACHE_TTL *and* newer than the
 * last build. Every build rewrites out/proxy.php, so its mtime marks the build;
 * comparing against it invalidates the whole cache on deploy without anyone
 * having to delete files (which the deploy user often can't — PHP-FPM owns them).
 */
function _hs_cache_fresh(string $file): bool {
    if (HS_CACHE_TTL <= 0 || !is_file($file)) return false;
    $mtime = filemtime($file);
    return (time() - $mtime) < HS_CACHE_TTL && $mtime >= filemtime(__FILE__);
}

/**
 * Upstream HTTP status of the most recent hs_fetch() call.
 *
 * Lets callers distinguish "this page does not exist" (404 — serve a real 404) from
 * "upstream is having a moment" (timeout/5xx — keep serving the shell with a notice).
 * Reports 200 whenever content was actually returned, including from stale cache.
 *
 * Read this immediately after hs_fetch(): hs_fetch_title() calls hs_fetch() internally
 * and will overwrite it.
 */
function hs_last_status(): int {
    return _hs_status();
}

// Backing store for hs_last_status(). Pass an argument to set; call with none to read.
function _hs_status(?int $set = null): int {
    static $status = 0;
    if ($set !== null) $status = $set;
    return $status;
}

/**
 * Fetches a stylesheet, cached on disk for a day regardless of HS_CACHE_TTL.
 * Every page pulls 5-15 stylesheets one after another; fetching them live made each
 * page take seconds. HubSpot puts a version in stylesheet URLs
 * (/hub_generated/.../1793932647172/template_main.min.css) and publishes a new URL
 * when the CSS changes, so a long cache never shows stale styling. Like page cache,
 * a build invalidates it.
 */
function _hs_fetch_css(string $url): ?string {
    $file = sys_get_temp_dir() . '/cesmii_css_' . md5($url) . '.css';
    if (is_file($file) && time() - filemtime($file) < 86400 && filemtime($file) >= filemtime(__FILE__)) {
        $css = file_get_contents($file);
        if ($css !== false) return $css;
    }
    $css = _hs_curl($url, $status, HS_CSS_FETCH_TIMEOUT);
    if ($css !== null) _hs_write_atomic($file, $css);
    return $css;
}

function _hs_curl(string $url, ?int &$status = null, int $timeout = HS_FETCH_TIMEOUT): ?string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => HS_CONNECT_TIMEOUT,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; CESMII-Proxy/1.0)',
        CURLOPT_ENCODING       => '',       // accept gzip/deflate
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $body   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    // $status is returned by reference: 0 on a transport failure (DNS, timeout, TLS).
    return ($body !== false && $status >= 200 && $status < 300) ? $body : null;
}

/**
 * Strip HubSpot chrome and return the page content as an HTML fragment.
 * Keeps styles scoped to .content-proxy so they don't bleed into the shell.
 * Strips scripts, HubSpot header/footer/nav, iframes (except video players, see
 * HS_ALLOWED_IFRAME_HOSTS), and non-stylesheet links.
 * Prefers <main>; falls back to <body>.
 */
function _hs_extract(string $html, string $source_url): string {
    // Cache page title as a side-effect (read back by hs_fetch_title).
    @file_put_contents(
        sys_get_temp_dir() . '/cesmii_' . md5($source_url) . '_title.txt',
        _hs_extract_title($html)
    );

    $dom = new DOMDocument();
    @$dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    // Cache the head meta tags too (read back by hs_head_tags).
    _hs_write_atomic(_hs_meta_file($source_url), json_encode(_hs_extract_meta($xpath)));
    $parts  = parse_url($source_url);
    $origin = $parts['scheme'] . '://' . $parts['host'];

    // Collect CSS: fetch external stylesheets inline, collect <style> contents.
    $css_parts = [];
    foreach (iterator_to_array($xpath->query('//link[@rel="stylesheet"]')) as $node) {
        $href = $node->getAttribute('href');
        if (!$href) continue;
        if (str_starts_with($href, '/')) $href = $origin . $href;
        $css = _hs_fetch_css($href);
        if ($css !== null) $css_parts[] = $css;
    }
    foreach (iterator_to_array($xpath->query('//style')) as $node) {
        // Skip <style> inside <noscript> — those rules only apply when JS is off.
        if ($node->parentNode && $node->parentNode->nodeName === 'noscript') continue;
        $css_parts[] = $node->textContent;
    }

    // Strip chrome and non-content elements (scripts handled separately below).
    foreach (['style', 'link', 'noscript', 'header', 'footer', 'nav'] as $tag) {
        foreach (iterator_to_array($xpath->query("//{$tag}")) as $node) {
            $node->parentNode?->removeChild($node);
        }
    }

    // Iframes: keep video/podcast players (HS_ALLOWED_IFRAME_HOSTS), strip the rest.
    foreach (iterator_to_array($xpath->query('//iframe')) as $node) {
        $src = trim($node->getAttribute('src'));
        if ($node->hasAttribute('srcdoc')) {
            $node->parentNode?->removeChild($node);
            continue;
        }
        if ($src === '' || $src === 'about:blank') continue;   // filled in by a pop-up player
        if (str_starts_with($src, '//')) {
            $src = 'https:' . $src;                              // protocol-relative embed code
            $node->setAttribute('src', $src);
        }
        if (!_hs_is_allowed_iframe($src)) {
            $node->parentNode?->removeChild($node);
        }
    }

    // Strip HubSpot's built-in blog tag filter widget (replaced by custom filters).
    foreach (iterator_to_array($xpath->query(
        '//*[contains(@class,"blog-index__filter-tags-container")]'
    )) as $node) {
        $node->parentNode?->removeChild($node);
    }

    // Drop empty drag-and-drop sections. HubSpot's legacy grid gives every column
    // min-height: 1px, so a section with no modules still renders as a 1px white
    // strip (a seam under the header on the home page, stacked strips above the
    // footer on others). Sections with a background are kept: they may be a band.
    foreach (iterator_to_array($xpath->query('//section[starts-with(@id,"section-")]')) as $node) {
        $content = $xpath->query(
            './/*[contains(@class,"hs_cos_wrapper") or contains(@class,"background")]'
            . ' | .//img | .//picture | .//iframe | .//video | .//svg | .//form'
            . ' | .//text()[normalize-space()]',
            $node
        );
        if ($content->length === 0) $node->parentNode?->removeChild($node);
    }

    // Scripts: keep inline scripts and HubSpot-hosted external scripts.
    // Strip third-party scripts unless their host is in HS_ALLOWED_SCRIPT_HOSTS.
    foreach (iterator_to_array($xpath->query('//script')) as $node) {
        $src = $node->getAttribute('src');
        if ($src === '') {
            // Inline — keep, except "only show me inside an iframe" redirects.
            // Some HubSpot pages were built to be iframed into the old
            // www.cesmii.org and bounce top-level visitors back there, e.g.
            // connect.cesmii.org/start-your-smart-manufacturing-roadmap-journey:
            //   if (window.self === window.top) window.location.href = "...";
            // We render them top-level, so that would always fire.
            $js = $node->textContent;
            if (preg_match('/\b(?:window|self|top|parent)\s*[!=]==?\s*(?:window\.)?(?:self|top|parent)\b|\bframeElement\b/', $js)
                && preg_match('/\blocation\s*(?:\.\s*href\s*)?=(?!=)|\blocation\s*\.\s*(?:replace|assign)\s*\(/', $js)) {
                $node->parentNode?->removeChild($node);
            }
            continue;
        }
        // HubSpot's tracking code: our page head loads it (HUBSPOT_PORTAL_ID in
        // lib/shell-renderer.js) on every page, so drop the page's own copy or
        // page views would be counted twice.
        if ($node->getAttribute('id') === 'hs-script-loader' || str_contains($src, '/hs/scriptloader/')) {
            $node->parentNode?->removeChild($node);
            continue;
        }
        if (_hs_is_hubspot_script($src)) continue;             // HubSpot CDN — keep
        $host = parse_url($src, PHP_URL_HOST) ?: '';
        if (in_array($host, HS_ALLOWED_SCRIPT_HOSTS, true)) continue;  // whitelisted — keep
        $node->parentNode?->removeChild($node);
    }

    // Collect kept scripts from the full body before narrowing to <main>.
    $body_scripts = '';
    $body = $xpath->query('//body')->item(0);
    if ($body) {
        // Only scripts outside <main>: those inside it are already in the fragment,
        // and copying them again would run them twice (e.g. a player opening twice).
        foreach (iterator_to_array($xpath->query('//body//script[not(ancestor::main)]')) as $node) {
            $body_scripts .= $dom->saveHTML($node);
        }
    }

    $container = $xpath->query('//main')->item(0) ?? $body;

    // Some templates put drag-and-drop content before <main> (e.g. the
    // connect.cesmii.org SM Roadmapping page has its hero in a
    // "dnd_area_header" area outside <main>). If any visible text survives
    // outside <main> after the chrome strip above, keep the whole body.
    if ($container !== $body && $body && $xpath->query(
        '//body//text()[normalize-space()][not(ancestor::main)][not(ancestor::script)]'
    )->length > 0) {
        $container = $body;
    }

    if ($container === null) {
        return _hs_error('Could not extract page content.');
    }

    $fragment = '';
    foreach ($container->childNodes as $child) {
        $fragment .= $dom->saveHTML($child);
    }

    // Append any kept scripts that lived outside <main>.
    if ($container->nodeName === 'main' && $body_scripts) {
        $fragment .= $body_scripts;
    }

    // Scope all HubSpot CSS inside .content-proxy so it can't affect the shell.
    $scoped_css = '';
    if ($css_parts) {
        $all_css = implode("\n", $css_parts);
        // Rewrite root-relative URLs in CSS (url(/...) references)
        $all_css = preg_replace_callback(
            '/url\(\s*["\']?(\/[^)"\']+)["\']?\s*\)/i',
            fn($m) => 'url(' . $origin . $m[1] . ')',
            $all_css
        );
        $scoped_css = '<style>' . _hs_scope_css($all_css) . '</style>';
    }

    $content = $scoped_css . _hs_rewrite_urls(trim($fragment), $source_url);
    return $content;
}

/**
 * Scope CSS rules by prepending .content-proxy to each selector.
 * Handles @media blocks, @font-face, @keyframes, and regular rules.
 */
function _hs_scope_css(string $css): string {
    // Remove comments, @charset, and @import
    $css = preg_replace('/\/\*.*?\*\//s', '', $css);
    $css = preg_replace('/@charset\s+[^;]+;/i', '', $css);
    $css = preg_replace('/@import\s+[^;]+;/i', '', $css);

    // Process the CSS: scope selectors inside .content-proxy
    return preg_replace_callback(
        '/@?[^{}]+\{/',
        function ($m) {
            $selectors = $m[0];
            $selectors = substr($selectors, 0, -1); // remove trailing {
            // Don't scope @-rules (media, keyframes, font-face, supports, layer)
            if (preg_match('/^\s*@/', $selectors)) return $m[0];
            // Don't scope selectors inside @keyframes (from, to, percentages)
            if (preg_match('/^\s*(\d+%|from|to)\s*$/i', trim($selectors))) return $m[0];

            // Split comma-separated selectors and prefix each. Only top-level commas:
            // a comma inside :is(), :where(), :not(), :has() or [attr="a,b"] belongs
            // to that selector. Prefixing inside :is() would raise its specificity
            // and let it beat rules that win on HubSpot.
            $parts = _hs_split_selectors($selectors);
            $scoped = array_map(function ($sel) {
                $sel = trim($sel);
                if ($sel === '') return $sel;
                // :root → .content-proxy. HubSpot themes and pages define their
                // CSS variables (fonts, colors) on :root; scoped as ".content-proxy
                // :root" they would match nothing and those settings would be lost.
                if (preg_match('/^:root(?=$|[\s.\[:>+~])/i', $sel)) {
                    $sel = preg_replace('/^:root/i', '.content-proxy', $sel);
                // body/html selectors → .content-proxy
                } elseif (preg_match('/^(body|html)(\s|$|\.|\[|:)/i', $sel)) {
                    $sel = preg_replace('/^(body|html)/i', '.content-proxy', $sel);
                } elseif (preg_match('/^(body|html)$/i', $sel)) {
                    $sel = '.content-proxy';
                } else {
                    $sel = '.content-proxy ' . $sel;
                }
                return $sel;
            }, $parts);
            return implode(', ', $scoped) . '{';
        },
        $css
    );
}

/** Split a selector list on commas outside (), [] and quotes. */
function _hs_split_selectors(string $selectors): array {
    $parts = [];
    $buf = '';
    $depth = 0;
    $quote = '';
    $len = strlen($selectors);
    for ($i = 0; $i < $len; $i++) {
        $c = $selectors[$i];
        if ($quote !== '') {
            if ($c === '\\' && $i + 1 < $len) { $buf .= $c . $selectors[++$i]; continue; }
            if ($c === $quote) $quote = '';
        } elseif ($c === '"' || $c === "'") {
            $quote = $c;
        } elseif ($c === '(' || $c === '[') {
            $depth++;
        } elseif (($c === ')' || $c === ']') && $depth > 0) {
            $depth--;
        } elseif ($c === ',' && $depth === 0) {
            $parts[] = $buf;
            $buf = '';
            continue;
        }
        $buf .= $c;
    }
    $parts[] = $buf;
    return $parts;
}

/**
 * Rewrite URLs in the HTML fragment:
 * - href pointing to HubSpot origin → local relative paths (keeps navigation on-site)
 * - src pointing to root-relative paths → absolute HubSpot URLs (so images load)
 * - href pointing to root-relative paths that look like assets → absolute HubSpot URLs
 */
function _hs_rewrite_urls(string $html, string $source_url): string {
    $parts  = parse_url($source_url);
    $origin = $parts['scheme'] . '://' . $parts['host'];

    // Remember every <a>'s original href so debug mode (?debug=true) can show what
    // was rewritten. The attribute name must not contain 'href=' or the passes below
    // would rewrite it too. Links whose href ends up unchanged lose it again at the end.
    $html = preg_replace(
        '/<a\b([^>]*?)\shref="([^"]*)"/i',
        '<a$1 data-hs-original="$2" href="$2"',
        $html
    );

    // Zeroth: unwrap unrendered HubL link fields. Some posts emit the link *object*
    // into the href instead of the URL inside it — {{ module.link }} where the template
    // wanted {{ module.link.href }} — producing:
    //   href="{type=EXTERNAL, content_id=null, href=https://…, href_with_scheme=https://…}"
    // (braces arrive percent-encoded, since this runs on DOM-serialised output). Left
    // alone the browser resolves that as a relative path and the visitor lands on a
    // proxied 404. Pull the real URL out so the link works.
    //
    // This is a workaround for broken upstream content, not a proxy defect — the fix
    // belongs in the HubSpot module template. It is a no-op once that is corrected.
    $html = preg_replace_callback(
        '/href="((?:%7B|\{)[^"]*(?:%7D|\}))"/i',
        function ($m) {
            $raw = urldecode($m[1]);
            if (!preg_match('/href_with_scheme=([^,}]+)/i', $raw, $mm)
                && !preg_match('/[,{]\s*href=([^,}]+)/i', $raw, $mm)) {
                return $m[0];
            }
            $url = trim($mm[1]);
            if ($url === '' || strcasecmp($url, 'null') === 0) return $m[0];
            return 'href="' . htmlspecialchars($url, ENT_QUOTES) . '"';
        },
        $html
    );

    // Point every link at the right place in one pass (see _hs_link_target()):
    // HubSpot pages in our menu or a dynamic section become local paths, other pages
    // on the HubSpot hosts and HubSpot assets stay (or become) absolute links.
    $rewrite = function (string $attr, string $url, string $q) use ($parts) {
        $to = _hs_link_target($url, $parts['host']);
        return $attr . $q . ($to ?? $url) . $q;
    };
    $html = preg_replace_callback(
        '/(href=)"((?:https?:)?\/\/[^"]*|\/[^"]*)"/i',
        fn($m) => $rewrite($m[1], $m[2], '"'),
        $html
    );
    // ...and onclick location.href URLs (e.g. blog filter buttons)
    $html = preg_replace_callback(
        "/(location\\.href=)'((?:https?:)?\\/\\/[^']*|\\/[^']*)'/i",
        fn($m) => $rewrite($m[1], $m[2], "'"),
        $html
    );

    // Root-relative src to absolute HubSpot URLs (images, scripts, etc.)
    $html = preg_replace_callback(
        '/src="(\/(?!\/)[^"]*)"/i',
        fn($m) => 'src="' . $origin . $m[1] . '"',
        $html
    );

    // Fix bare-domain hrefs missing a protocol (e.g. href="example.com")
    $html = preg_replace(
        '/href="(?!https?:\/\/|\/\/|\/|#|mailto:|tel:|javascript:)([^"\/]+\.[a-z]{2,}(?:\/[^"]*)?)"/i',
        'href="https://$1"',
        $html
    );

    // Drop the original-href marker from links that were not actually rewritten.
    $html = preg_replace_callback(
        '/<a\b[^>]*?\sdata-hs-original="([^"]*)"\shref="([^"]*)"/i',
        fn($m) => $m[1] === $m[2]
            ? str_replace(' data-hs-original="' . $m[1] . '"', '', $m[0])
            : $m[0],
        $html
    );

    return $html;
}

/**
 * Where a link in HubSpot content should point, or null to leave it as it is.
 * $url is absolute, protocol-relative or root-relative; root-relative links are on
 * $source_host, the host the content came from.
 *  - Our own aliases (HS_SITE_ALIASES): the local path.
 *  - Files and HubSpot's own paths (HS_UPSTREAM_PATHS): absolute on the HubSpot host.
 *  - Pages on the main HubSpot site: the local path, remapped onto the menu
 *    (hs_local_path), since dynamic.php serves the HubSpot site's sections.
 *  - Pages on the other HubSpot hosts (connect, go, membershiphub): our page if the
 *    menu links that URL, else absolute. Our server can't serve the rest of them.
 *  - Anything else (other sites, HS_NO_REWRITE): unchanged.
 */
function _hs_link_target(string $url, string $source_host): ?string {
    if (preg_match('~^(?:https?:)?//([^/?#]+)(.*)$~i', $url, $m)) {
        $host = strtolower($m[1]);
        $rest = $m[2];
        if ($rest === '' || $rest[0] !== '/') $rest = '/' . $rest;
    } elseif (str_starts_with($url, '/')) {
        $host = $source_host;
        $rest = $url;
    } else {
        return null;
    }
    if (in_array($host, HS_SITE_ALIASES, true)) return $rest;
    if (!in_array($host, HS_ALLOWED_HOSTS, true)) return null;

    $abs  = 'https://' . $host . $rest;
    $path = preg_replace('~[?#].*$~s', '', $rest);
    $tail = substr($rest, strlen($path));
    foreach (HS_NO_REWRITE as $skip) {
        if ('https://' . $host . $path === $skip || str_starts_with('https://' . $host . $path, $skip . '/')) {
            return $abs;
        }
    }
    foreach (HS_UPSTREAM_PATHS as $prefix) {
        if (str_starts_with($path, $prefix)) return $abs;
    }
    if (preg_match('~\.[a-z0-9]{2,5}$~i', $path)) return $abs;   // a file: PDF, image, ...

    if ($host === HS_ALLOWED_HOSTS[0]) return (hs_local_path($path) ?? $path) . $tail;
    $to = hs_path_map()['https://' . $host . (rtrim($path, '/') ?: '/')] ?? null;
    return $to !== null ? $to . $tail : $abs;
}

/**
 * HubSpot page path => local nav path. Generated entries come from out/hs-path-map.php
 * (written by build.js from gloomap.xml); HS_PATH_MAP entries override them.
 */
function hs_path_map(): array {
    static $map = null;
    if ($map === null) {
        $generated = @include __DIR__ . '/hs-path-map.php';
        $map = is_array($generated) ? $generated : [];
    }
    return $map;
}

/**
 * Local path for a HubSpot page path, or null if it needs no remapping.
 * '/meet-the-team' and '/meet-the-team/' both give '/about/team'.
 */
function hs_local_path(string $path): ?string {
    $trimmed = rtrim($path, '/') ?: '/';
    foreach (HS_PATH_MAP as $from => $to) {
        if ($trimmed === $from) return $to;
        if (str_starts_with($path, $from . '/')) return $to . substr($path, strlen($from));
    }
    return hs_path_map()[$trimmed] ?? null;
}

/**
 * Returns true if a script src is HubSpot-hosted and safe to pass through.
 * Root-relative paths (/hs/...) are HubSpot's own static assets.
 */
function _hs_is_hubspot_script(string $src): bool {
    if (str_starts_with($src, '/') && !str_starts_with($src, '//')) return true;  // root-relative
    $host = parse_url($src, PHP_URL_HOST) ?: '';
    return in_array($host, HS_ALLOWED_HOSTS, true)   // HubSpot sites we proxy, incl. custom domains
        || str_ends_with($host, '.hubspot.com')
        || str_ends_with($host, '.hs-sites.com')
        || str_ends_with($host, 'hubspotusercontent-na1.net')
        || str_ends_with($host, 'hubspotusercontent-eu1.net');
}

function _hs_is_allowed_iframe(string $src): bool {
    if (parse_url($src, PHP_URL_SCHEME) !== 'https') return false;
    $host = strtolower(parse_url($src, PHP_URL_HOST) ?: '');
    foreach (HS_ALLOWED_IFRAME_HOSTS as $allowed) {
        if ($host === $allowed || str_ends_with($host, '.' . $allowed)) return true;
    }
    return false;
}

function _hs_error(string $msg): string {
    return '<div class="content-error">' . htmlspecialchars($msg, ENT_QUOTES) . '</div>';
}

function _hs_extract_title(string $html): string {
    if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) {
        return html_entity_decode(trim(strip_tags($m[1])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return '';
}

/**
 * Return the page title for a HubSpot URL.
 * Reads the sidecar written by the most recent hs_fetch() of that URL. Callers
 * (dynamic.php) always call hs_fetch() first, so the sidecar is as fresh as the
 * content just served; only fetch if it is missing altogether.
 */
function hs_fetch_title(string $url): string {
    $allowed = false;
    foreach (HS_ALLOWED_HOSTS as $host) {
        if (str_starts_with($url, 'https://' . $host . '/')) { $allowed = true; break; }
    }
    if (!$allowed) return '';
    $title_file = sys_get_temp_dir() . '/cesmii_' . md5($url) . '_title.txt';
    if (is_file($title_file)) {
        $t = file_get_contents($title_file);
        if ($t !== false) return $t;
    }
    hs_fetch($url);
    $t = is_file($title_file) ? file_get_contents($title_file) : '';
    return ($t !== false) ? $t : '';
}

function _hs_meta_file(string $url): string {
    return sys_get_temp_dir() . '/cesmii_' . md5($url) . '_meta.json';
}

/** [[attribute, name, content], ...] for the HubSpot head tags in HS_HEAD_META. */
function _hs_extract_meta(DOMXPath $xpath): array {
    $tags = [];
    foreach ($xpath->query('//head/meta[@name or @property]') as $node) {
        $attr    = $node->hasAttribute('property') ? 'property' : 'name';
        $name    = $node->getAttribute($attr);
        $content = trim($node->getAttribute('content'));
        if ($content === '' || in_array($name, HS_HEAD_META_SKIP, true)) continue;
        foreach (HS_HEAD_META as $want) {
            if ($name === $want || (str_ends_with($want, ':') && str_starts_with($name, $want))) {
                $tags[] = [$attr, $name, $content];
                break;
            }
        }
    }
    return $tags;
}

/**
 * <head> tags for a proxied page: HubSpot's description and share tags (saved by the
 * last fetch of $url, so call after hs_fetch), plus a canonical link and og:url for
 * $canonical, our own address for the page.
 */
function hs_head_tags(string $url, string $canonical): string {
    $e    = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $json = @file_get_contents(_hs_meta_file($url));
    $out  = '<link rel="canonical" href="' . $e($canonical) . '">' . "\n"
          . '  <meta property="og:url" content="' . $e($canonical) . '">';
    $has = [];
    foreach (($json ? json_decode($json, true) : null) ?: [] as [$attr, $name, $content]) {
        $out .= "\n" . '  <meta ' . $attr . '="' . $e($name) . '" content="' . $e($content) . '">';
        $has[$name] = true;
    }
    // No share image in HubSpot: use the site default, from whichever server is
    // answering (staging or live) so the image always resolves.
    if (empty($has['og:image'])) {
        $host  = preg_replace('/[^A-Za-z0-9.\-:]/', '', $_SERVER['HTTP_HOST'] ?? '') ?: parse_url($canonical, PHP_URL_HOST);
        $image = 'https://' . $host . HS_DEFAULT_SHARE_IMAGE;
        $out  .= "\n" . '  <meta property="og:image" content="' . $e($image) . '">'
               . "\n" . '  <meta property="og:image:width" content="1200">'
               . "\n" . '  <meta property="og:image:height" content="630">';
        if (empty($has['twitter:image'])) {
            $out .= "\n" . '  <meta name="twitter:image" content="' . $e($image) . '">';
        }
    }
    if (empty($has['twitter:card'])) {
        $out .= "\n" . '  <meta name="twitter:card" content="summary_large_image">';
    }
    return $out . "\n";   // PHP swallows the newline after the closing tag that echoes this
}

/**
 * /sitemap.xml for this site, served by dynamic.php.
 *
 * $origin:   our canonical origin (https://www.cesmii.org), for absolute URLs.
 * $paths:    local paths that are always listed (menu pages and their link targets).
 * $prefixes: dynamic sections (/news, /events, ...): every page HubSpot's sitemap
 *            lists under one of them is listed at the same path here. The bare
 *            prefix itself is listed only if it is in $paths.
 * HubSpot pages that sit elsewhere in our menu (hs_local_path) give their lastmod to
 * the menu page. Anything else in HubSpot's sitemap (drafts, mockups, pages not in
 * the menu) is left out. If HubSpot can't be reached, the menu pages are still listed.
 */
function hs_sitemap_xml(string $origin, array $paths, array $prefixes): string {
    $file = sys_get_temp_dir() . '/cesmii_sitemap.xml';
    $xml  = null;
    if (is_file($file) && time() - filemtime($file) < HS_SITEMAP_TTL && filemtime($file) >= filemtime(__FILE__)) {
        $xml = file_get_contents($file) ?: null;
    }
    if ($xml === null) {
        $xml = _hs_curl(HS_SITEMAP_URL);
        if ($xml !== null) _hs_write_atomic($file, $xml);
        elseif (is_file($file)) $xml = file_get_contents($file) ?: null;  // stale beats nothing
    }

    $urls = array_fill_keys($paths, '');   // local path => lastmod ('' = unknown)
    preg_match_all('~<url>(.*?)</url>~s', $xml ?? '', $blocks);
    foreach ($blocks[1] as $block) {
        if (!preg_match('~<loc>([^<]+)</loc>~', $block, $m)) continue;
        $path    = rtrim(parse_url(html_entity_decode($m[1]), PHP_URL_PATH) ?? '', '/') ?: '/';
        $lastmod = preg_match('~<lastmod>([^<]+)</lastmod>~', $block, $lm) ? $lm[1] : '';
        $local   = hs_local_path($path);
        if ($local !== null) {
            // A menu page, or a page in a section that lives elsewhere in our menu
            // (HubSpot /members/x is our /membership/members/x).
            $in_section = false;
            foreach ($prefixes as $prefix) $in_section = $in_section || str_starts_with($local, $prefix . '/');
            if (isset($urls[$local]) || $in_section) $urls[$local] = $lastmod;
            continue;
        }
        foreach ($prefixes as $prefix) {
            if (str_starts_with($path, $prefix . '/')) { $urls[$path] = $lastmod; break; }
            if ($path === $prefix && isset($urls[$path])) { $urls[$path] = $lastmod; break; }
        }
    }

    $e   = fn($s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
         . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach ($urls as $path => $lastmod) {
        $out .= '  <url><loc>' . $e($origin . $path) . '</loc>'
              . ($lastmod !== '' ? '<lastmod>' . $e($lastmod) . '</lastmod>' : '') . "</url>\n";
    }
    return $out . "</urlset>\n";
}
