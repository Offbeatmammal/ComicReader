// Offline reading for the installed app. Browsers run service workers over HTTPS only,
// so on plain HTTP on a home network this file is never used.
//  - Each read (an arc, a series or an issue) has its own cache "read:<reader base URL>". Opening it in the reader
//    (public/reader.js posts {type: 'read'}) records the time and fetches every page image in the background.
//  - A read not opened for KEEP_DAYS is deleted, checked whenever a read is opened and when this worker starts.
//  - Page images are served from cache first: a page URL (id + width) always means the same bytes.
//  - Pages are fetched from the network first; offline, a read's reader page or a list of saved reads is shown.
//  - Signing out deletes every cache first (public/app.js), so nothing stays on a shared machine.
'use strict';

const STATIC = 'static-v1';
const READ = 'read:';
const KEEP_DAYS = 30;
const META = '/__meta';

self.addEventListener('install', () => self.skipWaiting());

self.addEventListener('activate', (e) => e.waitUntil((async () => {
  for (const k of await caches.keys()) {
    if (k.startsWith('static-') && k !== STATIC) await caches.delete(k);
  }
  await prune();
  await self.clients.claim();
})()));

self.addEventListener('message', (e) => {
  if (e.data?.type === 'read') e.waitUntil(save(e.data, e.source));
});

self.addEventListener('fetch', (e) => {
  const req = e.request;
  const url = new URL(req.url);
  if (req.method !== 'GET' || url.origin !== location.origin) return;
  if (url.pathname.startsWith('/img/')) {
    // Offline, any cached size of the same page will do (the first page in a reader is the server's default size).
    e.respondWith(caches.match(req).then((hit) => hit ?? fetch(req).catch(async () =>
      (await caches.match(req, { ignoreSearch: true })) ?? Response.error())));
  } else if (/\.(css|js|svg|png|ico|webmanifest)$/.test(url.pathname)) {
    e.respondWith(staleWhileRevalidate(req));
  } else if (req.mode === 'navigate') {
    e.respondWith(page(req, url));
  }
});

/** Record that a read was opened, keep its reader page, and fetch its page images not cached yet. */
async function save({ base, title, urls }, client) {
  const cache = await caches.open(READ + base);
  await cache.put(META, new Response(JSON.stringify({ base, title, opened: Date.now() }),
    { headers: { 'Content-Type': 'application/json' } }));
  await prune();
  if (!(await cache.match(base))) await keepPage(cache, base, await fetch(base + '1').catch(() => null));
  let done = 0, saved = 0;
  const report = () => client?.postMessage({ type: 'saved', base, done, saved, total: urls.length });
  const queue = [...urls];
  const worker = async () => {
    for (let u = queue.shift(); u; u = queue.shift()) {
      if (await cache.match(u)) {
        saved++;
      } else {
        const r = await fetch(u).catch(() => null);
        if (!r) return; // offline: stop quietly, try again next time it is opened
        if (r.ok && !r.redirected) {
          await cache.put(u, r);
          saved++;
        }
      }
      done++;
      if (done % 5 === 0 || done === urls.length) report();
    }
  };
  report();
  await Promise.all([worker(), worker(), worker()]);
}

/** Delete reads not opened for KEEP_DAYS. */
async function prune() {
  const cutoff = Date.now() - KEEP_DAYS * 86400e3;
  for (const k of await caches.keys()) {
    if (!k.startsWith(READ)) continue;
    const meta = await (await caches.open(k)).match(META);
    const opened = meta ? (await meta.json()).opened : 0;
    if (opened < cutoff) await caches.delete(k);
  }
}

/** The reader page of a saved read, stored under its base URL (reader.js turns to the page in the address). */
async function keepPage(cache, base, response) {
  if (response?.ok && !response.redirected) await cache.put(base, response);
}

async function page(req, url) {
  const read = url.pathname.match(/^(\/read\/(?:arc|issue)\/\d+\/)\d*$/);
  try {
    const r = await fetch(req);
    if (read && await caches.has(READ + read[1])) await keepPage(await caches.open(READ + read[1]), read[1], r.clone());
    return r;
  } catch {
    if (read) {
      const hit = await (await caches.open(READ + read[1])).match(read[1]);
      if (hit) return hit;
    }
    return offlineList();
  }
}

/** Offline and not a saved read: list what is saved on this device. */
async function offlineList() {
  const reads = [];
  for (const k of await caches.keys()) {
    if (!k.startsWith(READ)) continue;
    const meta = await (await caches.open(k)).match(META);
    if (meta) reads.push(await meta.json());
  }
  reads.sort((a, b) => b.opened - a.opened);
  const esc = (s) => String(s).replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
  const items = reads.map((r) => `<li><a href="${esc(r.base)}1">${esc(r.title)}</a></li>`).join('');
  const html = `<!doctype html><html lang="en-AU"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light dark">
<title>Offline · Comic Reader</title><link rel="stylesheet" href="/style.css"></head><body><main id="main">
<h1>You’re offline</h1>${reads.length ? `<p>Saved on this device:</p><ul>${items}</ul>`
    : '<p>Nothing is saved on this device yet. Anything you open in the reader while online is kept for 30 days.</p>'}
</main></body></html>`;
  return new Response(html, { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
}

async function staleWhileRevalidate(req) {
  const cache = await caches.open(STATIC);
  const hit = await cache.match(req);
  const fresh = fetch(req).then((r) => { if (r.ok) keepLatest(cache, req, r.clone()); return r; }).catch(() => null);
  return hit ?? (await fresh) ?? new Response('', { status: 504 });
}

/** Store a stylesheet or script and drop its older versions (style.css?v=… changes with every deploy). */
async function keepLatest(cache, req, response) {
  await cache.put(req, response);
  const path = new URL(req.url).pathname;
  for (const old of await cache.keys()) {
    if (new URL(old.url).pathname === path && old.url !== req.url) await cache.delete(old);
  }
}
