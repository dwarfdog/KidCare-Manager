/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { sessionExpired, showSessionExpired } from '../lib/session';
import { unitPriceText } from '../lib/money-text';

// Reglage d'un format de ticket (App\Controller\CourseFormatController): a chaque changement du
// formulaire, le serveur relit le texte du ticket avec le reglage en cours et renvoie les lignes
// trouvees, le total lu et les lignes restees sans emploi. Rien n'est enregistre par cet apercu.
export default class extends Controller {
    static targets = ['text', 'rows', 'total', 'sum', 'gap', 'meta', 'recognised'];
    static values = { url: String };

    connect() {
        this.refresh();
    }

    changed() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.refresh(), 250);
    }

    async refresh() {
        const data = new FormData(this.element);
        let result;
        try {
            const response = await fetch(this.urlValue, { method: 'POST', body: data, headers: { Accept: 'application/json' } });
            if (sessionExpired(response)) showSessionExpired(false);
            if (!response.ok) return;
            result = await response.json();
        } catch (error) {
            return;
        }

        const euros = (value) => (value === null || value === undefined ? '—' : Number(value).toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €');
        const number = (value) => Number(value).toLocaleString('fr-FR', { maximumFractionDigits: 3 });
        this.totalTarget.textContent = result.total === null ? 'Non lu' : euros(result.total);
        this.sumTarget.textContent = euros(result.sum);
        if (result.total === null) {
            this.gapTarget.textContent = 'Sans objet';
            this.gapTarget.className = 'font-semibold tabular-nums';
        } else {
            const gap = Math.round((result.total - result.sum) * 100) / 100;
            this.gapTarget.textContent = gap === 0 ? 'Aucun : les lignes tombent juste' : euros(gap);
            this.gapTarget.className = 'font-semibold tabular-nums ' + (gap === 0 ? 'text-emerald-700' : 'text-amber-700');
        }

        const meta = [`${result.lines.length} ligne${result.lines.length > 1 ? 's' : ''} lue${result.lines.length > 1 ? 's' : ''}`];
        meta.push(result.date ? `date : ${result.date}` : 'date non lue');
        if (result.payments.length > 0) meta.push('paiement : ' + result.payments.map((p) => `${p.label} ${euros(p.amount)}`).join(', '));
        this.metaTarget.textContent = meta.join(' · ');

        this.recognisedTarget.textContent = result.recognised
            ? 'Ce texte figure bien sur ce ticket.'
            : 'Ce texte ne figure pas sur ce ticket : le format ne le reconnaîtrait pas.';
        this.recognisedTarget.className = 'mt-1 text-xs ' + (result.recognised ? 'text-emerald-700' : 'text-amber-700');

        this.rowsTarget.replaceChildren(...result.lines.map((line) => {
            const row = document.createElement('tr');
            const cell = (text, right = false) => {
                const td = document.createElement('td');
                td.className = 'px-3 py-1.5' + (right ? ' text-right tabular-nums' : '');
                td.textContent = text;
                return td;
            };
            row.append(
                cell(line.label + (line.barcode ? ` (${line.barcode})` : '')),
                cell(number(line.quantity) + (line.unit !== 'piece' ? ' ' + line.unit : ''), true),
                cell(unitPriceText(line.unitPrice, line.unit), true),
                cell(line.discount > 0 ? '−' + euros(line.discount) : '', true),
                cell(euros(line.total), true),
            );
            return row;
        }));
        if (result.lines.length === 0) {
            const row = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = 5;
            td.className = 'px-3 py-6 text-center text-slate-500';
            td.textContent = 'Aucune ligne lue avec ce réglage.';
            row.appendChild(td);
            this.rowsTarget.appendChild(row);
        }

        const unread = new Set(result.unread.map(String));
        this.textTarget.querySelectorAll('[data-line]').forEach((item) => {
            item.classList.toggle('bg-amber-100', unread.has(item.dataset.line));
            item.classList.toggle('text-amber-900', unread.has(item.dataset.line));
        });
    }
}
