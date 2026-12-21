/* OpenProfile public card. No dependencies, cookies or tracking in the data request. */
(() => {
  'use strict';
  // Derive the instance from the actual script URL, never from the host page.
  const script = document.currentScript;
  if (!script?.src || !window.customElements || !HTMLElement.prototype.attachShadow) return;
  if (customElements.get('openprofile-card')) return;
  const base = new URL('../', script.src);
  const version = new URL(script.src).searchParams.get('v') || '';
  const stylesheet = new URL('assets/sharing-widget.css', base);
  if (/^(?:[a-f0-9]{16}|[0-9]+\.[0-9]+\.[0-9]+)$/.test(version)) stylesheet.searchParams.set('v', version);
  if (!['https:', 'http:'].includes(base.protocol) || base.username || base.password) return;
  const endpoint = (id, suffix) => new URL(`id/${encodeURIComponent(id)}/embed${suffix}`, base).href;
  const idPattern = /^(?:per|org)_[a-z0-9_]{1,36}$/;
  const handlePattern = /^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/;
  const plain = (value, max = 240) => typeof value === 'string' ? value.slice(0, max) : '';
  const element = (tag, cls, value) => {
    const node = document.createElement(tag);
    if (cls) node.className = cls;
    if (typeof value === 'string') node.textContent = value;
    return node;
  };
  function link(url, label, classes = '') {
    const node = element('a', classes, label);
    node.href = url;
    node.target = '_blank';
    node.rel = 'noopener noreferrer';
    return node;
  }
  function brand(handle) {
    const header = element('header', 'embed-brand');
    const logo = element('img', 'embed-logo');
    logo.alt = '';
    logo.width = 20;
    logo.height = 20;
    logo.referrerPolicy = 'no-referrer';
    logo.src = new URL('assets/favicon.svg', base).href;
    header.append(logo, element('span', '', 'OpenProfile'));
    if (handle) header.append(element('span', 'embed-handle', '/' + handle));
    return header;
  }
  class OpenProfileCard extends HTMLElement {
    static observedAttributes = ['profile-id'];
    constructor() {
      super();
      this.attachShadow({mode: 'open'});
      this._generation = 0;
      this._styles = element('link');
      this._styles.rel = 'stylesheet';
      this._styles.referrerPolicy = 'no-referrer';
      this._styles.href = stylesheet.href;
      this._content = element('div', 'embed-content');
      this._content.append(element('slot'));
      this.shadowRoot.append(this._styles, this._content);
    }
    connectedCallback() { this._load(); }
    disconnectedCallback() { this._cancel(); }
    attributeChangedCallback(name, oldValue, newValue) {
      if (oldValue !== newValue && this.isConnected) this._load();
    }
    _cancel() {
      ++this._generation;
      this._request?.abort();
      this._request = null;
    }
    _unavailable(message) {
      const card = element('article', 'embed-card embed-unavailable');
      card.append(brand(''), element('p', 'embed-bio', message), link(base.href, 'OpenProfile ↗'));
      this._content.replaceChildren(card);
    }
    async _load() {
      this._cancel();
      const generation = this._generation;
      // Do not retain the old identity while fetching another profile.
      this._content.replaceChildren(element('p', 'embed-loading', 'Loading profile…'));
      this.removeAttribute('aria-busy');
      const id = this.getAttribute('profile-id') || '';
      if (!idPattern.test(id)) { this._unavailable('Profile unavailable.'); return; }
      const request = new AbortController();
      this._request = request;
      this.setAttribute('aria-busy', 'true');
      const timeout = setTimeout(() => request.abort(), 10000);
      try {
        const response = await fetch(endpoint(id, '.json'), {
          mode: 'cors', credentials: 'omit', cache: 'no-cache',
          referrerPolicy: 'no-referrer', redirect: 'error', signal: request.signal,
        });
        if (generation !== this._generation) return;
        if (response.status === 404) { this._unavailable('This OpenProfile is not currently published.'); return; }
        if (!response.ok) throw new Error('Card unavailable');
        const data = await response.json();
        if (generation !== this._generation) return;
        // Treat profile data as text. Never insert arbitrary HTML, CSS or URLs.
        if (!data || !handlePattern.test(plain(data.handle, 31)) || !plain(data.name, 100)) throw new Error('Invalid card data');
        this._render(data, id);
      } catch (_) {
        if (generation === this._generation) this._unavailable('The profile could not be loaded.');
      } finally {
        clearTimeout(timeout);
        if (generation === this._generation) { this.removeAttribute('aria-busy'); this._request = null; }
      }
    }
    _render(data, id) {
      const card = element('article', 'embed-card h-card');
      card.setAttribute('aria-label', 'Public OpenProfile card');
      card.append(brand(data.handle));
      const person = element('div', 'embed-person');
      const initials = element('span', 'embed-avatar embed-initials', plain(data.initials, 8) || 'OP');
      initials.setAttribute('aria-hidden', 'true');
      person.append(initials);
      if (data.photo === true) {
        const photo = element('img', 'embed-avatar u-photo' + (data.organization === true ? ' organization u-logo' : ''));
        photo.alt = '';
        photo.width = 64;
        photo.height = 64;
        // The dedicated public photo endpoint is anonymous and CORS-enabled.
        // A missing/revoked/invalid image gracefully falls back to initials.
        photo.crossOrigin = 'anonymous';
        photo.referrerPolicy = 'no-referrer';
        photo.addEventListener('load', () => { if (initials.parentNode) initials.replaceWith(photo); }, {once: true});
        photo.src = endpoint(id, '/photo');
      }
      const details = element('div', 'embed-person-details');
      details.append(element('h2', data.organization === true ? 'p-name p-org' : 'p-name', plain(data.name, 100)));
      if (plain(data.descriptor)) details.append(element('p', 'embed-descriptor', plain(data.descriptor)));
      if (plain(data.location)) details.append(element('p', 'embed-location p-adr', plain(data.location)));
      person.append(details);
      card.append(person);
      if (plain(data.bio, 220)) card.append(element('p', 'embed-bio p-note', plain(data.bio, 220)));
      const footer = element('footer');
      // The server provides the current handle after a rename. Construct the
      // link on the trusted instance instead of trusting an arbitrary URL.
      footer.append(link(new URL(encodeURIComponent(data.handle), base).href, 'View profile ↗', 'u-url u-uid'));
      card.append(footer);
      this._content.replaceChildren(card);
    }
  }
  customElements.define('openprofile-card', OpenProfileCard);
})();
