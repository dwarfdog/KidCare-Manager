const { expect } = require('@playwright/test');

// Cibles visibles qui ne repondent pas sur 44 x 44 px. `within`: seulement dans cette zone (un menu ouvert cache ce qui
// est dessous). Une case compte avec son libelle; un lien au milieu d'une phrase est admis (WCAG 2.5.8). Une cible plus
// petite passe si, a 21 px de son centre, le doigt tombe encore sur elle: une voisine qui prendrait sa place est donc
// vue aussi.
const small = (page, within = null) => page.evaluate((within) => {
    const controls = 'a[href], button, summary, select, textarea, input:not([type="hidden"]), [role="button"], [role="tab"], [role="option"], [role="menuitem"], [tabindex="0"][data-tippy-content]';
    const dialog = [...document.querySelectorAll('[role="dialog"], dialog[open]')].filter((one) => one.checkVisibility() && getComputedStyle(one).position === 'fixed' && one.getBoundingClientRect().width > 0).pop();
    const wide = (box) => box.width >= 43.5 && box.height >= 43.5;
    const inSentence = (link) => {
        if (link.tagName !== 'A' || getComputedStyle(link).display !== 'inline') return false;
        let block = link.parentElement;
        while (getComputedStyle(block).display === 'inline') block = block.parentElement;
        return [...block.childNodes].filter((node) => !node.contains(link) && (node.nodeType === 3 || (node.nodeType === 1 && getComputedStyle(node).display === 'inline')))
            .map((node) => node.textContent.trim()).join('').length > 2;
    };
    // Chaque cible est amenee a l'ecran pour la mesure: les rangees qui defilent sont remises en place a la fin.
    const rows = [...document.querySelectorAll('*')].filter((one) => one.scrollWidth > one.clientWidth && ['auto', 'scroll'].includes(getComputedStyle(one).overflowX)).map((one) => [one, one.scrollLeft]);
    const found = [];
    for (const element of (within ? document.querySelector(within) : dialog || document).querySelectorAll(controls)) {
        // Une cible fermee au doigt (« .tap-none ») laisse l'appui a la case qui l'entoure.
        if (getComputedStyle(element).pointerEvents === 'none' || element.disabled || element.closest('.sr-only, [aria-hidden="true"]') || !element.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true })) continue;
        const box = element.getBoundingClientRect();
        if (box.width <= 1 || box.height <= 1 || wide(box) || inSentence(element)) continue;
        const label = ['checkbox', 'radio'].includes(element.type) && element.labels[0];
        if (label && wide(label.getBoundingClientRect())) continue;
        element.scrollIntoView({ block: 'center', inline: 'nearest' });
        const zone = (label || element).getClientRects()[0];
        const [x, y] = [zone.x + zone.width / 2, zone.y + zone.height / 2];
        const mine = (dx, dy) => { const hit = document.elementFromPoint(x + dx, y + dy); return hit !== null && (element.contains(hit) || (label && label.contains(hit))); };
        if ((zone.height >= 43.5 || (mine(0, -21) && mine(0, 21))) && (zone.width >= 43.5 || (mine(-21, 0) && mine(21, 0)))) continue;
        found.push(element.tagName.toLowerCase() + ' « ' + (element.getAttribute('aria-label') || element.innerText || element.name || '').trim().replace(/\s+/g, ' ').slice(0, 50) + ' » ' + Math.round(box.width) + ' x ' + Math.round(box.height) + ' [' + String(element.className).slice(0, 90) + ']');
    }
    rows.forEach(([row, left]) => { row.scrollLeft = left; });
    return found;
}, within);
// Defauts de mise en page qu'aucune mesure de cible ne voit, dans la fenetre ouverte ou la page: texte coupe sans
// « … », compte colle au mot qui le precede, bouton ou lien hors de son cadre, texte plus large que son bouton ou que
// sa cellule, rubrique ou onglet courant hors de l'ecran dans une rangee qui defile.
const flaws = (page) => page.evaluate(() => {
    const found = new Set();
    const shown = (one) => one.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) && !one.closest('.sr-only, select, textarea, script, style, svg, canvas, .fc');
    const say = (what, one, text) => found.add(what + ' : « ' + (text || one.textContent).trim().replace(/\s+/g, ' ').slice(0, 60) + ' » [' + one.tagName.toLowerCase() + ' ' + String(one.className).slice(0, 70) + ']');
    const inner = (one) => {
        const [box, style] = [one.getBoundingClientRect(), getComputedStyle(one)];
        const px = (name) => parseFloat(style[name]) || 0;
        return { left: box.left + px('borderLeftWidth') + px('paddingLeft'), right: box.right - px('borderRightWidth') - px('paddingRight'), edge: box.right - px('borderRightWidth') };
    };
    const rects = (node) => { const range = document.createRange(); range.selectNodeContents(node); return [...range.getClientRects()].filter((box) => box.width > 0); };
    const root = [...document.querySelectorAll('[role="dialog"], dialog[open]')].filter((one) => one.checkVisibility() && getComputedStyle(one).position === 'fixed' && one.getBoundingClientRect().width > 0).pop() || document.body;

    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        const text = walker.currentNode;
        if (!text.data.trim() || !shown(text.parentElement)) continue;
        const right = Math.max(...rects(text).map((box) => box.right));
        // « … » n'apparait que si le texte est en ligne, directement dans l'element qui coupe.
        let inline = true;
        for (let up = text.parentElement; up && up !== document.body; up = up.parentElement) {
            const style = getComputedStyle(up);
            if (['auto', 'scroll'].includes(style.overflowX)) break;
            if (['hidden', 'clip'].includes(style.overflowX) && up.clientWidth > 1) {
                if (right > inner(up).edge + 1.5 && !(inline && style.textOverflow === 'ellipsis')) say('texte coupé sans « … »', up, text.data);
                break;
            }
            if (up.matches('button, .btn') && right > inner(up).right + 1.5) { say('texte plus large que son bouton', up); break; }
            if (up.matches('td, th')) { if (right > up.getBoundingClientRect().right + 1.5) say('texte plus large que sa cellule', up); break; }
            if (['absolute', 'fixed'].includes(style.position)) break;
            if (style.display !== 'inline') inline = false;
        }
    }
    for (const one of root.querySelectorAll('*')) {
        const style = getComputedStyle(one);
        if (!['flex', 'inline-flex'].includes(style.display) || !shown(one)) continue;
        const nodes = [...one.childNodes].filter((node) => (node.nodeType === 3 ? node.data.trim() : node.nodeType === 1 && node.textContent.trim() && shown(node)));
        nodes.slice(1).forEach((node, index) => {
            const before = nodes[index];
            const spaced = (before.nodeType === 3 && /\s$/.test(before.data)) || (node.nodeType === 3 && /^\s/.test(node.data));
            const [a, b] = [rects(before).pop(), rects(node)[0]];
            if (spaced && a && b && Math.abs(a.top + a.height / 2 - b.top - b.height / 2) < 8 && Math.abs(b.left - a.right) < 1) say('mots collés', one);
        });
    }
    for (const one of root.querySelectorAll('a[href], button, input:not([type="hidden"]), select, summary')) {
        if (!shown(one) && one.tagName !== 'SELECT') continue;
        const box = one.getBoundingClientRect();
        if (box.width <= 1) continue;
        for (let up = one.parentElement; up && up !== document.body; up = up.parentElement) {
            const style = getComputedStyle(up);
            if (style.overflowX !== 'visible' || ['absolute', 'fixed'].includes(style.position) || getComputedStyle(one).position === 'absolute') break;
            if (up.matches('ul, ol, .card') && style.display !== 'inline' && box.right > up.getBoundingClientRect().right + 1.5) { say('hors de son cadre', one); break; }
        }
    }
    for (const one of root.querySelectorAll('[aria-current]:not([aria-current="false"]), [role="tab"][aria-selected="true"]')) {
        if (!shown(one)) continue;
        for (let up = one.parentElement; up && up !== document.body; up = up.parentElement) {
            if (!['auto', 'scroll'].includes(getComputedStyle(up).overflowX) || up.scrollWidth <= up.clientWidth) continue;
            const [box, row] = [one.getBoundingClientRect(), up.getBoundingClientRect()];
            if (box.left < row.left - 1 || box.right > row.right + 1) say('rubrique courante hors de l\'écran', one);
            break;
        }
    }
    return [...found];
});
const check = async (page, name, within = null) => {
    await page.waitForTimeout(300);
    expect.soft(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), name + ' : débordement en px').toBeLessThanOrEqual(0);
    // Avant les cibles: leur mesure fait defiler la page et les rangees.
    expect.soft(await flaws(page), name + ' : mise en page').toEqual([]);
    expect.soft(await small(page, within), name + ' : cibles sous 44 px').toEqual([]);
};

