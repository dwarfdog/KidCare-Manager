import Alpine from 'alpinejs';
import collapse from '@alpinejs/collapse'
// Composants Alpine nommes (enregistres avant Alpine.start(), les imports etant evalues d'abord).
import './alpine/kidcare_templates.js';
import './alpine/course_shop.js';
import './alpine/course_compare.js';

Alpine.plugin(collapse);
window.Alpine = Alpine;
Alpine.start();

import './bootstrap.js';
/*
 * Welcome to your app's main JavaScript file!
 *
 * We recommend including the built version of this JavaScript file
 * (and its CSS file) in your base layout (base.html.twig).
 */

// any CSS you import will output into a single css file (app.css in this case)
import './styles/app.css';
import './styles/theme-dark.css';
import './styles/bank-print.css';

import '@fortawesome/fontawesome-free/css/all.min.css';
