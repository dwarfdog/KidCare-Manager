/** @type {import('tailwindcss').Config} */
const defaultTheme = require('tailwindcss/defaultTheme');
const plugin = require('tailwindcss/plugin');

// Densite de l'interface: les marges internes et externes moyennes et
// grandes (p-3 a p-12, m-3 a m-12, gap-*, space-*) sont resserrees d'environ 40 % a l'ecran. Les valeurs sont des
// variables CSS definies dans assets/styles/app.css, remises aux valeurs Tailwind d'origine a l'impression.
// Les petites valeurs (0 a 2) et les tailles (w-*, h-*, top-*...) ne changent pas: les zones tactiles gardent leur taille.
// Les ecrans des Courses resserrent encore, en hauteur seulement, les pas 2 a 12: voir postcss.config.js.
const dense = {
  '2': 'var(--sp-2)',
  '2.5': 'var(--sp-2h)',
  '3': 'var(--sp-3)',
  '3.5': 'var(--sp-3h)',
  '4': 'var(--sp-4)',
  '5': 'var(--sp-5)',
  '6': 'var(--sp-6)',
  '7': 'var(--sp-7)',
  '8': 'var(--sp-8)',
  '10': 'var(--sp-10)',
  '12': 'var(--sp-12)',
};

module.exports = {
  content: [
    "./assets/**/*.js",
    "./templates/**/*.html.twig",
    "./src/Form/**/*.php",
    "./src/Twig/**/*.php"
  ],
  theme: {
    // Seuils de largeur en « em »: les memes qu'en pixels a la taille de police ordinaire (640, 768, 1024, 1280, 1536), et
    // un texte agrandi dans le navigateur prend la mise en page plus etroite qui lui laisse la place. Les seuils ecrits a la
    // main dans les styles et les scripts suivent la meme unite.
    screens: { sm: '40em', md: '48em', lg: '64em', xl: '80em', '2xl': '96em' },
    extend: {
      fontFamily: {
        // Inter (variable), servie par l'application: aucun appel a un service de polices.
        sans: ['"Inter Variable"', 'Inter', ...defaultTheme.fontFamily.sans],
      },
      colors: {
        // Couleur principale de l'application (boutons, liens, onglet actif). Texte blanc a partir de 600.
        brand: {
          50: '#f3f3ff',
          100: '#e9e8ff',
          200: '#d5d3fe',
          300: '#b6b2fc',
          400: '#928cf8',
          500: '#736cf0',
          600: '#5e55e3',
          700: '#4f44c9',
          800: '#4038a3',
          900: '#36327f',
          950: '#211e4b',
        },
        // Fond general des pages, legerement teinte pour detacher les cartes blanches.
        // Assez clair pour que le texte secondaire slate-500 garde un contraste AA (4,5:1) posé directement dessus.
        canvas: '#f8f9fb',
      },
      borderRadius: {
        md: '0.5rem',
        lg: '0.75rem',
        xl: '1rem',
      },
      padding: dense,
      margin: dense,
      gap: dense,
      space: dense,
      boxShadow: {
        card: '0 1px 2px rgba(15, 23, 42, .04), 0 1px 3px rgba(15, 23, 42, .06)',
        pop: '0 12px 32px -8px rgba(15, 23, 42, .18), 0 4px 8px -4px rgba(15, 23, 42, .08)',
      },
    },
  },
  plugins: [
    // touch: au doigt (telephone, telephone couche, tablette) ou ecran etroit; meme condition que les cibles de 44 px d'app.css.
    plugin(({ addVariant }) => addVariant('touch', '@media (pointer: coarse), (max-width: 39.99em)')),
  ],
};
