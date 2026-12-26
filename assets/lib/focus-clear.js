// Un champ ou un bouton qui recoit le focus n'est jamais laisse sous une barre collee (barre du haut, totaux d'un
// ticket, « Enregistrer » en bas d'une liste, barre du bas du telephone): la page defile juste ce qu'il faut. Le
// navigateur, lui, tient pour visible un element de l'ecran que cette barre recouvre.
const GAP = 8;

// Place prise par la barre collee ou fixe posee sur ce point de l'element (une pastille peut la depasser), ou null.
const barOver = (element, x, y) => {
    const top = document.elementFromPoint(x, y);
    if (!top || element.contains(top) || top.contains(element)) return null;
    for (let bar = top; bar && bar !== document.body; bar = bar.parentElement) {
        if (bar.contains(element) || bar.matches('.notyf, [data-tippy-root]')) return null;
        if (['sticky', 'fixed'].includes(getComputedStyle(bar).position)) {
            const boxes = [bar.getBoundingClientRect(), top.getBoundingClientRect()];
            return { top: Math.min(...boxes.map((box) => box.top)), bottom: Math.max(...boxes.map((box) => box.bottom)) };
        }
    }
    return null;
};

const scrollerOf = (element) => {
    for (let up = element.parentElement; up && up !== document.body; up = up.parentElement) {
        if (up.scrollHeight > up.clientHeight + 1 && ['auto', 'scroll'].includes(getComputedStyle(up).overflowY)) return up;
    }
    return document.scrollingElement;
};

export function clearOfBars(focused) {
    // Case dessinee par son libelle: c'est lui qui se voit.
    const label = focused.getBoundingClientRect().width <= 1 ? focused.closest('label') || focused.labels?.[0] : null;
    const element = label || focused;
    const scroller = scrollerOf(element);
    const zone = scroller === document.scrollingElement ? { top: 0, height: window.innerHeight } : scroller.getBoundingClientRect();
    // Plusieurs barres peuvent s'empiler en bas (totaux, puis barre du telephone). Une cible plus haute que la place
    // libre s'arrete sous la barre du haut: son debut se voit.
    let raised = false;
    for (let pass = 0; pass < 5; ++pass) {
        const box = element.getBoundingClientRect();
        const x = box.left + box.width / 2;
        const cover = [box.top + 2, box.top + box.height / 2, box.bottom - 2].map((y) => barOver(element, x, y)).find(Boolean);
        if (!cover) return;
        const above = (cover.top + cover.bottom) / 2 < zone.top + zone.height / 2;
        if (!above && raised) return;
        raised = above;
        scroller.scrollBy({ top: above ? box.top - cover.bottom - GAP : box.bottom - cover.top + GAP, behavior: 'instant' });
    }
}

// Au doigt et au stylet, le focus n'arrive qu'apres le relachement, juste avant le clic: l'appui dure jusqu'au clic, ou ce
// delai quand aucun clic ne suit.
const TOUCH_FOCUS_DELAY = 500;
let pressed = false;
let clicked = false;
let releasing = 0;
const release = () => {
    clearTimeout(releasing);
    pressed = false;
};
document.addEventListener('pointerdown', () => {
    clearTimeout(releasing);
    pressed = true;
}, true);
document.addEventListener('pointerup', (event) => {
    if (event.pointerType === 'mouse') release();
    else releasing = setTimeout(release, TOUCH_FOCUS_DELAY);
}, true);
document.addEventListener('pointercancel', release, true);
// Le clic suit le relachement: un focus pose par son traitement est encore celui d'un appui. Un clic du clavier (detail 0)
// n'en est pas un. Un champ refuse a l'envoi fait exception: il est ailleurs que sous le doigt.
document.addEventListener('click', (event) => {
    if (event.detail === 0) return;
    release();
    clicked = true;
    setTimeout(() => { clicked = false; }, 0);
}, true);
document.addEventListener('focusin', (event) => {
    // Element touche ou clique: il est deja sous le doigt, la page ne doit pas bouger.
    if (pressed || !(event.target instanceof HTMLElement) || (clicked && !event.target.matches(':invalid, [aria-invalid="true"]'))) return;
    // Apres le defilement du navigateur, qui suit l'arrivee du focus.
    window.requestAnimationFrame(() => { if (document.activeElement === event.target) clearOfBars(event.target); });
});
