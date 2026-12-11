/* Timetrack day chart: when the bi module is enabled the server emits `.bi-chart-wrap` markup
 * and this file hands it to the BI chart engine. Without bi the server renders plain SVG and this does nothing. */
(function () {
  'use strict';

  function run() {
    if (typeof window.biRenderCharts !== 'function') {
      return;
    }
    var root = document.querySelector('.tt-chart[data-tt-engine="bi"]');
    if (root) {
      window.biRenderCharts(root);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', run);
  } else {
    run();
  }
})();
