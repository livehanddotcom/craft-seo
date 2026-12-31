/**
 * The SEO field and the plugin's two boxes in the entry editor.
 *
 * Craft saves a draft shortly after each edit and then replaces our HTML with
 * the draft's. That's how the issues, the defaults and every "Why this value?"
 * follow an edit, also one in another field (e.g. the entry title). In between,
 * this script keeps the previews and length meters in step with the typing.
 *
 * Text is written with textContent. No HTML is inserted.
 */
(() => {
  if (customElements.get('livehand-seo-field')) {
    return;
  }

  // Approximate widths at which Google truncates on desktop. Google changes
  // these without notice, so the meters say "about".
  const LIMITS = {
    title: { font: '20px Arial, sans-serif', px: 580 },
    description: { font: '14px Arial, sans-serif', px: 920 },
  };

  let canvas;
  const measure = (text, font) => {
    canvas ??= document.createElement('canvas');
    const ctx = canvas.getContext('2d');
    ctx.font = font;
    return Math.round(ctx.measureText(text).width);
  };

  // Cuts text to fit `px` at `font`, ending in "…". Like Google, it cuts
  // after the last whole word that fits, so a few pixels over the limit
  // drops the last word rather than splitting it. A single word too long
  // to fit is cut mid-word.
  const fit = (text, { font, px }) => {
    if (measure(text, font) <= px) {
      return text;
    }
    const chars = [...text];
    let low = 0;
    let high = chars.length;
    while (low < high) {
      const mid = Math.ceil((low + high) / 2);
      if (measure(`${chars.slice(0, mid).join('').trimEnd()}…`, font) <= px) {
        low = mid;
      } else {
        high = mid - 1;
      }
    }
    let end = low;
    if (end < chars.length && !/\s/.test(chars[end])) {
      const lastSpace = chars.slice(0, end).findLastIndex((c) => /\s/.test(c));
      if (lastSpace > 0) {
        end = lastSpace;
      }
    }
    return `${chars.slice(0, end).join('').trimEnd()}…`;
  };

  const displayUrl = (url) => {
    try {
      const u = new URL(url);
      const path = u.pathname.split('/').filter(Boolean);
      return [u.host, ...path].join(' › ');
    } catch {
      return url || '';
    }
  };

  // What somebody opened in our HTML, by the part of the page around it, which Craft leaves in place.
  const kept = new WeakMap();
  const FOLDED = ['livehand-seo-field', 'livehand-seo-checks', '[data-why]'].map((ours) => `${ours} details`).join();
  const nameOf = (details) => details.closest('[data-finding]')?.dataset.finding
    ?? details.closest('[data-why]')?.dataset.why
    ?? details.className;

  // After Craft replaced our HTML: what was open is open again, and the
  // keyboard focus is back on the same link or button if it was lost.
  const keep = (around) => {
    let state = kept.get(around);
    if (!state) {
      state = { open: new Map(), focused: null };
      kept.set(around, state);
      around.addEventListener('toggle', ({ target }) => {
        if (target.matches(FOLDED)) state.open.set(nameOf(target), target.open);
      }, true);
      around.addEventListener('focusin', ({ target }) => {
        state.focused = target;
      });
      around.addEventListener('focusout', ({ target }) => setTimeout(() => {
        // Gone with the old HTML: that's the one to find again.
        if (target.isConnected && state.focused === target) state.focused = null;
      }));
      return;
    }
    around.querySelectorAll(FOLDED).forEach((details) => {
      details.open = state.open.get(nameOf(details)) ?? details.open;
    });
    const { focused } = state;
    if (focused && !focused.isConnected && (document.activeElement ?? document.body) === document.body) {
      [...around.querySelectorAll(focused.localName)].find((el) => el.isEqualNode(focused))?.focus({ preventScroll: true });
    }
  };

  /** <livehand-seo-field>: the previews. The meters and explanations are outside it, each below its own input. */
  class LiveHandSeoField extends HTMLElement {
    connectedCallback() {
      try {
        this.data = JSON.parse(this.dataset.preview || '{}');
      } catch {
        this.data = {};
      }
      this.defaults = this.data.defaults || {};
      this.inputs = {};
      // Only this field: a nested entry on the same screen can have one too.
      this.block = this.closest('craft-content-block-input') || this.closest('form') || document.body;
      this.onEdit = () => {
        this.bindInputs();
        this.update();
      };
      this.block.addEventListener('input', this.onEdit);
      this.block.addEventListener('change', this.onEdit);
      this.text('url', displayUrl(this.data.url));
      this.text('site', this.data.siteName || '');
      // Craft puts the other parts of the field in place next, and only then draws the page.
      requestAnimationFrame(() => {
        if (this.isConnected) {
          keep(this.block);
          this.onEdit();
        }
      });
    }

    disconnectedCallback() {
      this.block.removeEventListener('input', this.onEdit);
      this.block.removeEventListener('change', this.onEdit);
    }

    bindInputs() {
      this.inputs = {};
      const prefix = '[' + this.dataset.handle + '][';
      const scan = root => {
        for (const el of root.querySelectorAll('*')) {
          if (el.shadowRoot) scan(el.shadowRoot);
          if (el.name?.includes?.(prefix) && el.matches('input,textarea,select')) {
            const key = el.name.split(prefix).pop().split(']')[0];
            this.inputs[key] = el;
          }
        }
      };
      scan(this.block);
      this.block.querySelectorAll('[data-meter]').forEach((meter) => this.describe(this.inputs[meter.dataset.meter], meter));
    }

    // Screen readers read the meter with the input's instructions.
    describe(input, meter) {
      if (!input) return;
      meter.id = `${input.id}-meter`;
      const ids = (input.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
      if (!ids.includes(meter.id)) {
        input.setAttribute('aria-describedby', [...ids, meter.id].join(' '));
      }
    }

    placeholder(key, value) {
      if (this.inputs[key]) {
        this.inputs[key].placeholder = value || '';
      }
    }

    value(key) {
      const el = this.inputs[key];
      return el ? el.value.trim() : '';
    }

    text(name, value) {
      this.querySelectorAll(`[data-preview="${name}"]`).forEach((el) => {
        el.textContent = value;
      });
    }

    flag(key) {
      const selected = this.value(key);
      if (selected === '1') return true;
      if (selected === '0') return false;
      return Boolean(this.defaults[key]);
    }

    update() {
      const d = this.defaults;
      const title = this.value('title') || d.title || '';
      const description = this.value('description') || d.description || '';
      // A title or description typed on this page also becomes the social
      // one when that's blank (it beats the defaults), as on the site.
      const ogTitleDefault = this.value('title') || d.ogTitle || title;
      const ogDescriptionDefault = this.value('description') || d.ogDescription || description;
      const ogTitle = this.value('ogTitle') || ogTitleDefault;
      const ogDescription = this.value('ogDescription') || ogDescriptionDefault;
      // In an entry, Craft has done these two. The form of a page without one leaves them to us.
      this.placeholder('title', d.title);
      this.placeholder('description', d.description);
      this.placeholder('ogTitle', ogTitleDefault);
      this.placeholder('ogDescription', ogDescriptionDefault);

      this.text('title', fit(title, LIMITS.title));
      this.text('description', fit(description, LIMITS.description));
      this.text('og-title', ogTitle);
      this.text('og-description', ogDescription);

      const hidden = this.flag('noindex');
      this.querySelectorAll('[data-preview="noindex"]').forEach((el) => {
        el.hidden = !hidden;
      });

      this.meter('title', title, this.value('title') === '');
      this.meter('description', description, this.value('description') === '');
    }

    meter(key, text, usingDefault) {
      const el = this.block.querySelector(`[data-meter="${key}"]`);
      if (!el) {
        return;
      }
      const limit = LIMITS[key];
      const width = measure(text, limit.font);
      const chars = [...text].length;
      const t = (message, params = {}) => (window.Craft?.t
        ? Craft.t('livehand-seo', message, params)
        : message.replace(/\{(\w+)\}/g, (match, name) => (name in params ? String(params[name]) : match)));

      let message;
      let state;
      if (text === '') {
        message = key === 'description'
          ? t('No description: search engines will pick text from the page.')
          : t('No title.');
        state = 'warning';
      } else if (width > limit.px) {
        message = t('Too long: Google will likely cut off the end');
        state = 'warning';
      } else {
        message = t('Should fit in Google’s results');
        state = 'ok';
      }

      el.dataset.state = state;
      // The pixel estimate behind it, for anyone who wants it.
      el.title = text === '' ? '' : t('About {width} of {limit} px wide', { width, limit: limit.px });
      let bar = el.querySelector('.lh-seo-meter__bar');
      let label = el.querySelector('.lh-seo-meter__text');
      if (!bar) {
        el.textContent = '';
        bar = document.createElement('span');
        bar.className = 'lh-seo-meter__bar';
        bar.setAttribute('aria-hidden', 'true');
        bar.appendChild(document.createElement('span'));
        label = document.createElement('span');
        label.className = 'lh-seo-meter__text';
        el.append(bar, label);
      }
      bar.firstChild.style.width = `${Math.min(100, Math.round((width / limit.px) * 100))}%`;
      const parts = [message];
      if (text !== '') {
        parts.push(t('{count} characters', { count: chars }));
      }
      if (usingDefault && text !== '') {
        parts.push(t('default'));
      }
      label.textContent = parts.join(' · ');
    }
  }

  // The last number of issues in each sidebar.
  const counts = new WeakMap();

  /** <livehand-seo-checks>: "SEO issues" in the sidebar. "Show details" opens the field's tab and goes to its list. */
  class LiveHandSeoChecks extends HTMLElement {
    connectedCallback() {
      const sidebar = this.parentElement;
      keep(sidebar);
      this.onclick = (event) => {
        if (event.target.closest('[data-show-in-field]')) {
          this.showInField();
        }
      };
      const count = this.querySelector('[data-lh-seo-checks-count]');
      const before = counts.get(sidebar);
      counts.set(sidebar, count?.dataset.lhSeoChecksCount);
      if (count && before !== undefined && before !== count.dataset.lhSeoChecksCount) {
        // Read out the new number, not the whole box. Screen readers only notice a change in an element they know already.
        setTimeout(() => {
          this.querySelector('[data-lh-seo-checks-status]').textContent = (count.dataset.lhSeoChecksMessage || count.textContent).trim();
        }, 500);
      }
    }

    async showInField() {
      const field = [...document.querySelectorAll('livehand-seo-field')].find((el) => el.dataset.element === this.dataset.element);
      const list = field?.block.querySelector('.lh-seo-issues');
      if (!list) {
        return;
      }
      const pane = field.closest('[role="tabpanel"]');
      const tab = pane?.id && document.querySelector(`[role="tab"][aria-controls="${CSS.escape(pane.id)}"]`);
      if (tab && tab.getAttribute('aria-selected') !== 'true') {
        tab.click();
        // Craft shows the tab a moment later. Nothing in it can be focused before.
        for (let i = 0; i < 20 && !list.offsetParent; i++) {
          await new Promise(requestAnimationFrame);
        }
      }
      // The first finding opened, so its why and fix show without another click.
      // Not a length issue: the meter under its input already says it.
      const first = list.querySelector('.lh-seo-issues__item:not(.lh-seo-issues__item--meter) details');
      if (first) {
        first.open = true;
      }
      list.setAttribute('tabindex', '-1');
      list.scrollIntoView({ behavior: 'smooth', block: 'start' });
      list.focus({ preventScroll: true });
    }
  }

  customElements.define('livehand-seo-field', LiveHandSeoField);
  customElements.define('livehand-seo-checks', LiveHandSeoChecks);
})();
