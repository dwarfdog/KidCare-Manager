// Textes visibles d'une zone sous le contraste de 4,5 (fonds transparents superposes): [] quand tout se lit.
const contrasts = (page, selector) => page.evaluate((zone) => {
    const parse = (value) => { const n = value.match(/[\d.]+/g).map(Number); return [n[0], n[1], n[2], n[3] === undefined ? 1 : n[3]]; };
    const over = (top, under) => [0, 1, 2].map((i) => top[i] * top[3] + under[i] * (1 - top[3]));
    const light = (rgb) => rgb.map((v) => v / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)).reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
    const seen = new Map();
    document.querySelectorAll(zone + ', ' + zone + ' *').forEach((element) => {
        const text = [...element.childNodes].filter((node) => node.nodeType === 3).map((node) => node.textContent.trim()).join(' ').trim();
        if (!text || !element.checkVisibility() || element.closest('.sr-only, button:disabled')) return;
        const layers = [];
        for (let up = element; up; up = up.parentElement) {
            const style = getComputedStyle(up);
            if (style.backgroundImage !== 'none') return;
            layers.push(parse(style.backgroundColor));
            if (layers[layers.length - 1][3] === 1) break;
        }
        let ground = [255, 255, 255];
        layers.reverse().forEach((layer) => { ground = over(layer, ground); });
        const [a, b] = [light(over(parse(getComputedStyle(element).color), ground)), light(ground)];
        const ratio = (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        if (ratio < 4.5) seen.set(element.className + '', ratio.toFixed(2) + ' ' + text.slice(0, 40));
    });
    return [...seen.entries()].map(([name, value]) => value + ' [' + name.slice(0, 80) + ']');
}, selector);

module.exports = { contrasts };
