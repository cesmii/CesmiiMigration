# CESMII Website — Notes for Claude

This file is read by Claude Code at session start. It covers architecture decisions,
current state, and things that aren't obvious from reading the code alone. Read
"People and environments" first: it tells you who you are probably talking to.

---

## People and environments

**The site owner** is non-technical and works on a Mac. She owns the content and the
navigation. Her tools are HubSpot (page content), Gloomaps (the site map), and the
test server started by double-clicking `start-test-server.command`. She does not use
the terminal by choice. When helping her:

- Explain in plain language. Say "the menu" not "the nav tree", "the site map file"
  not "gloomap.xml" unless she needs to find it in Finder.
- Do the git work for her (stage, commit, push) and tell her what you did. Do not ask
  her to run git commands. The branch is `main`; pushing to it deploys (see Deployment).
- If she needs to run something, the only thing she should have to do is double-click
  `start-test-server.command`. If that fails, read its Terminal output for her.
- Content problems (wrong text, placeholder "lorem ipsum", broken images inside a page)
  are fixed in HubSpot, not here. Tell her which HubSpot page: debug mode shows the URL.
- Menu problems are fixed in Gloomaps and then by committing the exported XML.
- Anything in `lib/`, `public/proxy.php`, `build.js`, nginx, or the server is developer
  territory. Make the change if it is small and safe, and say clearly that a developer
  should review it.

**The developer** (the other regular user of this repo) handles the server, proxy.php,
and the build. Notes for them are in the rest of this file.

**Environments**

| | Where | Notes |
|---|---|---|
| Her Mac | `start-test-server.command` → http://127.0.0.1:8080/ | Real HubSpot content, PHP 8.5 via Homebrew. Site search does not work locally. |
| Staging | http://migration.cesmii.net (HTTP only, no cert yet) | Repo at `/home/cesmii/apps/CesmiiMigration`, PHP 8.5, deploys via `deploy.sh`. |
| Production | cesmii.org, not cut over yet | `nginx-example.config` is written for it: `/var/www/cesmii`, PHP 8.3, HTTPS. Adjust paths and PHP version when copying to another box. |
| Git | github.com/cesmii/CesmiiMigration | The old Chad-NextStep fork is dead. |
| HubSpot site | 43818189.hs-sites.com | Plus membershiphub.cesmii.org (HubSpot memberships) and connect.cesmii.org (HubSpot landing pages). www.cesmii.org is the **old** site and must not be linked from the menu. |

---

## How the site owner changes the menu

1. Edit the map in Gloomaps. A box's text is the label, then a second line starting
   with `#` holding the HubSpot page URL:
   ```
   Our Story
   #https://43818189.hs-sites.com/our-story
   ```
   No `#` line means "in the menu, but not linked yet" — it shows **red** on the site.
   `http://` is upgraded to `https://` automatically. Gloomaps drops `&` from labels;
   the parser turns the resulting double space back into ` & `.
2. Export the XML from Gloomaps and replace `gloomap.xml` in the repo.
3. Double-click `start-test-server.command`, check the menu, and check `/sitemap`,
   which lists every box, what it links to, and which ones are red.
4. Commit and push `gloomap.xml` to `main`. Staging rebuilds itself within ten minutes
   if the cron job is installed; otherwise a developer runs `deploy.sh` on the server.

Only two menu levels render: top-level items and one dropdown beneath each. Deeper
boxes are planning structure only; they produce no menu entry even with a URL. `/sitemap`
marks them "not in menu". The four dropdown headers (About, Membership, Our Focus,
Impact) are not links and are not red; that is by design.

**Symptoms she may report, and what they mean**

| She says | Cause | Fix |
|---|---|---|
| A menu item is red | Box has no `#` URL line in Gloomaps | Add the URL in Gloomaps, export, commit |
| A menu item goes to a "Page Not Found" | URL is on a host proxy.php does not allow, or the HubSpot page does not exist | Check the URL in `/sitemap`; fix in Gloomaps or HubSpot |
| Page says "Content temporarily unavailable" | HubSpot did not respond and nothing was cached | Retry; if persistent, a developer checks the server |
| Page says "Disallowed URL" | URL host is not in `HS_ALLOWED_HOSTS` in proxy.php | Use a HubSpot URL, or a developer adds the host |
| Lorem ipsum, "Facebook case study", empty links | HubSpot template placeholders never filled in | Fix the page in HubSpot |
| Her HubSpot edit does not show | Caching: our 5-minute page cache, then Cloudflare's | Add `?devMode=on` to the address and reload (a red "Dev mode" badge appears; it stays on as she clicks around). Otherwise wait 5 minutes plus Cloudflare's cache time |
| Search does nothing on her Mac | The `/_hcms/` proxy exists only in nginx | Expected locally; works on staging |
| "Port 8080 is already in use" | The test server is already running in another window | Close that window, double-click again |
| macOS refuses to open the script | Gatekeeper on a downloaded file | Right-click the file, choose Open |
| Which part is HubSpot? | | Add `?debug=true` to the address: HubSpot content gets a dotted red outline labelled with its URL; rewritten links get a dotted red underline and a tooltip |

