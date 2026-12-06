/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

// Relecture d'un ticket (App\Controller\CourseController::receiptReview):
//  - lignes: ajout, retrait, nature (produit, consigne, ajustement), montant paye par ligne;
//  - total: somme payee des lignes comparee au total a payer, ligne d'ajustement de l'ecart;
//  - paiement: parties du reglement, et pour chaque partie payee depuis un compte, l'operation de la
//    Banque a rattacher ou a creer (liste chargee selon le compte, le montant et la date).
export default class extends Controller {
    static targets = ['rows', 'template', 'sum', 'gap', 'gapNote', 'adjustButton', 'total', 'date',
        'payments', 'paymentTemplate', 'paymentSum', 'paymentGap', 'summary'];
    static values = { candidatesUrl: String, loginUrl: String };

    connect() {
        this.timers = new WeakMap();
        this.rowsTarget.querySelectorAll('[data-review-row]').forEach((row) => this.applyKind(row));
        this.reindex();
        this.paymentRows().forEach((row) => this.loadCandidates(row));
    }

    // --- Lignes ---

    add() {
        this.rowsTarget.appendChild(this.templateTarget.content.cloneNode(true));
        const row = this.rowsTarget.querySelector('[data-review-row]:last-child');
        this.applyKind(row);
        this.reindex();
        row.querySelector('input:not([type=hidden])')?.focus();
        return row;
    }

    remove(event) {
        event.currentTarget.closest('[data-review-row]')?.remove();
        this.reindex();
    }

    kind(event) {
        this.applyKind(event.currentTarget.closest('[data-review-row]'));
        this.recompute();
    }

    // Montre les champs utiles a la nature de la ligne: une consigne n'a pas de produit, un ajustement
    // n'a ni produit ni quantite et sa categorie est facultative.
    applyKind(row) {
        if (!row) return;
        const kind = row.querySelector('[data-review-kind]')?.value || 'product';
        row.querySelectorAll('[data-kind-only]').forEach((el) => el.classList.toggle('hidden', el.dataset.kindOnly !== kind));
        row.querySelectorAll('[data-kind-not]').forEach((el) => el.classList.toggle('hidden', el.dataset.kindNot === kind));
        const category = row.querySelector('[data-review-category]');
        if (category) category.required = kind !== 'adjustment';
        const amount = row.querySelector('[data-review-amount]');
        if (amount) amount.min = kind === 'product' ? '0.01' : '';
        const label = row.querySelector('[data-review-amount-label]');
        if (label) {
            // data-review-amount-label est le texte du libelle (un <span>), jamais le <label> qui entoure le champ.
            label.textContent = kind === 'product' ? 'Montant avant remise (€)'
                : (kind === 'deposit' ? 'Consigne (€, négatif si rendue)' : 'Montant (€, négatif = remise)');
        }
    }

    addAdjustment() {
        const gap = this.totalCents() - this.linesCents();
        if (gap === 0) return;
        const row = this.add();
        row.querySelector('[data-review-kind]').value = 'adjustment';
        this.applyKind(row);
        row.querySelector('[name$="[rawLabel]"]').value = gap < 0 ? 'Remise sur le ticket' : 'Ajustement';
        row.querySelector('[data-review-amount]').value = (gap / 100).toFixed(2);
        this.recompute();
    }

    // --- Paiement ---

    paymentRows() {
        return [...this.paymentsTarget.querySelectorAll('[data-payment-row]')];
    }

    addPayment() {
        this.paymentsTarget.appendChild(this.paymentTemplateTarget.content.cloneNode(true));
        const row = this.paymentsTarget.querySelector('[data-payment-row]:last-child');
        // La nouvelle partie prend ce qui reste a repartir.
        const rest = this.totalCents() - this.paymentsCents();
        if (rest > 0) row.querySelector('[data-payment-amount]').value = (rest / 100).toFixed(2);
        this.reindex();
        this.loadCandidates(row);
    }

    removePayment(event) {
        event.currentTarget.closest('[data-payment-row]')?.remove();
        this.reindex();
    }

    paymentChanged(event) {
        const row = event.currentTarget.closest('[data-payment-row]');
        // Un compte choisi a la main qui n'est pas celui de l'operation selectionnee: elle est deselectionnee.
        const select = row.querySelector('[data-payment-operation]');
        const account = row.querySelector('[data-payment-account]').value;
        const attached = select.selectedOptions[0]?.dataset.account;
        if (attached && attached !== account) {
            select.value = '';
            row.dataset.selectedOperation = '';
        }
        this.recompute();
        clearTimeout(this.timers.get(row));
        this.timers.set(row, setTimeout(() => this.loadCandidates(row), 300));
    }

