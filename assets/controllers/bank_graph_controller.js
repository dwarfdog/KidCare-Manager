/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { COMPACT_EUROS, EUROS, WHOLE_EUROS } from '../lib/money-text';

/*
 * Graphique generique du module Bank (barres, barres empilees, courbes), pilote par une configuration JSON:
 *   { type: 'bar' | 'line', labels: [...], datasets: [{ label, data, color, kind?: 'line', dashed?: true }],
 *     stacked?: bool, horizontal?: bool, area?: bool, partialLast?: bool, markers?: [{ index, label }] }
 *
 * Regles d'affichage: un seul axe de valeurs (en euros), legende presente des qu'il y a deux series, info-bulle au
 * survol, grille discrete. Le dernier point "partiel" (periode en cours) est attenue.
 *
 * Theme sombre: les couleurs de serie connues sont remplacees par leur equivalent valide sur fond sombre (meme teinte,
 * autre palier); les couleurs personnalisees (categories) sont gardees telles quelles.
 */
const DARK_SERIES = {
    '#257de0': '#338ced', // Bleu: revenus, periode etudiee.
    '#f47230': '#e76624', // Orange: depenses.
    '#334155': '#cbd5e1', // Encre neutre: resultat.
    '#9dc8f7': '#d28e05', // Periode de reference.
    '#94a3b8': '#7486a8', // "Autres".
};
const INK = {
    light: { surface: '#ffffff', grid: '#e2e8f0', axis: '#cbd5e1', tick: '#64748b', legend: '#334155', tooltip: '#0f172a' },
    dark: { surface: '#131c2e', grid: '#263450', axis: '#34435f', tick: '#8e9db3', legend: '#cbd5e1', tooltip: '#020617' },
};
export default class extends Controller {
    static targets = ['canvas'];
    static values = { config: Object };

    connect() {
        this.onThemeChange = () => this.render();
        window.addEventListener('theme:change', this.onThemeChange);
        this.render();
    }

