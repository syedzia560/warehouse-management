document.querySelector('[data-print]')?.addEventListener('click', () => window.print());
document.querySelector('[data-label-size]')?.addEventListener('change', (event) => {
  document.documentElement.dataset.labelSize = event.target.value;
});
