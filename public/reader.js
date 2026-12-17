// Touch-first reader for an arc or a whole issue. Enhances templates/reader.php (which works without JS):
//   swipe or tap the left/right quarter to turn pages, tap the middle or swipe up/down to show/hide controls,
//   pinch / double-tap / ctrl+wheel to zoom, one or two fingers to pan when the page is bigger than the screen
//   (pushing past the edge turns the page). Pages turn in place; the URL follows with history.replaceState.
// Page turns slide the new page in over the current one (from the right for next, from the left for previous);
// during a swipe it follows the finger. Two <img> layers swap roles after each turn, so nothing reloads or flickers.
'use strict';

const data = JSON.parse(document.getElementById('arc-data')?.textContent ?? 'null');
if (data) reader(data);

function reader({ base, title, n, fit: startFit, pages, csrf, end: after, furthest: reached = 0 }) {
  const $ = (s) => document.querySelector(s);
  const body = document.body, stage = $('#stage'), label = $('#label'), scrub = $('#scrub');
  const prevLink = $('a[rel="prev"]'), nextLink = $('a[rel="next"]'), fitLink = $('#fit'), hint = $('#hint');
  const endDialog = $('#end-dialog'), endNote = $('#reader-end'), resumeNote = $('#resume'), wholeIssue = $('#whole-issue'), storiesOnly = $('#stories-only');
  const origButton = $('#originals'), altFrom = $('#alt-from');
  const crumb = $('nav [aria-current="page"]'), jump = $('#jump'), episode = jump?.querySelector('select'); // no story list when there is only one
  const BUCKETS = [800, 1200, 1600, 2000, 2800, 4000]; // few widths, so the server cache stays small
  const reduceMotion = matchMedia('(prefers-reduced-motion: reduce)').matches;

  let cur = $('#page');                       // the page being read
  let spare = cur.cloneNode(false);           // the page sliding in
  spare.removeAttribute('id');
  spare.classList.add('spare');
  spare.alt = '';
  stage.append(spare);

  let i = n - 1, fit = startFit, loadToken = 0, slide = null;
  let W = stage.clientWidth, H = stage.clientHeight, bw = 0, bh = 0, scale = 1, tx = 0, ty = 0;

  body.classList.add('enhanced');
  stage.classList.remove('fit-page', 'fit-w');
  scrub.hidden = false;
  // The gesture hint shows on a device's first read only; with a mouse it names the keys instead
  if (matchMedia('(pointer: fine)').matches) {
    hint.textContent = '← → or click the page edges to turn pages · click the middle or press Esc to show or hide these controls';
  }
  try {
    if (!localStorage.getItem('cr-hint-seen')) { hint.hidden = false; localStorage.setItem('cr-hint-seen', '1'); }
  } catch { hint.hidden = false; } // storage blocked: show it, as before
  document.addEventListener('gesturestart', (e) => e.preventDefault()); // Safari: no page zoom, we zoom the page image

  // A page with a sharper copy in another edition (p.alt, a collected volume) shows that copy, unless this device
  // asked for the original scans (More: "Show the original scans", kept in localStorage cr-originals).
  let originals = false;
  try { originals = localStorage.getItem('cr-originals') === '1'; } catch { /* storage blocked: sharper copies */ }
  const img = (p) => (!originals && p.alt) || p;

  // ---- sizing -------------------------------------------------------------------------------------------
  const dims = (p) => [img(p).w || cur.naturalWidth || 1000, img(p).h || cur.naturalHeight || 1400];
  const overflowX = () => bw * scale > W + 1, overflowY = () => bh * scale > H + 1;

  // Scale that fits page p on screen. Spreads that would be much smaller than full height fill the height
  // instead and pan sideways (portrait tablets); "fit width" is for reading tall pages top to bottom.
  function fitScale(p) {
    const [w, h] = dims(p), contain = Math.min(W / w, H / h);
    if (fit === 'w') return W / w;
    return p.spread && contain < 0.75 * (H / h) ? H / h : contain;
  }
  function bucket(p, zoom = 1) {
    const [w] = dims(p), need = w * fitScale(p) * zoom * devicePixelRatio;
    const b = BUCKETS.find((x) => x >= need) ?? 4000;
    return b >= w ? null : b; // null = original bytes, never upscaled by the server
  }
  const urlFor = (p, b) => `/img/page/${img(p).id}${b ? `?w=${b}` : ''}`;
  const srcFor = urlFor;
  let shownWidth = Math.min(+new URL(cur.src).searchParams.get('w') || Infinity, dims(pages[i])[0]);

  // Unzoomed size and position of page p. A page wider than the screen starts at its left edge, or at its right
  // edge when arriving backwards, so reading back into a spread lands on its right-hand page.
  function pose(p, fromEnd = false) {
    const [w, h] = dims(p), s = fitScale(p), pw = w * s, ph = h * s;
    return { pw, ph, x: pw <= W ? (W - pw) / 2 : fromEnd ? W - pw : 0, y: ph <= H ? (H - ph) / 2 : 0 };
  }

  function layout(resetView = true, fromEnd = false) {
    W = stage.clientWidth; H = stage.clientHeight;
    const o = pose(pages[i], fromEnd);
    bw = o.pw; bh = o.ph;
    cur.style.width = `${bw}px`; cur.style.height = `${bh}px`;
    if (resetView) { scale = 1; tx = o.x; ty = o.y; }
    clamp(); apply();
  }

  function clamp() {
    const sw = bw * scale, sh = bh * scale;
    tx = sw <= W ? (W - sw) / 2 : Math.min(0, Math.max(W - sw, tx));
    ty = sh <= H ? (H - sh) / 2 : Math.min(0, Math.max(H - sh, ty));
  }

  function apply(animate = false) {
    cur.style.transition = animate && !reduceMotion ? 'transform .18s ease-out' : 'none';
    cur.style.transform = `translate(${tx}px, ${ty}px) scale(${scale})`;
  }

  // Swap in a sharper rendition once zoomed past what the current one can show.
  function sharpen() {
    const p = pages[i], b = bucket(p, scale), want = b ?? dims(p)[0];
    if (want <= shownWidth) return;
    const pre = new Image(), token = loadToken, el = cur;
    pre.onload = () => { if (token === loadToken && el === cur) { cur.src = pre.src; shownWidth = want; } };
    pre.src = urlFor(p, b);
  }

  function zoomTo(x, y, s) {
    s = Math.min(5, Math.max(1, s));
    tx = x - ((x - tx) * s) / scale; ty = y - ((y - ty) * s) / scale; scale = s;
    clamp(); apply(true); sharpen();
  }

  // ---- slide-over page turns ----------------------------------------------------------------------------
  // dir = +1 next (comes in from the right), -1 previous (from the left). Returns null at either end of the arc.
  // k is the page to bring in: the neighbour, or any page for a jump (which starts at the top, not the end).
  function prepare(dir, k = i + dir, fromEnd = dir < 0) {
    const p = pages[k];
    if (!p) return null;
    const b = bucket(p), o = pose(p, fromEnd), src = srcFor(p, b);
    // An <img> shows its old picture until a new src has loaded, so a page the server is still resizing (~1 s for a
    // large scan) slid in looking like the page before. A fresh layer shows the page's thumbnail until it arrives.
    if (spare.getAttribute('src') !== src) {
      const fresh = spare.cloneNode(false);
      fresh.removeAttribute('src');
      fresh.style.background = `#111 url(/img/thumb/${img(p).id}) center / 100% 100% no-repeat`;
      spare.replaceWith(fresh);
      spare = fresh;
    }
    spare.src = src;
    spare.style.width = `${o.pw}px`; spare.style.height = `${o.ph}px`;
    spare.style.transition = 'none';
    spare.style.visibility = 'visible';
    slide = { dir, k, p, b, o, fromEnd, offset: dir * W };
    place(slide.offset);
    return slide;
  }

  // offset 0 = fully in place; ±W = just off screen. The page underneath dims as it is covered.
  function place(offset) {
    slide.offset = offset;
    spare.style.transform = `translate(${slide.o.x + offset}px, ${slide.o.y}px)`;
    cur.style.filter = `brightness(${0.65 + 0.35 * Math.min(1, Math.abs(offset) / W)})`;
  }

  // Animate the sliding page home (commit) or back off screen; speed follows the flick velocity (px/ms).
  function settle(commit, velocity = 0) {
    const s = slide, target = commit ? 0 : s.dir * W;
    const ms = reduceMotion ? 0 : Math.max(120, Math.min(320, Math.abs(target - s.offset) / Math.max(velocity, 2.4)));
    const ease = `${ms}ms cubic-bezier(.2, .7, .2, 1)`;
    spare.style.transition = `transform ${ease}`;
    cur.style.transition = `filter ${ease}`;
    place(target);
    const done = () => {
      if (slide !== s) return;
      slide = null;
      if (commit) swap(s); else hideSpare();
    };
    s.finish = done;
    ms ? setTimeout(done, ms + 20) : done();
  }

  // Finish any running slide at once (a new turn or gesture started before it ended).
  const finishSlide = () => slide?.finish?.();

  function hideSpare() {
    spare.style.visibility = 'hidden';
    spare.style.transition = cur.style.transition = 'none';
    cur.style.filter = spare.style.filter = ''; // the dimmed layer becomes the next incoming page
  }

  function swap(s) {
    [cur, spare] = [spare, cur];
    cur.classList.remove('spare'); cur.id = 'page'; cur.alt = `${title}, page ${s.k + 1}`;
    spare.classList.add('spare'); spare.removeAttribute('id'); spare.alt = '';
    hideSpare();
    i = s.k; loadToken++;
    shownWidth = s.b ?? dims(s.p)[0];
    layout(true, s.fromEnd);
    afterTurn(s.keepUi);
  }

  function afterTurn(keepUi = false) {
    update();
    preload();
    hint.hidden = true;
    if (!keepUi && !document.getElementById('edit')?.open) setUi(false); // an editor stepping through pages keeps the panel
  }

  // ---- navigation ---------------------------------------------------------------------------------------
  function go(k, { keepUi = false, instant = false } = {}) {
    finishSlide();
    if (k < 0 || k >= pages.length) { // first/last page: spring back; past the last, show where to go next
      clamp(); apply(true);
      if (k >= pages.length) { setUi(true); if (endDialog && !endDialog.open) endDialog.showModal(); }
      return;
    }
    if (Math.abs(k - i) === 1 && prepare(k - i)) { // neighbouring page: slide it in
      slide.keepUi = keepUi;
      void spare.offsetWidth; // lay out the off-screen start first, or the browser jumps straight to the end (taps, keys, buttons)
      settle(true);
      return;
    }
    // Jumps (slider, story list, Home/End) slide in the same way once the new page is decoded; the first page of
    // a read restored offline (instant) swaps in place.
    if (k === i) return;
    const p = pages[k], token = ++loadToken, b = bucket(p), src = srcFor(p, b);
    if (instant || reduceMotion) { i = k; afterTurn(keepUi); }
    const show = () => {
      if (token !== loadToken) return;
      if (!instant && !reduceMotion) {
        finishSlide();
        if (prepare(Math.sign(k - i), k, false)) { slide.keepUi = keepUi; void spare.offsetWidth; settle(true); }
        return;
      }
      cur.src = src;
      cur.alt = `${title}, page ${i + 1}`;
      shownWidth = b ?? dims(p)[0];
      layout();
    };
    const pre = new Image();
    pre.src = src;
    pre.decode().then(show, show);
  }

  // Relative turns finish any running slide first, so quick repeated taps or keys each advance a page.
  const step = (d, opts) => { finishSlide(); go(i + d, opts); };

  function update() {
    const num = i + 1, p = pages[i], q = fit === 'w' ? '?fit=w' : '';
    label.textContent = `${p.label} · ${num}/${pages.length}`;
    scrub.value = num;
    if (crumb) crumb.textContent = `Page ${num}`;
    document.title = `${title}: page ${num} · Comic Reader`;
    history.replaceState(null, '', `${base}${num}${q}`);
    for (const [a, k] of [[prevLink, i - 1], [nextLink, i + 1]]) {
      a.hidden = k < 0 || k >= pages.length;
      if (!a.hidden) a.href = `${base}${k + 1}${q}`;
    }
    const last = i === pages.length - 1;
    if (last && after?.next) [nextLink.hidden, nextLink.href, nextLink.textContent] = [false, after.next[1], `${after.next[0]} ›`];
    else if (!last) nextLink.textContent = 'Next ›';
    nextLink.classList.toggle('primary', last && !!after?.next);
    nextLink.classList.toggle('at-end', last); // the end box below offers it, with Home
    if (endNote) endNote.hidden = !last;
    if (last) document.body.classList.remove('ui-hidden'); // the end offers what to read next: show it
    reached = Math.max(reached, num); // the saved place only moves forward (Bookmarks keeps the furthest page)
    if (resumeNote) {
      resumeNote.hidden = num >= reached;
      for (const s of resumeNote.querySelectorAll('.furthest')) s.textContent = reached;
      resumeNote.querySelector('a').href = `${base}${reached}${q}`;
    }
    if (wholeIssue) [wholeIssue.href, wholeIssue.textContent] = [`/read/issue/${p.issue}/?at=${p.id}`, `Read the whole ${data.issues[p.issue]}`];
    if (storiesOnly) storiesOnly.search = storiesOnly.search.replace(/at=\d+/, `at=${p.id}`);
    if (origButton) {
      origButton.hidden = !p.alt;
      origButton.textContent = originals ? 'Show the sharper copies' : 'Show the original scans';
      altFrom.hidden = !p.alt || originals;
      altFrom.textContent = p.alt ? `This page is from ${p.alt.from}` : '';
    }
    fitLink.textContent = fit === 'w' ? 'Fit page' : 'Fit width';
    fitLink.href = `${base}${num}${fit === 'w' ? '' : '?fit=w'}`;
    document.dispatchEvent(new CustomEvent('reader:page', { detail: p })); // edit.js follows the page on screen
    pinForm.elements.page.value = num;
    pinForm.elements.label.value = p.label;
    savePlace(num);
    const starts = [...(episode?.options ?? [])].map((o) => +o.value);
    if (episode) episode.selectedIndex = Math.max(0, starts.findLastIndex((s) => s <= num));
  }

  function preload() {
    for (const k of [i + 1, i + 2, i - 1]) {
      const p = pages[k];
      if (p) new Image().src = urlFor(p, bucket(p));
    }
  }

  // ---- reading place and bookmark ---------------------------------------------------------------------------
  // The page reached is saved to the account a moment after each turn, so "Continue reading" works on any device.
  // ☆ Bookmark pins this read to the top of that list. Offline, saving quietly fails and catches up next turn.
  // Mark read goes back to the page on screen, not the one the reader first opened at
  $('#mark-read')?.addEventListener('submit', (e) => { e.target.elements.return.value = location.pathname + location.search; });
  const pinForm = $('#pin'), pinButton = pinForm.querySelector('button');
  const post = (fields) => fetch('/bookmark', {
    method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' },
    body: new URLSearchParams({ csrf, base, title, total: pages.length, ...fields }),
  }).catch(() => {});
  let placeTimer = 0;
  function savePlace(num) {
    clearTimeout(placeTimer);
    if (num === 1 && reached <= 1) return; // opening a read isn't reading it: no "page 1 of 31" places
    placeTimer = setTimeout(() => post({ page: num, label: pages[num - 1].label }), 1500);
  }
  pinForm.addEventListener('submit', (e) => {
    e.preventDefault();
    const pin = pinForm.elements.pin.value;
    post({ page: i + 1, pin, label: pages[i].label });
    const on = pin === '1';
    pinForm.elements.pin.value = on ? '0' : '1';
    pinButton.setAttribute('aria-pressed', String(on));
    pinButton.textContent = on ? '★ Bookmarked' : '☆ Bookmark';
  });
  addEventListener('pagehide', () => {   // leaving mid-delay: send the last place now
    if (placeTimer) navigator.sendBeacon?.('/bookmark', new URLSearchParams({ csrf, base, title, total: pages.length, page: i + 1, label: pages[i].label }));
  });

  // ---- controls overlay ---------------------------------------------------------------------------------
  const setUi = (show) => body.classList.toggle('ui-hidden', !show);
  const toggleUi = () => setUi(body.classList.contains('ui-hidden'));
  endDialog?.addEventListener('click', (e) => { if (e.target === endDialog) endDialog.close(); }); // a tap beside the box

  prevLink.addEventListener('click', (e) => { e.preventDefault(); step(-1, { keepUi: true }); });
  resumeNote?.querySelector('a').addEventListener('click', (e) => { e.preventDefault(); go(reached - 1, { keepUi: true }); });
  nextLink.addEventListener('click', (e) => { // on the last page it is a real link to the next story
    if (i === pages.length - 1) return;
    e.preventDefault(); step(1, { keepUi: true });
  });
  scrub.addEventListener('input', () => { label.textContent = `${pages[scrub.value - 1].label} · ${scrub.value}/${pages.length}`; });
  scrub.addEventListener('change', () => go(scrub.value - 1, { keepUi: true }));
  jump?.addEventListener('submit', (e) => { e.preventDefault(); go(episode.value - 1); });
  fitLink.addEventListener('click', (e) => {
    e.preventDefault();
    finishSlide();
    fit = fit === 'w' ? 'page' : 'w';
    layout(); update(); preload(); sharpen();
  });

  origButton?.addEventListener('click', () => {
    finishSlide();
    originals = !originals;
    try { localStorage.setItem('cr-originals', originals ? '1' : '0'); } catch { /* this visit only */ }
    const p = pages[i], b = bucket(p);
    loadToken++;
    cur.src = urlFor(p, b);
    shownWidth = b ?? dims(p)[0];
    layout(); update(); preload();
  });
  const fsButton = $('#fullscreen'), root = document.documentElement;
  const requestFs = root.requestFullscreen ?? root.webkitRequestFullscreen;
  if (requestFs && !matchMedia('(display-mode: standalone)').matches) {
    fsButton.hidden = false;
    fsButton.addEventListener('click', () => {
      if (document.fullscreenElement ?? document.webkitFullscreenElement) {
        (document.exitFullscreen ?? document.webkitExitFullscreen).call(document);
      } else {
        requestFs.call(root);
      }
    });
  }

  // Offline reading (installed app over HTTPS): public/sw.js caches this arc or issue page by page in the background
  // and reports progress here. Without a service worker (plain HTTP on the LAN) nothing happens.
  const offlineStatus = $('#offline-status');
  navigator.serviceWorker?.addEventListener('message', ({ data: m }) => {
    if (m?.type !== 'saved' || m.base !== base) return;
    // Counts are of the pages near this one (a series can be thousands), so show progress, not page numbers
    offlineStatus.textContent = m.done < m.total ? `Saving for offline… ${Math.round(m.done / m.total * 100)}%`
      : m.saved === m.total ? 'Available offline' : 'Partly available offline';
  });
  navigator.serviceWorker?.ready.then((reg) => reg.active?.postMessage({
    // a window from here: a whole series can run to thousands of pages
    type: 'read', base, title, urls: pages.slice(Math.max(0, i - 2), i + 200).map((p) => urlFor(p, bucket(p))),
  }));

  // ---- gestures -----------------------------------------------------------------------------------------
  const pointers = new Map();
  let start = null, pinch = null, lastTap = null, tapTimer = 0;

  const mid = () => { const [a, b] = [...pointers.values()]; return { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 }; };
  const gap = () => { const [a, b] = [...pointers.values()]; return Math.hypot(a.x - b.x, a.y - b.y); };

  // Drag the neighbouring page in by `pull` px (negative = towards next). At either end of the arc there is
  // no neighbour, so the current page gives a little instead.
  function pullIn(pull, baseTx) {
    const dir = pull < 0 ? 1 : -1;
    if (pull === 0) { if (slide) place(slide.dir * W); tx = baseTx; apply(); return; }
    if (!slide || slide.dir !== dir) { if (slide) hideSpare(); slide = null; prepare(dir); }
    if (slide) {
      place(dir > 0 ? Math.max(0, W + pull) : Math.min(0, -W + pull));
      tx = baseTx;
    } else {
      tx = baseTx + pull * 0.3;
    }
    apply();
  }

  stage.addEventListener('pointerdown', (e) => {
    try { stage.setPointerCapture(e.pointerId); } catch { /* pointer already gone (very fast tap) */ }
    pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
    if (pointers.size === 1) {
      finishSlide();
      const sw = bw * scale; // which edges the page sits at when the finger lands: only a drag from an edge turns the page
      start = { x: e.clientX, y: e.clientY, t: performance.now(), tx, ty, moved: false, multi: false, axis: null,
        atLeft: sw <= W + 1 || tx >= -1, atRight: sw <= W + 1 || tx <= W - sw + 1 };
    } else if (pointers.size === 2) {
      if (slide) settle(false);
      pinch = { dist: gap(), mid: mid(), scale, tx, ty };
      if (start) start.multi = true;
    }
  });

  stage.addEventListener('pointermove', (e) => {
    if (!pointers.has(e.pointerId)) return;
    pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
    if (pinch && pointers.size >= 2) { // pinch zooms about the fingers' midpoint; moving both fingers pans
      const m = mid(), s = Math.min(5, Math.max(1, (pinch.scale * gap()) / pinch.dist));
      tx = m.x - ((pinch.mid.x - pinch.tx) * s) / pinch.scale;
      ty = m.y - ((pinch.mid.y - pinch.ty) * s) / pinch.scale;
      scale = s;
      clamp(); apply();
      return;
    }
    if (!start || start.multi) return;
    const dx = e.clientX - start.x, dy = e.clientY - start.y;
    if (!start.moved && Math.abs(dx) + Math.abs(dy) > 10) {
      start.moved = true;
      start.axis = Math.abs(dx) > Math.abs(dy) ? 'x' : 'y';
    }
    if (!start.moved) return;
    if (overflowX() || overflowY()) {
      // Pan. A spread wider than the screen at its fitted size moves faster than the finger, so one easy drag
      // crosses it (zoomed in, it follows the finger). What the finger pushes past the left/right edge pulls the
      // neighbouring page in, with some tension: only in a drag that began at that edge, and only past 40 px.
      const gain = overflowX() && scale <= 1.01 ? 1.8 : 1;
      tx = start.tx + dx * gain; ty = start.ty + dy;
      const rawX = tx;
      clamp();
      const over = (rawX - tx) / gain, fromEdge = over < 0 ? start.atRight : start.atLeft;
      pullIn(fromEdge ? Math.sign(over) * Math.max(0, Math.abs(over) - 40) : 0, tx);
    } else if (start.axis === 'x') {
      pullIn(dx, start.tx);
    }
  });

  const end = (e) => {
    if (!pointers.delete(e.pointerId)) return;
    if (pinch && pointers.size < 2) {
      pinch = null;
      if (scale < 1.05) scale = 1;
      clamp(); apply(true); sharpen();
      const [rest] = [...pointers.values()];
      // A finger left on the glass after a pinch keeps panning, but never counts as a tap or swipe.
      start = rest ? { ...rest, t: performance.now(), tx, ty, moved: true, multi: true } : null;
      return;
    }
    if (!start || pointers.size) return;
    const s = start; start = null;
    const dx = e.clientX - s.x, dy = e.clientY - s.y, dt = Math.max(1, performance.now() - s.t);
    if (!s.moved && dt < 350) { tap(e.clientX, e.clientY); return; }
    if (slide) {
      // Commit past a quarter of the screen, or on a flick in the slide's direction.
      const pulled = Math.abs(slide.dir * W - slide.offset), v = Math.abs(dx) / dt;
      const flick = v > 0.4 && pulled > 20 && Math.sign(-dx) === slide.dir;
      settle(pulled > W * 0.25 || flick, v);
      return;
    }
    // Past the last page there is no next page to pull in: a swipe that way opens where to go next.
    if (!s.multi && s.axis === 'x' && i === pages.length - 1 && s.atRight
        && (dx < -W * 0.15 || (dx < -20 && -dx / dt > 0.4))) {
      go(pages.length);
      return;
    }
    if (!s.multi && s.axis === 'y' && !overflowY() && Math.abs(dy) > 50) {
      setUi(dy < 0); // swipe up shows the controls, swipe down hides them
    }
    clamp(); apply(true);
  };
  stage.addEventListener('pointerup', end);
  stage.addEventListener('pointercancel', end);

  let lastEdge = 0;
  function tap(x, y) {
    const now = performance.now();
    if (x < W * 0.25 || x > W * 0.75) {
      // One click, one page: an edge tap 80 ms after the last is the same click arriving twice (seen on a laptop
      // trackpad); nobody clicks that fast on purpose, so quick deliberate taps still each turn a page.
      if (now - lastEdge < 80) return;
      lastEdge = now; lastTap = null;
      step(x < W * 0.25 ? -1 : 1);
      return;
    }
    if (lastTap && now - lastTap.t < 300 && Math.hypot(x - lastTap.x, y - lastTap.y) < 40) {
      clearTimeout(tapTimer); lastTap = null;
      if (scale > 1) { scale = 1; clamp(); apply(true); } else zoomTo(x, y, 2.5);
      return;
    }
    lastTap = { x, y, t: now };
    tapTimer = setTimeout(toggleUi, 260); // wait: this may be the first tap of a double-tap
  }

  // Trackpad and mouse: ctrl+wheel (and a macOS trackpad pinch) zooms, plain wheel pans a page bigger than the screen.
  stage.addEventListener('wheel', (e) => {
    e.preventDefault();
    if (e.ctrlKey) { zoomTo(e.clientX, e.clientY, scale * Math.exp(-e.deltaY / 100)); return; }
    if (overflowX() || overflowY()) { tx -= e.deltaX; ty -= e.deltaY; clamp(); apply(); }
  }, { passive: false });

  document.addEventListener('keydown', (e) => {
    if (e.target.closest?.('input, select, textarea, button, summary, details[open]') || e.altKey || e.ctrlKey || e.metaKey) return;
    const keys = {
      ArrowRight: () => step(1), ArrowLeft: () => step(-1), PageDown: () => step(1), PageUp: () => step(-1),
      ' ': () => step(e.shiftKey ? -1 : 1), Home: () => go(0), End: () => go(pages.length - 1),
      Escape: toggleUi,
      '+': () => zoomTo(W / 2, H / 2, scale * 1.5), '=': () => zoomTo(W / 2, H / 2, scale * 1.5),
      '-': () => zoomTo(W / 2, H / 2, scale / 1.5), '0': () => zoomTo(W / 2, H / 2, 1),
    };
    if (!keys[e.key]) return;
    e.preventDefault();
    keys[e.key]();
  });

  new ResizeObserver(() => { finishSlide(); layout(false); sharpen(); }).observe(stage); // rotation re-fits the page
  for (const el of [cur, spare]) {
    el.addEventListener('error', () => { if (el === cur) label.textContent = `${pages[i].label}: this page could not be loaded`; });
  }

  const wanted = Number(location.pathname.split('/').pop()); // read before update() rewrites the address
  if (originals && pages[i].alt) { // the server sent the sharper copy; this device wants the original
    const b = bucket(pages[i]);
    cur.src = urlFor(pages[i], b);
    shownWidth = b ?? dims(pages[i])[0];
  }
  update();
  layout();
  sharpen();
  preload();
  setTimeout(() => { if (i === n - 1 && !document.getElementById('edit')?.open) setUi(false); }, 3000); // controls show at first, then get out of the way
  // Opened offline from a cached copy of another page of this read: go to the page the address asks for.
  if (wanted >= 1 && wanted <= pages.length && wanted !== n) go(wanted - 1, { keepUi: true, instant: true });
}
