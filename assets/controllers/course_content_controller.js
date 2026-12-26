/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { plural } from '../lib/count-phrase';
import { numberText } from '../lib/money-text';

/*
 * Contenu du paquet d'un article (templates/courses/_content_fields.html.twig): nombre d'unites × contenu d'une unite +
 * unite. Ecrit sous les champs ce que cela donne (« 6 × 1,5 l, soit 9 l en tout »), et recopie une proposition de
 * Claude dans les champs au clic sur « Reprendre »: elle n'y est jamais mise d'avance.
 *
 * Un contenu connu sans nombre d'unites (« 630 g » pour une boite d'oeufs) est celui du paquet entier. Quand un nombre
 * y est ajoute, rien ne dit si ces 630 g sont le tout ou une unite: la question est posee sous les champs, sans reponse
 * d'avance. Tant qu'elle attend, ses boutons sont invalides (setCustomValidity): le navigateur refuse l'envoi de tout
 * formulaire qui contient ces champs, qu'il parte normalement, par fetch ou dans la file hors reseau. « known-* »:
 * contenu connu mais pas montre dans les cases (« Prix à vérifier »), que le serveur garde si elles sont vides.
 */
const number = (text) => {
    const value = parseFloat(numberText(text));
    return Number.isFinite(value) && value > 0 ? value : null;
};
const text = (value) => String(Math.round(value * 1000) / 1000).replace('.', ',');

// Le contenu d'une unite, avec juste assez de decimales pour que le total retombe exactement (630 g ÷ 11).
const share = (total, count) => {
    for (let digits = 3; digits < 6; digits += 1) {
        const each = Number((total / count).toFixed(digits));
        if (Math.abs(each * count - total) < 0.0005) return each;
    }
    return Number((total / count).toFixed(6));
};
const typed = (value) => String(value).replace('.', ',');
const shown = (value) => value.toLocaleString('fr-FR', { maximumFractionDigits: 3 });
const ASK = 'Choisissez : ce contenu est celui du paquet entier, ou d\'une seule unité ?';
let questions = 0;

export default class extends Controller {
    static targets = ['count', 'each', 'unit', 'summary', 'question', 'asked', 'choice', 'total', 'single'];

    static values = { unitName: String, knownEach: Number, knownCount: Number, knownUnit: String };

    connect() {
        questions += 1;
        this.choiceTargets.forEach((choice) => { choice.name = 'contenu-du-paquet-' + questions; });
        this.show();
    }

    // Ce que les champs montraient au depart (relu a chaque fois: une fiche hors reseau peut le remplacer).
    get start() {
        if (this.knownEachValue > 0) {
            return { each: this.knownEachValue, count: this.knownCountValue || null, unit: this.knownUnitValue, text: '', held: this.eachTarget.value.trim() === '' };
        }
        const each = number(this.eachTarget.defaultValue);
        return { each, count: number(this.countTarget.defaultValue), unit: this.unitTarget.value, text: this.eachTarget.defaultValue, held: each !== null && number(this.eachTarget.value) === each };
    }

    // Pose, garde ou retire la question. Vrai tant qu'elle attend sa reponse.
    ask() {
        if (!this.hasQuestionTarget) return false;
        const start = this.start;
        const count = number(this.countTarget.value);
        const rewritten = this.whole !== undefined && this.eachTarget.value === this.whole;
        const open = start.each !== null && start.count === null && count !== null && count > 1 && count !== this.taken && (start.held || rewritten);
        if (!open) {
            // Le nombre est retire: le contenu du paquet reprend sa valeur initiale.
            if (rewritten && (count === null || count <= 1)) this.eachTarget.value = start.text;
            this.whole = undefined;
            this.choiceTargets.forEach((choice) => { choice.checked = false; choice.setCustomValidity(''); });
            this.questionTarget.hidden = true;
            this.questionTarget.disabled = true;
            return false;
        }
        // Le nombre change apres « en tout »: le tout reste le meme, la part d'une unite suit.
        if (rewritten) this.rewrite(start, count);
        const text = shown(start.each) + ' ' + start.unit;
        this.askedTarget.textContent = text + ', est-ce le paquet entier ou une seule unité ? (réponse obligatoire)';
        this.totalTarget.textContent = text + ' en tout, soit ' + shown(start.each / count) + ' ' + start.unit + ' par unité';
        this.singleTarget.textContent = text + ' par unité, soit ' + shown(start.each * count) + ' ' + start.unit + ' en tout';
        this.questionTarget.disabled = false;
        this.questionTarget.hidden = false;
        const waiting = !this.choiceTargets.some((choice) => choice.checked);
        this.choiceTargets.forEach((choice) => choice.setCustomValidity(waiting ? ASK : ''));
        return waiting;
    }

