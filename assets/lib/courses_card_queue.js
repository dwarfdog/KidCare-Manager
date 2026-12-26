import { shelfProblem } from './shelf';
import { KEPT, canQueue, formChanges, notKept, pendingBadge, pendingFor, queueAction } from './courses_queue';
import { withSymbol } from './money-text';

// La fiche d'un produit sans reseau (fenetre: course_card_controller.js; page: course_card_page_controller.js).
// Ce que la fiche sait garder pour plus tard: les reglages de la fiche (nom du type, famille et sous-categorie,
// unite de comparaison), un article (marque, precision, contenu, type), la suppression d'un article et un prix vu
// en rayon. Chaque action porte seulement ce qui a change, avec ce que la fiche montrait avant: au retour du
// reseau, le serveur fusionne champ par champ et n'ecrase rien (ecran « Conflits »).
// Une photo, ou le retrait d'un prix vu en rayon, demandent le reseau.

const ULID = '[0-9A-HJKMNP-TV-Z]{26}';
const SETTINGS = { name: 'name', category: 'category', subcategory: 'subcategory', compareUnit: 'compareUnit', compareLabel: 'compareLabel' };
const SETTINGS_GROUPS = [['category', 'subcategory'], ['compareUnit', 'compareLabel']];
// Dans la fiche, le champ « type » d'un article est le « usualName » du formulaire d'un produit.
const ARTICLE = { brand: 'brand', precision: 'precision', unitCount: 'unitCount', unitQuantity: 'unitQuantity', contentUnit: 'contentUnit', type: 'usualName' };
const ARTICLE_GROUPS = [['unitCount', 'unitQuantity', 'contentUnit']];

const pathOf = (form) => new URL(form.action, window.location.href).pathname;

/** Ce qu'un formulaire de la fiche vise: { kind, key?, id? }, ou null s'il demande le reseau. */
export function kindOf(form) {
    const path = pathOf(form);
    let match = path.match(new RegExp('/card/([gp]' + ULID + ')/settings$'));
    if (match) return { kind: 'settings', key: match[1] };
    match = path.match(new RegExp('/card/([gp]' + ULID + ')/article/(' + ULID + ')$'));
    if (match) return { kind: 'article', key: match[1], id: match[2] };
    match = path.match(new RegExp('/products/(' + ULID + ')/delete$'));
    if (match) return { kind: 'delete', id: match[1] };
    match = path.match(new RegExp('/products/(' + ULID + ')/shelf-price$'));
    if (match) return { kind: 'shelf', id: match[1] };
    return null;
}

const articleForm = (root, id) => [...root.querySelectorAll('form[data-card-form]')].find((form) => {
    const target = kindOf(form);
    return target && target.kind === 'article' && target.id === id;
});

const titleOf = (root) => {
    const title = root.querySelector('h1, h2, [data-card-title]');
    return title ? title.textContent.replace(/\s+/g, ' ').trim().slice(0, 120) : '';
};

/**
 * L'action a garder pour un formulaire: { action } pret pour la file, { nothing: true } si rien n'a change,
 * { error } si la saisie ne peut pas partir telle quelle, ou null si ce formulaire demande le reseau.
 */
export function actionOf(form, root) {
    const target = kindOf(form);
    if (!target) return null;
    const label = titleOf(root);
    if (target.kind === 'settings') {
        const { fields, base } = formChanges(form, SETTINGS, SETTINGS_GROUPS);
        if (Object.keys(fields).length === 0) return { nothing: true };
        return { action: { op: 'type.edit', target: target.key, fields, base, label } };
    }
    if (target.kind === 'article') {
        const { fields, base } = formChanges(form, ARTICLE, ARTICLE_GROUPS);
        if (Object.keys(fields).length === 0) return { nothing: true };
        return { action: { op: 'product.edit', target: target.id, fields, base, label } };
    }
    if (target.kind === 'delete') {
        // Ce que la fiche montrait de l'article: s'il a ete modifie ailleurs entre-temps, il n'est pas supprime.
        const shown = articleForm(root, target.id);
        const base = {};
        if (shown) {
            for (const [name, key] of Object.entries(ARTICLE)) {
                const control = shown.elements[name];
                if (control && typeof control.defaultValue === 'string' && control.tagName !== 'SELECT') base[key] = control.defaultValue.trim();
            }
        }
        return { action: { op: 'product.delete', target: target.id, base, label } };
    }
    const value = (name) => (form.elements[name] ? form.elements[name].value : '');
    const shelf = { store: value('store'), price: value('price'), unit: value('unit'), promo: Boolean(form.elements.promo && form.elements.promo.checked), until: value('until') };
    const problem = shelfProblem(shelf);
    if (problem) return { error: problem };
    const action = { op: 'shelf.price', product: target.id, store: shelf.store, price: String(shelf.price).trim(), promo: shelf.promo, label };
    if (shelf.unit) action.unit = shelf.unit;
    if (shelf.promo && shelf.until) action.until = shelf.until;
    if (value('contentEach')) Object.assign(action, { contentCount: value('contentCount'), contentEach: value('contentEach'), contentUnit: value('contentUnit') });
    return { action };
}

