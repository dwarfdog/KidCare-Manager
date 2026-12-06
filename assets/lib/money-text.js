// Prix a l'unite, ecrit comme le fait le serveur (App\Service\Course\CourseUnits::unitPrice, filtre Twig
// course_unit_price): « 12,95 € / kg », deux decimales, quatre seulement pour un tout petit prix qui en a
// besoin (prix au gramme), et toujours l'unite en clair (« pièce », jamais « piece »).
// Les deux regles doivent rester identiques: une page ne doit pas ecrire un prix autrement qu'une autre.
const UNIT_LABELS = { piece: 'pièce', kg: 'kg', g: 'g', l: 'l', ml: 'ml' };

export function unitPriceText(price, unit) {
    if (price === null || price === undefined || price === '') return '—';
    const value = Number(price);
    const decimals = Math.abs(value) < 0.1 && Math.abs(Math.round(value * 100) / 100 - value) >= 0.00005 ? 4 : 2;
    const [whole, rest] = Math.abs(value).toFixed(decimals).split('.');
    return (value < 0 ? '-' : '') + whole.replace(/\B(?=(\d{3})+$)/g, ' ') + ',' + rest + ' € / ' + (UNIT_LABELS[unit] || unit);
}
