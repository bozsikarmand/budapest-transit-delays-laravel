/* Vilagos/sotet tema (APEX kfg-theme.js portja).
   A valasztas a localStorage 'kfg-theme' kulcsban el; betolteskor azonnal
   ervenyesul (nincs vilagos felvillanas). A terkep sotetben CSS-szurovel
   halvanyul (lasd kfg.css .leaflet-tile-pane). */
(function () {
  function apply(theme) {
    document.documentElement.setAttribute('data-theme', theme);
    var btn = document.getElementById('kfg-theme-toggle');
    if (btn) {
      btn.querySelector('.label').textContent = theme === 'dark' ? 'Világos téma' : 'Sötét téma';
    }
  }

  window.kfgToggleTheme = function () {
    var current = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
    var next = current === 'dark' ? 'light' : 'dark';
    localStorage.setItem('kfg-theme', next);
    apply(next);
  };

  var saved = localStorage.getItem('kfg-theme') ||
    (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');

  // a script a body vegen van, igy azonnal fut - nincs felvillanas
  document.documentElement.setAttribute('data-theme', saved);

  document.addEventListener('DOMContentLoaded', function () {
    apply(saved);
    var btn = document.getElementById('kfg-theme-toggle');
    if (btn) btn.addEventListener('click', window.kfgToggleTheme);
  });
})();
