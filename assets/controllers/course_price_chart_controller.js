import { Controller } from '@hotwired/stimulus';

// Graphique d'évolution du prix d'un produit (App\Controller\CourseAnalyticsController), rendu a partir
// des donnees embarquees au chargement de la page (pas d'appel AJAX : le changement de produit recharge
// la page via le formulaire de selection). Il suit le theme: la courbe et les reperes changent de palier
// sur fond sombre, comme les graphiques du module Bank.
const INK = {
    light: { line: '#0d9488', grid: '#e2e8f0', tick: '#64748b', legend: '#334155', tooltip: '#0f172a' },
    dark: { line: '#2dd4bf', grid: '#263450', tick: '#8e9db3', legend: '#cbd5e1', tooltip: '#020617' },
};

export default class extends Controller {
    static targets = ['canvas'];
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
        if (!data || !data.hasData) return;

        const { default: Chart } = await import('chart.js/auto');
        if (this.chart) {
            this.chart.destroy();
            this.chart = null;
        }
        const ink = document.documentElement.dataset.theme === 'dark' ? INK.dark : INK.light;
        const euro = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' });

        this.chart = new Chart(this.canvasTarget, {
            type: 'line',
            data: {
                labels: data.labels,
                datasets: [{ label: 'Prix unitaire', data: data.prices, borderColor: ink.line, backgroundColor: ink.line, borderWidth: 2, pointRadius: 4, spanGaps: true, tension: 0.25 }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: { backgroundColor: ink.tooltip, callbacks: { label: (context) => `Prix unitaire : ${euro.format(context.parsed.y)}` } },
                },
                scales: {
                    x: { grid: { display: false }, ticks: { color: ink.tick }, border: { color: ink.grid } },
                    y: { grid: { color: ink.grid }, ticks: { color: ink.tick, callback: (value) => euro.format(value) }, border: { display: false } },
                },
            },
        });
    }
}
