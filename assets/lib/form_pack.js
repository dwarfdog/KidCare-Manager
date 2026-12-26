// PHP ne lit que max_input_vars champs par envoi (1000 par defaut) et ignore la suite. Au-dela de MANY champs, un
// formulaire part donc avec un seul champ, « _packed », qui porte tous les autres; le serveur les remet a leur place
// avant toute action (src/EventSubscriber/WholeFormSubscriber.php). Les fichiers et le jeton restent des champs a part.
const MANY = 200;

document.addEventListener('formdata', (event) => {
    if ((event.target.getAttribute('method') || '').toLowerCase() !== 'post') return;
    const data = event.formData;
    const entries = [...data];
    if (entries.length <= MANY) return;
    const apart = new Set(['_token', ...entries.filter(([, value]) => typeof value !== 'string').map(([name]) => name)]);
    const packed = entries.filter(([name]) => !apart.has(name));
    packed.forEach(([name]) => data.delete(name));
    data.append('_packed', JSON.stringify(packed));
});
