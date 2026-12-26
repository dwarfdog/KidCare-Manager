/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { euros, judgeNumbers, numberText, roundTo, withSymbol } from '../lib/money-text';

// Relecture d'un ticket (App\Controller\CourseReceiptController::receiptReview):
//  - lignes: ajout, retrait, nature (produit, consigne, ajustement), montant paye par ligne;
//  - une ligne reconnue est repliee sur une rangee (« Modifier » l'ouvre); une ligne « à traiter » reste ouverte
//    tant qu'il lui reste une raison (reevaluees a chaque correction): sans raison, elle quitte le compte d'elle-meme
//    et se replie au passage a une autre ligne; « Ligne vérifiée » leve les raisons que la saisie ne leve pas;
//    le compteur « 3 lignes à traiter » mene a la suivante, dans l'ordre du ticket;
//  - total: somme payee des lignes comparee au total a payer, ligne d'ajustement de l'ecart;
//  - paiement: parties du reglement, et pour chaque partie payee depuis un compte, l'operation de la
//    Banque a rattacher ou a creer (liste chargee selon le compte, le montant et la date).
export default class extends Controller {
    static targets = ['rows', 'template', 'sum', 'gap', 'gapNote', 'adjustButton', 'total', 'date',
        'payments', 'paymentTemplate', 'paymentSum', 'paymentGap', 'summary', 'todo', 'todoText', 'intro', 'all', 'splitDialog', 'splits', 'splitTemplate', 'refusal'];
    static values = { candidatesUrl: String, loginUrl: String, reasons: Object };

    connect() {
        this.timers = new WeakMap();
        this.candidateRuns = new WeakMap();
        this.charges = new WeakMap();
        this.rowsTarget.querySelectorAll('[data-review-row]').forEach((row) => this.applyKind(row));
        // Une ligne repliee dont un champ ne passerait pas la verification du navigateur s'ouvre: elle est a traiter.
        this.rows().filter((row) => this.isFolded(row)).forEach((row) => {
            if (this.invalidField(row)) {
                row.setAttribute('data-review-todo', '');
                this.setFolded(row, false);
            } else {
                this.summarize(row);
            }
        });
        // L'article, la mention « à vérifier », le prix inhabituel changent apres une reponse du serveur: les raisons
        // des lignes a traiter sont relues a chaque changement de leur contenu.
        this.observer = new MutationObserver(() => this.watchSoon());
        this.observer.observe(this.rowsTarget, { subtree: true, childList: true, attributes: true, attributeFilter: ['class'] });
        this.reindex();
        this.paymentRows().forEach((row) => this.loadCandidates(row));
        // Le nom du magasin entre dans le libelle de la depense creee, donc dans la charge anticipee proposee.
        this.element.querySelectorAll('[name="store"], [name="newStoreName"]').forEach((field) => field.addEventListener('change', () => {
            this.paymentRows().filter((row) => row.querySelector('[data-payment-operation]').value === 'new').forEach((row) => this.loadCandidates(row));
        }));
        // Les champs obligatoires et mal ecrits sont dits tous a la fois (check), pas un par un par le navigateur.
        this.element.noValidate = true;
        requestAnimationFrame(() => this.showRefusals());
    }

    // Refus.

    // A l'envoi: des champs vides ou mal ecrits arretent le formulaire ici, sans recharger la page, et sont tous dits a
    // la fois avec ce que l'ecran sait deja faux (magasin, operation, sommes). Une saisie complete part au serveur, qui
    // verifie tout et repond lui aussi avec tous ses refus.
    check(event) {
        judgeNumbers(this.element);
        const wrong = [...this.element.elements].filter((field) => field.willValidate && !field.validity.valid && !field.closest('[data-kind-only].hidden, [data-kind-not].hidden'));
        if (wrong.length === 0) return;
        event.preventDefault();
        const clean = (text) => (text || '').trim().replace(/\s+/g, ' ');
        const points = wrong.map((field) => {
            const row = field.closest('[data-review-row]');
            const label = field.labels?.[0];
            const name = label ? clean([...label.childNodes].find((node) => clean(node.textContent) !== '' && !node.contains(field))?.textContent) : '';
            return [field.name, [clean((row || field.closest('[data-payment-row]'))?.querySelector('[data-review-legend], [data-payment-legend]')?.textContent), name].filter(Boolean).join(', ') + ' : ' + field.validationMessage];
        });
        const store = this.element.querySelector('[name="store"]');
        if (store && store.value === '' && this.element.querySelector('[name="newStoreName"]').value.trim() === '') {
            points.push(['store', 'Choisissez un magasin existant ou saisissez son nom pour en créer un nouveau.']);
        }
        this.paymentRows().forEach((row) => {
            const [account, operation] = [row.querySelector('[data-payment-account]').value, row.querySelector('[data-payment-operation]')];
            if (account !== '' && account !== 'outside' && operation.value === '' && operation.validity.valid) points.push([operation.name, clean(row.querySelector('[data-payment-legend]').textContent) + ' : choisissez l\'opération de la Banque à rattacher, ou « Créer une nouvelle opération ».']);
        });
        // Un montant vide ou mal ecrit rend sa somme sans valeur.
        const readable = (...names) => !wrong.some((field) => names.some((name) => field.name.endsWith(name)));
        const [lines, total, payments] = [this.linesCents(), this.totalCents(), this.paymentsCents()];
        const totalWrong = total !== null && readable('totalToPay', '[lineTotal]', '[discount]') && lines !== total;
        if (totalWrong) points.push(['totalToPay', `La somme des lignes (${this.euros(lines)}) n'est pas égale au total à payer (${this.euros(total)}).`]);
        if (total !== null && readable('totalToPay', '[amount]') && payments !== total && !(totalWrong && payments === lines)) {
            points.push(['payments[0][amount]', `La somme des paiements (${this.euros(payments)}) doit être égale au total à payer (${this.euros(total)}).`]);
        }
        this.refusalTarget.querySelectorAll('li').forEach((item) => this.forget(item));
        this.refusalTarget.querySelector('ul').replaceChildren(...points.map(([field, text]) => {
            const item = document.createElement('li');
            item.dataset.field = field;
            item.textContent = text;
            return item;
        }));
        this.showRefusals();
    }

