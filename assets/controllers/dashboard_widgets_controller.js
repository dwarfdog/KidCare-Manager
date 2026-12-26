/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Accueil personnalisable: monter, descendre, replier ou masquer un bloc, et le glisser-deposer, seulement en mode
 * « Personnaliser ». L'ordre et l'etat sont rendus par le serveur (pas de saut a l'affichage); ici les blocs sont
 * deplaces dans la page puis l'ordre est enregistre. Un echec d'enregistrement est affiche.
 */
export default class extends Controller {
    static targets = ['status', 'toggle', 'toggleLabel', 'hiddenPanel', 'list'];
    static values = { preferences: Object, titles: Object, endpoint: String, csrf: String };

    connect() {
        this.preferences = { order: [], hidden: [], collapsed: [], ...this.preferencesValue };
        this.customizing = false;
        this.widgets = Array.from(this.listTarget.querySelectorAll(':scope > [data-dashboard-widget]'));
        this.widgets.forEach((widget) => this.decorate(widget));
        this.renderHiddenPanel();
    }

    title(id) {
        return this.titlesValue[id] || id;
    }

    toggleCustomize() {
        this.customizing = !this.customizing;
        this.toggleLabelTarget.textContent = this.customizing ? 'Terminer' : 'Personnaliser l\'accueil';
        this.toggleTarget.setAttribute('aria-pressed', this.customizing ? 'true' : 'false');
        this.widgets.forEach((widget) => {
            widget.querySelector('[data-widget-controls]')?.classList.toggle('hidden', !this.customizing);
            widget.draggable = this.customizing;
            widget.classList.toggle('is-customizing', this.customizing);
        });
        this.renderHiddenPanel();
    }

    decorate(widget) {
        const id = widget.dataset.dashboardWidget;
        const name = this.title(id);
        const controls = document.createElement('div');
        controls.dataset.widgetControls = '';
        controls.className = 'dashboard-controls hidden mb-2 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-dashed border-brand-300 bg-brand-50 px-3 py-2';
        const label = document.createElement('span');
        label.className = 'text-sm font-semibold text-brand-900';
        label.innerHTML = '<i class="fa-solid fa-grip-vertical mr-2 text-brand-400" aria-hidden="true"></i>';
        label.append(document.createTextNode(name));
        const actions = document.createElement('div');
        actions.className = 'flex flex-wrap gap-1.5';
        const make = (action, text, icon, extra = '') => {
            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.action = 'dashboard-widgets#' + action;
            button.className = 'btn btn-secondary btn-sm ' + extra;
            button.setAttribute('aria-label', text + ' : ' + name);
            button.innerHTML = '<i class="fa-solid fa-' + icon + '" aria-hidden="true"></i>';
            button.append(document.createTextNode(text));
            return button;
        };
        actions.append(
            make('up', 'Monter', 'arrow-up'),
            make('down', 'Descendre', 'arrow-down'),
            make('collapse', 'Replier ou déplier', 'compress'),
            make('hide', 'Masquer', 'eye-slash', 'btn-danger-outline'),
        );
        controls.append(label, actions);
        widget.prepend(controls);
        widget.draggable = false;
        widget.addEventListener('dragstart', (event) => {
            if (!this.customizing) {
                event.preventDefault();
                return;
            }
            this.dragged = widget;
        });
        widget.addEventListener('dragover', (event) => {
            if (this.customizing) event.preventDefault();
        });
        widget.addEventListener('drop', (event) => {
            if (!this.customizing || !this.dragged || this.dragged === widget) return;
            event.preventDefault();
            widget.before(this.dragged);
            this.persist();
        });
    }

    widgetOf(event) {
        return event.currentTarget.closest('[data-dashboard-widget]');
    }

    up(event) {
        const widget = this.widgetOf(event);
        let previous = widget.previousElementSibling;
        while (previous && previous.classList.contains('hidden')) previous = previous.previousElementSibling;
        if (previous) {
            previous.before(widget);
            event.currentTarget.focus();
            this.persist();
        }
    }

    down(event) {
        const widget = this.widgetOf(event);
        let next = widget.nextElementSibling;
        while (next && next.classList.contains('hidden')) next = next.nextElementSibling;
        if (next) {
            next.after(widget);
            event.currentTarget.focus();
            this.persist();
        }
    }

    collapse(event) {
        const widget = this.widgetOf(event);
        const id = widget.dataset.dashboardWidget;
        const body = widget.querySelector('[data-widget-body]');
        body.classList.toggle('dashboard-widget-collapsed');
        this.preferences.collapsed = this.toggle(this.preferences.collapsed, id, body.classList.contains('dashboard-widget-collapsed'));
        this.persist();
    }

    hide(event) {
        const widget = this.widgetOf(event);
        const id = widget.dataset.dashboardWidget;
        widget.classList.add('hidden');
        this.preferences.hidden = this.toggle(this.preferences.hidden, id, true);
        this.renderHiddenPanel();
        this.persist();
    }

    show(event) {
        const id = event.currentTarget.dataset.widgetId;
        this.widgets.find((widget) => widget.dataset.dashboardWidget === id)?.classList.remove('hidden');
        this.preferences.hidden = this.toggle(this.preferences.hidden, id, false);
        this.renderHiddenPanel();
        this.persist();
    }

    renderHiddenPanel() {
        const holder = this.hiddenPanelTarget.querySelector('[data-hidden-widgets]');
        holder.replaceChildren();
        this.preferences.hidden.forEach((id) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.action = 'dashboard-widgets#show';
            button.dataset.widgetId = id;
            button.className = 'btn btn-secondary btn-sm';
            button.innerHTML = '<i class="fa-solid fa-eye" aria-hidden="true"></i>';
            button.append(document.createTextNode('Réafficher « ' + this.title(id) + ' »'));
            holder.append(button);
        });
        const visible = this.customizing && this.preferences.hidden.length > 0;
        this.hiddenPanelTarget.classList.toggle('hidden', !visible);
        this.hiddenPanelTarget.classList.toggle('flex', visible);
    }

    toggle(values, id, active) {
        return active ? Array.from(new Set([...values, id])) : values.filter((value) => value !== id);
    }

    say(text, error = false) {
        if (!this.hasStatusTarget) return;
        this.statusTarget.textContent = text;
        this.statusTarget.classList.toggle('text-rose-700', error);
        this.statusTarget.classList.toggle('text-slate-500', !error);
        clearTimeout(this.sayTimer);
        if (!error) {
            this.sayTimer = setTimeout(() => { this.statusTarget.textContent = ''; }, 2500);
        }
    }

    async persist() {
        this.preferences.order = Array.from(this.listTarget.querySelectorAll(':scope > [data-dashboard-widget]')).map((widget) => widget.dataset.dashboardWidget);
        try {
            const response = await fetch(this.endpointValue, {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.csrfValue },
                body: JSON.stringify(this.preferences),
            });
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            this.say('Disposition enregistrée.');
        } catch (error) {
            this.say('La disposition n\'a pas pu être enregistrée. Rechargez la page et réessayez.', true);
        }
    }
}
