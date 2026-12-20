(function () {
  'use strict';

  // Keep the plain links usable if this enhancement is unavailable.
  if (typeof window.matchMedia !== 'function') return;
  const mobile = window.matchMedia('(max-width: 740px)');

  document.querySelectorAll('[data-card-actions]').forEach(nav => {
    const toggle = nav.querySelector('[data-card-formats-toggle]');
    const panel = nav.querySelector('[data-card-formats-panel]');
    const save = nav.querySelector('.card-save');
    if (!toggle || !panel || !save || !panel.id || toggle.getAttribute('aria-controls') !== panel.id
      || nav.classList.contains('card-formats--enhanced')) return;

    let expanded = false;

    function close(restoreFocus = false) {
      if (!mobile.matches || !expanded) return;
      const focusedLink = panel.contains(document.activeElement);
      expanded = false;
      panel.hidden = true;
      toggle.setAttribute('aria-expanded', 'false');
      if (restoreFocus || focusedLink) toggle.focus();
    }

    function updateViewport() {
      const focusInPanel = panel.contains(document.activeElement);
      const focusOnToggle = toggle.contains(document.activeElement);
      expanded = false;
      toggle.hidden = !mobile.matches;
      panel.hidden = mobile.matches;
      toggle.setAttribute('aria-expanded', 'false');
      if (mobile.matches && focusInPanel) toggle.focus();
      else if (!mobile.matches && focusOnToggle) save.focus();
    }

    toggle.addEventListener('click', () => {
      if (!mobile.matches) return;
      if (expanded) {
        close();
        return;
      }
      expanded = true;
      panel.hidden = false;
      toggle.setAttribute('aria-expanded', 'true');
    });

    panel.addEventListener('click', event => {
      const link = event.target.closest('a');
      // Do not cancel the original click: the normal link/download owns it.
      if (link && panel.contains(link)) close();
    });

    document.addEventListener('click', event => {
      if (!toggle.contains(event.target) && !panel.contains(event.target)) close();
    });

    document.addEventListener('keydown', event => {
      if (event.key !== 'Escape' || !mobile.matches || !expanded) return;
      event.preventDefault();
      close(true);
    });

    if (typeof mobile.addEventListener === 'function') mobile.addEventListener('change', updateViewport);
    else if (typeof mobile.addListener === 'function') mobile.addListener(updateViewport);
    updateViewport();
    nav.classList.add('card-formats--enhanced');
  });
})();