    // Chaque refus de la liste du haut devient un lien vers son champ; le message est repete a cote du champ, marque en
    // erreur, sa ligne ouverte. Le tout s'efface a la correction. Le premier champ concerne prend le focus; sans champ
    // connu, c'est la liste.
    showRefusals() {
        const list = this.refusalTarget.querySelector('ul');
        const items = [...list.children];
        if (items.length === 0) return;
        this.refusalTarget.hidden = false;
        const marked = items.map((item, index) => [item, this.markRefused(item, 'review-refusal-' + (index + 1))]);
        // Dans l'ordre de la page.
        marked.sort(([, a], [, b]) => (a && b ? (a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING ? -1 : 1) : (a ? 1 : 0) - (b ? 1 : 0)));
        list.append(...marked.map(([item]) => item));
        this.countRefusals();
        this.count();
        this.reach(marked.map(([, field]) => field).find(Boolean) || this.refusalTarget);
    }

    markRefused(item, id) {
        const named = item.dataset.field ? this.element.querySelector(`[name="${item.dataset.field}"]`) : null;
        // Le choix de l'article est un champ cache: son bouton le represente.
        const field = named && named.type === 'hidden' ? named.closest('[data-article-field]')?.querySelector('button') : named;
        if (!field) return null;
        const row = field.closest('[data-review-row]');
        if (row) {
            row.setAttribute('data-review-todo', '');
            row.setAttribute('data-review-watch', '');
            this.setFolded(row, false);
        }
        const extra = field.closest('details');
        if (extra) extra.open = true;
        const message = document.createElement('p');
        message.id = id;
        message.className = 'mt-1 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700';
        message.textContent = item.textContent;
        const bar = field.closest('[data-review-totals]');
        if (bar) {
            // La barre deplie son detail sur telephone.
            field.dispatchEvent(new Event('invalid'));
            bar.prepend(message);
            // Le refus dit deja l'ecart: l'explication de la barre ne le repete pas.
            bar.querySelector('[data-gap-reason]').hidden = true;
        } else {
            (field.closest('label') || field).after(message);
        }
        const link = document.createElement('a');
        link.href = '#' + id;
        link.className = 'underline touch:inline-flex touch:min-h-[2.75rem] touch:items-center';
        link.textContent = item.textContent;
        link.addEventListener('click', (event) => {
            event.preventDefault();
            if (row) this.setFolded(row, false);
            this.reach(field);
        });
        item.replaceChildren(link);
        field.setAttribute('aria-invalid', 'true');
        field.setAttribute('aria-describedby', id);
        item.forget = () => {
            field.removeAttribute('aria-invalid');
            field.removeAttribute('aria-describedby');
            message.remove();
            if (bar) bar.querySelector('[data-gap-reason]').hidden = false;
        };
        field.addEventListener(field.tagName === 'BUTTON' ? 'click' : 'input', () => this.forget(item), { once: true });

        return field;
    }

    forget(item) {
        item.forget?.();
        item.remove();
        this.countRefusals();
    }

    countRefusals() {
        const count = this.refusalTarget.querySelectorAll('li').length;
        this.refusalTarget.hidden = count === 0;
        this.refusalTarget.querySelector('[data-refusal-count]').textContent = (count > 1 ? count + ' points empêchent ' : '1 point empêche ') + this.refusalTarget.dataset.what + ' :';
    }

    // Au milieu de l'ecran, ou de ce que la barre du total (depliee, elle est haute) et sa pastille en laissent.
    reach(target) {
        target.scrollIntoView({ block: 'center' });
        const bar = this.element.querySelector('[data-review-totals]');
        const [box, limit] = [target.getBoundingClientRect(), bar.getBoundingClientRect().top - 56];
        if (!bar.contains(target) && box.bottom > limit && getComputedStyle(bar).position === 'sticky') {
            const top = document.querySelector('.app-topbar')?.getBoundingClientRect().bottom || 0;
            window.scrollBy(0, box.top + box.height / 2 - (top + limit) / 2);
        }
        target.focus({ preventScroll: true });
    }

    disconnect() {
        this.observer?.disconnect();
        if (this.watching) cancelAnimationFrame(this.watching);
        this.watching = null;
    }

    // Lignes.

    add() {
        this.rowsTarget.appendChild(this.templateTarget.content.cloneNode(true));
        const row = this.rowsTarget.querySelector('[data-review-row]:last-child');
        this.applyKind(row);
        this.reindex();
        row.querySelector('input:not([type=hidden])')?.focus();
        return row;
    }

    remove(event) {
        this.drop(event.currentTarget.closest('[data-review-row]'), 'remove', 'add');
    }

    // Retire une ligne ou un paiement; le focus passe au meme bouton du suivant (ou du precedent), sinon a « Ajouter ».
    drop(row, action, add) {
        if (!row) return;
        const next = row.nextElementSibling || row.previousElementSibling;
        row.remove();
        this.reindex();
        const button = [...(next ? next.querySelectorAll(`[data-action="course-receipt-review#${action}"]`) : [])].find((one) => one.getClientRects().length > 0)
            || next?.querySelector('[data-review-summary] button')
            || this.element.querySelector(`[data-action="course-receipt-review#${add}"]`);
        button?.focus({ preventScroll: true });
    }

