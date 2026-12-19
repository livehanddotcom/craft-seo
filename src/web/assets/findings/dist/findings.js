/**
 * <livehand-seo-checks>: the SEO checks box in the entry sidebar.
 *
 * Follows Craft's autosaves: when the page has an SEO field, the field
 * fetches fresh data and announces it (livehand-seo:preview), and the box
 * takes its part from that; without one, the box fetches it itself.
 * "Show details" opens the field's tab and scrolls to its list.
 *
 * The only HTML inserted is server-rendered and escaped.
 */
(() => {
  if (customElements.get('livehand-seo-checks')) {
    return;
  }

  class LiveHandSeoChecks extends HTMLElement {
    connectedCallback() {
      if (this.ready) {
        return;
      }
      this.ready = true;

      this.addEventListener('click', (event) => {
        if (event.target.closest('[data-show-in-field]')) {
          this.showInField();
        }
      });
      this.onPreview = (event) => {
        const s = this.editor?.settings;
        if (s && String(event.detail?.elementId) === String(s.elementId) && String(event.detail?.siteId) === String(s.siteId)) {
          this.apply(event.detail.why);
        }
      };
      document.addEventListener('livehand-seo:preview', this.onPreview);
      this.connectEditor();
    }

    disconnectedCallback() {
      document.removeEventListener('livehand-seo:preview', this.onPreview);
      this.ready = false;
    }

    form() {
      return this.closest('form') || document.getElementById('main-form');
    }

    field() {
      return this.form()?.querySelector('livehand-seo-field') || null;
    }

    /** Craft creates the element editor after the page renders; look for it briefly. */
    connectEditor(attempt = 0) {
      const editor = window.jQuery ? window.jQuery(this.form()).data('elementEditor') : null;
      if (!editor) {
        if (attempt < 20) {
          setTimeout(() => this.connectEditor(attempt + 1), 150);
        }
        return;
      }
      this.editor = editor;
      editor.on('afterSaveDraft', () => {
        if (!this.field()) {
          this.refresh();
        }
      });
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
        if (request === this.requestId) {
          this.apply(data?.why);
        }
      } catch {
        // Keep what's shown; the next autosave tries again.
      }
    }

    apply(why) {
      const holder = this.querySelector('[data-lh-seo-checks]');
      if (holder && typeof why?.sidebar === 'string') {
        const count = (root) => root.querySelector('[data-lh-seo-checks-count]');
        const before = count(holder)?.dataset.lhSeoChecksCount;
        // Findings opened, and the one focused, stay so after the update.
        const open = [...holder.querySelectorAll('[data-finding] details[open]')].map((d) => d.closest('[data-finding]').dataset.finding);
        const focused = holder.contains(document.activeElement) ? document.activeElement.closest('[data-finding]')?.dataset.finding : null;
        holder.innerHTML = why.sidebar; // server-rendered, escaped
        holder.querySelectorAll('[data-finding]').forEach((item) => {
          const details = item.querySelector('details');
          if (details && open.includes(item.dataset.finding)) {
            details.open = true;
          }
          if (focused && item.dataset.finding === focused) {
            (item.querySelector('summary') || item).focus?.();
          }
        });
        const after = count(holder);
        const status = this.querySelector('[data-lh-seo-checks-status]');
        // Announce the new count only when it changed, not the whole box on every autosave.
        if (status && after && before !== undefined && before !== after.dataset.lhSeoChecksCount) {
          status.textContent = (after.dataset.lhSeoChecksMessage || after.textContent).trim();
        }
      }
    }

    showInField() {
      const field = this.field();
      if (!field) {
        return;
      }
      const pane = field.closest('.flex-fields');
      const tab = pane?.id && document.querySelector(`[role="tab"][aria-controls="${pane.id}"]`);
      if (tab && tab.getAttribute('aria-selected') !== 'true') {
        tab.click();
      }
      const list = field.querySelector('.lh-seo-issues');
      if (list) {
        list.setAttribute('tabindex', '-1');
        // Clear of Craft's sticky header, which would otherwise cover it.
        const header = document.querySelector('#header');
        const headerBottom = header && ['sticky', 'fixed'].includes(getComputedStyle(header).position) ? header.getBoundingClientRect().bottom : 0;
        list.style.scrollMarginTop = `${Math.max(0, headerBottom) + 16}px`;
        // The first finding opened, so its why and fix show without another click.
        // Not a length issue: the meter under its input already says it.
        const first = list.querySelector('.lh-seo-issues__item:not(.lh-seo-issues__item--meter) details');
        if (first) {
          first.open = true;
        }
        list.scrollIntoView({ behavior: 'smooth', block: 'start' });
        list.focus({ preventScroll: true });
      }
    }
  }

  customElements.define('livehand-seo-checks', LiveHandSeoChecks);
})();
