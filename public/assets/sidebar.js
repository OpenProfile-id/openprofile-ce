/* OpenProfile workspace sidebar collapse. */
(() => {
  'use strict';
  const sidebar = document.getElementById('sidebar');
  if (!sidebar) return;
  const KEY = 'openprofile.sidebar.collapsed';
  const desktop = window.matchMedia('(min-width: 901px)');
  let collapsed = false;
  try { collapsed = localStorage.getItem(KEY) === 'true'; } catch (_) {}

  const button = document.createElement('button');
  button.type = 'button';
  button.className = 'sidebar-collapse-toggle icon-button';
  button.setAttribute('aria-label', 'Collapse navigation');
  button.setAttribute('aria-pressed', 'false');
  button.title = 'Collapse navigation';
  const geometry = window.OpenProfileIcons?.['chevrons-left'] || '<path d="m11 6-6 6 6 6m7-12-6 6 6 6"/>';
  button.innerHTML = '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true">' + geometry + '</svg>';
  sidebar.appendChild(button);

  const apply = () => {
    const active = desktop.matches && collapsed;
    document.body.classList.toggle('sidebar-collapsed', active);
    button.setAttribute('aria-pressed', String(active));
    button.setAttribute('aria-label', active ? 'Expand navigation' : 'Collapse navigation');
    button.title = active ? 'Expand navigation' : 'Collapse navigation';
  };
  button.addEventListener('click', () => {
    collapsed = !collapsed;
    try { localStorage.setItem(KEY, String(collapsed)); } catch (_) {}
    apply();
  });
  desktop.addEventListener?.('change', apply);
  apply();

  // Account settings is not a profile editor and does not load app.js.
  if (document.body.dataset.page === 'account') {
    const opener = document.querySelector('[data-action="open-nav"]');
    const closer = sidebar.querySelector('[data-action="close-nav"]');
    const scrim = document.getElementById('nav-scrim');
    if (opener && closer && scrim) {
      document.body.classList.add('js-enabled');
      const setOpen = (open, restoreFocus = true) => {
        const wasOpen = sidebar.classList.contains('nav-open');
        sidebar.classList.toggle('nav-open', open);
        scrim.hidden = !open;
        opener.setAttribute('aria-expanded', String(open));
        if (open) closer.focus();
        else if (wasOpen && restoreFocus) opener.focus();
      };
      opener.addEventListener('click', () => setOpen(true));
      closer.addEventListener('click', () => setOpen(false));
      scrim.addEventListener('click', () => setOpen(false));
      document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !event.defaultPrevented && sidebar.classList.contains('nav-open')) setOpen(false);
      });
      desktop.addEventListener?.('change', () => { if (desktop.matches) setOpen(false, false); });
    }
  }
})();
