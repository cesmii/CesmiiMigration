#!/usr/bin/env node
/**
 * check-redirects.js — Tests the old-site redirects in redirects/http.conf.
 *
 *   node tools/check-redirects.js
 *       Offline checks (plus one fetch of HubSpot's sitemap.xml):
 *       - no real page on the new site is caught by a redirect (gloomap pages, and
 *         every HubSpot page under a DYNAMIC_SECTIONS prefix such as /events/12044);
 *       - no redirect lands on another redirect (a chain or a loop).
 *
 *   node tools/check-redirects.js --base http://migration.cesmii.net
 *       Also requests every exact old path in the map from that server and
 *       checks it answers 301 with the expected Location. Run after loading the
 *       nginx config there. One request at a time: these are answered by nginx
 *       alone, but the server is small.
 *
 *   --destinations   With --base: also fetch each distinct destination page once
 *                    and expect 200. These are full HubSpot page loads (~470 of
 *                    them); run it off-hours.
 *
 * Mirrors nginx map semantics: exact keys ignore case and are checked first; then
 * the regex keys, case-sensitive, in file order.
 */

const fs = require('fs');
const path = require('path');
const { loadNavFromGloomap } = require('../lib/gloomap-parser');
const { DYNAMIC_SECTIONS } = require('../build');

const ROOT = path.join(__dirname, '..');
const MAP_FILE = path.join(ROOT, 'redirects', 'http.conf');
const HS_SITEMAP = 'https://43818189.hs-sites.com/sitemap.xml';

