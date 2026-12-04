// Every page with thumbnails (layout.php). Hover (or keyboard focus) on a page thumbnail shows the page large beside it, to read titles and credits.
// Mouse and pen only: on touch the link opens the page anyway. On cover cards (series list, issues grid) only the
// magnifier in the cover's corner does it, so moving across the grid to pick one doesn't pop pages up.
(() => {
  'use strict';
  if (!matchMedia('(hover: hover)').matches) return;
  const box = document.createElement('figure');
  box.className = 'magnify';
  box.hidden = true;
  box.setAttribute('aria-hidden', 'true');
  const img = new Image();
  img.alt = '';
  box.append(img);
  document.body.append(box);
  let timer = 0;
  for (const t of document.querySelectorAll('.cards a > img[src^="/img/thumb/"]')) {
    t.insertAdjacentHTML('afterend', '<span class="mag" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><circle cx="10" cy="10" r="6"/><path d="m15 15 5 5"/></svg></span>');
  }

  const show = (thumb) => {
    const id = thumb.getAttribute('src').match(/^\/img\/thumb\/(\d+)$/)?.[1];
    if (!id) return;
    const wide = thumb.classList.contains('spread');
    const h = Math.min(innerHeight - 24, 900);
    const w = Math.round(h * (thumb.naturalWidth || thumb.width) / (thumb.naturalHeight || thumb.height));
    img.src = `/img/page/${id}?w=${wide ? 1600 : 800}`;
    img.width = Math.min(w, innerWidth - 24);
    img.height = Math.round(img.width * h / w);
    const r = thumb.getBoundingClientRect();
    const left = r.left + r.width / 2 < innerWidth / 2 ? Math.min(r.right + 12, innerWidth - img.width - 12)
      : Math.max(r.left - img.width - 12, 12);
    box.style.left = `${left}px`;
    box.style.top = `${Math.max(12, Math.min(r.top, innerHeight - img.height - 12))}px`;
    box.hidden = false;
  };
  const hide = () => { clearTimeout(timer); box.hidden = true; };
  const thumbIn = (e) => {
    const t = e.target.closest?.('a')?.querySelector('img[src^="/img/thumb/"]');
    return t && t.closest('.cards') && !e.type.startsWith('focus') && !e.target.closest('.mag') ? null : t;
  };

  for (const [on, off] of [['pointerover', 'pointerout'], ['focusin', 'focusout']]) {
    document.addEventListener(on, (e) => {
      const t = thumbIn(e);
      if (!t || (e.pointerType && e.pointerType === 'touch')) return;
      clearTimeout(timer);
      timer = setTimeout(() => show(t), 250);
    });
    document.addEventListener(off, (e) => { if (thumbIn(e)) hide(); });
  }
  addEventListener('scroll', hide, { passive: true });
  addEventListener('keydown', (e) => { if (e.key === 'Escape') hide(); });
})();

