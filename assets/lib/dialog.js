// Fenetre modale: a l'ouverture le focus y entre; Tab et Maj+Tab y tournent sans passer dans la page restee derriere; a
// la fermeture il revient sur l'element d'origine. Deux fenetres peuvent se superposer (la fiche d'un produit ouverte
// depuis le scanner): seule celle du dessus retient le focus.
const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
const open = [];
// Une etape d'historique est posee tant qu'une fenetre au moins sait se fermer (« close »): le retour du navigateur ou
// du telephone ferme la fenetre du dessus au lieu de quitter la page. `leaving`: le retour en cours vient d'ici.
let held = false;
let leaving = false;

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

function settle() {
    if (leaving) return;
    const wanted = open.some((entry) => entry.close);
    if (wanted && !held) {
        window.history.pushState({ ...(window.history.state || {}), dialog: true }, '');
        held = true;
    } else if (!wanted && held) {
        held = false;
        leaving = true;
        window.history.back();
    }
}

window.addEventListener('popstate', () => {
    if (leaving) {
        leaving = false;
    } else if (held) {
        held = false;
        [...open].reverse().find((entry) => entry.close)?.close();
    }
    settle();
});
// Page rechargee, ou retrouvee par le retour, sur l'etape d'une fenetre qui n'est plus ouverte: l'etape est quittee.
if (window.history.state && window.history.state.dialog) {
    leaving = true;
    window.history.back();
}

/** Vrai si aucune autre fenetre n'est au-dessus de celle-ci: Echap ne ferme que la fenetre du dessus. */
export const isTop = (dialog) => open.length > 0 && open[open.length - 1].dialog === dialog && document.querySelector('dialog:modal') === null;

/**
 * Retient le focus dans la fenetre. `first`: l'element a viser a l'ouverture (par defaut le premier de la
 * fenetre; null pour ne pas deplacer le focus tout de suite). `close`: ferme la fenetre au retour du navigateur.
 * Rend la fonction a appeler a la fermeture.
 */
export function holdFocus(dialog, first, close) {
    const entry = { dialog, opener: document.activeElement, close };
    if (open.length === 0) document.addEventListener('keydown', onKey, true);
    open.push(entry);
    settle();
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
        settle();
        if (open.length === 0) document.removeEventListener('keydown', onKey, true);
        if (entry.opener && entry.opener.focus && document.contains(entry.opener)) entry.opener.focus();
    };
}
