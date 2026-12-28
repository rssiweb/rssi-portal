<?php
// Light / Dark / System theme (header button). Runs before the page draws so there is no white flash.
// Choice is kept in this browser (localStorage "rssi-theme"); styles: assets_new/css/theme-dark.css
if (!defined('RSSI_THEME_HEAD')):
    define('RSSI_THEME_HEAD', 1); ?>
<script>
  (function() {
    try {
      var c = localStorage.getItem('rssi-theme') || 'system';
      var dark = c === 'dark' || (c === 'system' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
      var e = document.documentElement;
      e.setAttribute('data-theme', dark ? 'dark' : 'light');
      e.setAttribute('data-bs-theme', dark ? 'dark' : 'light');
      e.setAttribute('data-theme-choice', c);
    } catch (x) {}
  })();
</script>
<link href="../assets_new/css/theme-dark.css?v=1.0.0" rel="stylesheet">
<script src="../assets_new/js/theme-dark.js?v=1.0.0" defer></script>
<?php endif; ?>
