import { Controller } from '@hotwired/stimulus';

/*
 * Filtre par famille, le meme partout dans Courses: une rangee d'onglets soulignes a partir de 640 px, une liste
 * deroulante « Famille : Boissons » en dessous. Balisage et regles: assets/styles/space-courses.css (« family-tabs »).
 *
 * Le <select> est la seule source: ses options deviennent les onglets, dans leur ordre, et un onglet choisi y pose sa
 * valeur puis emet « change », comme un choix fait a la main. L'ecran n'ecoute donc que le <select> (x-model, @change,
 * data-action), et sans JavaScript il reste seul, a toute largeur.
 *
 * Quand l'ecran change la valeur lui-meme: data-family-tabs-current-value lie a l'etat (Alpine), ou l'evenement
 * « family-tabs:refresh » emis sur le <select>. Des options ajoutees, retirees ou recomptees sont suivies toutes
 * seules.
 */
export default class extends Controller {
    static targets = ['select'];
    static values = { current: String, panel: String };

    connect() {
        this.build();
        this.refresh = () => this.mark();
        this.selectTarget.addEventListener('change', this.refresh);
        this.selectTarget.addEventListener('family-tabs:refresh', this.refresh);
        this.options = new MutationObserver(() => this.draw());
        this.options.observe(this.selectTarget, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['value', 'hidden', 'data-name', 'data-count', 'data-icon'] });
        // Rangee cachee puis montree (recherche videe), ecran tourne: l'onglet choisi revient dans la vue.
        this.size = new ResizeObserver(() => this.mark());
        this.size.observe(this.list);
        this.draw();
        this.element.classList.add('is-ready');
    }

    disconnect() {
        this.options.disconnect();
        this.size.disconnect();
        this.selectTarget.removeEventListener('change', this.refresh);
        this.selectTarget.removeEventListener('family-tabs:refresh', this.refresh);
        this.row.remove();
        this.element.classList.remove('is-ready');
    }

    currentValueChanged() {
        if (this.list) this.mark(true);
    }

    build() {
        this.row = document.createElement('div');
        this.row.className = 'family-tabs-row';
        this.list = document.createElement('div');
        this.list.className = 'family-tabs-list';
        this.list.setAttribute('role', 'tablist');
        this.list.setAttribute('aria-label', 'Famille');
        this.list.addEventListener('click', (event) => {
            const tab = event.target.closest('[role="tab"]');
            if (tab) this.choose(tab.dataset.value);
        });
        this.list.addEventListener('keydown', (event) => this.move(event));
        this.list.addEventListener('scroll', () => this.edges(), { passive: true });
        // A la souris seulement: au clavier, les fleches parcourent deja les onglets.
        [this.before, this.after] = [-1, 1].map((way) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.tabIndex = -1;
            button.hidden = true;
            button.setAttribute('aria-hidden', 'true');
            button.className = 'family-tabs-more ' + (way < 0 ? 'is-before' : 'is-after');
            button.innerHTML = '<i class="fa-solid fa-chevron-' + (way < 0 ? 'left' : 'right') + '"></i>';
            button.addEventListener('click', () => this.list.scrollBy({ left: way * this.list.clientWidth * 0.7, behavior: 'smooth' }));
            return button;
        });
        this.row.append(this.before, this.list, this.after);
        this.element.append(this.row);
    }

    draw() {
        const focused = this.list.contains(document.activeElement) ? document.activeElement.dataset.value : null;
        const id = this.panelValue || 'family';
        this.list.replaceChildren(...[...this.selectTarget.options].filter((option) => !option.hidden).map((option, index) => {
            const tab = document.createElement('button');
            tab.type = 'button';
            tab.className = 'family-tab';
            tab.id = id + '-tab-' + index;
            tab.dataset.value = option.value;
            tab.setAttribute('role', 'tab');
            if (this.panelValue) tab.setAttribute('aria-controls', this.panelValue);
            if (option.dataset.icon) {
                const icon = document.createElement('i');
                icon.className = 'fa-solid fa-' + option.dataset.icon;
                icon.setAttribute('aria-hidden', 'true');
                tab.append(icon, ' ');
            }
            tab.append(option.dataset.name || option.textContent.trim());
            if (option.dataset.count) {
                const count = document.createElement('span');
                count.className = 'family-tab-count';
                count.textContent = option.dataset.count;
                tab.append(' ', count);
            }
            return tab;
        }));
        this.mark(true);
        if (focused !== null) this.tabs.find((tab) => tab.dataset.value === focused)?.focus({ preventScroll: true });
    }

    get tabs() {
        return [...this.list.children];
    }

    /**
     * Pose l'onglet choisi; fromState: la valeur vient de l'ecran (data-family-tabs-current-value), pas du <select>.
     */
    mark(fromState = false) {
        if (fromState && this.hasCurrentValue && this.selectTarget.value !== this.currentValue) this.selectTarget.value = this.currentValue;
        const { value } = this.selectTarget;
        const chosen = this.tabs.find((tab) => tab.dataset.value === value);
        this.tabs.forEach((tab, index) => {
            tab.setAttribute('aria-selected', (tab === chosen).toString());
            tab.tabIndex = tab === chosen || (!chosen && index === 0) ? 0 : -1;
        });
        const panel = this.panelValue ? document.getElementById(this.panelValue) : null;
        if (panel && chosen) panel.setAttribute('aria-labelledby', chosen.id);
        else if (panel) panel.removeAttribute('aria-labelledby');
        if (chosen) this.reveal(chosen);
        this.edges();
    }

    choose(value) {
        // Reclic sur l'onglet choisi: rien.
        if (this.selectTarget.value === value) return;
        this.selectTarget.value = value;
        this.selectTarget.dispatchEvent(new Event('change', { bubbles: true }));
    }

    move(event) {
        const { tabs } = this;
        const from = tabs.indexOf(event.target.closest('[role="tab"]'));
        const to = { ArrowRight: from + 1, ArrowLeft: from - 1, Home: 0, End: tabs.length - 1 }[event.key];
        if (from < 0 || to === undefined || event.ctrlKey || event.altKey || event.metaKey) return;
        event.preventDefault();
        const { value } = tabs[(to + tabs.length) % tabs.length].dataset;
        if (value !== this.selectTarget.value) this.choose(value);
        // Relu apres le choix: les onglets ont pu etre redessines.
        const tab = this.tabs.find((one) => one.dataset.value === value);
        tab?.focus({ preventScroll: true });
        if (tab) this.reveal(tab);
    }

    /** Amene l'onglet dans la rangee sans faire defiler la page. */
    reveal(tab) {
        const margin = 48;
        const left = tab.offsetLeft - margin;
        const right = tab.offsetLeft + tab.offsetWidth + margin - this.list.clientWidth;
        if (this.list.scrollLeft > left) this.list.scrollLeft = left;
        else if (this.list.scrollLeft < right) this.list.scrollLeft = right;
    }

    edges() {
        const { scrollLeft, scrollWidth, clientWidth } = this.list;
        this.before.hidden = scrollLeft <= 1;
        this.after.hidden = scrollLeft + clientWidth >= scrollWidth - 1;
    }
}
