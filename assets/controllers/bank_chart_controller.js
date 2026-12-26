/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { EUROS } from '../lib/money-text';

// Donut des depenses par categorie: couleurs des categories, total au centre,
// tooltips avec montant et pourcentage. La legende est rendue en HTML par le template.
export default class extends Controller {
    static targets = ['canvas'];
    static values = {
        type: { type: String, default: 'doughnut' },
        unit: { type: String, default: 'eur' },
        caption: { type: String, default: 'dépenses ce mois' },
        labels: Array,
        values: Array,
        colors: Array,
    };

    async connect() {
        if (!this.hasCanvasTarget || this.valuesValue.length === 0) {
            return;
        }

        const turn = this.turn = (this.turn || 0) + 1;
        const { default: Chart } = await import('chart.js/auto');
        // Le graphique a pu quitter la page pendant le chargement.
        if (turn !== this.turn) return;

        if (this.typeValue === 'line') {
            this.renderLine(Chart);
            return;
        }

        this.renderDoughnut(Chart);
    }

    renderLine(Chart) {
        const format = this.formatter();
        // Courbe et reperes changent de palier sur fond sombre, pour rester lisibles.
        const ink = (dark) => (dark
            ? { line: '#928cf8', grid: '#263450', tick: '#8e9db3', tooltip: '#020617' }
            : { line: '#5e55e3', grid: '#e2e8f0', tick: '#64748b', tooltip: '#0f172a' });
        const paint = (dark) => {
            const colors = ink(dark);
            const dataset = this.chart.data.datasets[0];
            dataset.borderColor = colors.line;
            dataset.backgroundColor = colors.line;
            this.chart.options.plugins.tooltip.backgroundColor = colors.tooltip;
            this.chart.options.scales.x.ticks.color = colors.tick;
            this.chart.options.scales.y.ticks.color = colors.tick;
            this.chart.options.scales.y.grid.color = colors.grid;
            this.chart.options.scales.x.border.color = colors.grid;
        };
        this.onThemeChange = (event) => {
            if (this.chart) {
                paint(event.detail.dark);
                this.chart.update();
            }
        };
        window.addEventListener('theme:change', this.onThemeChange);
        this.chart = new Chart(this.canvasTarget, {
            type: 'line',
            data: {
                labels: this.labelsValue,
                datasets: [{
                    data: this.valuesValue,
                    borderWidth: 2,
                    pointRadius: 4,
                    tension: 0.25,
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: { callbacks: { label: (context) => format(context.parsed.y) } },
                },
                scales: {
                    x: { grid: { display: false }, ticks: {}, border: {} },
                    y: { grid: {}, ticks: { callback: (value) => format(value) }, border: { display: false } },
                },
            },
        });
        paint(document.documentElement.dataset.theme === 'dark');
        this.chart.update();
    }

    formatter() {
        if (this.unitValue === 'hours') {
            const hours = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 2 });
            return (value) => `${hours.format(value)} h`;
        }

        const euro = EUROS;
        return (value) => euro.format(value);
    }

    renderDoughnut(Chart) {
        const euro = EUROS;
        const total = this.valuesValue.reduce((sum, value) => sum + value, 0);
        const colors = this.colorsValue.length === this.valuesValue.length
            ? this.colorsValue
            : ['#0f766e', '#2563eb', '#ea580c', '#9333ea', '#dc2626', '#64748b', '#16a34a', '#db2777'];

        const caption = this.captionValue;
        const centerTotal = {
            id: 'centerTotal',
            afterDraw(chart) {
                const { ctx, chartArea } = chart;
                const x = (chartArea.left + chartArea.right) / 2;
                const y = (chartArea.top + chartArea.bottom) / 2;
                ctx.save();
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                ctx.font = '600 16px ui-sans-serif, system-ui, sans-serif';
                const dark = document.documentElement.dataset.theme === 'dark';
                ctx.fillStyle = dark ? '#f1f5f9' : '#0f172a';
                ctx.fillText(euro.format(total), x, y - 9);
                ctx.font = '400 11px ui-sans-serif, system-ui, sans-serif';
                ctx.fillStyle = dark ? '#8e9db3' : '#64748b';
                ctx.fillText(caption, x, y + 10);
                ctx.restore();
            },
        };

        this.chart = new Chart(this.canvasTarget, {
            type: 'doughnut',
            data: {
                labels: this.labelsValue,
                datasets: [{
                    data: this.valuesValue,
                    backgroundColor: colors,
                    borderColor: document.documentElement.dataset.theme === 'dark' ? '#131c2e' : '#ffffff',
                    borderWidth: 2,
                    hoverOffset: 8,
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '68%',
                layout: { padding: 8 },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label(context) {
                                const percent = total > 0 ? Math.round((context.parsed / total) * 1000) / 10 : 0;
                                return `${context.label} : ${euro.format(context.parsed)} (${percent} %)`;
                            },
                        },
                    },
                },
            },
            plugins: [centerTotal],
        });
        // Le contour des parts reprend la couleur de la carte: il suit le changement de theme.
        this.onThemeChange = (event) => {
            if (this.chart) {
                this.chart.data.datasets[0].borderColor = event.detail.dark ? '#131c2e' : '#ffffff';
                this.chart.update();
            }
        };
        window.addEventListener('theme:change', this.onThemeChange);
    }

    disconnect() {
        this.turn = (this.turn || 0) + 1;
        if (this.onThemeChange) {
            window.removeEventListener('theme:change', this.onThemeChange);
        }
        if (this.chart) {
            this.chart.destroy();
        }
    }
}