    // L'operation choisie apporte son compte.
    operationChanged(event) {
        const row = event.currentTarget.closest('[data-payment-row]');
        this.syncAccount(row);
        row.dataset.selectedOperation = event.currentTarget.value;
        // Choix fait par l'utilisateur: il est garde quand la liste se recharge.
        delete row.dataset.autoNew;
        this.recompute();
    }

    syncAccount(row) {
        const account = row.querySelector('[data-payment-operation]').selectedOptions[0]?.dataset.account;
        if (account) row.querySelector('[data-payment-account]').value = account;
    }

    dateChanged() {
        this.paymentRows().forEach((row) => this.loadCandidates(row));
    }

    // Bouton « Réessayer » affiche quand les operations de la Banque n'ont pas pu etre lues.
    retryCandidates(event) {
        this.loadCandidates(event.currentTarget.closest('[data-payment-row]'));
    }

    // Les operations de la Banque n'ont pas pu etre lues (reseau coupe, session expiree, erreur du
    // serveur). Rien n'est choisi a la place de l'utilisateur: proposer « Creer une nouvelle operation »
    // alors que l'operation existe peut-etre deja ecrirait la depense en double. Le choix d'avant est
    // garde en memoire (data-selected-operation) et revient des que la lecture reussit.
    candidatesUnread(row, select, hint, expired) {
        select.replaceChildren(new Option('Opérations de la Banque non lues', ''));
        select.value = '';
        const retry = document.createElement('button');
        retry.type = 'button';
        retry.className = 'font-semibold underline';
        retry.dataset.action = 'course-receipt-review#retryCandidates';
        retry.textContent = 'Réessayer';
        const parts = [];
        if (expired) {
            const login = document.createElement('a');
            login.href = this.loginUrlValue || '/login';
            login.target = '_blank';
            login.rel = 'noopener';
            login.className = 'font-semibold underline';
            login.textContent = 'Se reconnecter dans un nouvel onglet';
            parts.push('Votre session a expiré : les opérations de la Banque n\'ont pas été lues, rien n\'est sélectionné. ', login, ', puis ', retry, '. Vos saisies sur cette page sont conservées.');
        } else {
            parts.push('Les opérations de la Banque n\'ont pas pu être lues (réseau ou serveur) : rien n\'est sélectionné, pour ne pas créer une dépense en double. ', retry, '.');
        }
        hint.replaceChildren(...parts);
        hint.classList.add('text-amber-700');
        this.recompute();
    }

