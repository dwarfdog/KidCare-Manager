import { Controller } from '@hotwired/stimulus';

// Apercu d'un releve de prix (templates/courses/price_survey_preview.html.twig): les lignes cochees partent en une
// seule valeur, et le bouton dit combien de prix seront enregistres.
export default class extends Controller {
    static targets = ['line', 'keep', 'count', 'submit'];

    connect() {
        this.refresh();
    }

    all(event) {
        const group = event.target.dataset.group;
        this.lineTargets.forEach((line) => { if (line.dataset.group === group) line.checked = event.target.checked; });
        this.refresh();
    }

    refresh() {
        const kept = this.lineTargets.filter((line) => line.checked).map((line) => line.value);
        this.keepTarget.value = kept.join(',');
        this.countTarget.textContent = kept.length === 0 ? 'Aucun prix coché.' : kept.length + (kept.length > 1 ? ' prix seront enregistrés' : ' prix sera enregistré') + ' comme prix vu' + (kept.length > 1 ? 's' : '') + ' en rayon.';
        this.submitTarget.disabled = kept.length === 0;
    }
}
