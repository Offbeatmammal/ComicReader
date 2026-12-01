// New-password forms (templates/_password.php): each rule in the list turns from red to green as it is met, and the
// submit button waits (aria-disabled, with the reason beside it) until all are. The server checks again on submit.
// Same rules as Password::unmet().
'use strict';

for (const form of document.querySelectorAll('form[data-password]')) {
  const pw = form.elements.password, again = form.elements.password2, current = form.elements.current;
  const list = form.querySelector('.pw-rules'), button = form.querySelector('button[type="submit"]');
  const note = form.querySelector('.wait-note');
  const min = Number(list.dataset.min), symbols = list.dataset.symbols;

  const check = () => {
    const p = pw.value;
    const met = {
      length: [...p].length >= min,
      lower: /[a-z]/.test(p),
      upper: /[A-Z]/.test(p),
      digit: /[0-9]/.test(p),
      symbol: [...p].some((c) => symbols.includes(c)),
      match: again.value !== '' && again.value === p,
    };
    for (const li of list.children) {
      const ok = met[li.dataset.rule];
      li.classList.toggle('met', ok);
      li.querySelector('.rule-state').textContent = ok ? ' (done)' : ' (not yet)';
    }
    if (current && !current.value) return 'Type your current password first.';
    if (Object.entries(met).some(([rule, ok]) => rule !== 'match' && !ok)) return 'The password needs everything on the list.';
    if (!met.match) return 'Type the same password twice.';
    return '';
  };

  const update = () => {
    const reason = check();
    note.textContent = reason;
    note.hidden = !reason;
    button.toggleAttribute('aria-disabled', !!reason);
    return reason;
  };
  button.addEventListener('click', (e) => { if (update()) { e.preventDefault(); note.focus(); } });
  form.addEventListener('input', update);
  update();
}