    // Charge les operations de la Banque qui peuvent porter cette partie du paiement, tous comptes confondus.
    async loadCandidates(row) {
        const accountSelect = row.querySelector('[data-payment-account]');
        const account = accountSelect.value;
        const select = row.querySelector('[data-payment-operation]');
        const block = row.querySelector('[data-payment-operation-block]');
        const hint = row.querySelector('[data-payment-hint]');
        const outside = account === 'outside';
        block.classList.toggle('hidden', outside);
        select.required = !outside;
        if (outside) {
            select.replaceChildren(new Option('', ''));
            this.recompute();
            return;
        }

        const wanted = select.value || row.dataset.selectedOperation || '';
        const amount = row.querySelector('[data-payment-amount]').value;
        const date = this.hasDateTarget ? this.dateTarget.value : '';
        let candidates = [];
        let near = [];
        let data = {};
        if (amount && date) {
            let failed = false;
            let expired = false;
            try {
                // "current": l'operation que ce paiement porte deja, a garder dans la liste meme si le montant a change.
                const query = { amount, date };
                if (wanted && wanted !== 'new') query.current = wanted;
                const url = `${this.candidatesUrlValue}?${new URLSearchParams(query)}`;
                const response = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                const json = (response.headers.get('content-type') || '').includes('json');
                // Session expiree: le serveur repond 401, ou renvoie vers la page de connexion (du HTML).
                expired = response.status === 401 || response.redirected || (response.ok && !json);
                if (response.ok && json && !expired) {
                    data = await response.json();
                    candidates = data.candidates || [];
                    near = data.near || [];
                } else {
                    failed = true;
                }
            } catch (error) {
                failed = true;
            }
            if (failed) {
                this.candidatesUnread(row, select, hint, expired);
                return;
            }
        }

        const proposed = candidates.filter((c) => c.proposed || c.current);
        const others = candidates.filter((c) => !c.proposed && !c.current);
        const sharing = (c) => (c.sharedWith && c.sharedWith.length ? ` · partagée avec le ${c.sharedWith.join(' et le ')}` : '');
const text = (c) => `${c.date} · ${c.accountName} · ${c.label} · ${c.amount} €${c.verified ? ' · vérifiée' : ''}${c.planned ? ' · prévue' : ''}${c.current ? ' · opération actuelle du ticket' : ''}${c.difference ? ` · écart de ${c.difference} € avec ce paiement` : ''}${sharing(c)}`;
        const group = (label, items) => {
            const element = document.createElement('optgroup');
            element.label = label;
            items.forEach((c) => {
                const option = new Option(text(c), c.id);
                option.dataset.account = c.account || '';
                element.appendChild(option);
            });
            return element;
        };

        const options = [];
        if (proposed.length !== 1) options.push(new Option(proposed.length > 1 ? 'Choisir : rattacher ou créer' : 'Choisir', ''));
        if (proposed.length > 0) options.push(group('Rattacher à une opération proche (tous comptes)', proposed));
        options.push(new Option('Créer une nouvelle opération (compte à choisir)', 'new'));
        if (others.length > 0) options.push(group('Autres opérations du même montant, plus éloignées', others));
        select.replaceChildren(...options);

        // « Creer une nouvelle operation » n'est garde d'un rechargement a l'autre que s'il a ete choisi par
        // l'utilisateur (ou renvoye par le serveur). Pose d'office faute d'operation proche, il est reevalue:
        // sinon, la date ou le montant une fois corriges, l'operation retrouvee ne serait pas selectionnee
        // et la depense serait ecrite une seconde fois.
        const keptNew = wanted === 'new' && row.dataset.autoNew !== '1';
        const known = keptNew || candidates.some((c) => c.id === wanted);
        let value = known ? wanted : '';
        delete row.dataset.autoNew;
        if (!known) {
            // Une seule operation proche: elle est choisie d'avance, avec son compte; sans operation
            // proche, c'est une creation (le compte reste a choisir).
            if (proposed.length === 1) value = proposed[0].id;
            else if (proposed.length === 0 && !(data.taken || []).length) {
                value = 'new';
                row.dataset.autoNew = '1';
            }
        }
        select.value = value;
        row.dataset.selectedOperation = value;
        this.syncAccount(row);

        const cue = (c) => `${c.amount} € le ${c.date} (${c.accountName}, « ${c.label} »)`;
        const taken = data.taken || [];
        const only = proposed.length === 1 ? proposed[0] : null;
        const chosen = candidates.find((c) => c.id === value);
        if (chosen && chosen.difference) {
            // L'operation actuelle du ticket n'a plus le montant de ce paiement (ticket corrige).
            hint.textContent = chosen.editable
                ? `L'opération actuelle du ticket est de ${chosen.amount} € : créée par ce ticket, elle reste sélectionnée et prendra le montant de ce paiement à l'enregistrement.`
                : `L'opération actuelle du ticket est de ${chosen.amount} € (écart de ${chosen.difference} € avec ce paiement). Elle vient de la Banque et garde son montant : corrigez le paiement, ou choisissez une autre opération.`;
        } else if (only && value !== only.id) {
            // Le texte dit ce qui est reellement selectionne: une operation proche existe, mais ce n'est pas elle.
            hint.textContent = `Une opération de ${only.amount} € existe autour de cette date (${only.accountName}, « ${only.label} »), et vous avez choisi ${value === 'new' ? 'd\'en créer une nouvelle' : 'une autre opération'} : si c'est le même achat, rattachez-la plutôt, pour ne pas compter la dépense deux fois.`;
        } else if (only && only.sharedWith && only.sharedWith.length) {
            hint.textContent = only.waiting
                ? `Aucune opération de ce montant, mais une opération de ${only.amount} € règle en une fois ce ticket et le ${only.sharedWith.join(' et le ')} : elle est sélectionnée. Ce ticket y prend sa part ; le reste garde la catégorie de l'opération jusqu'à la confirmation de l'autre ticket.`
                : `L'opération de ${only.amount} € est déjà portée en partie par le ${only.sharedWith.join(' et le ')} : ce qu'il en reste est exactement le montant de ce paiement. Elle est sélectionnée, et sa répartition par catégorie réunira les tickets.`;
        } else if (only) {
            hint.textContent = 'Une seule opération de ce montant autour de cette date : elle est sélectionnée avec son compte. Rattachée, elle garde son montant, sa date et son libellé ; sa répartition par catégorie devient celle du ticket.';
        } else if (proposed.length === 0 && taken.length > 0) {
            hint.textContent = `L'opération de ${taken[0].operation.amount} € du ${taken[0].operation.date} (${taken[0].operation.accountName}) existe, mais elle est déjà rattachée au ${taken[0].receipt}. Ce ticket est sans doute son doublon : archivez l'un des deux.`;
        } else if (proposed.length > 1) {
            hint.textContent = `${proposed.length} opérations de ce montant autour de cette date : choisissez la bonne, ou créez-en une.`;
        } else if (near.length > 0) {
            hint.textContent = `Aucune opération de ce montant autour de cette date. Montant proche dans la Banque : ${near.map(cue).join(' ; ')}. Si c'est cet achat, soit le total lu est faux (corrigez les lignes et le total), soit l'opération regroupe plusieurs tickets.`;
        } else {
            hint.textContent = amount && date ? 'Aucune opération de ce montant autour de cette date, sur aucun compte.' : 'Indiquez la date et le montant pour voir les opérations de la Banque.';
        }
        hint.classList.toggle('text-amber-700', (proposed.length === 0 && (near.length > 0 || taken.length > 0)) || Boolean(chosen && chosen.difference && !chosen.editable) || Boolean(only && value !== only.id && !(chosen && chosen.difference)));
        this.recompute();
    }