    async render() {
        const dark = document.documentElement.dataset.theme === 'dark';
        const ink = dark ? INK.dark : INK.light;
        const config = JSON.parse(JSON.stringify(this.configValue));
        (config.datasets || []).forEach((dataset) => {
            dataset.color = dark ? (DARK_SERIES[String(dataset.color).toLowerCase()] || dataset.color) : dataset.color;
        });
        if (!this.hasCanvasTarget || !config.datasets || config.datasets.length === 0) {
            return;
        }

        // Seul le dernier dessin demande aboutit: un autre a pu partir, ou le graphique quitter la page, pendant le
        // chargement.
        const turn = this.turn = (this.turn || 0) + 1;
        const { default: Chart } = await import('chart.js/auto');
        if (turn !== this.turn) return;
        if (this.chart) {
            this.chart.destroy();
            this.chart = null;
        }
        // Un montant arrondi a zero s'ecrit "0 €" et jamais "-0 €" (valeur negative infime, ex. -0,0004).
        const unsigned = (formatter, tolerance) => ({ format: (value) => formatter.format(Math.abs(value) < tolerance ? 0 : value) });
        const euro = unsigned(EUROS, 0.005);
        const compact = unsigned(COMPACT_EUROS, 0.05);
        const whole = unsigned(WHOLE_EUROS, 0.5);
        // Un axe qui reste sous 10 000 euros s'ecrit en euros entiers: abrege, il repeterait "1 k", "1 k".
        // Au-dela, tout l'axe est abrege, avec une decimale pour distinguer 2 k de 2,5 k.
        const tick = (value, index, ticks) => (ticks.some((item) => Math.abs(item.value) >= 10000) ? compact.format(value) : whole.format(value));
        const lastIndex = config.labels.length - 1;
        const horizontal = config.horizontal === true;
        const surface = ink.surface;

        const datasets = config.datasets.map((dataset, position) => {
            const isLine = (dataset.kind || config.type) === 'line';
            const faded = this.fade(dataset.color, 0.4);
            if (isLine) {
                return {
                    type: 'line',
                    label: dataset.label,
                    data: dataset.data,
                    borderColor: dataset.color,
                    backgroundColor: config.area && position === 0 ? this.fade(dataset.color, 0.12) : dataset.color,
                    fill: config.area === true && position === 0 ? 'origin' : false,
                    borderWidth: 2,
                    borderDash: dataset.dashed ? [6, 4] : [],
                    tension: 0.25,
                    pointRadius: config.labels.length > 36 ? 0 : 3,
                    pointHoverRadius: 5,
                    pointBackgroundColor: dataset.color,
                    pointBorderColor: surface,
                    pointBorderWidth: 2,
                    order: 0,
                    segment: config.partialLast ? { borderDash: (context) => (context.p1DataIndex === lastIndex ? [4, 4] : undefined) } : undefined,
                };
            }

            return {
                type: 'bar',
                label: dataset.label,
                data: dataset.data,
                backgroundColor: dataset.data.map((value, index) => (config.partialLast && index === lastIndex ? faded : dataset.color)),
                borderColor: surface,
                borderWidth: config.stacked ? { top: 2, right: 0, bottom: 0, left: 0 } : 0,
                borderRadius: config.stacked ? 0 : 4,
                maxBarThickness: 44,
                categoryPercentage: 0.7,
                barPercentage: 0.9,
                order: 1,
            };
        });

        const valueAxis = {
            stacked: config.stacked === true,
            grid: { color: ink.grid },
            border: { display: false },
            ticks: { color: ink.tick, callback: tick },
        };
        const categoryAxis = {
            stacked: config.stacked === true,
            grid: { display: false },
            border: { color: ink.axis },
            ticks: { color: ink.tick, maxRotation: 0, autoSkip: true, autoSkipPadding: 12 },
        };

        const partialNote = config.partialLast ? ' (période en cours, incomplète)' : '';
        this.chart = new Chart(this.canvasTarget, {
            data: { labels: config.labels, datasets },
            options: {
                indexAxis: horizontal ? 'y' : 'x',
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false, axis: horizontal ? 'y' : 'x' },
                scales: horizontal ? { x: valueAxis, y: categoryAxis } : { x: categoryAxis, y: valueAxis },
                plugins: {
                    legend: {
                        display: datasets.length > 1,
                        position: 'bottom',
                        labels: { color: ink.legend, usePointStyle: true, pointStyle: 'rectRounded', boxWidth: 10, boxHeight: 10, padding: 16 },
                    },
                    tooltip: {
                        backgroundColor: ink.tooltip,
                        padding: 10,
                        callbacks: {
                            title: (items) => (items.length && items[0].dataIndex === lastIndex ? items[0].label + partialNote : items[0]?.label ?? ''),
                            label: (context) => {
                                const value = horizontal ? context.parsed.x : context.parsed.y;
                                return ' ' + context.dataset.label + ' : ' + euro.format(value);
                            },
                            footer: (items) => {
                                if (!config.stacked || items.length < 2) {
                                    return '';
                                }
                                const total = items.reduce((sum, item) => sum + (horizontal ? item.parsed.x : item.parsed.y), 0);
                                return 'Total : ' + euro.format(total);
                            },
                        },
                    },
                },
            },
        });
    }

    disconnect() {
        this.turn = (this.turn || 0) + 1;
        window.removeEventListener('theme:change', this.onThemeChange);
        if (this.chart) {
            this.chart.destroy();
            this.chart = null;
        }
    }

    fade(hex, alpha) {
        const value = hex.replace('#', '');
        const red = parseInt(value.substring(0, 2), 16);
        const green = parseInt(value.substring(2, 4), 16);
        const blue = parseInt(value.substring(4, 6), 16);

        return 'rgba(' + red + ', ' + green + ', ' + blue + ', ' + alpha + ')';
    }
}
