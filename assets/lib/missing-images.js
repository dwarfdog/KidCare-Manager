// Image d'article servie par un site exterieur (referrerpolicy="no-referrer") et injoignable: un panier prend sa place,
// comme pour un article sans image, au lieu de l'icone d'image cassee du navigateur. Au retour du reseau, elle est
// redemandee. Une photo de ticket ou d'etiquette n'est pas concernee: son texte de remplacement dit ce qu'elle est.
const BASKET = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" viewBox="-14 -14 52 52" width="52" height="52" fill="none" stroke="#94a3b8" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9h18l-2 11H5zM8 9l3-6M16 9l-3-6M9 13v3M12 13v3M15 13v3"/></svg>');
const EXTERNAL = 'img[referrerpolicy="no-referrer"]';

const replace = (image) => {
    if (image.src === BASKET) return;
    image.dataset.imageMissing = '';
    image.dataset.imageSource = image.src;
    image.src = BASKET;
};

document.addEventListener('error', (event) => {
    if (event.target instanceof HTMLImageElement && event.target.matches(EXTERNAL)) replace(event.target);
}, true);
document.addEventListener('load', (event) => {
    if (event.target instanceof HTMLImageElement && 'imageMissing' in event.target.dataset && event.target.src !== BASKET) {
        delete event.target.dataset.imageMissing;
        delete event.target.dataset.imageSource;
    }
}, true);
window.addEventListener('online', () => document.querySelectorAll('img[data-image-missing]').forEach((image) => { image.src = image.dataset.imageSource; }));
// Images deja en echec avant le chargement de ce script.
document.querySelectorAll(EXTERNAL).forEach((image) => { if (image.complete && image.getAttribute('src') && image.naturalWidth === 0) replace(image); });
