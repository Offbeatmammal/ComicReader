// Edit controls, for editors only: the reader's "Edit this page" panel and the Pages view's bulk edit form.
//  - .story-picker selects are filled from /edit/stories (the stories of the page's issue; .story-search searches)
//  - in the reader, the hidden page_ids[] and return fields follow the page on screen (event from reader.js)
//  - in the Pages view, shift-click ticks every page between two ticks (on a touch screen, "Tick 5–9" does)
'use strict';

// Edits on this sheet go ahead in one tap: each can be undone from the bar. Forms that go back to this page fill in
// their return address as they post.
for (const input of document.querySelectorAll('.edit-return')) {
  input.form.addEventListener('submit', () => { if (!input.value) input.value = location.pathname + location.search; });
}

// ---- keep the place: a form that comes back to this page (Apply, Use this, Undo, Looks right) leaves you where you
// were, with its message floating on screen for a while instead of out of sight at the top. On Check pages the form
// posts in the background and only #sheet-head and #sheet-pages are swapped; elsewhere the page reloads at the same
// scroll position.
const here = location.pathname + location.search;
const inPlace = document.getElementById('sheet-pages') !== null;
const backHere = (form) => {
  const back = form.querySelector?.('input[name="return"]');
  return back !== null && back !== undefined && (back.value || here) === here;
};
function float(flash) {
  flash.classList.add('floating');
  setTimeout(() => { if (!flash.contains(document.activeElement)) flash.classList.remove('floating'); }, 10000);
}
document.addEventListener('submit', (e) => {
  if (!inPlace && backHere(e.target)) sessionStorage.setItem('cr-place', JSON.stringify({ url: here, y: scrollY }));
}, true);
const place = JSON.parse(sessionStorage.getItem('cr-place') || 'null');
sessionStorage.removeItem('cr-place');
if (place?.url === here && !document.body.classList.contains('reader')) { // the reader keeps its own place
  scrollTo(0, place.y);
  const flash = document.querySelector('main .flash');
  if (flash) float(flash);
}

async function postInPlace(form, submitter) {
  const body = new FormData(form, submitter); // before disabling it, or its name and value are left out
  if (submitter) submitter.disabled = true;
  try {
    const res = await fetch(form.getAttribute('action'), { method: 'POST', body, credentials: 'same-origin' }); // form.action is its "action" field
    const to = new URL(res.url);
    if (!res.ok || to.pathname + to.search !== here) { // signed out, an error, or a form that leads elsewhere
      location.assign(res.url);
      return;
    }
    swapIn(new DOMParser().parseFromString(await res.text(), 'text/html'));
    const done = new Set(body.getAll('page_ids[]').map(String)); // changed now: untick them, so Apply can't do it twice
    for (const b of boxes()) if (done.has(b.value)) b.checked = false;
    showPicked();
    for (const input of document.querySelectorAll('.bulk-edit .new-story input, .bulk-edit .story-search')) input.value = '';
    document.querySelector('.bulk-edit .story-results')?.replaceChildren();
  } finally {
    if (submitter) {
      submitter.disabled = false;
      document.body.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true })); // disarm it (arm.js)
    }
  }
}