---

## Architecture in one sentence

`gloomap.xml` → `build.js` → `out/` (PHP page shells + static assets) → nginx serves them.

---

## How content loading works

All page content lives in HubSpot. A gloomap entry with a `#https://...` URL becomes
`out/{path}/index.php`, which nginx passes to PHP-FPM. That file calls `hs_fetch()` in
`public/proxy.php`, which fetches the page **server-side at request time**, strips its
chrome, and echoes the body into our shell. The URL host must be in `HS_ALLOWED_HOSTS`
in proxy.php (the HubSpot site plus membershiphub.cesmii.org and connect.cesmii.org).

Gloomap entries with **no URL** appear in the nav but produce **no output file**. They
are nav structure only — placeholders for content not yet linked.

Sections with many pages (`/news/*`, `/bio/*`, `/events/*`, …) are not in the gloomap.
Their path prefixes are listed in `DYNAMIC_SECTIONS` in `build.js`. nginx falls through
to `out/dynamic.php` for any unmatched path, and that handler maps the request path onto
the same path on HubSpot. This is how the News listing, its tag pages, and posts load.
The Impact nav items are just gloomap entries whose URLs are `/news/tag/...` pages.

`NAV_LINK_OVERRIDES` in `lib/shell-renderer.js` makes a nav item link somewhere other
than its own generated path. Use it sparingly; prefer fixing the gloomap.

**Breadcrumbs** show on every page except home and are built by the wrapper, so HubSpot
pages shouldn't add their own "← back" links. Gloomap pages use their place in the nav
(nav labels with no URL show as plain text). Dynamic pages sit under the nav page given
in `DYNAMIC_PARENTS` in `lib/shell-renderer.js`, with the HubSpot page title last; a
dynamic section missing from it gets "Home › title". When adding a `DYNAMIC_SECTIONS`
prefix, add its parent there too. A section's `hsBase` can differ from its prefix:
`/membership/members/<company>` serves HubSpot's `/members/<company>` profiles. The trail carries schema.org `BreadcrumbList` microdata.

---

## Key files

| File | What a developer touches |
|------|--------------------------|
| `gloomap.xml` | Site map and nav — edit in Gloomaps, export, commit |
| `build.js` | Build orchestrator — reads gloomap, writes `out/` |
| `lib/gloomap-parser.js` | Parses gloomap XML into a nav tree |
| `lib/shell-renderer.js` | Renders the HTML/PHP shell for each page |
| `public/proxy.php` | PHP function library — `hs_fetch()` fetches and strips HubSpot pages |
| `public/css/theme-bridge.css` | Chrome styles only (header, nav, footer, content-area layout). See "Styling ownership" |
| `public/css/cesmii-brand.css` | CESMII design system variables (`--cesmii-*`), Jillian's file. Replace wholesale when a new version ships; keep its `@import` line removed (fonts load in `<head>`) |
| `public/js/app.js` | Client-side nav interactivity (mobile toggle, dropdowns, scroll) |
| `nginx-example.config` | Reference nginx config for production (HTTP redirect + HTTPS) |
| `deploy.sh` | Cron-driven deploy script — git pull + conditional rebuild |
| `tools/gloomap-viewer.html` | Site map viewer; the build copies it to `out/sitemap/` and `gloomap.xml` to `out/` |
| `tools/router.php` | Router for PHP's built-in server so `npm run dev` behaves like nginx |
| `redirects/` | Old WordPress cesmii.org addresses → new pages, as nginx snippets. See "Old-site redirects" |
| `tools/check-redirects.js` | Tests the redirects: none hides a real page or chains; `--base <url>` tests a live server |
| `start-test-server.command` | Double-click script for non-technical Mac users: installs deps, builds, serves |

---

## Build behaviour