    kind(event) {
        this.applyKind(event.currentTarget.closest('[data-review-row]'));
        this.recompute();
    }

    // Lignes repliees, lignes a traiter.

    rows() {
        return [...this.rowsTarget.querySelectorAll('[data-review-row]')];
    }

    isFolded(row) {
        return row.hasAttribute('data-review-folded');
    }

    invalidField(row) {
        judgeNumbers(row);
        return [...row.querySelectorAll('input, select, textarea')].find((field) => !field.validity.valid) || null;
    }

    // Repliee, la ligne garde tous ses champs (ils partent avec le formulaire): seule sa rangee de resume se voit.
    setFolded(row, folded) {
        row.toggleAttribute('data-review-folded', folded);
        const open = row.querySelector('[data-review-open]');
        if (open) open.value = folded ? '0' : '1';
        if (folded) {
            ['data-review-todo', 'data-review-watch', 'data-review-done'].forEach((name) => row.removeAttribute(name));
            this.summarize(row);
        }
        const text = row.querySelector('[data-review-fold-text]');
        if (text) text.textContent = row.hasAttribute('data-review-todo') ? 'Ligne vérifiée : replier' : 'Replier la ligne';
    }

    // « Modifier »: la ligne s'ouvre (elle n'est pas comptee « à traiter » pour autant).
    unfold(event) {
        const row = event.currentTarget.closest('[data-review-row]');
        this.setFolded(row, false);
        this.count();
        // Le focus reste dans la ligne (le ticket la surligne), sans ouvrir le clavier du telephone.
        row.tabIndex = -1;
        row.focus({ preventScroll: true });
    }

    // « Ligne vérifiée : replier »: seulement si la ligne peut partir telle quelle (libelle, famille, montant).
    fold(event) {
        const row = event.currentTarget.closest('[data-review-row]');
        const invalid = this.invalidField(row);
        if (invalid) {
            invalid.reportValidity();
            return;
        }
        this.setFolded(row, true);
        this.count();
        row.querySelector('[data-review-summary] button')?.focus({ preventScroll: true });
    }

    // « Tout déplier », puis « Replier les lignes sans rien à traiter ».
    toggleAll() {
        const folded = this.rows().filter((row) => this.isFolded(row));
        if (folded.length > 0) folded.forEach((row) => this.setFolded(row, false));
        else this.rows().filter((row) => !row.hasAttribute('data-review-todo') && !this.invalidField(row)).forEach((row) => this.setFolded(row, true));
        this.count();
    }

    // Le navigateur refuse l'envoi a cause d'un champ d'une ligne repliee: la ligne s'ouvre pour qu'il puisse le
    // montrer.
    reveal(event) {
        const row = event.target.closest('[data-review-row]');
        if (!row || !this.isFolded(row)) return;
        row.setAttribute('data-review-todo', '');
        row.setAttribute('data-review-watch', '');
        this.setFolded(row, false);
        this.count();
        this.watchSoon();
    }

    // « Ce code-barres est déjà sur l'article X »: demande chaque fois que la ligne est rattachee a un autre article
    // que celui qui le porte. A la correction d'un ticket, une ligne qui garde son article (data-attached) ne le
    // demande pas. Cachee, la question est desactivee: sa reponse n'est pas envoyee.
    barcode(row) {
        const question = row.querySelector('[data-review-barcode]');
        if (!question) return false;
        const article = row.querySelector('[data-article-input]')?.value || '';
        const asked = article !== question.dataset.reviewBarcode && article !== question.dataset.attached;
        if (asked === question.disabled) {
            question.disabled = !asked;
            question.classList.toggle('hidden', !asked);
            // La ligne est a traiter: elle ne se replie pas avant une reponse ou « Ligne vérifiée ».
            if (asked) row.setAttribute('data-review-watch', '');
        }
        return asked && !question.querySelector('input:checked');
    }

    // La ligne a un article du catalogue. Un article archive que le serveur vient de refuser (data-article-refused) n'en
    // est pas un.
    hasArticle(row) {
        const input = row.querySelector('[data-article-input]');
        return !!input && input.value !== '' && input.value !== input.dataset.articleRefused;
    }

    // Ce qu'il reste a traiter sur une ligne, lu sur ce qu'elle montre (memes raisons et meme ordre que le serveur:
    // App\Service\Course\CourseReceiptLineView::REASONS).
    reasonsOf(row) {
        judgeNumbers(row);
        const kind = row.querySelector('[data-review-kind]')?.value || 'product';
        const product = kind === 'product';
        const alert = row.querySelector('[data-review-price-alert]');
        const amount = row.querySelector('[data-review-amount]');
        const found = {
            label: (row.querySelector('[name$="[rawLabel]"]')?.value || '').trim() === '',
            article: product && !this.hasArticle(row),
            trust: product && row.querySelector('[data-article-trust][data-review-approximate]') !== null,
            pack: product && row.querySelector('[data-article-pack]') !== null,
            barcode: this.barcode(row) && product,
            reading: row.querySelector('[data-review-uncertain]') !== null,
            price: product && alert !== null && !alert.classList.contains('hidden'),
            family: kind !== 'adjustment' && (row.querySelector('[data-review-category]')?.value || '') === '',
            amount: !amount || amount.value === '' || !amount.validity.valid,
        };
        const reasons = Object.keys(found).filter((key) => found[key]);
        // Un autre champ que le navigateur refuserait (une quantite a zero…).
        const invalid = this.invalidField(row);
        if (invalid && !reasons.some((key) => ['label', 'family', 'amount'].includes(key))) reasons.push('field');
        return reasons;
    }

