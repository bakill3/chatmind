// Runs synchronously in <head> so the page never flashes the wrong theme.
(function () {
  var root = document.documentElement;
  if (root.hasAttribute('data-theme-locked')) return;
  var saved = null;
  try { saved = localStorage.getItem('cm-theme'); } catch (e) {}
  var dark = saved ? saved === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
  root.setAttribute('data-theme', dark ? 'dark' : 'light');
})();