- `out/` is wiped and regenerated on every build — never edit files there directly.
- `public/` is copied to `out/` first, then gloomap pages are written on top.
- Linked entries → `out/{path}/index.php`
- Entries without URLs → nothing written, but the entry still appears in the nav.
- Homepage → `out/index.php` from the root box's URL (or a placeholder `index.html` if unset).
- `out/404.html`, `out/dynamic.php`, `out/hs-path-map.php`, `out/robots.txt`, `out/sitemap/index.html`, and `out/gloomap.xml` are always written.
- The header, nav, and footer markup lives in one place: `renderPage()` in
  `lib/shell-renderer.js`. Both the build-time shell and `dynamic.php` use it.
- CSS and JS URLs carry a `?v=<build timestamp>` so browsers refetch after a deploy.

---

## Server requirements

- **OS:** Ubuntu 24.04 LTS
- **nginx** with PHP-FPM 8.1 or newer, with the `curl` and `xml` extensions
  (staging runs PHP 8.5; `nginx-example.config` names the 8.3 socket, so edit it).
  There are **two** `fastcgi_pass` lines (`location ~ \.php$` and `location @dynamic`)
  and they must match. Staging uses `unix:/run/php/php-fpm.sock`, a symlink to the
  installed version, so a PHP upgrade doesn't break it. A stale `@dynamic` socket was
  the cause of the Nov 2026 staging 502s: menu pages worked, every news tag/post/
  redirect failed.
- **Node.js** for the build (only needed at build time, not at runtime)
- The full repo is checked out on the server (not just `out/`). Staging uses
  `/home/cesmii/apps/CesmiiMigration`; the example nginx config assumes `/var/www/cesmii`.
- nginx serves `out/` as the document root — see `nginx-example.config`. Page addresses have
  no trailing slash: its `location /` 301s `/x/` to `/x` and serves `x/index.php` directly.
- The nginx and PHP-FPM user (`www-data`) must be able to traverse every directory on
  the path to `out/`. Home directories are 750 by default: `chmod o+x` each level, or
  the log shows `stat() ... Permission denied` and pages return "File not found".

---

## Deployment

`deploy.sh` is the deploy mechanism — intended to run from cron:

```
*/10 * * * * /var/www/cesmii/deploy.sh >> /var/log/cesmii-deploy.log 2>&1
```

It: pulls from git, compares HEAD with `.last-build` (the commit `out/` was last built
from), runs `npm install` if `node_modules/` is missing or `package-lock.json` changed,
then runs `build.js` and writes the stamp. Also builds if `out/` is missing. It does not
delete cache files; a build invalidates them (see PHP proxy details). Run it by hand on
the server to deploy immediately. Paths in the cron line above are for production;
staging's repo lives under `/home/cesmii/apps/`.

---

## PHP proxy details

`proxy.php` is a function library, not a web endpoint. Direct access is blocked by
nginx (`location = /proxy.php { return 404; }`).

Generated `index.php` pages include it like this:
```php
require_once $_SERVER['DOCUMENT_ROOT'] . '/proxy.php';
echo hs_fetch('https://43818189.hs-sites.com/page-slug');
```

`hs_fetch()` caches results in the system temp dir as `cesmii_<md5>.html` for
`HS_CACHE_TTL` seconds (300), the flag at the top of proxy.php. Its only job is to cut
HubSpot round trips: Cloudflare caches pages at the edge in front of the server, so an
editor's change can take this TTL plus Cloudflare's to show. When an entry expires, one
request refetches (non-blocking `flock` on `<cache>.lock`) while concurrent requests keep
getting the old copy, so a popular page expiring doesn't burst HubSpot. Cache files are
written via temp file + rename. dynamic.php leaves `HS_IGNORED_QUERY_PARAMS` (utm_*,
gclid, HubSpot tracking) out of the HubSpot URL and cache key, but keeps them on its own
redirects so analytics still sees them. Fetch timeouts: `HS_CONNECT_TIMEOUT` 3s,
`HS_FETCH_TIMEOUT` 8s per page, `HS_CSS_FETCH_TIMEOUT` 5s per stylesheet.
Stylesheets are cached separately (`cesmii_css_<md5>.css`, one day, `_hs_fetch_css()`)
whatever `HS_CACHE_TTL` is: HubSpot versions their URLs, so this can't show stale
styling, and fetching 5-15 of them per request was most of the page time (~1-2.5s → ~0.25s).
A cache entry is also treated as stale if it is older than `out/proxy.php`, which every
build rewrites, so a deploy invalidates the cache without deleting anything. That matters
because PHP-FPM owns the files and the deploy user cannot remove them from sticky `/tmp`.
On upstream failure it serves stale cache rather than an error. To force a refresh
without a code change, run `node build.js` (or `deploy.sh`).

