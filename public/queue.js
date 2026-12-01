// Review queue keys: j / k move between issues, Enter opens the one in focus, v marks it verified. "Looks right"
// asks first (arm.js), so v twice confirms. Keys are ignored while typing in a field.
'use strict';
const rows = [...document.querySelectorAll('.queue > li')];
let at = -1;
function focusRow(k) {
  at = Math.max(0, Math.min(rows.length - 1, k));
  const link = rows[at].querySelector('.queue-body > a');
  link.focus();
  link.scrollIntoView({ block: 'nearest' });
}
document.addEventListener('keydown', (e) => {
  if (!rows.length || e.metaKey || e.ctrlKey || e.altKey || e.target.closest?.('input, select, textarea')) return;
  const current = rows.findIndex((r) => r.contains(document.activeElement));
  if (current >= 0) at = current;
  const act = { j: () => focusRow(at + 1), k: () => focusRow(at - 1), v: () => at >= 0 && rows[at].querySelector('.queue-ok button')?.click() }[e.key];
  if (act) { e.preventDefault(); act(); }
});
