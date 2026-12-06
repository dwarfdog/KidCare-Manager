// Fenetre modale: a l'ouverture le focus y entre; Tab et Maj+Tab y tournent sans passer dans la page
// restee derriere; a la fermeture il revient sur l'element d'ou l'on venait.
// Deux fenetres peuvent se superposer (la fiche d'un produit ouverte depuis le scanner): seule celle du
// dessus retient le focus.
const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
const open = [];

const focusables = (dialog) => [...dialog.querySelectorAll(FOCUSABLE)].filter((element) => element.getClientRects().length > 0);

function onKey(event) {
    if (event.key !== 'Tab' || open.length === 0) return;
    const dialog = open[open.length - 1].dialog;
    const list = focusables(dialog);
    if (list.length === 0) {
        event.preventDefault();
        return;
    }
    const first = list[0];
    const last = list[list.length - 1];
    const active = document.activeElement;
    if (!dialog.contains(active)) {
        event.preventDefault();
        first.focus();
    } else if (event.shiftKey && active === first) {
        event.preventDefault();
        last.focus();
    } else if (!event.shiftKey && active === last) {
        event.preventDefault();
        first.focus();
    }
}

/**
 * Retient le focus dans la fenetre. `first`: l'element a viser a l'ouverture (par defaut le premier de la
 * fenetre; null pour ne pas deplacer le focus tout de suite). Rend la fonction a appeler a la fermeture.
 */
export function holdFocus(dialog, first) {
    const entry = { dialog, opener: document.activeElement };
    if (open.length === 0) document.addEventListener('keydown', onKey, true);
    open.push(entry);
    let target = first === undefined ? focusables(dialog)[0] : first;
    if (target === undefined) {
        // Rien a viser encore (contenu en cours de chargement): la fenetre elle-meme prend le focus.
        if (!dialog.hasAttribute('tabindex')) dialog.setAttribute('tabindex', '-1');
        target = dialog;
    }
    if (target && target.focus) target.focus();

    return () => {
        const index = open.indexOf(entry);
        if (index === -1) return;
        open.splice(index, 1);
        if (open.length === 0) document.removeEventListener('keydown', onKey, true);
        if (entry.opener && entry.opener.focus && document.contains(entry.opener)) entry.opener.focus();
    };
}