    watchSoon() {
        if (this.watching) return;
        this.watching = requestAnimationFrame(() => {
            this.watching = null;
            this.watch();
        });
    }

    // Les lignes a traiter encore ouvertes: une ligne qui n'a plus de raison quitte le compte d'elle-meme (elle se
    // repliera au passage a une autre ligne); si une raison revient entre-temps, elle y revient.
    watch() {
        let changed = false;
        this.rows().forEach((row) => this.barcode(row));
        this.rows().filter((row) => row.hasAttribute('data-review-watch') && !this.isFolded(row)).forEach((row) => {
            const reasons = this.reasonsOf(row);
            const text = reasons.map((key) => this.reasonsValue[key] || key).join(' · ');
            const note = row.querySelector('[data-review-todo-reasons]');
            if (note && note.textContent !== text) note.textContent = text;
            const todo = reasons.length > 0;
            if (todo !== row.hasAttribute('data-review-todo')) {
                row.toggleAttribute('data-review-todo', todo);
                changed = true;
            }
            row.toggleAttribute('data-review-done', !todo);
            const fold = row.querySelector('[data-review-fold-text]');
            const label = todo ? 'Ligne vérifiée : replier' : 'Replier la ligne';
            if (fold && fold.textContent !== label) fold.textContent = label;
        });
        if (changed) this.count();
    }

    // Passage a un autre element (une autre ligne, le compteur, le total: un focus, un appui ou un choix ailleurs que
    // dans la ligne): les lignes qui n'ont plus rien a traiter se replient. L'element touche reste a la meme hauteur
    // d'ecran, meme si une ligne se replie au-dessus. Faire defiler la page ne replie rien.
    moved(event) {
        const target = event.target;
        if (!(target instanceof Element) || target.closest('[data-course-receipt-review-target="all"]')) return;
        const here = target.closest('[data-review-row]');
        const done = this.rows().filter((row) => row !== here && row.hasAttribute('data-review-done') && !this.isFolded(row) && this.reasonsOf(row).length === 0);
        if (done.length === 0) return;
        const top = target.getBoundingClientRect().top;
        done.forEach((row) => this.setFolded(row, true));
        this.count();
        const shift = target.getBoundingClientRect().top - top;
        if (Math.abs(shift) >= 1) window.scrollBy(0, shift);
    }

    // « 3 lignes à traiter »: la suivante dans l'ordre du ticket, puis de nouveau la premiere.
    nextTodo() {
        const todo = this.rows().filter((row) => row.hasAttribute('data-review-todo'));
        if (todo.length === 0) return;
        const last = this.lastTodo && this.lastTodo.isConnected ? this.lastTodo : null;
        const row = (last && todo.find((candidate) => last.compareDocumentPosition(candidate) & Node.DOCUMENT_POSITION_FOLLOWING)) || todo[0];
        this.lastTodo = row;
        const calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        row.scrollIntoView({ block: 'center', behavior: calm ? 'auto' : 'smooth' });
        row.tabIndex = -1;
        row.focus({ preventScroll: true });
        row.setAttribute('data-review-shown', '');
        setTimeout(() => row.removeAttribute('data-review-shown'), 1500);
    }

    // La rangee de resume d'une ligne, ecrite comme le serveur l'ecrit (templates/courses/review.html.twig).
    summarize(row) {
        const set = (name, text) => { const element = row.querySelector('[data-review-summary-' + name + ']'); if (element) element.textContent = text; };
        const kind = row.querySelector('[data-review-kind]')?.value || 'product';
        const label = row.querySelector('[name$="[rawLabel]"]')?.value || '';
        set('label', label);
        set('name', label);
        if (kind === 'product') {
            const type = (row.querySelector('[data-article-type]')?.textContent || '').trim();
            const name = (row.querySelector('[data-article-name]')?.textContent || '').trim();
            const input = row.querySelector('[data-article-input]');
            const refused = input && input.value !== '' && !this.hasArticle(row);
            set('article', refused ? 'Article à choisir' : this.hasArticle(row) ? (type && type !== 'aucun' ? type + ' — ' : '') + name : (name.startsWith('Nouvel article :') ? (type && !type.startsWith('aucun') ? type + ' — ' : '') + name : 'Nouvel article'));
        } else {
            set('article', kind === 'deposit' ? 'Consigne' : 'Remise ou ajustement');
        }
        const quantity = parseFloat(numberText(row.querySelector('[name$="[quantity]"]')?.value));
        const unit = row.querySelector('select[name$="[unit]"]');
        const shown = kind !== 'adjustment' && Number.isFinite(quantity);
        set('quantity', shown ? 'Quantité : ' + quantity.toLocaleString('fr-FR', { maximumFractionDigits: 3, useGrouping: false }) + (kind === 'product' && unit && unit.value !== 'piece' ? ' ' + unit.selectedOptions[0].textContent.trim() : '') : '');
        set('gap', shown ? ' · ' : '');
        const amount = row.querySelector('[data-review-amount]')?.value || '';
        const discount = kind === 'product' ? this.cents(row.querySelector('[data-review-discount]')?.value) : 0;
        set('paid', amount === '' ? '' : 'Payé : ' + this.euros(this.cents(amount) - discount));
    }

