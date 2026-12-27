/** A switch that shows or hides the part of the form that depends on it. */
document.addEventListener('change', (event) => {
  const toggle = event.target.closest('[data-lh-toggle]');
  if (toggle) document.getElementById(toggle.dataset.lhToggle)?.classList.toggle('hidden', !toggle.checked);
});