// Put a freshly fetched copy of this page's sheet in place: the head and pages, the story list, its message and the
// header's queue count. Ticks stay ticked (by page id).
function swapIn(doc) {
  const ticked = new Set(boxes().filter((b) => b.checked).map((b) => b.value));
  // The page at the top of the screen stays where it is, however much the flags or pages above it grew or shrank
  const anchor = [...document.querySelectorAll('#sheet-pages .sheet > li')].find((li) => li.getBoundingClientRect().bottom > 0);
  const top = anchor?.getBoundingClientRect().top;
  for (const id of ['sheet-head', 'sheet-pages']) {
    const fresh = doc.getElementById(id);
    if (fresh) document.getElementById(id)?.replaceWith(fresh);
  }
  const again = anchor && document.getElementById(anchor.id);
  if (again) scrollBy({ top: again.getBoundingClientRect().top - top, behavior: 'instant' });
  for (const b of boxes()) b.checked = ticked.has(b.value);
  const picker = document.querySelector('.bulk-edit .story-picker'), list = doc.querySelector('.bulk-edit .story-picker');
  if (picker && list) picker.replaceChildren(...list.children); // a new story is in the list now
  const buttons = document.querySelector('.bulk-edit .story-buttons'), newButtons = doc.querySelector('.bulk-edit .story-buttons');
  if (buttons && newButtons) buttons.replaceWith(newButtons); // and its button, coloured as the sheet now is
  const flash = doc.querySelector('main .flash');
  if (flash) {
    document.querySelector('main .flash')?.remove();
    showFlash(flash);
  }
  const count = doc.querySelector('.account-nav a[href^="/review"]'), mine = document.querySelector('.account-nav a[href^="/review"]');
  if (count && mine) mine.textContent = count.textContent;
  last = null;
  if (chip) chip.hidden = true;
  showPicked();
}

// On Check pages an edit's message and its Undo stay in the bar until the next edit (the sheet is long, and a toast at
// the top is gone before you have checked the pages it changed). The message's own form stays, hidden, for Undo to post.
const note = document.querySelector('.bulk-bar .bar-note');
function showFlash(flash) {
  document.querySelector('main').prepend(flash);
  if (!note) {
    float(flash);
    return;
  }
  flash.hidden = true;
  const form = flash.querySelector('form');
  const undo = form && Object.assign(document.createElement('button'), { type: 'submit', textContent: 'Undo' });
  if (undo) {
    form.id = 'undo-form';
    undo.setAttribute('form', form.id);
  }
  note.replaceChildren(`${flash.querySelector('span')?.textContent ?? ''} `, ...(undo ? [undo] : []));
}
if (note) {
  const flash = document.querySelector('main .flash'); // from the page before (Mark verified & next)
  if (flash) showFlash(flash);
}
document.addEventListener('submit', (e) => {
  if (!inPlace || e.defaultPrevented || !backHere(e.target)) return;
  e.preventDefault();
  postInPlace(e.target, e.submitter).catch(() => e.target.submit()); // offline or a network error: the plain way
});

// ---- story picker ---------------------------------------------------------------------------------------
const pickerPage = (form) => form.querySelector('.edit-page')?.value || form.dataset.page;

async function fillPicker(form, q = '') {
  const select = form.querySelector('.story-picker');
  const page = pickerPage(form);
  if (!select || !page) return;
  const r = await fetch(`/edit/stories?${new URLSearchParams({ page, q })}`, { credentials: 'same-origin' });
  const stories = r.ok ? await r.json() : [];
  const keep = select.value;
  select.replaceChildren(new Option(stories.length ? 'Choose a story…' : (q ? 'No stories match' : 'No stories in this issue'), ''));
  for (const s of stories) select.add(new Option(s.label, s.id));
  if ([...select.options].some((o) => o.value === keep)) select.value = keep;
  // Search results show as buttons under the box (a closed select hides that anything was found, and iPads ignore a
  // select's size); a single match is chosen for you.
  if (q && stories.length === 1) select.value = String(stories[0].id);
  const search = form.querySelector('.story-search');
  let results = form.querySelector('.story-results');
  if (!results && search) {
    results = Object.assign(document.createElement('div'), { className: 'story-results' });
    results.setAttribute('role', 'group');
    results.setAttribute('aria-label', 'Stories found');
    search.after(results);
  }
  results?.replaceChildren(...(q ? stories : []).map((s) => {
    const b = Object.assign(document.createElement('button'), { type: 'button', value: s.id, textContent: s.label });
    b.setAttribute('aria-pressed', String(select.value === String(s.id)));
    return b;
  }));
  form.dataset.loadedFor = page;
}

