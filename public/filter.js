// Live filter: an <input data-filter="<selector>"> hides the matching elements whose data-search lacks any typed
// word (the same rule as Library::seriesMatches(), which the server applies without JavaScript). The address keeps
// ?q= in step, so the filter survives going back. With data-save="<url>" (and data-csrf) the search is also posted
// there once typing pauses, so the server remembers it. A select with data-autosubmit submits its form when changed.
'use strict';

// Series page: once a search is down to a handful of series, list each card's matching stories under it, so a search
// for "moon" offers The Lost Moon itself rather than every Star Patrol story. Card links carry the search on, so the
// series page opens already filtered to those stories.
const storyIndex = JSON.parse(document.getElementById('arc-index')?.textContent ?? 'null');
const LIST_WHEN_AT_MOST = 24, PER_CARD = 6;

function showStories(items, words, shown) {
  for (const item of items) {
    item.querySelector('.arc-hits')?.remove();
    const link = item.querySelector('a');
    if (!link || !item.dataset.series) continue;
    const base = link.getAttribute('href').split('?')[0];
    const query = words.length ? `?${new URLSearchParams({ q: words.join(' ') })}` : '';
    link.setAttribute('href', base + query);
    if (!storyIndex || !words.length || item.hidden || shown > LIST_WHEN_AT_MOST) continue;
    const name = item.dataset.name ?? '';
    const hits = (storyIndex[item.dataset.series] ?? []).filter(([, , hay]) =>
      words.every((w) => hay.includes(w) || name.includes(w)) && words.some((w) => hay.includes(w)));
    if (!hits.length) continue;
    const list = document.createElement('ul');
    list.className = 'arc-hits';
    for (const [id, title, , range] of hits.slice(0, PER_CARD)) {
      const li = list.appendChild(document.createElement('li'));
      const a = li.appendChild(document.createElement('a'));
      a.href = `/arc/${id}`;
      a.textContent = title;
      if (range) li.append('\u00a0· ', Object.assign(document.createElement('span'), { className: 'range', textContent: range }));
    }
    if (hits.length > PER_CARD) {
      const a = list.appendChild(document.createElement('li')).appendChild(document.createElement('a'));
      a.href = base + query;
      a.textContent = `+${hits.length - PER_CARD} more`;
    }
    item.append(list);
  }
}

for (const input of document.querySelectorAll('input[data-filter]')) {
  const items = [...document.querySelectorAll(input.dataset.filter)];
  const count = document.querySelector('#filter-count');
  const noun = (count?.textContent.match(/\d+\s+(.*)$/) ?? [, 'shown'])[1];
  const apply = () => {
    const words = input.value.toLowerCase().split(/\s+/).filter(Boolean);
    let shown = 0;
    for (const item of items) {
      const hay = item.dataset.search ?? '';
      item.hidden = !words.every((w) => hay.includes(w));
      shown += !item.hidden;
    }
    if (count) count.textContent = `${shown} ${shown === 1 ? count.dataset.one ?? noun : count.dataset.many ?? noun}`;
    showStories(items, words, shown);
    const url = new URL(location.href);
    if (input.value.trim()) url.searchParams.set('q', input.value.trim()); else url.searchParams.delete('q');
    history.replaceState(null, '', url);
  };
  input.addEventListener('input', apply);
  let saveTimer, saved = input.value.trim();
  if (input.dataset.save) input.addEventListener('input', () => {
    clearTimeout(saveTimer);
    saveTimer = setTimeout(() => {
      const q = input.value.trim();
      if (q === saved) return;
      saved = q;
      fetch(input.dataset.save, { method: 'POST', headers: { 'X-Requested-With': 'fetch' },
        body: new URLSearchParams({ csrf: input.dataset.csrf ?? '', q }) }).catch(() => {});
    }, 700);
  });
  if (input.value.trim()) apply(); // arrived with ?q=: show the matching stories too
  // Enter or "Show" just filters in place; only a sort change reloads the page (it is sorted on the server).
  input.form?.addEventListener('submit', (e) => {
    if (input.form.dataset.sorting) return;
    e.preventDefault();
    apply();
  });
}

for (const select of document.querySelectorAll('select[data-autosubmit]')) {
  select.addEventListener('change', () => {
    select.form.dataset.sorting = '1';
    select.form.requestSubmit();
  });
}

