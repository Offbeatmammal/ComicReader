// Edit controls, for editors only: the reader's "Edit this page" panel and the Pages view's bulk edit form.
//  - .story-picker selects are filled from /edit/stories (the stories of the page's issue; .story-search searches)
//  - in the reader, the hidden page_ids[] and return fields follow the page on screen (event from reader.js)
//  - in the Pages view, shift-click ticks every page between two ticks
'use strict';

// Buttons that change the library ask first with public/arm.js (data-arm). Forms that go back to this page fill in
// their return address as they post.
for (const input of document.querySelectorAll('.edit-return')) {
  input.form.addEventListener('submit', () => { if (!input.value) input.value = location.pathname + location.search; });
}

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
  // Search results show as an open list under the box (a closed select hides that anything was found);
  // a single match is chosen for you.
  select.size = q && stories.length > 1 ? Math.min(stories.length + 1, 8) : 0;
  if (q && stories.length === 1) select.value = String(stories[0].id);
  form.dataset.loadedFor = page;
}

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

// ---- Pages view: shift-click selects a range --------------------------------------------------------------
let last = null;
const boxes = [...document.querySelectorAll('input.pick')];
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
function showPicked() {
  const count = boxes.filter((b) => b.checked).length;
  bar?.classList.toggle('idle', !count);
  if (out) out.textContent = count ? `${count} selected` : 'Tick pages to change them';
}
showPicked();
for (const box of boxes) {
  box.addEventListener('change', showPicked);
  box.addEventListener('click', (e) => {
    if (e.shiftKey && last) {
      const [a, b] = [boxes.indexOf(last), boxes.indexOf(box)].sort((x, y) => x - y);
      for (const other of boxes.slice(a, b + 1)) other.checked = box.checked;
    }
    last = box;
    showPicked();
  });
}

// ---- Pages view: one "Change them" list; the story list only matters for "Move to a story" ---------------
const action = document.querySelector('.bulk-action'), apply = document.querySelector('.bulk-apply');
const moveTo = document.querySelector('.move-to');
function showAction() {
  const option = action.selectedOptions[0];
  if (moveTo) moveTo.hidden = action.value !== 'assign';
  if (apply && option?.dataset.arm) apply.dataset.arm = option.dataset.arm;
}
if (action) {
  action.addEventListener('change', showAction);
  showAction();
}