// Tapping a found story chooses it in the list
document.addEventListener('click', (e) => {
  const b = e.target.closest?.('.story-results button');
  if (!b) return;
  const select = b.closest('form').querySelector('.story-picker');
  select.value = b.value;
  select.dispatchEvent(new Event('change', { bubbles: true }));
  for (const other of b.parentElement.children) other.setAttribute('aria-pressed', String(other === b));
});

for (const form of document.querySelectorAll('.story-form')) {
  let timer = 0;
  form.querySelector('.story-search')?.addEventListener('input', (e) => {
    clearTimeout(timer);
    timer = setTimeout(() => fillPicker(form, e.target.value.trim()), 250);
  });
  // The Pages view has its issue's stories already; the reader loads them when the panel opens.
  if (!form.querySelector('.story-picker option[value]:not([value=""])')) {
    const panel = form.closest('details');
    if (panel) panel.addEventListener('toggle', () => { if (panel.open && form.dataset.loadedFor !== pickerPage(form)) fillPicker(form); });
    else fillPicker(form);
  }
}

// ---- "New story": complete the series from the ones the imprint has (so "Star" offers Star Patrol, spelt as it
// is), and the title from that series' stories. Native <datalist>s, filled as you type.
let lists = 0;
for (const form of document.querySelectorAll('.story-form')) {
  const series = form.querySelector('input[name="new_series"]'), title = form.querySelector('input[name="new_title"]');
  if (!series || !title) continue;
  const complete = (input, params) => {
    const list = Object.assign(document.createElement('datalist'), { id: `story-names-${++lists}` });
    input.after(list);
    input.setAttribute('list', list.id);
    let timer = 0;
    const fill = async () => {
      const page = pickerPage(form);
      if (!page) return;
      const r = await fetch(`/edit/stories?${new URLSearchParams({ page, names: 1, q: input.value.trim(), ...params() })}`,
        { credentials: 'same-origin' }).catch(() => null);
      if (r?.ok) list.replaceChildren(...(await r.json()).map((name) => new Option(name)));
    };
    input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(fill, 200); });
    input.addEventListener('focus', fill);
  };
  complete(series, () => ({}));
  complete(title, () => ({ series: series.value.trim() }));
}

// ---- reader: follow the page on screen -------------------------------------------------------------------
document.addEventListener('reader:page', ({ detail: page }) => {
  for (const input of document.querySelectorAll('.edit-page')) input.value = page.id;
  for (const input of document.querySelectorAll('.edit-return')) input.value = location.pathname + location.search;
  const link = document.querySelector('.edit-issue');
  if (link) link.href = `/issue/${page.issue}?check=1`;
  for (const form of document.querySelectorAll('.story-form')) {
    const search = form.querySelector('.story-search');
    if (search) search.value = '';
    if (form.closest('details')?.open) fillPicker(form);
  }
});

// ---- Pages view: shift-click (or the range chip) selects a range ------------------------------------------
let last = null;
const boxes = () => [...document.querySelectorAll('input.pick')]; // the sheet is swapped after each edit
const bar = document.querySelector('.bulk-bar'), out = document.querySelector('#picked');
// On a phone the bar stays one line ("2 selected · Change ▾") until opened, so the sheet stays visible while ticking
const toggle = bar && Object.assign(document.createElement('button'), { type: 'button', className: 'bulk-toggle', textContent: 'Change ▾' });
if (toggle) {
  toggle.setAttribute('aria-expanded', 'false');
  out.after(toggle);
  toggle.addEventListener('click', () => {
    const open = bar.classList.toggle('open');
    toggle.setAttribute('aria-expanded', String(open));
    toggle.textContent = open ? 'Close ▴' : 'Change ▾';
  });
}
// The story buttons cover most moves, so the list, search and "New story" open from "Other story…": the bar then
// takes a third of a landscape iPad instead of half (without JavaScript they always show)
const otherStory = bar && document.querySelector('.bulk-bar .move-to') && Object.assign(document.createElement('button'),
  { type: 'button', className: 'other-story', textContent: 'Other story…' });