Content extraction (`_hs_extract()`), in order:
1. Fetches every `<link rel="stylesheet">` the page references and collects inline
   `<style>` blocks. `_hs_scope_css()` prefixes every selector with `.content-proxy`
   and the result is emitted as one `<style>` block ahead of the content. This keeps
   HubSpot layouts intact without letting HubSpot's CSS touch our header/nav/footer.
   It is the most involved code in the repo.
2. Strips `<style>`, `<link>`, `<noscript>`, `<header>`, `<footer>`, `<nav>`, `<iframe>`,
   HubSpot's built-in blog tag filter, and third-party `<script>`s (HubSpot-hosted scripts,
   including those on the `HS_ALLOWED_HOSTS` custom domains such as connect.cesmii.org,
   and `HS_ALLOWED_SCRIPT_HOSTS` scripts are kept). Also strips inline "iframe-only" redirect
   scripts (frame check + `location` change): the SM Roadmapping page on connect.cesmii.org
   bounces top-level visitors to the old www.cesmii.org. Prefers `<main>`, falls back to
   `<body>`; also uses `<body>` when visible text remains outside `<main>` (that same page
   puts its hero in a drag-and-drop area before `<main>`).
3. `_hs_rewrite_urls()` rewrites links, deciding each one in `_hs_link_target()`: main
   HubSpot site pages become local paths, remapped onto the nav hierarchy (see "Link
   remapping" below); files and HubSpot's own paths (`HS_UPSTREAM_PATHS`: `/hs/` CTAs,
   `/hubfs/`) become absolute HubSpot URLs; links to `HS_SITE_ALIASES`
   (migration.cesmii.net) become local paths. Root-relative `src` becomes absolute. It also patches known upstream
   content bugs (unrendered HubL link fields) — each is
   commented inline with why.

`hs_last_status()` reports the upstream HTTP status of the last fetch so `dynamic.php`
can return a real 404 for missing pages. The page `<title>` is cached in a `_title.txt`
sidecar; only `dynamic.php` reads it (gloomap pages get their title from the nav label).
If extraction quality is wrong for a specific page, adjust `_hs_extract()` in proxy.php.

---

## Styling ownership

`public/css/theme-bridge.css` styles **only the site chrome**: top bar, header, menu,
footer, debug mode, and the layout of the content area itself. **HubSpot owns everything
inside `.content-proxy`**: colours, links, buttons, spacing, typography, animations.
proxy.php scopes HubSpot's CSS under `.content-proxy`, so it can't touch the chrome;
this rule is the other half of that.

- Don't add rules to theme-bridge.css that style elements inside `.content-proxy`. If
  content looks wrong, fix it in the HubSpot theme or template, where it also fixes
  HubSpot directly.
- Site-wide consistency (e.g. link colours matching the header) is also set in the
  HubSpot theme, not overridden here.
- The only exception is where proxying itself breaks something HubSpot can't fix. Even
  then, prefer fixing the proxy so HubSpot's own CSS applies. If a CSS rule is
  unavoidable, make it narrow, no `!important`, no `revert`, with a comment naming the
  page it fixes.
- This was cleaned up in Nov 2026: earlier content rules forced every link blue with
  `!important`, which turned button text browser-default blue (purple once visited)
  and overrode HubSpot's spacing. Don't reintroduce them.

---

## Link remapping

HubSpot pages have flat paths (`/meet-the-team`) but sit deeper in our nav (`/about/team`).
`buildPathMap()` in `build.js` writes `out/hs-path-map.php` from every gloomap entry that
links a page on the HubSpot site, so this never needs hand-maintaining. It is used twice:
`_hs_rewrite_urls()` rewrites links inside HubSpot content to the nav path, and `dynamic.php`
301-redirects a visitor who lands on the flat path. Paths under a `DYNAMIC_SECTIONS` prefix
(e.g. `/news/tag/...`) are left alone. If two gloomap boxes link the same HubSpot page, the
first wins. `HS_PATH_MAP` in proxy.php holds manual overrides only (they also remap sub-paths);
the three entries there are now duplicated by the generated map and can be removed.
Menu pages on the other HubSpot hosts (connect.cesmii.org, go.cesmii.org, membershiphub)
are keyed by full URL, so a link to one from any page goes to our menu page. Every other
page on those hosts stays an absolute link (root-relative links on their pages included):
our server can only serve the main HubSpot site's pages. Links to the main HubSpot site
from those hosts' pages are rewritten like any other.
nginx blocks direct requests for `hs-path-map.php`, like `proxy.php`.

