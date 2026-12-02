// Runs synchronously in <head> so the page never flashes the wrong theme.
// Light is the default look; the toggle remembers a choice per browser.
(function () {
  var root = document.documentElement;
  var saved = null;
  try { saved = localStorage.getItem('cm-theme'); } catch (e) {}
  root.setAttribute('data-theme', saved === 'dark' ? 'dark' : 'light');
})();
