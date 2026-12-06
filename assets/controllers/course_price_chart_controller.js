/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

// Graphique d'évolution du prix d'un produit ou d'un nom usuel (App\Controller\CourseAnalyticsController):
// une courbe par enseigne, un point par achat, sur un axe du temps. Les donnees sont embarquees au
// chargement de la page. Le graphique suit le theme: couleurs et reperes changent de palier sur fond sombre.
//
// Couleurs des enseignes: huit teintes dans un ordre fixe (palette verifiee pour les daltonismes, en clair
// comme en sombre). Le rang d'une enseigne vient du serveur et ne change pas d'un graphique a l'autre; une
// enseigne au-dela du huitieme rang est tracee en gris, en pointilles.
const SERIES = {
    light: ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'],
    dark: ['#338ced', '#e76624', '#00a888', '#d28e05', '#e24d8b', '#0aac23', '#9887ef', '#eb6263'],
};
const INK = {
    light: { surface: '#ffffff', other: '#94a3b8', grid: '#e2e8f0', tick: '#64748b', legend: '#334155', tooltip: '#0f172a' },
    dark: { surface: '#131c2e', other: '#7486a8', grid: '#263450', tick: '#8e9db3', legend: '#cbd5e1', tooltip: '#020617' },
};

export default class extends Controller {
    static targets = ['canvas', 'note'];
    static values = { data: Object };

    connect() {
        this.onThemeChange = () => this.render();
        window.addEventListener('theme:change', this.onThemeChange);
        this.render();
    }

    disconnect() {
        window.removeEventListener('theme:change', this.onThemeChange);
        if (this.chart) {
            this.chart.destroy();
            this.chart = null;
        }
    }

    async render() {
        const data = this.dataValue;
        if (!data || !data.hasData || !this.hasCanvasTarget) return;

        const { default: Chart } = await import('chart.js/auto');
        if (this.chart) {
            this.chart.destroy();
            this.chart = null;
        }
        const dark = document.documentElement.dataset.theme === 'dark';
        const ink = dark ? INK.dark : INK.light;
        const palette = dark ? SERIES.dark : SERIES.light;
        const euro = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' });
        const day = new Intl.DateTimeFormat('fr-FR', { day: '2-digit', month: '2-digit', year: '2-digit' });
        const unit = data.unitLabel || '';
        const several = data.series.length > 1;

        const datasets = data.series.map((serie) => {
            const color = serie.slot >= 0 && serie.slot < palette.length ? palette[serie.slot] : ink.other;
            return {
                label: serie.chain,
                data: serie.points.map((point) => ({ x: point.t, y: point.y, date: point.date, name: point.label })),
                borderColor: color,
                backgroundColor: color,
                borderWidth: 2,
                borderDash: serie.slot < 0 ? [6, 4] : [],
                pointRadius: 4,
                pointHoverRadius: 6,
                // Un anneau de la couleur du fond detache les points qui se recouvrent.
                pointBorderColor: ink.surface,
                pointBorderWidth: 2,
                tension: 0,
            };
        });

        // Avec quatre courbes au plus, le nom de l'enseigne est ecrit au bout de chacune, en plus de la legende.
        const direct = several && data.series.length <= 4;
        const endLabels = {
            id: 'endLabels',
            afterDatasetsDraw: (chart) => {
                if (!direct) return;
                const { ctx, chartArea } = chart;
                const labels = chart.data.datasets.map((dataset, index) => {
                    const meta = chart.getDatasetMeta(index);
                    const last = meta.data[meta.data.length - 1];
                    return last && !meta.hidden ? { text: dataset.label, x: last.x, y: last.y } : null;
                }).filter(Boolean).sort((a, b) => a.y - b.y);
                // Deux noms trop proches sont ecartes de la hauteur d'une ligne.
                for (let i = 1; i < labels.length; i += 1) {
                    if (labels[i].y - labels[i - 1].y < 14) labels[i].y = labels[i - 1].y + 14;
                }
                ctx.save();
                ctx.font = '12px system-ui, sans-serif';
                ctx.fillStyle = ink.legend;
                ctx.textBaseline = 'middle';
                labels.forEach((label) => ctx.fillText(label.text, Math.min(label.x + 10, chartArea.right + 8), Math.min(Math.max(label.y, chartArea.top + 6), chartArea.bottom - 6)));
                ctx.restore();
            },
        };

        this.chart = new Chart(this.canvasTarget, {
            type: 'line',
            data: { datasets },
            plugins: [endLabels],
            options: {
                responsive: true,
                maintainAspectRatio: false,
                parsing: false,
                layout: { padding: { right: direct ? 110 : 8 } },
                interaction: { mode: 'nearest', intersect: false },
                plugins: {
                    legend: { display: several, position: 'bottom', labels: { color: ink.legend, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, boxHeight: 8 } },
                    tooltip: {
                        backgroundColor: ink.tooltip,
                        callbacks: {
                            title: (items) => (items[0] ? items[0].raw.date : ''),
                            label: (context) => `${context.dataset.label} : ${euro.format(context.parsed.y)} / ${unit}`,
                            afterLabel: (context) => context.raw.name,
                        },
                    },
                },
                scales: {
                    x: {
                        type: 'linear',
                        grid: { display: false },
                        border: { color: ink.grid },
                        ticks: { color: ink.tick, maxTicksLimit: 8, callback: (value) => day.format(new Date(value)) },
                    },
                    y: {
                        grid: { color: ink.grid },
                        border: { display: false },
                        ticks: { color: ink.tick, callback: (value) => euro.format(value) },
                        title: { display: unit !== '', text: `Prix par ${unit}`, color: ink.tick },
                    },
                },
            },
        });

        if (this.hasNoteTarget) {
            const single = data.series.filter((serie) => serie.points.length === 1).length;
            this.noteTarget.textContent = single > 0
                ? `${single === data.series.length ? 'Chaque enseigne n\'a' : `${single} enseigne${single > 1 ? 's n\'ont' : ' n\'a'}`} qu'un seul achat : son point reste isolé, sans courbe.`
                : '';
        }
    }
}
