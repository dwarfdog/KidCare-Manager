/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { sessionExpired, showSessionExpired } from '../lib/session';

// Barre « Enregistrer » qui apparait des qu'un reglage change (templates/courses/settings.html.twig). La page a
// plusieurs formulaires: ceux marques « form » comptent, chacun garde son adresse et son bouton. Un seul modifie: il
// part normalement. Plusieurs: les premiers partent en arriere-plan, le dernier normalement, donc rien n'est perdu; un
// refus du serveur (budget mal ecrit) revient sur la page avec la saisie, comme par le bouton du bloc.
export default class extends Controller {
    static targets = ['form', 'bar', 'what', 'save'];

    connect() {
        this.refresh();
    }

    refresh() {
        const names = this.changed().flatMap((form) => {
            const titles = this.fields(form).filter((field) => this.differs(field)).map((field) => field.closest('section')?.querySelector('h2')?.textContent.trim());
            return titles.length ? titles : [form.closest('section')?.querySelector('h2')?.textContent.trim()];
        }).filter(Boolean);
        this.barTarget.classList.toggle('hidden', names.length === 0);
        this.barTarget.classList.toggle('flex', names.length > 0);
        this.whatTarget.textContent = 'Modifié, pas encore enregistré : ' + [...new Set(names)].join(', ') + '.';
    }

    // data-unsaved: le serveur a refuse la saisie et la remontre, elle n'est donc pas enregistree.
    changed() {
        return this.formTargets.filter((form) => form.hasAttribute('data-unsaved') || this.fields(form).some((field) => this.differs(field)));
    }

    fields(form) {
        return [...form.elements].filter((field) => field.name && !['hidden', 'submit', 'button'].includes(field.type));
    }

    differs(field) {
        if (field.type === 'checkbox' || field.type === 'radio') return field.checked !== field.defaultChecked;
        if (field.tagName === 'SELECT') return field.selectedOptions[0] !== ([...field.options].find((option) => option.defaultSelected) || field.options[0]);
        return field.value !== field.defaultValue;
    }

    async save() {
        const forms = this.changed();
        if (forms.length === 0 || !forms.every((form) => form.reportValidity())) return;
        const last = forms.pop();
        this.saveTarget.disabled = true;
        try {
            for (const form of forms) {
                // Reponse normale: une redirection (non suivie, pour que son message s'affiche au chargement de la
                // page).
                const response = await fetch(form.action, { method: 'POST', body: new FormData(form), redirect: 'manual', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (sessionExpired(response)) {
                    showSessionExpired();
                    return;
                }
                if (response.type !== 'opaqueredirect' && !response.ok) throw new Error(String(response.status));
            }
        } catch (error) {
            this.whatTarget.textContent = 'Rien n\'a pu être enregistré : vérifiez la connexion, puis réessayez.';
            return;
        } finally {
            this.saveTarget.disabled = false;
        }
        last.requestSubmit();
    }
}
