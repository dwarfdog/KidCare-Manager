/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Apercu d'un releve: chaque choix fait a la main (action ou operation) est garde, et le serveur refait les propositions
 * des autres lignes d'apres ce qui reste. Une operation ne va qu'a une ligne: la choisir la retire a celle qui l'avait.
 * Tant que les propositions ne sont pas refaites, le formulaire ne part pas.
 */
export default class extends Controller {
    static targets = ['row', 'submit', 'status'];

    connect() { this.chosen = new Map(); this.pending = false; }
    disconnect() { this.request?.abort(); }

    choose(event) {
        const row = event.target.closest('[data-index]');
        const action = this.field(row, 'action').value;
        const operation = action === 'match' ? this.field(row, 'operation').value : '';
        this.released = 0;
        if (operation !== '') {
            this.chosen.forEach((choice, index) => {
                if (index !== row.dataset.index && choice.operation === operation) { this.chosen.delete(index); this.released += 1; }
            });
        }
        this.chosen.set(row.dataset.index, { action, operation });
        this.recompute();
    }

    async recompute() {
        this.request?.abort();
        const request = this.request = new AbortController();
        this.pending = true;
        this.submitTarget.disabled = true;
        this.say('Les propositions des autres lignes sont en cours de révision…');
        const body = new FormData();
        body.append('_token', this.element.querySelector('input[name="_token"]').value);
        body.append('step', 'review');
        body.append('chosen', JSON.stringify(Object.fromEntries(this.chosen)));
        try {
            const response = await fetch(window.location.href, { method: 'POST', body, credentials: 'same-origin', signal: request.signal });
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const rows = new Map([...page.querySelectorAll('[data-bank-incoming-target="row"]')].map((row) => [row.dataset.index, row]));
            if (!response.ok || rows.size === 0) throw new Error(String(response.status));
            const changed = this.replaceRows(rows);
            document.querySelector('[data-incoming-counts]')?.replaceWith(document.adoptNode(page.querySelector('[data-incoming-counts]')));
            this.pending = false;
            this.submitTarget.disabled = false;
            this.say(this.summary(changed));
        } catch (error) {
            if (request.signal.aborted) return;
            this.say('Les propositions des autres lignes n\'ont pas pu être révisées d\'après votre choix : rien n\'est intégré pour l\'instant.', true);
        }
    }

    // Seules les lignes dont la proposition change sont remplacees: la categorie et la case choisies sur les autres restent.
    replaceRows(rows) {
        let changed = 0;
        this.rowTargets.forEach((row) => {
            const next = rows.get(row.dataset.index);
            if (!next || next.dataset.state === row.dataset.state) return;
            const fresh = document.adoptNode(next);
            const category = row.querySelector('select[name^="category["]');
            const freshCategory = fresh.querySelector('select[name^="category["]');
            if (category && freshCategory) freshCategory.value = category.value;
            const box = row.querySelector('input[name^="anticipated["]');
            const freshBox = fresh.querySelector('input[name^="anticipated["]');
            if (box && freshBox && row.dataset.state.split('|')[2] === fresh.dataset.state.split('|')[2]) freshBox.checked = box.checked;
            fresh.dataset.sortOrigin = row.dataset.sortOrigin || '0';
            const focused = row.contains(document.activeElement) ? document.activeElement.dataset.choice : null;
            row.replaceWith(fresh);
            if (focused) this.field(fresh, focused)?.focus();
            if (!this.chosen.has(fresh.dataset.index)) changed += 1;
        });

        return changed;
    }

    summary(changed) {
        const released = this.released > 0 ? 'L\'opération choisie l\'était déjà pour une autre ligne : cette autre ligne a reçu une nouvelle proposition. ' : '';
        if (changed === 0) return released + 'Votre choix est retenu. Les propositions des autres lignes ne changent pas.';

        return released + 'Votre choix est retenu. ' + (changed === 1 ? 'La proposition d\'une autre ligne a changé : vérifiez-la.' : `Les propositions de ${changed} autres lignes ont changé : vérifiez-les.`);
    }

    submit(event) {
        if (this.pending) event.preventDefault();
    }

    say(text, retry = false) {
        this.statusTarget.hidden = false;
        this.statusTarget.textContent = text;
        if (!retry) return;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-secondary ml-2';
        button.textContent = 'Réessayer';
        button.addEventListener('click', () => this.recompute());
        this.statusTarget.append(' ', button);
    }

    field(row, name) { return row.querySelector(`[data-choice="${name}"]`); }
}