if (otherStory) {
  bar.classList.add('compact');
  otherStory.setAttribute('aria-expanded', 'false');
  bar.querySelector('.kind-buttons')?.before(otherStory);
  otherStory.addEventListener('click', () => {
    const open = bar.classList.toggle('picking');
    otherStory.setAttribute('aria-expanded', String(open));
    if (open) bar.querySelector('.story-picker')?.focus();
  });
}
function showPicked() {
  const count = boxes().filter((b) => b.checked).length;
  bar?.classList.toggle('idle', !count);
  if (out) out.textContent = count ? `${count} selected` : 'Tick pages to change them';
}
showPicked();
document.addEventListener('change', (e) => { if (e.target.matches?.('input.pick')) showPicked(); });
// Without a shift key (a touch screen), ticking a second page offers "Tick 5–9" above the bar for the pages between
const chip = bar && Object.assign(document.createElement('button'), { type: 'button', className: 'range-chip', hidden: true });
let run = [];
if (chip) {
  bar.append(chip);
  chip.addEventListener('click', () => {
    for (const b of run) b.checked = true;
    chip.hidden = true;
    showPicked();
  });
}
const pageNo = (box) => box.closest('li')?.id.replace('page-', '');
document.addEventListener('click', (e) => {
  const box = e.target.closest?.('input.pick');
  if (!box) return;
  const all = boxes();
  const [a, b] = last && all.includes(last) ? [all.indexOf(last), all.indexOf(box)].sort((x, y) => x - y) : [0, 0];
  if (e.shiftKey && b > a) {
    for (const other of all.slice(a, b + 1)) other.checked = box.checked;
  }
  run = box.checked && last?.checked && !e.shiftKey ? all.slice(a, b + 1) : [];
  if (chip) {
    chip.hidden = !run.some((other) => !other.checked);
    chip.textContent = `Tick ${pageNo(all[a])}–${pageNo(all[b])}`;
  }
  last = box;
  showPicked();
});

// ---- Check pages: "Tick" beside a flag or a story ticks just the pages it is about and brings them into view, so
// the fix starts from the pages in question instead of a hunt down the sheet
document.addEventListener('click', (e) => {
  const link = e.target.closest?.('a[data-select]');
  if (!link) return;
  e.preventDefault();
  const want = new Set(link.dataset.select.split(' ').map((n) => `page-${n}`));
  for (const b of boxes()) b.checked = want.has(b.closest('li')?.id);
  last = null;
  if (chip) chip.hidden = true;
  showPicked();
  const first = document.getElementById(`page-${link.dataset.select.split(' ')[0]}`);
  first?.scrollIntoView({ block: 'center', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
  first?.querySelector('input.pick')?.focus({ preventScroll: true });
});

// ---- Pages view: one "Change them" list; the story list only matters for "Move to a story" ---------------
const action = document.querySelector('.bulk-action'), apply = document.querySelector('.bulk-apply');
const moveTo = document.querySelector('.move-to');
// Every control stays where it is whatever the action (Apply never moves): the ones the action doesn't use are dimmed,
// and touching one picks its action (choose a story: "Move to a story"; type a page: "Move after page…")
function showAction() {
  const option = action.selectedOptions[0];
  moveTo?.classList.toggle('inactive', action.value !== 'assign');
  for (const el of document.querySelectorAll('[data-show-for]')) el.classList.toggle('inactive', action.value !== el.dataset.showFor);
  if (apply && option?.dataset.title) apply.title = option.dataset.title;
}
function pick(value) {
  if (action.value === value) return;
  action.value = value;
  showAction();
}
if (action) {
  action.addEventListener('change', () => {
    showAction();
    if (action.value === 'assign' && otherStory && !bar.classList.contains('picking')) otherStory.click(); // it needs the list
  });
  moveTo?.addEventListener('focusin', () => pick('assign'));
  moveTo?.addEventListener('click', () => pick('assign'));
  for (const el of document.querySelectorAll('[data-show-for]')) el.addEventListener('focusin', () => pick(el.dataset.showFor));
  showAction();
}
