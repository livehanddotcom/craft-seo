/**
 * <livehand-seo-field>: live search and social previews for the SEO field.
 *
 * Reads the server-computed defaults from data-preview, listens to the
 * field's inputs and updates the previews and length meters as the editor
 * types. Blank inputs show the value the defaults would produce.
 *
 * After each Craft autosave it fetches fresh defaults for the draft, so
 * defaults built from other fields (e.g. the entry title) follow edits.
 *
 * Text is written with textContent. The only HTML inserted is the
 * server-rendered (escaped) "Why this value?" fragment.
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

  class LiveHandSeoField extends HTMLElement {
    connectedCallback() {
      if (this.ready) {
        return;
      }
      this.ready = true;

      try {
        this.data = JSON.parse(this.dataset.preview || '{}');
      } catch {
        this.data = {};
      }
      this.defaults = this.data.defaults || {};

      this.inputs = {};
      this.querySelectorAll('[data-seo-input]').forEach((el) => {
        this.inputs[el.dataset.seoInput] = el;
      });

      const update = () => this.update();
      this.addEventListener('input', update);
      this.addEventListener('change', update);

      this.text('url', displayUrl(this.data.url));
      this.text('site', this.data.siteName || '');
      this.update();
      this.connectEditor();
    }

    /**
     * Craft creates the element editor after the field renders, so look for
     * it briefly (as Craft's own fields do), then refresh after autosaves.
     */
    connectEditor(attempt = 0) {
      const editor = window.jQuery ? window.jQuery(this).closest('form').data('elementEditor') : null;
      if (!editor) {
        if (attempt < 20) {
          setTimeout(() => this.connectEditor(attempt + 1), 150);
        }
        return;
      }
      this.editor = editor;
      editor.on('afterSaveDraft', () => this.refresh());
    }

    async refresh() {
      const settings = this.editor?.settings;
      if (!settings || !window.Craft?.sendActionRequest) {
        return;
      }

      const request = (this.requestId = (this.requestId || 0) + 1);
      try {
        const { data } = await Craft.sendActionRequest('GET', 'livehand-seo/preview/data', {
          params: {
            elementType: settings.elementType,
            elementId: settings.elementId,
            draftId: settings.draftId || '',
            siteId: settings.siteId,
          },
        });
        if (request === this.requestId && data?.preview) {
          this.applyPreview(data.preview, data.why || {});
          // The sidebar's SEO checks box follows the same refresh.
          document.dispatchEvent(new CustomEvent('livehand-seo:preview', {
            detail: { elementId: settings.elementId, siteId: settings.siteId, why: data.why || {} },
          }));
        }
      } catch {
        // Keep the current preview; the next autosave tries again.
      }
    }

    applyPreview(preview, why) {
      this.data = preview;
      this.defaults = preview.defaults || {};
      const d = this.defaults;

      // Social placeholders are set by update().
      this.placeholder('title', d.title);
      this.placeholder('description', d.description);
      this.placeholder('canonical', preview.url);

      Object.entries(why).forEach(([key, html]) => {
        const holder = this.querySelector(`[data-why="${key}"]`);
        if (holder) {
          const wasOpen = holder.querySelector('details')?.open;
          holder.innerHTML = html; // server-rendered, escaped
          const details = holder.querySelector('details');
          if (details && wasOpen) {
            details.open = true;
          }
        }
      });

      this.setImage(preview.image);
      this.text('url', displayUrl(preview.url));
      this.update();
    }

    setImage(url) {
      const holder = this.querySelector('[data-preview-image]');
      if (!holder) {
        return;
      }
      const img = holder.querySelector('img');
      if (url) {
        if (img) {
          img.src = url;
        } else {
          const el = document.createElement('img');
          Object.assign(el, { src: url, alt: '', width: 1200, height: 630, loading: 'lazy' });
          holder.replaceChildren(el);
        }
      } else if (img) {
        const span = document.createElement('span');
        span.textContent = window.Craft ? Craft.t('livehand-seo', 'No social image') : 'No social image';
        holder.replaceChildren(span);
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
      const el = this.querySelector(`[data-meter="${key}"]`);
      if (!el) {
        return;
      }
      const limit = LIMITS[key];
      const width = measure(text, limit.font);
      const chars = [...text].length;
      const t = (message, params = {}) => (window.Craft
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

  customElements.define('livehand-seo-field', LiveHandSeoField);
})();
