// Arm → confirm. Buttons that change the library carry data-arm="<what will
// happen>" instead of a browser confirm() box:
//   First tap:  arms the button (danger colour, label "<label> — tap again") and shows the full confirmation in a
//               small bubble beside it (below, or above when there is no room), announced once.
//   Second tap: goes ahead (submits its form, with the button's own name/value).
// Tapping elsewhere, moving focus away, scrolling the button away or waiting 8 seconds disarms it.
'use strict';

document.addEventListener('click', (e) => {
  const button = e.target.closest('button[data-arm]');
  if (!button || button.classList.contains('armed')) return;
  e.preventDefault();

  const DISARM_AFTER_MS = 8000;
  const original = button.textContent;
  const confirmation = button.dataset.arm.replace(/[.\s]*$/, '');

  button.classList.add('armed');
  button.textContent = `${original.trim()} — tap again`;
  const bubble = document.createElement('div');
  bubble.className = 'arm-bubble';
  bubble.setAttribute('role', 'status');
  bubble.textContent = `${confirmation}. Tap again to go ahead.`;
  document.body.append(bubble);
  placeBubble(bubble, button);

  const stop = new AbortController();
  const disarm = () => {
    stop.abort();
    clearTimeout(timer);
    bubble.remove();
    button.classList.remove('armed');
    button.textContent = original;
  };
  const timer = setTimeout(disarm, DISARM_AFTER_MS);
  const { signal } = stop;
  button.addEventListener('blur', disarm, { signal });
  document.addEventListener('pointerdown', (event) => { if (!button.contains(event.target)) disarm(); }, { signal });
  // Disarm if the page moves the button (the bubble would point at the wrong place), but not for the scroll events a
  // relabel that re-wraps its row can cause while the button stands still.
  const armedAt = button.getBoundingClientRect();
  window.addEventListener('scroll', () => {
    const now = button.getBoundingClientRect();
    if (Math.abs(now.top - armedAt.top) > 4 || Math.abs(now.left - armedAt.left) > 4) disarm();
  }, { signal, passive: true, capture: true });
  window.addEventListener('resize', disarm, { signal, once: true });
}, true);

/** Put the bubble just below the button (above it if there is no room), inside the screen. */
function placeBubble(bubble, button) {
  const MARGIN = 8;
  const r = button.getBoundingClientRect();
  const b = bubble.getBoundingClientRect();
  const below = r.bottom + MARGIN + b.height <= window.innerHeight - MARGIN;
  const top = below ? r.bottom + MARGIN : Math.max(MARGIN, r.top - MARGIN - b.height);
  const left = Math.min(Math.max(MARGIN, r.left), window.innerWidth - MARGIN - b.width);
  bubble.style.setProperty('top', `${Math.round(top)}px`); // CSSOM, which the Content-Security-Policy allows
  bubble.style.setProperty('left', `${Math.round(left)}px`);
}
