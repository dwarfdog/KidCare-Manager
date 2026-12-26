import Alpine from 'alpinejs';
import collapse from '@alpinejs/collapse'

Alpine.plugin(collapse);
window.Alpine = Alpine;

// Composants Alpine nommes: chacun n'est charge que sur une page qui le porte (la preparation des courses
// embarque la recherche et la file hors ligne, inutiles ailleurs). Alpine demarre une fois ceux de la page
// enregistres. Le script est differe: la page est deja lue quand ce code s'execute.
const components = [
    ['courseShop', () => import('./alpine/course_shop.js')],
    ['courseCompare', () => import('./alpine/course_compare.js')],
    ['presetTable', () => import('./alpine/kidcare_templates.js')],
    ['templateWeek', () => import('./alpine/kidcare_templates.js')],
];
Promise.all(components
    .filter(([name]) => document.querySelector(`[x-data^="${name}"]`))
    .map(([, load]) => load()))
    .catch((error) => console.error(error))
    .finally(() => Alpine.start());

import './lib/refused-form.js';
import './bootstrap.js';
import './lib/missing-images.js';
import './lib/form_pack.js';
import './lib/focus-clear.js';

// Barre laterale: un groupe de rubriques replie le reste d'une page a l'autre (cookie lu par le serveur, sans eclair).
// L'appui, pas « toggle »: cet evenement part aussi a l'affichage du groupe de la rubrique courante, toujours ouvert.
document.addEventListener('click', (event) => {
    const details = event.target.closest?.('[data-nav-group] > summary')?.parentElement;
    const group = details?.dataset.navGroup;
    if (!group) {
        return;
    }
    const match = document.cookie.match(/(?:^|; )nav_closed=([^;]*)/);
    const closed = new Set((match ? decodeURIComponent(match[1]) : '').split(',').filter(Boolean));
    if (details.open) {
        closed.add(group);
    } else {
        closed.delete(group);
    }
    document.cookie = 'nav_closed=' + encodeURIComponent([...closed].join(',')) + '; path=/; max-age=31536000; SameSite=Lax';
});

// Un tableau qui defile de cote sans rien de focalisable doit pouvoir defiler au clavier (WCAG 2.1.1): il est rendu
// focalisable et nomme d'apres sa legende ou le titre qui le precede.
const makeScrollablesFocusable = () => {
    document.querySelectorAll('.overflow-x-auto, .overflow-auto').forEach((zone) => {
        const scrolls = zone.scrollWidth > zone.clientWidth + 1 || zone.scrollHeight > zone.clientHeight + 1;
        if (zone.hasAttribute('tabindex') || !scrolls
            || zone.querySelector('a[href], button, input, select, textarea, [tabindex]')) {
            return;
        }
        zone.tabIndex = 0;
        if (!zone.hasAttribute('aria-label') && !zone.hasAttribute('aria-labelledby')) {
            const caption = zone.querySelector('caption')?.textContent
                || zone.closest('section, .card, [class*="rounded-lg"]')?.querySelector('h2, h3')?.textContent;
            zone.setAttribute('role', 'region');
            zone.setAttribute('aria-label', (caption ? caption.trim() + ' : ' : '') + 'tableau défilant');
        }
    });
};
window.addEventListener('load', makeScrollablesFocusable);
// Fenetre native ouverte (recherche rapide, menu du telephone): Echap ne ferme qu'elle, pas le menu ni la fenetre de
// dessous, qui l'ecoutent sur la fenetre du navigateur.
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && document.querySelector('dialog:modal')) event.stopPropagation();
});
let scrollablesTimer = null;
window.addEventListener('resize', () => {
    window.clearTimeout(scrollablesTimer);
    scrollablesTimer = window.setTimeout(makeScrollablesFocusable, 300);
});
/*
 * Point d'entree JavaScript de l'application. Le fichier compile et sa feuille de style sont inclus par le gabarit de
 * base (base.html.twig).
 */

// Les feuilles de style importees ici sont reunies dans un seul fichier (app.css).
import '@fontsource-variable/inter/wght.css';
import './styles/app.css';
import './styles/theme-dark.css';
import './styles/bank-print.css';
import './styles/shop-print.css';
import './styles/space-general.css';
import './styles/space-nanny.css';
import './styles/space-bank.css';
import './styles/space-courses.css';

import '@fortawesome/fontawesome-free/css/all.min.css';