/**
 * Garde l'envoi d'un formulaire de la fiche pour plus tard. Rend null si ce formulaire demande le reseau (ou si
 * l'appareil ne sait rien garder), sinon { kept, text, error }: le texte a afficher.
 * id: celui sous lequel il est deja parti (actionId()), quand la reponse s'est perdue.
 */
export async function keepCardForm(form, root, id = null) {
    const built = actionOf(form, root);
    if (!built || !(await canQueue())) return null;
    if (built.error) return { kept: false, error: true, text: built.error };
    if (built.nothing) return { kept: false, error: false, text: 'Rien n\'a changé dans ce formulaire.' };
    try {
        await queueAction(id ? { ...built.action, id } : built.action);
    } catch (error) {
        return { kept: false, error: true, text: await notKept('Cette modification n\'a pas pu être gardée sur cet appareil', error) };
    }
    await overlayCard(root);
    return { kept: true, error: false, text: KEPT };
}

/**
 * Met une valeur dans un champ et en fait sa valeur « d'avant » (celle qu'une nouvelle modification donnera comme
 * base).
 */
export const setControl = (form, name, value) => {
    const controls = [...form.elements].filter((control) => control.name === name);
    if (controls.length === 0) return;
    const first = controls[0];
    if (first.type === 'radio') {
        controls.forEach((control) => { control.checked = control.value === value; control.defaultChecked = control.checked; });
    } else if (first.tagName === 'SELECT') {
        [...first.options].forEach((option) => { option.selected = option.value === value; option.defaultSelected = option.selected; });
    } else {
        first.value = value;
        first.defaultValue = value;
    }
};

const mark = (form, text) => {
    if (form.querySelector('[data-pending]')) return;
    const button = form.querySelector('button[type="submit"]');
    if (button) button.after(pendingBadge(text));
    else form.append(pendingBadge(text));
};

/**
 * Montre dans la fiche ce qui attend l'envoi: les valeurs gardees sont dans les champs (elles deviennent la valeur
 * « d'avant » d'une nouvelle modification), marquees « en attente d'envoi ». Rend le nombre d'actions en attente.
 */
export async function overlayCard(root) {
    const forms = [...root.querySelectorAll('form[data-card-form]')].map((form) => ({ form, target: kindOf(form) })).filter((one) => one.target);
    const key = (forms.find((one) => one.target.key) || { target: {} }).target.key || '';
    const articles = [...new Set(forms.map((one) => one.target.id).filter(Boolean))];
    let pending = [];
    try {
        pending = await pendingFor(key, articles);
    } catch (error) {
        return 0;
    }
    for (const action of pending) {
        if (action.op === 'type.edit') {
            forms.filter((one) => one.target.kind === 'settings').forEach(({ form }) => {
                let touched = false;
                for (const [name, field] of Object.entries(SETTINGS)) {
                    if (field in (action.fields || {}) && [...form.elements].some((control) => control.name === name)) {
                        setControl(form, name, action.fields[field]);
                        touched = true;
                    }
                }
                if ('name' in (action.fields || {})) {
                    // Le type renomme est aussi le type de chacun de ses articles: leur formulaire (et la valeur
                    // « d'avant » d'une correction ou d'une suppression gardee ensuite) le montre.
                    forms.filter((one) => one.target.kind === 'article').forEach((one) => setControl(one.form, 'type', action.fields.name));
                }
                if (touched) {
                    mark(form);
                    // Les sous-categories proposees suivent la famille gardee.
                    const family = form.elements.category;
                    if (family && 'category' in (action.fields || {})) family.dispatchEvent(new Event('change', { bubbles: true }));
                    if ('subcategory' in (action.fields || {})) setControl(form, 'subcategory', action.fields.subcategory);
                }
            });
        } else if (action.op === 'product.edit') {
            const form = articleForm(root, action.target);
            if (!form) continue;
            for (const [name, field] of Object.entries(ARTICLE)) {
                if (field in (action.fields || {})) setControl(form, name, action.fields[field]);
            }
            mark(form);
            const details = form.closest('details');
            if (details && !details.querySelector(':scope > summary [data-pending]')) details.querySelector(':scope > summary').append(pendingBadge());
        } else if (action.op === 'product.delete') {
            forms.filter((one) => one.target.id === action.target).forEach(({ form, target }) => {
                if (target.kind === 'delete') mark(form, 'suppression en attente d\'envoi');
                [...form.elements].forEach((control) => { if (control.type !== 'hidden') control.disabled = true; });
            });
        } else if (action.op === 'shelf.price') {
            const form = forms.find((one) => one.target.kind === 'shelf' && one.target.id === action.product);
            if (form) {
                const old = form.form.querySelector('[data-pending]');
                if (old) old.remove();
                mark(form.form, 'prix de ' + withSymbol(action.price) + ' en attente d\'envoi');
            }
        }
    }
    const notice = root.querySelector('[data-card-notice]');
    if (notice && pending.length > 0) {
        notice.textContent = (pending.length > 1 ? pending.length + ' modifications de cette fiche sont' : 'Une modification de cette fiche est') + ' en attente d\'envoi : ' + (pending.length > 1 ? 'elles partiront' : 'elle partira') + ' au retour du réseau.';
        notice.dataset.pendingNotice = '';
        notice.hidden = false;
    }
    return pending.length;
}