    rewrite(start, count) {
        this.whole = typed(share(start.each, count));
        this.eachTarget.value = this.whole;
        if (this.knownEachValue > 0) this.unitTarget.value = start.unit;
    }

    choose(event) {
        const start = this.start;
        if (event.currentTarget.value === 'total') this.rewrite(start, number(this.countTarget.value));
        else if (this.whole !== undefined) {
            this.eachTarget.value = start.text;
            this.whole = undefined;
        }
        this.show();
    }

    // Envoi refuse faute de reponse: la question doit etre visible (ligne cachee par une recherche, bloc replie).
    unanswered() {
        const hidden = this.element.closest('.hidden');
        if (hidden) hidden.classList.remove('hidden');
        const folded = this.element.closest('details:not([open])');
        if (folded) folded.open = true;
    }

    show() {
        const waiting = this.ask();
        if (!this.hasSummaryTarget) return;
        if (waiting) {
            this.summaryTarget.textContent = '';
            return;
        }
        const start = this.start;
        const count = number(this.countTarget.value);
        // Case vide, contenu connu: le serveur le garde pour chaque unite.
        const kept = count !== null && this.knownEachValue > 0 && start.held;
        const each = kept ? start.each : number(this.eachTarget.value);
        const unit = kept ? start.unit : this.unitTarget.value;
        const name = this.unitNameValue || 'pièce';
        let summary = '';
        if (each !== null && count !== null && count > 1) {
            summary = 'Soit ' + text(count) + ' × ' + text(each) + ' ' + unit + ' : ' + text(count * each) + ' ' + unit + ' en tout.';
        } else if (each !== null) {
            summary = 'Soit ' + text(each) + ' ' + unit + '.';
        } else if (count !== null && (count > 1 || this.unitNameValue)) {
            summary = 'Soit ' + text(count) + ' ' + plural(name, count) + '.';
        }
        this.summaryTarget.textContent = summary;
    }

    // « Reprendre »: la proposition ecrite a cote passe dans les champs. Rien n'est enregistre avant « Enregistrer ».
    take(event) {
        const proposal = event.currentTarget.dataset;
        // Sans nombre d'unites, le champ d'a cote porte le contenu du paquet entier: quand la proposition n'apporte que
        // le nombre (« 12 œufs » pour une boite de 630 g), ce contenu devient celui d'une unite, et le total ne change
        // pas.
        const whole = number(this.eachTarget.value);
        const units = number(proposal.count);
        if (proposal.count && !proposal.each && number(this.countTarget.value) === null && whole !== null && units !== null && units > 1) {
            this.eachTarget.value = typed(share(whole, units));
        }
        if (proposal.count) this.countTarget.value = proposal.count;
        if (proposal.each) this.eachTarget.value = proposal.each;
        if (proposal.unit) this.unitTarget.value = proposal.unit;
        // Une proposition complete (nombre et contenu d'une unite) dit deja tout: pas de question pour elle.
        this.taken = proposal.count && proposal.each ? units : undefined;
        this.show();
        [this.countTarget, this.eachTarget].forEach((field) => field.dispatchEvent(new Event('change', { bubbles: true })));
        (proposal.each ? this.eachTarget : this.countTarget).focus();
    }
}
