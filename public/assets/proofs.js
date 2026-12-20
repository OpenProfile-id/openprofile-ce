/* Scoped proof badges. Profile content and evidence have independent lifetimes. */
(() => {
  'use strict';
  const scopes = Object.freeze({
    github: 'Control of this GitHub account was confirmed through GitHub sign-in.',
    linkedin: 'Control of a LinkedIn account was confirmed through LinkedIn sign-in. A public LinkedIn URL and personal identity are outside this check.',
    orcid: 'This ORCID iD was authenticated through ORCID sign-in. This confirms access to the record, not its contents or a legal identity.',
    website: 'A link from this website back to this OpenProfile was confirmed.'
  });
  const node = (tag, className, text) => {
    const el = document.createElement(tag); if (className) el.className = className;
    if (text !== undefined) el.textContent = text; return el;
  };
  const layers = new WeakMap();
  let activeLayer = null, layerSequence = 0;
  function closeLayer(layer, restoreFocus = false) {
    if (!layer) return;
    clearTimeout(layer.leaveTimer);
    if (activeLayer === layer) activeLayer = null;
    if (restoreFocus && layer.content.contains(document.activeElement)) {
      layer.ignoreFocus = true;
      layer.label.focus({preventScroll: true});
      layer.ignoreFocus = false;
    }
    if (layer.topLayer && layer.content.matches(':popover-open')) layer.content.hidePopover();
    layer.detail.open = false;
    layer.label.setAttribute('aria-expanded', 'false');
  }
  function positionLayer(layer) {
    if (!layer.topLayer || activeLayer !== layer) return;
    if (!layer.detail.isConnected) { closeLayer(layer); return; }
    const viewport = window.visualViewport;
    const width = viewport?.width || document.documentElement.clientWidth;
    const height = viewport?.height || window.innerHeight;
    const x = viewport?.offsetLeft || 0, y = viewport?.offsetTop || 0;
    const edge = 12, gap = 8, anchor = layer.label.getBoundingClientRect();
    if (anchor.bottom < y || anchor.top > y + height || anchor.right < x || anchor.left > x + width) {
      closeLayer(layer); return;
    }
    const panelWidth = Math.max(0, Math.min(320, width - edge * 2));
    layer.content.style.width = panelWidth + 'px';
    layer.content.style.maxHeight = Math.max(0, height - edge * 2) + 'px';
    const panelHeight = layer.content.getBoundingClientRect().height;
    const below = y + height - edge - anchor.bottom - gap;
    const above = anchor.top - gap - y - edge;
    const placeAbove = panelHeight > below && above > below;
    layer.content.style.maxHeight = Math.max(0, placeAbove ? above : below) + 'px';
    const actualHeight = layer.content.getBoundingClientRect().height;
    const left = Math.max(x + edge, Math.min(anchor.right - panelWidth, x + width - edge - panelWidth));
    const top = placeAbove ? anchor.top - gap - actualHeight : anchor.bottom + gap;
    layer.content.style.left = left + 'px';
    layer.content.style.top = Math.max(y + edge, Math.min(top, y + height - edge - actualHeight)) + 'px';
  }
  function openLayer(layer) {
    if (!layer.detail.isConnected) return;
    const expires = Date.parse(layer.detail.dataset.proofExpires);
    if (!Number.isFinite(expires) || expires <= Date.now()) { pruneExpired(); return; }
    if (activeLayer && activeLayer !== layer) closeLayer(activeLayer);
    clearTimeout(layer.leaveTimer);
    activeLayer = layer;
    layer.detail.open = true;
    layer.label.setAttribute('aria-expanded', 'true');
    if (layer.topLayer && !layer.content.matches(':popover-open')) layer.content.showPopover();
    positionLayer(layer);
  }
  function scheduleClose(layer) {
    clearTimeout(layer.leaveTimer);
    layer.leaveTimer = setTimeout(() => {
      if (!layer.hovered && !layer.detail.contains(document.activeElement)) closeLayer(layer);
    }, 160);
  }
  function enhanceLayers(root) {
    for (const detail of root.querySelectorAll('.card-proof')) {
      if (layers.has(detail)) continue;
      const label = detail.querySelector('.card-proof-label'), content = detail.querySelector('.card-proof-content');
      if (!label || !content) continue;
      const layer = {detail, label, content, hovered: false, pointerFocus: false, ignoreFocus: false,
        topLayer: typeof content.showPopover === 'function' && typeof content.hidePopover === 'function'};
      layers.set(detail, layer);
      content.id = 'card-proof-layer-' + (++layerSequence);
      content.setAttribute('role', 'region');
      content.setAttribute('aria-label', label.textContent.replace('✓', '').trim() + ' verification details');
      label.setAttribute('aria-controls', content.id);
      label.setAttribute('aria-expanded', String(detail.open));
      if (layer.topLayer) content.setAttribute('popover', 'manual');
      const enter = event => {
        if (event.pointerType !== 'mouse') return;
        layer.hovered = true; openLayer(layer);
      };
      const leave = event => {
        if (event.pointerType !== 'mouse') return;
        if (detail.contains(event.relatedTarget)) {
          layer.hovered = true; clearTimeout(layer.leaveTimer); return;
        }
        layer.hovered = false; scheduleClose(layer);
      };
      detail.addEventListener('pointerenter', enter);
      detail.addEventListener('pointerleave', leave);
      content.addEventListener('pointerenter', enter);
      content.addEventListener('pointerleave', leave);
      label.addEventListener('pointerdown', () => { layer.pointerFocus = true; });
      label.addEventListener('pointercancel', () => { layer.pointerFocus = false; });
      label.addEventListener('click', event => {
        event.preventDefault();
        layer.pointerFocus = false;
        if (detail.open) closeLayer(layer); else openLayer(layer);
      });
      detail.addEventListener('focusin', () => {
        if (!layer.ignoreFocus && !layer.pointerFocus) openLayer(layer);
      });
      detail.addEventListener('focusout', event => {
        layer.pointerFocus = false;
        if (!detail.contains(event.relatedTarget) && !layer.hovered) closeLayer(layer);
      });
      detail.addEventListener('toggle', () => {
        if (detail.open) { if (activeLayer !== layer) openLayer(layer); }
        else if (activeLayer === layer) closeLayer(layer);
      });
      content.addEventListener('toggle', () => {
        if (layer.topLayer && activeLayer === layer && !content.matches(':popover-open')) closeLayer(layer);
      });
      if (detail.open) openLayer(layer);
    }
  }
  document.addEventListener('pointerdown', event => {
    if (activeLayer && !activeLayer.detail.contains(event.target)) closeLayer(activeLayer);
  });
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && activeLayer) {
      event.preventDefault(); closeLayer(activeLayer, true);
    }
  });
  const reposition = event => {
    if (activeLayer && event?.target !== activeLayer.content) positionLayer(activeLayer);
  };
  window.addEventListener('resize', reposition);
  document.addEventListener('scroll', reposition, true);
  window.visualViewport?.addEventListener('resize', reposition);
  window.visualViewport?.addEventListener('scroll', reposition);
  function mount(article, payload) {
    if (!article) return;
    if (activeLayer && article.contains(activeLayer.detail)) closeLayer(activeLayer);
    const proofs = (window.OpenProfileModel?.publicProofs(payload) || []).filter(proof => ['github', 'linkedin', 'orcid'].includes(proof.kind));
    for (const marker of article.querySelectorAll('[data-website-proof]')) marker.remove();
    for (const link of article.querySelectorAll('[data-card-website-link]')) {
      const proof = window.OpenProfileModel?.websiteLinkProof(payload, link.getAttribute('href'));
      if (!proof) continue;
      const marker = node('span', 'card-link-verified', '✓');
      marker.setAttribute('data-website-proof', '');
      marker.dataset.proofExpires = proof.expiresAt;
      marker.setAttribute('role', 'img');
      marker.setAttribute('aria-label', 'Verified website link');
      marker.setAttribute('title', 'A link from this page back to this OpenProfile was confirmed.');
      (link.querySelector('[data-card-link-label]') || link).append(marker);
    }
    let container = article.querySelector('[data-card-proofs]');
    if (!container && proofs.length) {
      container = node('div', 'card-proofs');
      container.setAttribute('data-card-proofs', '');
      container.setAttribute('aria-label', 'Confirmed connections');
      const header = article.querySelector('.card-header');
      const tabs = article.querySelector('.profile-extension-tabs');
      const heading = article.querySelector('.card-name');
      if (header) header.append(container); else if (tabs) tabs.before(container); else if (heading) heading.after(container); else return;
    }
    if (!container) { pruneExpired(); return; }
    container.replaceChildren(); container.hidden = proofs.length === 0;
    for (const proof of proofs) {
      const detail = node('details', 'card-proof');
      detail.dataset.proofKind = proof.kind; detail.dataset.proofExpires = proof.expiresAt;
      const summary = node('summary', 'card-proof-label');
      const tick = node('span', 'card-proof-check', '✓'); tick.setAttribute('aria-hidden', 'true');
      summary.append(tick, node('span', '', proof.label));
      const content = node('div', 'card-proof-content');
      const url = proof.kind === 'linkedin' ? proof.profileLink : proof.url;
      const subject = proof.kind === 'linkedin' && url ? url.split('/')[4] : proof.subject;
      if (url) {
        const link = node('a', 'card-proof-subject', subject);
        link.href = url; link.target = '_blank';
        link.rel = ['github','orcid'].includes(proof.kind) ? 'me ugc nofollow noopener noreferrer' : 'ugc nofollow noopener noreferrer';
        if (proof.kind === 'orcid') link.setAttribute('aria-label', 'View ORCID record — '+proof.subject);
        content.append(link);
      } else content.append(node('strong', 'card-proof-subject', subject));
      content.append(node('p', 'card-proof-scope', proof.kind === 'linkedin' && proof.profileLink ? 'Control of a LinkedIn account was confirmed through sign-in. This profile link is supplied by the owner and is outside that check.' : scopes[proof.kind]));
      const dates = node('p', 'card-proof-dates');
      dates.append(node('span', '', 'Checked '));
      const checked = node('time', '', proof.verifiedAt.slice(0, 10)); checked.dateTime = proof.verifiedAt;
      const expires = node('time', '', proof.expiresAt.slice(0, 10)); expires.dateTime = proof.expiresAt;
      dates.append(checked, node('span', '', ' · Expires '), expires);
      content.append(dates); detail.append(summary, content); container.append(detail);
    }
    pruneExpired();
    enhanceLayers(article);
  }
  let timer;
  function pruneExpired() {
    clearTimeout(timer);
    let next = Infinity;
    for (const el of document.querySelectorAll('[data-proof-expires]')) {
      const delay = Date.parse(el.dataset.proofExpires) - Date.now();
      if (!Number.isFinite(delay) || delay <= 0) {
        if (activeLayer?.detail === el) closeLayer(activeLayer);
        el.remove();
      } else next = Math.min(next, delay);
    }
    for (const el of document.querySelectorAll('[data-card-proofs]')) el.hidden = !el.querySelector('[data-proof-expires]');
    if (Number.isFinite(next)) timer = setTimeout(pruneExpired, Math.min(next + 50, 2147483647));
  }
  window.OpenProfileProofs = Object.freeze({mount, scopes});
  window.addEventListener('focus', pruneExpired);
  window.addEventListener('blur', () => closeLayer(activeLayer));
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) closeLayer(activeLayer); else pruneExpired();
  });
  pruneExpired();
  enhanceLayers(document);
})();
