// Formulaire refuse par le serveur, sur toutes les pages: le premier champ en erreur est amene a l'ecran et prend le focus,
// chaque champ en erreur est relie a son message (aria-invalid, aria-describedby), et une notification dit le refus. Les
// messages d'un formulaire Symfony portent le nom de leur champ (« data-errors-for », templates/form/tailwind_theme.html.twig).
// Une page rendue a la suite d'un envoi porte son adresse et les noms de ses champs (« data-refused-form », base.html.twig): avec
// un message d'erreur, le champ est celui dont la saisie ou l'intitule y est cite. La relecture d'un ticket a sa propre
// liste de refus (course_receipt_review_controller.js).
// Charge avant les controleurs: la notification est ajoutee avant que notyf_controller.js l'affiche.
const page = document.getElementById('contenu');
const flashes = document.getElementById('flash-messages');
const plain = (text) => String(text || '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().replace(/\s+/g, ' ').trim();
const visible = (field) => field.getClientRects().length > 0;

// Champ d'un formulaire d'apres son nom; pour un groupe (cases, date en trois listes), le premier de ses champs.
function fieldNamed(form, name) {
    const fields = [...form.elements].filter((field) => field.type !== 'hidden' && field.type !== 'submit');
    return fields.find((field) => field.name === name) || fields.find((field) => field.name.startsWith(name + '[')) || null;
}

function mark(field, message) {
    if (!message.id) message.id = 'refus-' + document.querySelectorAll('[id^="refus-"]').length;
    const before = field.getAttribute('aria-describedby');
    field.setAttribute('aria-invalid', 'true');
    field.setAttribute('aria-describedby', [before, message.id].filter(Boolean).join(' '));
    const corrected = () => {
        field.removeAttribute('aria-invalid');
        if (before) field.setAttribute('aria-describedby', before);
        else field.removeAttribute('aria-describedby');
        ['input', 'change'].forEach((type) => field.removeEventListener(type, corrected));
    };
    ['input', 'change'].forEach((type) => field.addEventListener(type, corrected));
}

// Champs que les messages d'un formulaire Symfony designent, dans l'ordre de la page; sans champ, le message lui-meme.
function named() {
    return [...page.querySelectorAll('[data-errors-for]')].map((message) => {
        const form = message.closest('form');
        const field = message.dataset.errorsFor && form ? fieldNamed(form, message.dataset.errorsFor) : null;
        if (field) mark(field, message);
        return field || message;
    });
}

// Formulaire de la page qui a ete envoye: meme adresse; celui que le modele marque, sinon celui dont les champs sont le plus
// proches de ceux de l'envoi.
function sentForm(sent) {
    const distance = (form) => {
        const names = new Set([...form.elements].map((field) => field.name.replace(/\[.*$/s, '')).filter((name) => name && !name.startsWith('_')));

        return 100 * sent.names.filter((name) => !names.has(name)).length + [...names].filter((name) => !sent.names.includes(name)).length;
    };
    const forms = [...page.querySelectorAll('form')]
        .filter((form) => (form.getAttribute('method') || '').toLowerCase() === 'post' && new URL(form.getAttribute('action') || window.location.href, window.location.href).pathname === sent.path);

    return forms.find((form) => form.hasAttribute('data-refused')) || forms.sort((one, other) => distance(one) - distance(other))[0] || null;
}

function titleOf(field) {
    const label = field.labels?.[0];
    const text = label ? [...label.childNodes].find((node) => plain(node.textContent) !== '' && !node.contains(field))?.textContent : field.getAttribute('aria-label');
    return plain(text).replace(/[^\p{L}\p{N})]+$/u, '').replace(/ \([^)]*\)$/, '');
}

// Champ dont parle un message d'erreur: sa saisie y est citee, sinon son intitule; sinon le premier du formulaire envoye.
function told(errors) {
    const text = errors.join(' ');
    const sent = page.dataset.refusedForm ? JSON.parse(page.dataset.refusedForm) : null;
    const form = sent && sentForm(sent);
    const fields = [...(form ? form.elements : page.querySelectorAll('input[inputmode]'))].filter((field) => field.name && !['hidden', 'submit', 'button'].includes(field.type));
    const quoted = fields.find((field) => field.type === 'text' && field.value.trim() !== '' && text.includes('« ' + field.value.trim().slice(0, 40) + ' »'));
    const spoken = ' ' + plain(text).replace(/[^\p{L}\p{N}]+/gu, ' ') + ' ';
    // Parmi les champs cites, le premier reste vide.
    const cited = () => {
        const all = fields.filter((field) => titleOf(field).length > 2 && spoken.includes(' ' + titleOf(field).replace(/[^\p{L}\p{N}]+/gu, ' ') + ' '));

        return all.find((field) => field.value.trim() === '') || all[0];
    };
    const field = quoted || (form ? cited() : null);
    if (!field) return form ? fields[0] || null : null;
    const message = document.createElement('p');
    message.className = 'mt-1 text-xs font-medium text-rose-700';
    message.textContent = errors.find((error) => error.includes('« ' + field.value.trim().slice(0, 40) + ' »')) || errors[0];
    field.after(message);
    mark(field, message);
    return field;
}

function reach(target) {
    for (let details = target.closest('details:not([open])'); details; details = details.parentElement.closest('details:not([open])')) details.open = true;
    // Une zone ouverte par un script de la page (champs d'un pret) arrive un peu apres le chargement.
    let tries = 0;
    const go = () => {
        if (used) return;
        if (!visible(target) && tries < 40) {
            tries += 1;
            window.setTimeout(go, 50);
            return;
        }
        if (!target.matches('input, select, textarea, button')) target.tabIndex = -1;
        target.scrollIntoView({ block: 'center' });
        target.focus({ preventScroll: true });
    };
    go();
}

// La page n'est plus deplacee une fois que l'utilisateur s'en sert.
let used = false;

if (page && flashes && !page.querySelector('[data-controller~="course-receipt-review"]')) {
    const messages = { ...JSON.parse(flashes.dataset.flashes || '{}') };
    const errors = messages.error || [];
    const count = page.querySelectorAll('[data-errors-for]').length;
    if (count > 0 && errors.length === 0) {
        messages.error = ['Le formulaire n\'a pas été enregistré : ' + (count > 1 ? count + ' points sont à corriger.' : 'un point est à corriger.')];
        flashes.dataset.flashes = JSON.stringify(messages);
    }
    if (count > 0 || errors.length > 0) {
        ['pointerdown', 'keydown', 'wheel', 'touchstart'].forEach((type) => window.addEventListener(type, () => { used = true; }, { capture: true, once: true, passive: true }));
        // Les champs ecrits par un script de la page (Alpine) n'ont leur nom qu'une fois celui-ci demarre.
        const show = () => window.setTimeout(() => {
            const target = count > 0 ? named().find((element) => element.type !== 'hidden') : told(errors);
            if (target) reach(target);
        }, 0);
        if (document.readyState === 'complete') show();
        else window.addEventListener('load', show, { once: true });
    }
}
