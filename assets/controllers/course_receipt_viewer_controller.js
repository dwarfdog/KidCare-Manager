/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { sessionExpired, showSessionExpired } from '../lib/session';
import { unitPriceText } from '../lib/money-text';

// Relecture avec l'image du ticket affichee, sur le formulaire de relecture (templates/courses/review.html.twig,
// _review_viewer.html.twig):
//  - la ligne en cours de saisie est surlignee sur l'image du ticket, et l'image se recentre sur elle;
//  - toucher le ticket mene a la ligne touchee;
//  - quand un prix change, le serveur dit s'il s'ecarte fort du dernier prix connu du produit: une alerte
//    s'affiche sous la ligne. Aucun seuil ici: le calcul est celui du serveur (CoursePriceBook).
// Sans image (fichier texte, tableur, saisie a la main), la visionneuse n'existe pas et seules les alertes servent.
const ZOOMS = [1, 1.5, 2, 3];
// Delai avant de redemander l'alerte pendant la saisie d'un prix: evite une requete par touche.
const DEBOUNCE = 450;

export default class extends Controller {
    static targets = ['panel', 'scroller', 'wrapper', 'image', 'mark', 'pageLabel', 'toggle', 'error'];
    static values = { imageUrl: String, pages: Number, priceCheckUrl: String };

    connect() {
        this.page = 1;
        this.zoom = 0;
        this.current = null;
        this.timers = new WeakMap();
        this.runs = new WeakMap();
        if (this.hasImageTarget && this.imageUrlValue) this.showPage(1);
        // Alertes calculees par le serveur a l'ouverture: le gabarit n'ecrit que les donnees, la phrase est celle
        // d'alert().
        this.element.querySelectorAll('[data-review-price-alert][data-last]').forEach((cell) => {
            this.alert(cell.closest('[data-review-row]'), { last: cell.dataset.last, lastDate: cell.dataset.lastDate, lastStore: cell.dataset.lastStore, kind: cell.dataset.kind, unit: cell.dataset.unit });
        });
    }

    // Image.

    showPage(page) {
        this.page = Math.min(Math.max(1, page), Math.max(1, this.pagesValue));
        this.imageTarget.src = this.imageUrlValue.replace('__PAGE__', String(this.page));
        if (this.hasPageLabelTarget) this.pageLabelTarget.textContent = this.page + ' / ' + this.pagesValue;
        this.mark(null);
    }

    next() { this.showPage(this.page + 1); this.refresh(); }
    previous() { this.showPage(this.page - 1); this.refresh(); }

    loaded() {
        if (this.hasErrorTarget) this.errorTarget.classList.add('hidden');
        this.imageTarget.classList.remove('hidden');
        this.refresh();
    }

    failed() {
        this.imageTarget.classList.add('hidden');
        if (this.hasErrorTarget) this.errorTarget.classList.remove('hidden');
    }

    zoomIn() { this.setZoom(this.zoom + 1); }
    zoomOut() { this.setZoom(this.zoom - 1); }

    setZoom(level) {
        this.zoom = Math.min(Math.max(0, level), ZOOMS.length - 1);
        this.wrapperTarget.style.width = (ZOOMS[this.zoom] * 100) + '%';
        this.refresh();
    }

    // Masque ou montre le ticket sur telephone (il prend alors de la place sur l'ecran).
    toggle() {
        const hidden = this.scrollerTarget.classList.toggle('hidden');
        this.toggleTarget.setAttribute('aria-expanded', String(!hidden));
        this.toggleTarget.firstElementChild?.classList.toggle('fa-eye-slash', !hidden);
        this.toggleTarget.firstElementChild?.classList.toggle('fa-eye', hidden);
    }

    // Ligne en cours.

    rowOf(element) {
        return element.closest ? element.closest('[data-review-row]') : null;
    }

    // « page:x,y,w,h » (fractions de l'image) lu dans le champ cache de la ligne.
    boxOf(row) {
        const raw = row?.querySelector('[data-review-box]')?.value || '';
        const match = raw.match(/^(\d+):([\d.]+),([\d.]+),([\d.]+),([\d.]+)$/);
        if (!match) return null;
        return { page: Number(match[1]), x: Number(match[2]), y: Number(match[3]), w: Number(match[4]), h: Number(match[5]) };
    }

    // Un champ d'une ligne prend le focus: la ligne est surlignee sur le ticket.
    focus(event) {
        if (!this.hasImageTarget) return;
        const row = this.rowOf(event.target);
        if (!row) return;
        this.current = row;
        this.refresh();
    }

    refresh() {
        if (!this.hasMarkTarget) return;
        const box = this.current && this.current.isConnected ? this.boxOf(this.current) : null;
        this.mark(box);
        if (box) this.center(box);
    }

    mark(box) {
        if (!this.hasMarkTarget) return;
        if (!box || box.page !== this.page) {
            this.markTarget.classList.add('hidden');
            return;
        }
        // Une marge autour de la ligne: la boite du serveur colle au texte.
        const pad = 0.004;
        const style = this.markTarget.style;
        style.left = (Math.max(0, box.x - pad) * 100) + '%';
        style.top = (Math.max(0, box.y - pad) * 100) + '%';
        style.width = (Math.min(1, box.w + pad * 2) * 100) + '%';
        style.height = (box.h + pad * 2) * 100 + '%';
        this.markTarget.classList.remove('hidden');
    }

