// Loaded on every signed-in page. Registers the offline-reading service worker (public/sw.js; HTTPS only), and on
// "Sign out" deletes everything it cached before signing out, so no pages stay behind on a shared machine.
'use strict';

if ('serviceWorker' in navigator && window.isSecureContext) {
  navigator.serviceWorker.register('/sw.js').catch(() => {});
}

for (const form of document.querySelectorAll('form[action="/logout"]')) {
  form.addEventListener('submit', async (e) => {
    if (!('caches' in window) || form.dataset.cleared) return;
    e.preventDefault();
    await Promise.all((await caches.keys()).map((k) => caches.delete(k))).catch(() => {});
    form.dataset.cleared = '1';
    form.submit();
  });
}