    // Le compte des lignes a traiter et des lignes repliees, la ou il est ecrit.
    count() {
        const rows = this.rows();
        const todo = rows.filter((row) => row.hasAttribute('data-review-todo')).length;
        const folded = rows.filter((row) => this.isFolded(row)).length;
        this.todoTargets.forEach((button) => button.classList.toggle('hidden', todo === 0));
        this.todoTextTargets.forEach((text) => { text.textContent = todo + (todo > 1 ? ' lignes' : ' ligne') + ' à traiter'; });
        if (this.hasIntroTarget) this.introTarget.textContent = rows.length + (rows.length > 1 ? ' lignes' : ' ligne') + ', dans l\'ordre du ticket : ' + todo + ' à traiter, ' + folded + (folded > 1 ? ' repliées' : ' repliée') + '.';
        if (this.hasAllTarget) this.allTarget.textContent = folded > 0 ? 'Tout déplier' : 'Replier les lignes sans rien à traiter';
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
        row.querySelector('[data-review-amount]').value = (gap / 100).toFixed(2).replace('.', ',');
        this.recompute();
    }

    // Paiement.

    paymentRows() {
        return [...this.paymentsTarget.querySelectorAll('[data-payment-row]')];
    }

    addPayment() {
        this.paymentsTarget.appendChild(this.paymentTemplateTarget.content.cloneNode(true));
        const row = this.paymentsTarget.querySelector('[data-payment-row]:last-child');
        // La nouvelle partie prend ce qui reste a repartir.
        const rest = this.totalCents() - this.paymentsCents();
        if (rest > 0) row.querySelector('[data-payment-amount]').value = (rest / 100).toFixed(2).replace('.', ',');
        this.reindex();
        this.loadCandidates(row);
    }

    removePayment(event) {
        this.drop(event.currentTarget.closest('[data-payment-row]'), 'removePayment', 'addPayment');
    }

    paymentChanged(event) {
        const row = event.currentTarget.closest('[data-payment-row]');
        const chosen = row.querySelector('[data-payment-account]').value;
        if (event.currentTarget.matches('[data-payment-account]')) row.toggleAttribute('data-account-by-hand', chosen !== '' && chosen !== 'outside');
        // Un compte choisi a la main qui n'est pas celui de l'operation selectionnee: elle est deselectionnee, sauf
        // l'operation creee par ce ticket, qui passera sur ce compte a l'enregistrement.
        const select = row.querySelector('[data-payment-operation]');
        const moves = 'follows' in (select.selectedOptions[0]?.dataset || {}) && row.hasAttribute('data-account-by-hand');
        const attached = select.selectedOptions[0]?.dataset.account;
        if (attached && attached !== chosen && !moves) {
            select.value = '';
            row.dataset.selectedOperation = '';
        }
        this.forgetAutoNew(row);
        this.recompute();
        // Une reponse encore attendue porte sur la saisie precedente: elle ne s'applique plus.
        this.startRun(row);
        clearTimeout(this.timers.get(row));
        this.timers.set(row, setTimeout(() => this.loadCandidates(row), 300));
    }

    // L'operation choisie apporte son compte.
    operationChanged(event) {
        const row = event.currentTarget.closest('[data-payment-row]');
        if (event.currentTarget.selectedOptions[0]?.dataset.account) row.removeAttribute('data-account-by-hand');
        this.syncAccount(row);
        row.dataset.selectedOperation = event.currentTarget.value;
        // Choix fait a la main: il est garde quand la liste se recharge.
        delete row.dataset.autoNew;
        this.showCharge(row);
        this.recompute();
    }

    // Le compte choisi a la main reste quand l'operation selectionnee, creee par ce ticket, peut y passer.
    syncAccount(row) {
        const option = row.querySelector('[data-payment-operation]').selectedOptions[0];
        const account = option?.dataset.account;
        if (account && !('follows' in option.dataset && row.hasAttribute('data-account-by-hand'))) row.querySelector('[data-payment-account]').value = account;
    }

    dateChanged() {
        this.paymentRows().forEach((row) => {
            this.forgetAutoNew(row);
            this.loadCandidates(row);
        });
    }

    // « Créer une nouvelle opération » pose d'office ne vaut que pour la date et le montant deja cherches. Des que l'un
    // change, rien n'est selectionne jusqu'a la reponse: envoye pendant l'attente, le formulaire creerait une depense
    // en double de l'operation qui allait etre trouvee.
    forgetAutoNew(row) {
        const select = row.querySelector('[data-payment-operation]');
        if (row.dataset.autoNew !== '1' || select.value !== 'new') return;
        select.value = '';
        row.dataset.selectedOperation = '';
        this.showCharge(row);
        const hint = row.querySelector('[data-payment-hint]');
        hint.textContent = 'Recherche des opérations de la Banque de ce montant autour de cette date…';
        hint.classList.remove('text-amber-700');
    }

    // Bouton « Réessayer » affiche quand les operations de la Banque n'ont pas pu etre lues.
    retryCandidates(event) {
        this.loadCandidates(event.currentTarget.closest('[data-payment-row]'));
    }

    // Les operations de la Banque n'ont pas pu etre lues (reseau coupe, session expiree, erreur du serveur). Aucun
    // choix n'est fait automatiquement: proposer « Créer une nouvelle opération » alors que l'operation existe
    // peut-etre deja ecrirait la depense en double. Le choix d'avant est garde en memoire (data-selected-operation) et
    // revient des que la lecture reussit.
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

    // Numero de la derniere demande d'un paiement: seule la reponse qui porte ce numero s'affiche.
    startRun(row) {
        const run = (this.candidateRuns.get(row) || 0) + 1;
        this.candidateRuns.set(row, run);
        return run;
    }