// Check pages on a touch screen (no hover): tapping a thumbnail opens the page large in a dialog instead of leaving
// for the reader. Tap the page to zoom in (drag to pan), swipe or ‹ › to step through, Tick to tick it on the sheet.
(() => {
  'use strict';
  if (!document.querySelector('.sheet[data-zoom]')) return;
  // edit.js swaps the sheet after each edit: look it up each time
  const pages = () => [...document.querySelectorAll('.sheet[data-zoom] li')].filter((li) => li.querySelector('a > img[src^="/img/thumb/"]'));
  let items = pages();
  let by = 'mouse';
  addEventListener('pointerdown', (e) => { by = e.pointerType; }, true);
  addEventListener('keydown', () => { by = 'key'; }, true);
  const dlg = document.createElement('dialog');
  dlg.className = 'zoom';
  dlg.setAttribute('aria-label', 'Page');
  dlg.innerHTML = `<div class="zoom-bar"><button type="button" data-step="-1" aria-label="Previous page">‹</button>
    <span class="zoom-label"></span><button type="button" data-step="1" aria-label="Next page">›</button>
    <button type="button" class="zoom-tick" aria-pressed="false">Tick</button><a class="zoom-open">Reader</a>
    <button type="button" class="zoom-close" aria-label="Close">✕</button></div><div class="zoom-view"><img alt=""></div>`;
  document.body.append(dlg);
  const view = dlg.querySelector('.zoom-view');
  const img = view.querySelector('img');
  const tick = dlg.querySelector('.zoom-tick');
  let at = 0;

  const show = (k) => {
    at = (k + items.length) % items.length;
    const li = items[at];
    const thumb = li.querySelector('a > img');
    const id = thumb.getAttribute('src').match(/\d+$/)[0];
    const w = Math.min(4000, Math.round(innerWidth * devicePixelRatio * (thumb.classList.contains('spread') ? 2 : 1.5)));
    view.classList.remove('zoomed');
    img.src = `/img/page/${id}?w=${w}`;
    img.alt = thumb.alt;
    dlg.querySelector('.zoom-label').textContent = li.dataset.story ?? (li.querySelector('label, span')?.textContent ?? '').trim();
    dlg.querySelector('.zoom-open').href = li.querySelector('a').href;
    const box = li.querySelector('input.pick');
    tick.hidden = !box;
    tick.setAttribute('aria-pressed', String(!!box?.checked));
    if (!dlg.open) dlg.showModal();
  };
  document.addEventListener('click', (e) => {
    const li = e.target.closest?.('.sheet[data-zoom] li');
    if (by !== 'touch' && by !== 'pen' || !li || !e.target.closest('a')) return;
    items = pages();
    if (!items.includes(li)) return;
    e.preventDefault();
    show(items.indexOf(li));
  });
  dlg.addEventListener('click', (e) => {
    const b = e.target.closest('button');
    if (b?.dataset.step) show(at + Number(b.dataset.step));
    else if (b === tick) {
      items[at].querySelector('input.pick').click(); // edit.js counts it like a tap on the sheet
      tick.setAttribute('aria-pressed', String(items[at].querySelector('input.pick').checked));
    } else if (b?.classList.contains('zoom-close')) dlg.close();
  });
  // a tap on the page zooms in or out; a sideways swipe (not zoomed) steps
  let x0 = null;
  view.addEventListener('pointerdown', (e) => { x0 = e.clientX; });
  view.addEventListener('pointerup', (e) => {
    if (x0 === null) return;
    const dx = e.clientX - x0;
    x0 = null;
    if (Math.abs(dx) < 10) {
      const zoom = !view.classList.contains('zoomed');
      const r = img.getBoundingClientRect(); // object-fit: contain, so the page is centred in the box
      const k = Math.min(r.width / (img.naturalWidth || 1), r.height / (img.naturalHeight || 1));
      const pw = img.naturalWidth * k, ph = img.naturalHeight * k;
      const fx = Math.max(0, Math.min(1, (e.clientX - r.left - (r.width - pw) / 2) / pw));
      const fy = Math.max(0, Math.min(1, (e.clientY - r.top - (r.height - ph) / 2) / ph));
      view.classList.toggle('zoomed', zoom);
      if (zoom) view.scrollTo(fx * view.scrollWidth - view.clientWidth / 2, fy * view.scrollHeight - view.clientHeight / 2);
    } else if (Math.abs(dx) > 50 && !view.classList.contains('zoomed')) show(at + (dx < 0 ? 1 : -1));
  });
  view.addEventListener('pointercancel', () => { x0 = null; });
  dlg.addEventListener('close', () => { img.removeAttribute('src'); });
})();

// Thumbnail size, per device: pinch a strip, sheet or cover grid to step it bigger or smaller (touch), or use the
// "Thumbnails − +" buttons (any pointer, and the single-tap way for WCAG 2.5.1). style.css scales by --thumbs.
(() => {
  'use strict';
  const SIZES = [1, 1.5, 2];
  const AREAS = '.strip, .sheet, .cards:has(img[src^="/img/thumb/"])';
  const first = document.querySelector(AREAS);
  if (!first) return;
  const root = document.documentElement;
  let at = Math.max(0, SIZES.indexOf(Number(localStorage.getItem('cr-thumbs'))));
  const bar = document.createElement('p');
  bar.className = 'thumb-size';
  bar.innerHTML = `<span id="thumb-size-label">Thumbnails</span>
    <button type="button" data-d="-1" aria-label="Smaller thumbnails" aria-describedby="thumb-size-label">−</button>
    <button type="button" data-d="1" aria-label="Bigger thumbnails" aria-describedby="thumb-size-label">+</button>`;
  const set = (k) => {
    at = Math.max(0, Math.min(SIZES.length - 1, k));
    root.style.setProperty('--thumbs', SIZES[at]);
    localStorage.setItem('cr-thumbs', SIZES[at]);
    for (const b of bar.querySelectorAll('button')) b.disabled = at + Number(b.dataset.d) < 0 || at + Number(b.dataset.d) >= SIZES.length;
  };
  set(at);
  (first.closest('#stories, section.episode, #sheet-pages') ?? first).before(bar); // above the list, not in its first story
  bar.addEventListener('click', (e) => { const b = e.target.closest('button'); if (b) set(at + Number(b.dataset.d)); });

  // Two fingers on thumbnails: each 40% spread or squeeze is one step. One finger (taps, scrolling) is left alone.
  let d0 = 0;
  const dist = (t) => Math.hypot(t[0].clientX - t[1].clientX, t[0].clientY - t[1].clientY);
  document.addEventListener('touchstart', (e) => {
    d0 = e.touches.length === 2 && e.target.closest?.(AREAS) ? dist(e.touches) : 0;
  }, { passive: true });
  document.addEventListener('touchmove', (e) => {
    if (!d0 || e.touches.length !== 2) return;
    e.preventDefault(); // this pinch resizes the thumbnails, not the page
    const r = dist(e.touches) / d0;
    if (r > 1.4 || r < 0.7) { set(at + (r > 1 ? 1 : -1)); d0 = dist(e.touches); }
  }, { passive: false });
  document.addEventListener('touchend', () => { d0 = 0; }, { passive: true });
})();