    // --- Calculs ---

    reindex() {
        this.rowsTarget.querySelectorAll('[data-review-row]').forEach((row, index) => {
            row.querySelector('[data-review-legend]')?.replaceChildren(document.createTextNode(`Ligne ${index + 1}`));
            this.rename(row, 'lines', index);
        });
        this.paymentRows().forEach((row, index) => this.rename(row, 'payments', index));
        this.recompute();
    }

    rename(row, group, index) {
        row.querySelectorAll('[name], [data-name]').forEach((input) => {
            const field = input.dataset.name || (input.name.match(/\[([^\]]+)\]$/)?.[1]);
            if (field) input.name = `${group}[${index}][${field}]`;
        });
    }

    cents(value) {
        return Math.round((parseFloat(String(value ?? '').replace(',', '.')) || 0) * 100);
    }

    // Somme payee des lignes, en centimes entiers (une somme a virgule ne doit pas afficher 12,019999).
    linesCents() {
        let total = 0;
        this.rowsTarget.querySelectorAll('[data-review-row]').forEach((row) => {
            const kind = row.querySelector('[data-review-kind]')?.value || 'product';
            const amount = this.cents(row.querySelector('[data-review-amount]')?.value);
            const discount = kind === 'product' ? this.cents(row.querySelector('[data-review-discount]')?.value) : 0;
            const paid = amount - discount;
            total += paid;
            const cell = row.querySelector('[data-review-paid]');
            if (cell) cell.textContent = this.euros(paid);
        });
        return total;
    }

    totalCents() {
        return this.hasTotalTarget && this.totalTarget.value !== '' ? this.cents(this.totalTarget.value) : null;
    }

    paymentsCents() {
        return this.paymentRows().reduce((total, row) => total + this.cents(row.querySelector('[data-payment-amount]')?.value), 0);
    }

    recompute() {
        if (!this.hasSumTarget) return;
        const lines = this.linesCents();
        const total = this.totalCents();
        this.sumTarget.textContent = this.euros(lines);
        if (total === null) {
            this.gapTarget.textContent = 'Total à payer non saisi';
            this.gapNoteTarget.classList.add('hidden');
        } else {
            const gap = total - lines;
            this.gapTarget.textContent = gap === 0 ? 'Aucun' : (gap > 0 ? '+' : '−') + this.euros(Math.abs(gap));
            this.gapNoteTarget.classList.toggle('hidden', gap === 0);
            if (this.hasAdjustButtonTarget) {
                this.adjustButtonTarget.textContent = `Ajouter une ligne d'ajustement de ${gap > 0 ? '+' : '−'}${this.euros(Math.abs(gap))}`;
            }
        }

        const payments = this.paymentsCents();
        this.paymentSumTarget.textContent = this.euros(payments);
        this.paymentGapTarget.textContent = total === null ? '—' : this.euros(total - payments);

        if (this.hasSummaryTarget) {
            let attached = 0;
            let created = 0;
            let outside = 0;
            this.paymentRows().forEach((row) => {
                const account = row.querySelector('[data-payment-account]').value;
                const operation = row.querySelector('[data-payment-operation]').value;
                if (account === 'outside') outside += 1;
                else if (account !== '' && operation === 'new') created += 1;
                else if (account !== '' && operation !== '') attached += 1;
            });
            const parts = [];
            if (attached > 0) parts.push(`${attached} opération${attached > 1 ? 's' : ''} existante${attached > 1 ? 's' : ''} rattachée${attached > 1 ? 's' : ''}`);
            if (created > 0) parts.push(`${created} opération${created > 1 ? 's' : ''} créée${created > 1 ? 's' : ''}`);
            if (outside > 0) parts.push(`${outside} paiement${outside > 1 ? 's' : ''} hors Banque`);
            this.summaryTarget.textContent = parts.length > 0 ? `Dans la Banque : ${parts.join(', ')}.` : '';
        }
    }

    euros(cents) {
        return (cents / 100).toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';
    }
}