    // Charge les operations de la Banque qui peuvent porter cette partie du paiement, tous comptes confondus.
    async loadCandidates(row) {
        const run = this.startRun(row);
        const accountSelect = row.querySelector('[data-payment-account]');
        const account = accountSelect.value;
        const select = row.querySelector('[data-payment-operation]');
        const block = row.querySelector('[data-payment-operation-block]');
        const hint = row.querySelector('[data-payment-hint]');
        const outside = account === 'outside';
        block.classList.toggle('hidden', outside);
        select.required = !outside;
        this.charges.delete(row);
        this.showCharge(row);
        if (outside) {
            select.replaceChildren(new Option('', ''));
            this.recompute();
            return;
        }

        let wanted = select.value || row.dataset.selectedOperation || '';
        const amount = row.querySelector('[data-payment-amount]').value;
        const date = this.hasDateTarget ? this.dateTarget.value : '';
        let candidates = [];
        let near = [];
        let data = {};
        if (amount && date) {
            let failed = false;
            let expired = false;
            try {
                // "current": l'operation que ce paiement porte deja, a garder dans la liste meme si le montant a
                // change.
                const query = { amount, date, payingAccount: account, families: this.familyCents(), store: this.fieldValue('store'), newStore: this.fieldValue('newStoreName') };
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
            // Une reponse plus lente que la demande suivante est ignoree, echec compris.
            if (this.candidateRuns.get(row) !== run) return;
            // L'operation a pu etre choisie dans la liste pendant l'attente.
            wanted = select.value || row.dataset.selectedOperation || '';
            if (failed) {
                this.candidatesUnread(row, select, hint, expired);
                return;
            }
        }

        candidates.forEach((c) => this.addSplit(c));
        const proposed = candidates.filter((c) => c.proposed || c.current);
        const others = candidates.filter((c) => !c.proposed && !c.current);
        const sharing = (c) => (c.sharedWith && c.sharedWith.length ? ` · partagée avec le ${c.sharedWith.join(' et le ')}` : '');
const text = (c) => `${c.date} · ${c.accountName} · ${c.label} · ${withSymbol(c.amount)}${c.verified ? ' · vérifiée' : ''}${c.planned ? ' · prévue' : ''}${c.current ? ' · opération actuelle du ticket' : ''}${c.difference ? ` · écart de ${withSymbol(c.difference)} avec ce paiement` : ''}${sharing(c)}`;
        const group = (label, items) => {
            const element = document.createElement('optgroup');
            element.label = label;
            items.forEach((c) => {
                const option = new Option(text(c), c.id);
                option.dataset.account = c.account || '';
                if (c.editable) option.dataset.follows = '';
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

        // « Créer une nouvelle opération » n'est garde d'un rechargement a l'autre que s'il a ete choisi a la main (ou
        // renvoye par le serveur). Pose d'office faute d'operation proche, il est reevalue: sinon, la date ou le
        // montant une fois corriges, l'operation retrouvee ne serait pas selectionnee et la depense serait ecrite une
        // seconde fois.
        const keptNew = wanted === 'new' && row.dataset.autoNew !== '1';
        const byHand = row.hasAttribute('data-account-by-hand');
        const known = keptNew || candidates.some((c) => c.id === wanted);
        let value = known ? wanted : '';
        delete row.dataset.autoNew;
        if (!known) {
            // Une seule operation proche: elle est choisie d'avance, avec son compte; sans operation
            // proche, c'est une creation (le compte reste a choisir).
            // Le compte choisi a la main compte plus que le montant: une operation d'un autre compte reste a choisir.
            if (proposed.length === 1) value = byHand && proposed[0].account !== accountSelect.value ? '' : proposed[0].id;
            else if (proposed.length === 0 && !(data.taken || []).length) {
                value = 'new';
                row.dataset.autoNew = '1';
            }
        }
        if (value === '' && proposed.length === 1) select.prepend(new Option('Choisir', ''));
        select.value = value;
        row.dataset.selectedOperation = value;
        this.syncAccount(row);
        if (data.charge) this.charges.set(row, data.charge);
        this.showCharge(row);

        const cue = (c) => `${withSymbol(c.amount)} le ${c.date} (${c.accountName}, « ${c.label} »)`;
        const taken = data.taken || [];
        const only = proposed.length === 1 ? proposed[0] : null;
        const chosen = candidates.find((c) => c.id === value);
        const paying = accountSelect.selectedOptions[0]?.textContent.trim() || '';
        // L'operation creee par ce ticket suit le compte choisi; une operation de la Banque garde le sien.
        const moving = chosen && chosen.editable && chosen.account !== accountSelect.value ? ` Elle passera du compte « ${chosen.accountName} » au compte « ${paying} » à l'enregistrement.` : '';
        const elsewhere = only && value === '' && only.account !== accountSelect.value;
        if (chosen && chosen.part) {
            // Le paiement garde la part qu'il a deja dans une operation plus grande.
            hint.textContent = `L'opération actuelle du ticket est de ${withSymbol(chosen.amount)}, dont ${withSymbol(chosen.part)} payés pour ce ticket. Elle reste sélectionnée et garde son montant.`;
        } else if (chosen && chosen.difference) {
            // L'operation actuelle du ticket n'a plus le montant de ce paiement (ticket corrige).
            hint.textContent = chosen.editable
                ? `L'opération actuelle du ticket est de ${withSymbol(chosen.amount)} : créée par ce ticket, elle reste sélectionnée et prendra le montant de ce paiement à l'enregistrement.${moving}`
                : `L'opération actuelle du ticket est de ${withSymbol(chosen.amount)} (écart de ${withSymbol(chosen.difference)} avec ce paiement). Elle vient de la Banque et garde son montant : corrigez le paiement, ou choisissez une autre opération.`;
        } else if (chosen && chosen.editable) {
            const twin = proposed.find((c) => c.id !== chosen.id);
            hint.textContent = `Opération créée par ce ticket : elle reste sélectionnée et suit son montant, sa date et son compte.${moving}${twin ? ` Une autre opération de ce montant existe autour de cette date : ${cue(twin)}. Si c'est ce paiement, choisissez-la plutôt.` : ''}`;
        } else if (elsewhere) {
            hint.textContent = `Une opération de ${withSymbol(only.amount)} existe autour de cette date, mais sur un autre compte (${only.accountName}, « ${only.label} ») : rien n'est sélectionné, et le compte « ${paying} » que vous avez choisi est gardé. Si c'est ce paiement, choisissez-la ; sinon, créez une nouvelle opération.`;
        } else if (only && value !== only.id) {
            // Le texte dit ce qui est reellement selectionne: une operation proche existe, mais ce n'est pas elle.
            hint.textContent = `Une opération de ${withSymbol(only.amount)} existe autour de cette date (${only.accountName}, « ${only.label} »), et vous avez choisi ${value === 'new' ? 'd\'en créer une nouvelle' : 'une autre opération'} : si c'est le même achat, rattachez-la plutôt, pour ne pas compter la dépense deux fois.`;
        } else if (only && only.sharedWith && only.sharedWith.length) {
            hint.textContent = only.waiting
                ? `Aucune opération de ce montant, mais une opération de ${withSymbol(only.amount)} règle en une fois ce ticket et le ${only.sharedWith.join(' et le ')} : elle est sélectionnée. Ce ticket y prend sa part ; le reste garde la catégorie de l'opération jusqu'à la confirmation de l'autre ticket.`
                : `L'opération de ${withSymbol(only.amount)} est déjà portée en partie par le ${only.sharedWith.join(' et le ')} : ce qu'il en reste est exactement le montant de ce paiement. Elle est sélectionnée, et sa répartition par catégorie réunira les tickets.`;
        } else if (only) {
            hint.textContent = `Une seule opération de ce montant autour de cette date : elle est sélectionnée, sur le compte « ${only.accountName} ». Rattachée, elle garde son montant, sa date et son libellé ; sa répartition par catégorie devient celle du ticket.`;
        } else if (proposed.length === 0 && taken.length > 0) {
            hint.textContent = `L'opération de ${withSymbol(taken[0].operation.amount)} du ${taken[0].operation.date} (${taken[0].operation.accountName}) existe, mais elle est déjà rattachée au ${taken[0].receipt}. Ce ticket est sans doute son doublon : archivez l'un des deux.`;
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

    // Charge anticipee.

    fieldValue(name) {
        return this.element.querySelector(`[name="${name}"]`)?.value.trim() || '';
    }

    // Ce que coutent les lignes par famille, en centimes: « identifiant:centimes,… ».
    familyCents() {
        const cents = new Map();
        this.rows().forEach((row) => {
            const family = row.querySelector('[data-review-category]')?.value;
            if (!family) return;
            const discount = row.querySelector('[data-review-kind]')?.value === 'product' ? this.cents(row.querySelector('[data-review-discount]')?.value) : 0;
            cents.set(family, (cents.get(family) || 0) + this.cents(row.querySelector('[data-review-amount]')?.value) - discount);
        });
        return [...cents].map(([family, value]) => `${family}:${value}`).join(',');
    }

    // Une depense a creer peut correspondre a une charge anticipee: la case n'est cochee d'avance que pour un libelle
    // proche, et une charge n'est proposee qu'a un seul paiement.
    showCharge(row) {
        const block = row.querySelector('[data-payment-charge-block]');
        const input = row.querySelector('[data-payment-charge]');
        const charge = this.charges.get(row);
        const elsewhere = charge && this.paymentRows().some((other) => other !== row && !other.querySelector('[data-payment-charge]').disabled && other.querySelector('[data-payment-charge]').value === charge.id);
        const shown = Boolean(charge) && !elsewhere && row.querySelector('[data-payment-operation]').value === 'new';
        block.classList.toggle('hidden', !shown);
        input.disabled = !shown;
        input.value = shown ? charge.id : '';
        if (!shown) return;
        const choice = row.dataset.chargeChoice;
        input.checked = choice === undefined ? charge.checked : choice === charge.id;
        row.querySelector('[data-payment-charge-text]').textContent = `Rattacher à la charge anticipée « ${charge.label} » (${withSymbol(charge.amount)} prévus, période de paie du ${charge.from} au ${charge.to}) : la dépense y remplacera la réservation.${charge.checked ? '' : ' Proposée pour sa catégorie seulement : cochez si c\'est bien cette dépense.'}`;
    }

    chargeToggled(event) {
        event.currentTarget.closest('[data-payment-row]').dataset.chargeChoice = event.currentTarget.checked ? event.currentTarget.value : 'none';
    }

    // Repartition modifiee dans la Banque.

    // Une operation proposee dont la repartition a ete modifiee dans la Banque: sa question est prete si elle est
    // choisie.
    addSplit(candidate) {
        if (!candidate.split || !this.hasSplitTemplateTarget || this.splitsTarget.querySelector(`[data-review-split="${candidate.id}"]`)) return;
        this.splitsTarget.appendChild(this.splitTemplateTarget.content.cloneNode(true));
        const question = this.splitsTarget.lastElementChild;
        question.dataset.reviewSplit = candidate.id;
        if (candidate.split.own) question.dataset.own = '';
        if (candidate.split.shared) question.dataset.shared = '';
        if (candidate.split.leaving) question.dataset.leaving = '';
        if (candidate.split.made) question.querySelector('[data-split-verb]').textContent = 'faite à la main';
        question.querySelector('[data-split-date]').textContent = candidate.date;
        question.querySelector('[data-split-amount]').textContent = candidate.amount;
        question.querySelector('[data-split-parts]').replaceChildren(...candidate.split.parts.flatMap((part, index) => {
            const amount = document.createElement('span');
            amount.className = 'whitespace-nowrap font-semibold tabular-nums';
            amount.textContent = `${withSymbol(part.amount)}`;
            return [`${index > 0 ? ' · ' : ''}${part.name} `, amount];
        }));
        question.querySelectorAll('input').forEach((input) => { input.name = `bankSplit[${candidate.id}]`; });
    }

    // A chaque enregistrement, pour chaque operation que le ticket reecrirait: celle qu'il garde ou qu'il rejoint, et
    // celle qu'il quitte (data-leaving: elle serait refaite d'apres les autres tickets, ou remise comme avant
    // celui-ci).
    askSplit(event) {
        if (!this.hasSplitDialogTarget || event.defaultPrevented) return;
        if (this.splitAsked) {
            this.splitAsked = false;
            return;
        }
        const chosen = this.paymentRows()
            .filter((row) => row.querySelector('[data-payment-account]').value !== 'outside')
            .map((row) => row.querySelector('[data-payment-operation]').value);
        let asked = false;
        this.splitDialogTarget.querySelectorAll('[data-review-split]').forEach((question) => {
            const own = 'own' in question.dataset;
            const taken = chosen.includes(question.dataset.reviewSplit);
            const shared = 'shared' in question.dataset;
            const concerned = taken || 'leaving' in question.dataset;
            const texts = this.splitDialogTarget.dataset;
            const joined = shared ? texts.redoJoined : texts.redoAlone;
            const left = shared ? texts.redoLeft : texts.redoBefore;
            question.querySelector('[data-split-text="redo"]').textContent = !taken ? left : (own ? texts.redoOwn : joined);
            question.disabled = !concerned;
            question.classList.toggle('hidden', !concerned);
            asked = asked || concerned;
        });
        if (!asked) return;
        event.preventDefault();
        this.splitDialogTarget.showModal();
    }

    closeSplit() {
        this.splitDialogTarget.close();
    }

    saveSplit() {
        this.splitDialogTarget.close();
        this.splitAsked = true;
        this.element.requestSubmit();
        // Un envoi refuse par le navigateur (champ obligatoire vide) n'a pas eu lieu: la question reviendra.
        this.splitAsked = false;
    }

    // Calculs.

    reindex() {
        this.rowsTarget.querySelectorAll('[data-review-row]').forEach((row, index) => {
            row.querySelector('[data-review-legend]')?.replaceChildren(document.createTextNode(`Ligne ${index + 1}`));
            this.rename(row, 'lines', index);
        });
        this.paymentRows().forEach((row, index) => {
            row.querySelector('[data-payment-legend]').textContent = `Paiement ${index + 1}`;
            this.rename(row, 'payments', index);
        });
        this.recompute();
        this.count();
    }

    rename(row, group, index) {
        row.querySelectorAll('[name], [data-name]').forEach((input) => {
            const field = input.dataset.name || (input.name.match(/\[([^\]]+)\]$/)?.[1]);
            if (field) input.name = `${group}[${index}][${field}]`;
        });
    }

    cents(value) {
        return Math.round(roundTo(parseFloat(numberText(value)) || 0) * 100);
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
        this.watchSoon();
        if (!this.hasSumTarget) return;
        const lines = this.linesCents();
        const total = this.totalCents();
        this.sumTarget.textContent = this.euros(lines);
        if (total === null) {
            this.gapTarget.textContent = 'Total à payer non saisi';
            this.gapTarget.classList.add('text-rose-700');
            this.gapNoteTarget.classList.add('hidden');
        } else {
            const gap = total - lines;
            this.gapTarget.textContent = gap === 0 ? 'Aucun' : (gap > 0 ? '+' : '-') + this.euros(Math.abs(gap));
            // Un ecart se voit aussi dans la barre reduite du telephone, ou son explication est repliee.
            this.gapTarget.classList.toggle('text-rose-700', gap !== 0);
            this.gapNoteTarget.classList.toggle('hidden', gap === 0);
            if (this.hasAdjustButtonTarget) {
                this.adjustButtonTarget.textContent = `Ajouter une ligne d'ajustement de ${gap > 0 ? '+' : '-'}${this.euros(Math.abs(gap))}`;
            }
        }

        const payments = this.paymentsCents();
        this.paymentSumTarget.textContent = this.euros(payments);
        this.paymentGapTarget.textContent = total === null ? '—' : this.euros(total - payments);

        if (this.hasSummaryTarget) {
            let attached = 0;
            let created = 0;
            let outside = 0;
            let open = 0;
            this.paymentRows().forEach((row) => {
                const account = row.querySelector('[data-payment-account]').value;
                const operation = row.querySelector('[data-payment-operation]').value;
                if (account === 'outside') outside += 1;
                else if (account !== '' && operation === 'new') created += 1;
                else if (account !== '' && operation !== '') attached += 1;
                else open += 1;
            });
            const parts = [];
            if (attached > 0) parts.push(`${attached} opération${attached > 1 ? 's' : ''} existante${attached > 1 ? 's' : ''} rattachée${attached > 1 ? 's' : ''}`);
            if (created > 0) parts.push(`${created} opération${created > 1 ? 's' : ''} créée${created > 1 ? 's' : ''}`);
            if (outside > 0) parts.push(`${outside} paiement${outside > 1 ? 's' : ''} hors Banque`);
            if (open > 0) parts.push(`${open} paiement${open > 1 ? 's' : ''} à compléter`);
            this.summaryTarget.textContent = parts.length > 0 ? `Dans la Banque : ${parts.join(', ')}.` : '';
        }
    }

    euros(cents) {
        return euros(cents / 100);
    }
}