## Head tags, sitemap.xml and analytics

`SITE_ORIGIN` in `lib/shell-renderer.js` (`https://www.cesmii.org`) is the canonical origin
on every server, so staging pages point search engines at the live site.

- **Head tags.** `_hs_extract()` saves the HubSpot page's meta description, `og:*` and
  `twitter:*` tags (`HS_HEAD_META` in proxy.php) to a `_meta.json` sidecar; `hs_head_tags()`
  writes them into our `<head>` with a canonical link and `og:url` for our own address.
  Gloomap pages therefore call `hs_fetch()` at the top of the generated file (before
  `<head>`) into `$hs_content`. Missing descriptions or share images are fixed per page in
  HubSpot's page settings.
- **`/sitemap.xml`** is served by dynamic.php via `hs_sitemap_xml()`: every menu page and
  `NAV_LINK_OVERRIDES` target, plus every page HubSpot's own sitemap lists under a
  `DYNAMIC_SECTIONS` prefix (sections with `sitemap: false` are skipped), with HubSpot's
  lastmod. HubSpot's sitemap is cached an hour. Drafts and pages not in the menu are left
  out. `robots.txt` (written by the build) points to it; Cloudflare adds its own lines.
- **GA4.** Set `GA4_MEASUREMENT_ID` in `lib/shell-renderer.js` ("G-...", from GA4 Admin >
  Data streams > the cesmii.org web stream) and every page gets the gtag snippet. Empty
  means no tag. HubSpot's own head is not carried over.
- **HubSpot tracking code.** `HUBSPOT_PORTAL_ID` in `lib/shell-renderer.js` puts HubSpot's
  loader (`js.hs-scripts.com/<id>.js`) in every page's head, 404s included. `_hs_extract()`
  strips the copy HubSpot puts in its own pages (`hs-script-loader`), so it loads once.

## Old-site redirects

`redirects/http.conf` holds ~900 one-to-one redirects (both slash forms) and regex rules
for old listing/calendar/tag shapes, from marketing's Dec 9 launch handoff (24 months of
GA4 traffic). `redirects/server.conf` does the 301. They are nginx snippets, symlinked into
`/etc/nginx/snippets/` as `cesmii-redirects-http.conf` and `cesmii-redirects-server.conf`
and included by the site config (see `nginx-example.config`). Exact keys win over regexes
and ignore case; regexes are tried in file order. Redirects run before any location block.
Paths go to `$cesmii_redirect_origin`: `https://www.cesmii.org` for the production hosts
(so a bare-domain old link lands in one hop), the request's own host anywhere else, so the
same snippets work on staging. They are nginx config, not build output: after editing, run
`node tools/check-redirects.js`, then `nginx -t` and reload on the server (a git pull
alone does not apply them). The local test server (`npm run dev`) does not apply them.
Never add a broad pattern like `^/events/`: the new site uses `/events/<id>`,
`/news/<post>` and `/project/<id>` too.

## Dev mode

`?devMode=on` (`HS_DEV_MODE_PARAM` in proxy.php) makes `hs_fetch()` skip the page cache
and fetch live from HubSpot, writing the result back to the cache, so editors see their
HubSpot changes on reload and everyone else gets them right away. dynamic.php keeps the flag
off the HubSpot URL. `initDevMode()` in app.js shows a corner badge and carries the flag
onto same-site links, like debug mode. Cloudflare must bypass its cache when the query
string contains `devMode`, or it will serve its own cached copy. The flag is public, so each
dev-mode request costs a HubSpot fetch; a Cloudflare rate-limit rule on it is cheap insurance.

## Debug mode

Append `?debug=true` to any page URL. `initDebug()` in `public/js/app.js` adds a `debug`
class to `<html>`, which outlines proxied HubSpot content with a dotted red border and a
red tag showing the URL it was fetched from (the `data-source` attribute on
`.content-proxy`, set at build time for gloomap pages and at request time in `dynamic.php`).
Links whose href the proxy rewrote carry `data-hs-original` (set in `_hs_rewrite_urls()`,
and by `app.js` for links HubSpot injects client-side); in debug mode they get a dotted
red underline and a tooltip with the original URL. The query string is the only switch:
same-site links get `?debug=true` appended at click time so it follows you around, and
removing the parameter from the URL turns it off. `dynamic.php` strips the `debug` parameter
before building the upstream URL so it never reaches HubSpot or the cache key. Add other
debug-only behaviour under the same class/function.

