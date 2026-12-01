// Hover (or keyboard focus) on a page thumbnail shows the page large beside it, to read titles and credits.
// Mouse and pen only: on touch the link opens the page anyway.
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
  const thumbIn = (e) => e.target.closest?.('a')?.querySelector('img[src^="/img/thumb/"]');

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
