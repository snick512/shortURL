(() => {
  'use strict';

  const form = document.getElementById('install-form');
  const theme = form.elements.default_theme;
  theme.addEventListener('change', () => {
    document.documentElement.dataset.theme = theme.value;
  });

  // This is an ordinary server-rendered form. JavaScript only previews the
  // theme and gives feedback while the browser submits the installation.
  form.addEventListener('submit', () => {
    try { localStorage.setItem('shorturl-theme', theme.value); } catch { /* Optional preference. */ }
    const button = document.getElementById('install-submit');
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    button.textContent = 'Setting up shortURL…';
  });
})();
