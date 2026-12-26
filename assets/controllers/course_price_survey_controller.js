import { Controller } from '@hotwired/stimulus';
import { isOffline } from '../lib/network';

// Releve de prix (templates/courses/price_survey.html.twig): choix des articles et des magasins, taille du fichier
// annoncee avant le telechargement. Cocher une famille ou une sous-categorie coche ses types; seuls les types partent,
// en une seule valeur.
const many = (count, one, more) => count.toLocaleString('fr-FR') + ' ' + (count > 1 ? more : one);

export default class extends Controller {
    static targets = ['scope', 'list', 'listPanel', 'choicePanel', 'without', 'type', 'store', 'picks', 'size', 'download', 'upload', 'offline'];
    static values = { productColumns: Number, storeColumns: Number, max: Number };

    connect() {
        this.onState = () => this.refresh();
        window.addEventListener('reseau:etat', this.onState);
        this.refresh();
    }

    disconnect() {
        window.removeEventListener('reseau:etat', this.onState);
    }

    refresh(event) {
        const box = event ? event.target : null;
        if (box && box.matches && box.matches('[data-survey-parent]')) {
            box.closest('[data-survey-branch]').querySelectorAll('input[type="checkbox"]').forEach((one) => { one.checked = box.checked; });
        }
        // Une famille est cochee quand tous ses types le sont, a demi quand une partie l'est.
        this.element.querySelectorAll('[data-survey-parent]').forEach((parent) => {
            const types = [...parent.closest('[data-survey-branch]').querySelectorAll('input[data-articles]')];
            const checked = types.filter((one) => one.checked).length;
            parent.checked = types.length > 0 && checked === types.length;
            parent.indeterminate = checked > 0 && checked < types.length;
        });

        const chosen = this.scopeTargets.find((one) => one.checked);
        const scope = chosen ? chosen.value : '';
        if (this.hasListPanelTarget) this.listPanelTarget.classList.toggle('hidden', scope !== 'list');
        this.choicePanelTarget.classList.toggle('hidden', scope !== 'choice');
        const types = this.typeTargets.filter((one) => one.checked);
        this.picksTarget.value = scope === 'choice' ? types.map((one) => one.value).join(',') : '';

        let articles = 0;
        if (scope === 'choice') {
            articles = types.reduce((sum, one) => sum + Number(one.dataset.articles), 0);
        } else if (scope === 'list' && this.hasListTarget) {
            const option = this.listTarget.selectedOptions[0];
            articles = option ? Number(option.dataset.articles) : 0;
            const without = option ? Number(option.dataset.without) : 0;
            this.withoutTarget.textContent = without > 0 ? many(without, 'ligne sans article du catalogue ne sera pas dans le fichier.', 'lignes sans article du catalogue ne seront pas dans le fichier.') : '';
        } else if (chosen) {
            articles = Number(chosen.dataset.articles);
        }
        const stores = this.storeTargets.filter((one) => one.checked).length;
        const tooBig = articles * stores > this.maxValue;
        const offline = isOffline();
        this.sizeTarget.textContent = articles === 0 ? 'Choisissez au moins un article.'
            : stores === 0 ? 'Choisissez au moins un magasin.'
                : 'Le fichier aura ' + many(articles, 'ligne d\'article', 'lignes d\'articles') + ' et ' + (this.productColumnsValue + stores * this.storeColumnsValue) + ' colonnes (' + this.productColumnsValue + ' pour l\'article, ' + this.storeColumnsValue + ' par magasin).'
                    + (tooBig ? ' C\'est trop : choisissez moins d\'articles ou de magasins.' : '');
        this.downloadTarget.disabled = articles === 0 || stores === 0 || tooBig || offline;
        this.uploadTarget.disabled = offline;
        this.offlineTarget.classList.toggle('hidden', !offline);
    }

    /** Autour de la case, le doigt la coche: sans cela, l'appui deplierait aussi la ligne qui la porte. */
    tick(event) {
        if (event.target !== event.currentTarget) return;
        event.preventDefault();
        event.currentTarget.querySelector('input').click();
    }

    // Le fichier se fabrique en quelques secondes: un second appui en demanderait un autre pour rien.
    send() {
        window.setTimeout(() => { this.downloadTarget.disabled = true; }, 0);
        window.setTimeout(() => this.refresh(), 3000);
    }
}