---

## Things to watch for

- **Two cache layers.** `HS_CACHE_TTL` (5 min, on the server) and Cloudflare (edge).
  "Why isn't my edit showing" means checking both. nginx sends `Cache-Control: no-store`
  on PHP responses, so the Cloudflare cache rule must override origin headers. With
  caching off (`HS_CACHE_TTL` 0) a few requests a second exhausted the server during the
  Dec 9 review (Cloudflare 522s), so don't turn it off on a server with real traffic.

- **`add_header` inheritance in nginx:** a `location` block that defines any `add_header`
  directive does NOT inherit `add_header` from the outer server block. Security headers
  are therefore repeated in every location block that sets headers. This is intentional.
- **PHP pages need PHP-FPM running** — if pages return 502, check `systemctl status php8.5-fpm`
  on staging (8.3 on production), and that both `fastcgi_pass` lines point at a socket
  that exists in `/run/php/`.
- **Stale deploy lock** — if deploy.sh was killed mid-run, remove `/tmp/cesmii-deploy.lock`
  manually before the next run.
- **srcset not rewritten** — `hs_rewrite_urls()` handles `src` and `href` but not `srcset`.
  If responsive images break on a proxied page, add a srcset rewrite pass in proxy.php.

---

## Coding standards (from Jillian, Nov 2026)

Follow these on every change. When proposing a change, say how it meets them.

### Stay in scope: look and feel only
Claude's default job in this repo is aesthetics: how the site looks, not how it runs.
- **In scope:** styles in `public/css/`, images in `public/images/`, and the visual
  markup and wording of the header, menu and footer in `lib/shell-renderer.js`.
- **Out of scope unless Jillian explicitly asks:** anything that affects how the
  site runs, including `public/proxy.php`, `build.js`, `lib/gloomap-parser.js`, the
  dynamic page handler and routing, caching, `public/js/app.js` behaviour, nginx
  configs, `deploy.sh`, `package.json` and server setup.
- If a request can only be done by touching out-of-scope code, stop and say so in
  plain language first. If Jillian approves, put that work in its own pull request,
  separate from styling, and flag it for Olivia to review.

### Good practice
- Make the smallest change that does the job, and match the style of the code around it.
- Explain *why* in comments where the reason isn't obvious from the code.
- Test before handing back: `php -l` on PHP files, run `node build.js`, and check
  affected pages locally (`npm run dev`).
- Never edit `out/`; it is regenerated on every build.

### Git and approvals
- Never push to `main`. Work on a branch and open a pull request; Jillian approves
  and merges everything.
- Never erase or rewrite history: no force push, no `git reset --hard` on shared
  branches, no rebasing published commits, no deleting branches you didn't create.
- Write commit messages in plain English that a non-developer can follow.

### No hardcoding
- Put settings (hosts, URLs, paths, timeouts) in one named constant or config map
  near the top of the file, with a comment saying what it's for, not scattered
  through the code. Existing examples: `HS_ALLOWED_HOSTS`, `HS_ALLOWED_IFRAME_HOSTS`
  and `NAV_LINK_OVERRIDES`.
- Menu structure belongs in `gloomap.xml`; brand colors, fonts and spacing belong in
  the CSS variables in `public/css/cesmii-brand.css`. Use `var(--cesmii-...)`, not
  raw hex values.
- Anything that differs between servers (domains, credentials) belongs in
  environment variables, not in code.

### Secrets and sensitive information
- Never commit passwords, API keys, tokens, private keys or `.env` files. `.env` is
  in `.gitignore`; keep it there.
- Never put secrets, internal server details or personal data (emails, phone
  numbers beyond the public contact info) in code, comments, commit messages, logs
  or error pages shown to visitors.
- Treat HubSpot content as untrusted: keep the proxy's allow-lists (scripts,
  iframes) as narrow as possible and only https. Add a host only when a real page
  needs it.

### Performance
- No new runtime dependencies or third-party scripts without a clear reason.
- Keep `hs_fetch()` caching intact; never add an uncached upstream fetch to a page
  request.
- Prefer static pages (see "prefer static HTML" above).
- Keep CSS and JS lean: no large libraries for small effects, and respect
  `prefers-reduced-motion` for animation.
- Keep CSS and JS as files linked through `ASSET_VERSION` (set on every build), so
  browsers cache them but always get new versions after a deploy.
