import { Controller } from '@hotwired/stimulus';

/*
 * Actions par lot sur une liste d'operations: cases a cocher, barre d'actions avec le nombre et le
 * total de la selection, et recapitulatif a confirmer avant de verifier plusieurs operations.
 */
export default class extends Controller {
    static targets = ['checkbox', 'all', 'bar', 'count', 'total', 'form', 'action', 'row'];

    connect() {
        this.refresh();
    }

    toggleAll() {
        this.checkboxTargets.forEach((checkbox) => {
            checkbox.checked = this.allTarget.checked;
        });
        this.refresh();
    }

    refresh() {
        const selected = this.selected();
        const total = selected.reduce((sum, checkbox) => sum + Number(checkbox.dataset.amount || 0), 0);
        this.barTarget.classList.toggle('hidden', selected.length === 0);
        this.barTarget.classList.toggle('flex', selected.length > 0);
        this.countTarget.textContent = selected.length + (selected.length > 1 ? ' opérations' : ' opération');
        this.totalTarget.textContent = this.money(total);
        if (this.hasAllTarget) {
            this.allTarget.checked = selected.length > 0 && selected.length === this.checkboxTargets.length;
            this.allTarget.indeterminate = selected.length > 0 && selected.length < this.checkboxTargets.length;
        }
    }

    async verify(event) {
        event.preventDefault();
        const pending = this.selected().filter((checkbox) => checkbox.dataset.verifiable === '1' && checkbox.closest('[data-bank-batch-target="row"]')?.dataset.verified !== '1');
        const { default: Swal } = await import('sweetalert2');
        if (pending.length === 0) {
            await Swal.fire({ title: 'Rien à vérifier', text: 'Les opérations cochées sont déjà vérifiées, ou encore prévues.', icon: 'info', confirmButtonText: 'Fermer' });
            return;
        }
        const total = pending.reduce((sum, checkbox) => sum + Number(checkbox.dataset.amount || 0), 0);
        const result = await Swal.fire({
            title: 'Vérifier ' + pending.length + (pending.length > 1 ? ' opérations ?' : ' opération ?'),
            text: 'Total : ' + this.money(total) + '. Une fois vérifiées, leur compte, leur date et leur montant sont verrouillés.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Vérifier',
            cancelButtonText: 'Annuler',
            confirmButtonColor: '#0f766e',
        });
        if (result.isConfirmed) {
            this.submit('verify');
        }
    }

    apply(event) {
        event.preventDefault();
        this.submit(event.currentTarget.dataset.batchAction);
    }

    submit(action) {
        this.actionTarget.value = action;
        this.formTarget.requestSubmit();
    }

    selected() {
        return this.checkboxTargets.filter((checkbox) => checkbox.checked);
    }

    money(amount) {
        return new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' }).format(amount);
    }
}