    // Recentre le ticket sur la ligne, sans toucher au defilement de la page.
    center(box) {
        if (box.page !== this.page) {
            this.showPage(box.page);
            return;
        }
        const scroller = this.scrollerTarget;
        const wrapper = this.wrapperTarget;
        if (scroller.classList.contains('hidden')) return;
        const top = (box.y + box.h / 2) * wrapper.offsetHeight - scroller.clientHeight / 2;
        const left = (box.x + box.w / 2) * wrapper.offsetWidth - scroller.clientWidth / 2;
        scroller.scrollTo({ top: Math.max(0, top), left: Math.max(0, left), behavior: 'smooth' });
    }

    // Toucher le ticket: la ligne touchee prend le focus (et la page defile jusqu'a elle).
    pick(event) {
        if (!this.hasWrapperTarget) return;
        const rect = this.wrapperTarget.getBoundingClientRect();
        if (rect.width === 0 || rect.height === 0) return;
        const x = (event.clientX - rect.left) / rect.width;
        const y = (event.clientY - rect.top) / rect.height;
        let best = null;
        for (const row of this.element.querySelectorAll('[data-review-row]')) {
            const box = this.boxOf(row);
            if (!box || box.page !== this.page) continue;
            // Tolerance verticale d'une demi-hauteur de ligne: un doigt ne vise pas au pixel.
            const slack = Math.max(box.h / 2, 0.006);
            if (y >= box.y - slack && y <= box.y + box.h + slack) {
                const distance = Math.abs(y - (box.y + box.h / 2));
                if (!best || distance < best.distance) best = { row, distance };
            }
        }
        if (!best) return;
        this.current = best.row;
        best.row.scrollIntoView({ block: 'center', behavior: 'smooth' });
        // Une ligne repliee n'a que sa rangee de resume a l'ecran: le focus va sur « Modifier ».
        best.row.querySelector(best.row.hasAttribute('data-review-folded') ? '[data-review-summary] button' : '[data-review-unit-price], [data-review-amount]')?.focus({ preventScroll: true });
        this.refresh();
    }

    // Alerte de prix.

    // Un champ change: si c'est le prix, le produit, la quantite ou le contenu, l'alerte de la ligne est redemandee.
    check(event) {
        const row = this.rowOf(event.target);
        if (!row || !this.priceCheckUrlValue) return;
        const watched = event.target.matches('[data-review-unit-price], [data-review-amount], [name$="[product]"], [name$="[unit]"], [name$="[quantity]"], [name$="[contentQuantity]"], [name$="[contentUnit]"], [data-review-kind]');
        if (!watched) return;
        clearTimeout(this.timers.get(row));
        this.timers.set(row, setTimeout(() => this.ask(row), DEBOUNCE));
    }

    async ask(row) {
        const kind = row.querySelector('[data-review-kind]')?.value || 'product';
        const product = row.querySelector('[name$="[product]"]')?.value || '';
        const price = row.querySelector('[data-review-unit-price]')?.value || '';
        if (kind !== 'product' || product === '' || price === '') {
            this.alert(row, null);
            return;
        }
        const query = new URLSearchParams({
            product,
            unitPrice: price,
            unit: row.querySelector('[name$="[unit]"]')?.value || 'piece',
            quantity: row.querySelector('[name$="[quantity]"]')?.value || '1',
            // Le libelle du ticket sert au serveur a comparer au kilo quand la contenance s'y lit.
            label: row.querySelector('[name$="[rawLabel]"]')?.value || '',
            contentQuantity: row.querySelector('[name$="[contentQuantity]"]')?.value || '',
            contentUnit: row.querySelector('[name$="[contentUnit]"]')?.value || '',
        });
        // Seule la derniere reponse compte: une reponse lente ne remplace pas une plus recente.
        const run = (this.runs.get(row) || 0) + 1;
        this.runs.set(row, run);
        try {
            const response = await fetch(this.priceCheckUrlValue + '?' + query, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            if (sessionExpired(response)) {
                showSessionExpired(false);
                return;
            }
            if (!response.ok || !(response.headers.get('content-type') || '').includes('json')) return;
            const data = await response.json();
            if (this.runs.get(row) !== run) return;
            this.alert(row, data && data.alert ? data : null);
        } catch (error) { /* Reseau coupe: l'alerte d'avant reste, la relecture n'est pas bloquee. */ }
    }

    alert(row, data) {
        const cell = row.querySelector('[data-review-price-alert]');
        if (!cell) return;
        if (!data) {
            cell.classList.add('hidden');
            cell.replaceChildren();
            return;
        }
        cell.dataset.last = data.last;
        // Ecrit comme partout ailleurs: « 1,42 € / pièce », « 1,42 € / kg » ou « 0,30 € / œuf » selon
        // la mesure ou le serveur a compare.
        const price = unitPriceText(data.last, data.unit || 'piece');
        const date = data.lastDate ? new Date(data.lastDate + 'T12:00:00').toLocaleDateString('fr-FR') : '';
        const where = data.lastStore ? ' chez ' + data.lastStore : '';
        const direction = data.kind === 'low' ? 'beaucoup plus bas' : 'beaucoup plus élevé';
        const icon = document.createElement('i');
        icon.className = 'fa-solid fa-triangle-exclamation mr-1';
        const text = document.createElement('span');
        text.textContent = 'Prix inhabituel : ce prix est ' + direction + ' que le dernier prix connu de cet article (' + price + where + (date ? ', le ' + date : '') + '). Comparez-le au ticket.';
        cell.replaceChildren(icon, text);
        cell.classList.remove('hidden');
    }

}
