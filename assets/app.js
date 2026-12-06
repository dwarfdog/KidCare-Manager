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

import './bootstrap.js';

// Barre laterale: un groupe de rubriques replie le reste d'une page a l'autre (cookie lu par le serveur, sans eclair).
document.addEventListener('toggle', (event) => {
    const group = event.target instanceof HTMLDetailsElement ? event.target.dataset.navGroup : null;
    if (!group) {
        return;
    }
    const match = document.cookie.match(/(?:^|; )nav_closed=([^;]*)/);
    const closed = new Set((match ? decodeURIComponent(match[1]) : '').split(',').filter(Boolean));
    if (event.target.open) {
        closed.delete(group);
    } else {
        closed.add(group);
    }
    document.cookie = 'nav_closed=' + encodeURIComponent([...closed].join(',')) + '; path=/; max-age=31536000; SameSite=Lax';
}, true);

// Un tableau qui defile de cote sans rien de focalisable doit pouvoir defiler au clavier (WCAG 2.1.1):
// on le rend focalisable et on le nomme d'apres sa legende ou le titre qui le precede.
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
let scrollablesTimer = null;
window.addEventListener('resize', () => {
    window.clearTimeout(scrollablesTimer);
    scrollablesTimer = window.setTimeout(makeScrollablesFocusable, 300);
});
/*
 * Welcome to your app's main JavaScript file!
 *
 * We recommend including the built version of this JavaScript file
 * (and its CSS file) in your base layout (base.html.twig).
 */

// any CSS you import will output into a single css file (app.css in this case)
import '@fontsource-variable/inter/wght.css';
import './styles/app.css';
import './styles/theme-dark.css';
import './styles/bank-print.css';
import './styles/space-general.css';
import './styles/space-nanny.css';
import './styles/space-bank.css';
import './styles/space-courses.css';

import '@fortawesome/fontawesome-free/css/all.min.css';