// Texte agrandi dans les reglages du navigateur: la taille de police par defaut passe de 16 px a `percent` %. Comme
// dans un vrai navigateur, les « rem » et les requetes de media en « em » suivent.
const enlarge = async (page, percent) => {
    const session = await page.context().newCDPSession(page);
    await session.send('Page.setFontSizes', { fontSizes: { standard: Math.round(16 * percent / 100), fixed: Math.round(13 * percent / 100) } });
};
// Textes qui passent le bord droit de l'ecran sans zone qui defile, mots courants coupes par un retour a la ligne, et
// commandes des barres qui se couvrent.
const covered = (page) => page.evaluate(() => {
    const shown = (one) => one.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }) && !one.closest('.sr-only, [aria-hidden="true"]') && one.getBoundingClientRect().width > 1;
    const name = (one) => '« ' + (one.getAttribute('aria-label') || one.innerText || one.name || '').trim().replace(/\s+/g, ' ').slice(0, 40) + ' »';
    const found = [];
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        const one = walker.currentNode.parentElement;
        if (!walker.currentNode.data.trim() || !shown(one) || one.closest('.sr-only, select, textarea, script, style, svg')) continue;
        const range = document.createRange();
        // Une adresse ou un identifiant (chasse fixe) se coupe n'importe ou.
        if (!one.closest('code, .font-mono')) for (const word of walker.currentNode.data.matchAll(/\p{L}{3,12}/gu)) {
            range.setStart(walker.currentNode, word.index);
            range.setEnd(walker.currentNode, word.index + word[0].length);
            const lines = [...range.getClientRects()].filter((box) => box.width > 0);
            if (lines.some((box) => box.top >= lines[0].bottom - 2)) found.push('mot coupé : « ' + word[0] + ' » [' + String(one.className).slice(0, 60) + ']');
        }
        range.selectNodeContents(walker.currentNode);
        if (Math.max(...[...range.getClientRects()].map((box) => box.right)) <= window.innerWidth + 1) continue;
        let inside = false;
        for (let up = one; up && up !== document.body; up = up.parentElement) inside ||= getComputedStyle(up).overflowX !== 'visible';
        if (!inside) found.push('hors de l\'écran : « ' + walker.currentNode.data.trim().slice(0, 40) + ' » [' + String(one.className).slice(0, 60) + ']');
    }
    for (const bar of document.querySelectorAll('.app-topbar, .app-bottom-bar, main [role="group"]')) {
        const parts = [...bar.querySelectorAll('a[href], button, .app-logo-mark')].filter((one) => one.matches('.app-logo-mark') ? one.getClientRects().length : shown(one));
        parts.forEach((one, index) => parts.slice(index + 1).filter((other) => !one.contains(other) && !other.contains(one)).forEach((other) => {
            const [a, b] = [one.getBoundingClientRect(), other.getBoundingClientRect()];
            if (Math.min(a.right, b.right) - Math.max(a.left, b.left) > 2 && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 2) found.push(name(one) + ' et ' + name(other) + ' se couvrent');
        }));
    }
    return [...new Set(found)];
});

module.exports = { small, flaws, check, covered, enlarge };
