import('./manual-reader.mjs?v=20261129-reviewed-text1').catch(() => {
  const reader = document.querySelector('[data-manual-reader]');
  const status = reader?.querySelector('[data-status]');
  if (!status) return;
  status.textContent = reader.hasAttribute('data-view-manual-id')
    ? 'This browser could not load the book reader. Reload this page to try again.'
    : 'This browser could not load the book reader. Use Download PDF to continue.';
});
