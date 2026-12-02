// Keeps the Status page's scanner section current without a reload: every [data-refresh] seconds it fetches the page
// again and swaps in the new section. Skipped while the tab is hidden or a button in it is armed (arm.js).
'use strict';

const section = document.querySelector('[data-refresh]');
if (section) {
  const every = Number(section.dataset.refresh) * 1000;
  const refresh = async () => {
    if (document.hidden || section.querySelector('.armed')) return;
    try {
      const res = await fetch(location.pathname, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } });
      if (!res.ok || res.redirected) return; // signed out: leave the page as it is
      const fresh = new DOMParser().parseFromString(await res.text(), 'text/html').getElementById(section.id);
      if (fresh) section.replaceChildren(...fresh.childNodes);
    } catch {
      // offline or the server is restarting: try again next time
    }
  };
  setInterval(refresh, every);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
}