// One map line: "key" value;  (key quoted, value quoted or bare)
const LINE = /^"([^"]+)"\s+"?([^";\s]+)"?\s*;\s*$/;

// The entries of the "map $uri $cesmii_redirect { ... }" block, in file order.
function mapLines() {
  const text = fs.readFileSync(MAP_FILE, 'utf8');
  const start = text.indexOf('map $uri $cesmii_redirect {');
  if (start < 0) throw new Error('http.conf: no "map $uri $cesmii_redirect" block');
  const lines = [];
  for (const raw of text.slice(start).split('\n').slice(1)) {
    const line = raw.trim();
    if (line === '}') return lines;
    if (!line || line.startsWith('#') || line.startsWith('default ')) continue;
    const m = line.match(LINE);
    if (!m) throw new Error(`http.conf: cannot parse line: ${line}`);
    lines.push({ key: m[1], to: m[2] });
  }
  throw new Error('http.conf: map block is not closed');
}

function loadMaps() {
  const exact = new Map();
  const patterns = [];
  for (const { key, to } of mapLines()) {
    if (key.startsWith('~')) patterns.push({ re: new RegExp(key.slice(1)), src: key, to });
    else exact.set(key.toLowerCase(), to);
  }
  return { exact, patterns };
}

function lookup({ exact, patterns }, uri) {
  const hit = exact.get(uri.toLowerCase());
  if (hit !== undefined) return { to: hit, by: 'exact' };
  for (const p of patterns) if (p.re.test(uri)) return { to: p.to, by: p.src };
  return null;
}

async function livePaths() {
  const paths = new Set();
  const { homepageUrl, navItems } = await loadNavFromGloomap(path.join(ROOT, 'gloomap.xml'));
  (function walk(items) {
    for (const item of items) {
      if (item.url) paths.add(item.localPath);
      walk(item.children);
    }
  })(navItems);
  if (homepageUrl) paths.add('/');

  // Dynamic sections are served under the same path as on HubSpot.
  const res = await fetch(HS_SITEMAP);
  if (!res.ok) throw new Error(`${HS_SITEMAP}: HTTP ${res.status}`);
  const xml = await res.text();
  for (const [, loc] of xml.matchAll(/<loc>([^<]+)<\/loc>/g)) {
    const p = new URL(loc).pathname.replace(/\/+$/, '') || '/';
    if (DYNAMIC_SECTIONS.some(({ prefix }) => p === prefix || p.startsWith(prefix + '/'))) paths.add(p);
  }
  for (const { prefix } of DYNAMIC_SECTIONS) paths.add(prefix);
  return paths;
}

async function main() {
  const args = process.argv.slice(2);
  const base = args.includes('--base') ? args[args.indexOf('--base') + 1].replace(/\/+$/, '') : null;
  const maps = loadMaps();
  let problems = 0;
  const fail = (msg) => { problems++; console.log('  ✗ ' + msg); };

  console.log(`Loaded ${maps.exact.size} exact keys and ${maps.patterns.length} patterns.`);

  console.log('\nReal pages caught by a redirect:');
  const live = await livePaths();
  // Bare listing pages that marketing deliberately send to the Project Library.
  const intended = new Set(['/projects', '/project']);
  for (const p of [...live].sort()) {
    const hit = lookup(maps, p) || lookup(maps, p + '/');
    if (hit && !intended.has(p)) fail(`${p} → ${hit.to}  (${hit.by})`);
  }
  console.log(`  checked ${live.size} pages`);

  // HubSpot's sitemap leaves out tag listings (/news/tag/...), so ask HubSpot about
  // every exact key under a dynamic section: if it answers, the redirect hides it.
  const inSections = [...new Set([...maps.exact.keys()].map((k) => k.replace(/\/+$/, '')))]
    .map((k) => ({ k, s: DYNAMIC_SECTIONS.find(({ prefix }) => k === prefix || k.startsWith(prefix + '/')) }))
    .filter(({ k, s }) => s && !intended.has(k));
  for (const { k, s } of inSections) {
    const res = await fetch(s.hsBase + k.slice(s.prefix.length), { method: 'HEAD', redirect: 'manual' });
    if (res.status === 200) fail(`${k} is a live HubSpot page but redirects to ${lookup(maps, k).to}`);
  }
  console.log(`  asked HubSpot about ${inSections.length} old paths under ${DYNAMIC_SECTIONS.map((s) => s.prefix).join(', ')}`);

  console.log('\nRedirects that land on another redirect:');
  const dests = new Set([...maps.exact.values(), ...maps.patterns.map((p) => p.to)]);
  for (const d of dests) {
    if (/^https?:/.test(d)) continue;
    const hit = lookup(maps, d);
    if (hit) fail(`${d} → ${hit.to}  (${hit.by})`);
  }
  console.log(`  checked ${dests.size} destinations`);

  if (base) {
    console.log(`\nLive redirects on ${base}:`);
    const keys = [...new Set(mapLines().map((l) => l.key).filter((k) => !k.startsWith('~')))];
    let ok = 0;
    for (const key of keys) {
      const want = maps.exact.get(key.toLowerCase());
      let res;
      try {
        res = await fetch(base + encodeURI(key), { redirect: 'manual' });
      } catch (e) {
        fail(`${key}: ${e.message}`);
        continue;
      }
      const loc = res.headers.get('location') || '';
      // A path destination comes back with the server's canonical host in front.
      const got = want.startsWith('/') ? loc.replace(/^https?:\/\/[^/]+/, '') : loc;
      if (res.status !== 301 || got !== want) fail(`${key}: ${res.status} ${loc || '(no Location)'}, expected ${want}`);
      else ok++;
    }
    console.log(`  ${ok} of ${keys.length} correct`);

    if (args.includes('--destinations')) {
      console.log(`\nDestination pages on ${base}:`);
      let good = 0;
      const paths = [...dests].filter((d) => d.startsWith('/'));
      for (const d of paths) {
        const res = await fetch(base + d, { redirect: 'manual' }).catch((e) => ({ status: e.message }));
        if (res.status !== 200) fail(`${d}: ${res.status}`);
        else good++;
      }
      console.log(`  ${good} of ${paths.length} load`);
    }
  }

  console.log(problems ? `\n${problems} problem(s).` : '\nAll good.');
  process.exit(problems ? 1 : 0);
}

main().catch((e) => {
  console.error(e.message);
  process.exit(2);
});
