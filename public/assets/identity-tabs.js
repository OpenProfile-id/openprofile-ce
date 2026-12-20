/* Profile management tabs. The existing editor bridge owns all draft writes. */
(() => {
  'use strict';
  if (document.body.dataset.page !== 'profile-id') return;
  const tabs = [...document.querySelectorAll('[data-identity-tab]')];
  const $ = id => document.getElementById(id);
  if (!tabs.length) return;
  function activate(section, {focus = false, updateUrl = true} = {}) {
    if (window.OpenProfileDemo?.getState().deleted || $('profile-deleted-state')) return;
    if (!tabs.some(tab => tab.dataset.identityTab === section)) section = 'address';
    for (const tab of tabs) {
      const active = tab.dataset.identityTab === section;
      tab.setAttribute('aria-selected', String(active));
      tab.tabIndex = active ? 0 : -1;
      $(tab.getAttribute('aria-controls')).hidden = !active;
      if (active && focus) tab.focus();
    }
    $('savebar').hidden = !['address', 'appearance'].includes(section);
    if (updateUrl) {
      const url = new URL(location.href);
      if (section === 'address') url.searchParams.delete('section');
      else url.searchParams.set('section', section);
      history.replaceState(history.state, '', url.href);
      document.dispatchEvent(new CustomEvent('openprofile:identity-tab-change', {detail:{section}}));
    }
  }
  tabs.forEach((tab, index) => {
    tab.addEventListener('click', () => activate(tab.dataset.identityTab));
    tab.addEventListener('keydown', event => {
      if (event.altKey || event.ctrlKey || event.metaKey) return;
      let next;
      if (event.key === 'ArrowRight') next = (index + 1) % tabs.length;
      else if (event.key === 'ArrowLeft') next = (index + tabs.length - 1) % tabs.length;
      else if (event.key === 'Home') next = 0;
      else if (event.key === 'End') next = tabs.length - 1;
      else return;
      event.preventDefault(); activate(tabs[next].dataset.identityTab, {focus:true});
    });
  });
  document.addEventListener('openprofile:identity-section', event => activate(event.detail.section));
  activate(tabs.find(tab => tab.getAttribute('aria-selected') === 'true')?.dataset.identityTab, {updateUrl:false});
})();
