/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Fenêtre « Évolution » (templates/bank/_loan_evolution.html.twig) : page Prêts (scope 'all'), fiche d'un prêt
 * (scope 'loan'), données de BankLoanEvolution ; accueil Banque (scope 'budget'), données de BankBudgetEvolution.
 *
 * Panneaux superposés sur le même axe du temps, un axe par panneau, tous à gauche :
 *   - en haut (pages Prêts seulement), le capital restant dû en fin de mois (€) : une aire, empilée par prêt dans
 *     la vue « Par prêt » ;
 *   - au milieu, en €/mois, les barres empilées (mensualités ; sur l'accueil, mensualités des prêts et charges
 *     fixes, récurrences et autres) et le reste à vivre : ligne verte pleine et épaisse, sur un liseré de la couleur
 *     du fond pour rester lisible quand elle traverse les barres ;
 *   - en bas, le taux d'endettement (%), avec le repère de 35 % (pas sur la fiche d'un prêt : sa part du taux).
 * Repères : trait « Aujourd'hui » ; triangles pointe en haut aux débuts de prêt (première échéance d'un prêt qui
 * commence plus tard ; fonds versés et début du remboursement d'un prêt avec différé ; rien pour un prêt saisi
 * déjà en cours), pointe en bas aux fins de prêt ; liste « Débuts et fins de prêt » sous le graphique.
 * Taux d'endettement et reste à vivre : partout ceux de BankBudgetEvolution (mêmes valeurs sur l'accueil et sur
 * les pages Prêts), absents des mois où l'historique des comptes courants n'est pas complet.
 * Vue « Total » : mensualités découpées par nature (capital remboursé, intérêts, assurance ; les deux dernières
 * n'apparaissent que si un taux ou une assurance est renseigné). Vue « Par prêt » : une couleur par prêt, fixée
 * une fois pour toutes sur l'ensemble des données, pour qu'un prêt garde sa couleur quand la période change : les
 * prêts en cours ou à venir d'abord, puis les terminés et clôturés, chaque groupe par plus grosse mensualité ; les 7
 * premiers ont leur couleur, les autres vont dans « Autres prêts ».
 *
 * Couleurs : palette catégorielle contrôlée (bande de luminosité, daltonisme, écart entre voisines) en clair et sur
 * la surface sombre #131c2e. Le vert est réservé au reste à vivre, le gris aux « Autres prêts », l'encre neutre au
 * taux d'endettement et aux repères. Les valeurs exactes restent lisibles dans le tableau sous le graphique.
 */
const PALETTE = {
    light: { blue: '#257de0', orange: '#f47230', aqua: '#00b894', yellow: '#f2a600', magenta: '#ee7fac', green: '#008a17', violet: '#6a4ce2', red: '#ec4647', other: '#94a3b8' },
    dark: { blue: '#338ced', orange: '#e76624', aqua: '#00a888', yellow: '#d28e05', magenta: '#e24d8b', green: '#0aac23', violet: '#9887ef', red: '#eb6263', other: '#7486a8' },
};
const LOAN_SLOTS = ['blue', 'orange', 'aqua', 'yellow', 'magenta', 'violet', 'red'];
const INK = {
    light: { surface: '#ffffff', grid: '#e2e8f0', axis: '#cbd5e1', tick: '#64748b', legend: '#334155', tooltip: '#0f172a' },
    dark: { surface: '#131c2e', grid: '#263450', axis: '#34435f', tick: '#8e9db3', legend: '#cbd5e1', tooltip: '#020617' },
};
const PERIOD_MONTHS = { '1y': 12, '5y': 60 };
const NBSP = String.fromCharCode(160);

const euro = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' });
const euroWhole = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR', maximumFractionDigits: 0 });
const euroCompact = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR', maximumFractionDigits: 1, notation: 'compact' });
const decimal = new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
const monthShort = new Intl.DateTimeFormat('fr-FR', { month: 'short', year: 'numeric' });
const monthLong = new Intl.DateTimeFormat('fr-FR', { month: 'long', year: 'numeric' });
const dayFormat = new Intl.DateTimeFormat('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric' });

const eur = (value) => euro.format(Math.abs(value) < 0.005 ? 0 : value);
const pct = (value) => decimal.format(value) + NBSP + '%';
const zero = (value) => (value === null || value === undefined ? 0 : value);
const toDate = (key) => new Date(Number(key.slice(0, 4)), Number(key.slice(5, 7)) - 1, 1);
const dayText = (value) => dayFormat.format(new Date(Number(value.slice(0, 4)), Number(value.slice(5, 7)) - 1, Number(value.slice(8, 10))));
const money = (value) => (value === null || value === undefined ? '—' : eur(value));
// « Jusqu'à la fin » : prêts en cours sans date de fin, laissés de côté.
const openEndedText = (count) => count + (count > 1 ? ' prêts en cours sans date de fin, non pris en compte' : ' prêt en cours sans date de fin, non pris en compte');

export default class extends Controller {
    static targets = ['dialog', 'canvas', 'status', 'summary', 'note', 'legend', 'period', 'view', 'ends', 'endsCount', 'head', 'rows'];
    static values = { url: String, scope: { type: String, default: 'all' }, terms: String };

    connect() {
        this.connected = true;
        this.periodKey = '5y';
        this.viewKey = 'total';
        this.payload = null;
        this.focus = null;
        this.onThemeChange = () => {
            if (this.payload && this.dialogTarget.open) {
                this.render();
            }
        };
        window.addEventListener('theme:change', this.onThemeChange);
    }

    disconnect() {
        this.connected = false;
        window.removeEventListener('theme:change', this.onThemeChange);
        if (this.chart) {
            this.chart.destroy();
            this.chart = null;
        }
    }

    async open() {
        if (!this.dialogTarget.open) {
            this.dialogTarget.showModal();
        }
        if (!this.payload) {
            this.setStatus('Chargement…');
            try {
                const response = await fetch(this.urlValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }
                this.payload = await response.json();
                this.prepare();
            } catch (error) {
                this.payload = null;
                this.summaryTarget.textContent = '';
                this.setStatus("Les données n'ont pas pu être chargées. Fermez la fenêtre puis rouvrez-la pour réessayer.");
                return;
            }
        }
        this.render();
    }

    close() {
        this.dialogTarget.close();
    }

    /* Un clic sur le fond assombri (hors de la fenêtre) la ferme. */
    backdrop(event) {
        if (event.target !== this.dialogTarget) {
            return;
        }
        const box = this.dialogTarget.getBoundingClientRect();
        const inside = event.clientX >= box.left && event.clientX <= box.right && event.clientY >= box.top && event.clientY <= box.bottom;
        if (!inside) {
            this.close();
        }
    }

    period(event) {
        this.periodKey = event.currentTarget.dataset.period;
        this.render();
    }

    switchView(event) {
        this.viewKey = event.currentTarget.dataset.view;
        this.render();
    }

    /* Calculs faits une fois au chargement : plage utile, natures présentes, groupes de la vue « Par prêt ». */
    prepare() {
        const data = this.payload;
        const last = data.months.length - 1;
        this.focus = this.scopeValue === 'loan' ? data.focus : null;
        this.range = [0, last];
        if (this.budget()) {
            this.hasInterest = false;
            this.hasInsurance = false;
            this.groups = [];
            this.others = [];
            this.statusById = Object.fromEntries(data.loans.map((loan) => [loan.id, loan.status]));
            return;
        }
        if (this.focus) {
            const focus = this.focus;
            const used = (index) => zero(focus.capital[index]) > 0.005 || focus.payment[index] > 0.005;
            let first = 0;
            while (first < last && !used(first)) {
                first += 1;
            }
            let end = last;
            while (end > first && !used(end)) {
                end -= 1;
            }
            // Un mois de plus pour montrer le capital tombé à zéro.
            this.range = [first, Math.min(last, end + 1)];
        }
        const source = this.focus || data.total;
        this.hasInterest = source.interest.some((value) => value > 0.005);
        this.hasInsurance = source.insurance.some((value) => value > 0.005);

        const over = (loan) => (loan.status === 'finished' || loan.status === 'closed' ? 1 : 0);
        const ranked = data.loans
            .map((loan) => ({ loan, over: over(loan), peak: Math.max(0, ...loan.payment) }))
            .sort((left, right) => left.over - right.over || right.peak - left.peak || left.loan.name.localeCompare(right.loan.name, 'fr'));
        const named = ranked.slice(0, LOAN_SLOTS.length);
        const others = ranked.slice(LOAN_SLOTS.length).map((item) => item.loan);
        this.groups = named.map((item, position) => ({ name: item.loan.name, slot: LOAN_SLOTS[position], loans: [item.loan] }));
        if (others.length > 0) {
            this.groups.push({ name: others.length === 1 ? others[0].name : 'Autres prêts (' + others.length + ')', slot: 'other', loans: others });
        }
        this.others = others.length > 1 ? others : [];
        this.groups.forEach((group) => {
            group.capital = data.months.map((month, index) => group.loans.reduce((sum, loan) => sum + zero(loan.capital[index]), 0));
            group.payment = data.months.map((month, index) => group.loans.reduce((sum, loan) => sum + loan.payment[index], 0));
        });
        this.statusById = Object.fromEntries(data.loans.map((loan) => [loan.id, loan.status]));
        // Prêt déjà terminé : rien après aujourd'hui, la fenêtre s'ouvre sur toute sa durée.
        if (data.today_index > this.range[1]) {
            this.periodKey = 'all';
        }
    }

    windowRange() {
        const [first, last] = this.range;
        if (this.periodKey === 'all') {
            return [first, last];
        }
        const start = Math.min(Math.max(first, this.payload.today_index), last);
        if (this.periodKey === 'end') {
            // Accueil : jusqu'à la fin du dernier prêt en cours (les récurrences, elles, n'ont pas de fin).
            const end = this.budget() && this.payload.end_index !== null ? this.payload.end_index : last;
            return [start, Math.max(start, end)];
        }

        return [start, Math.min(last, start + PERIOD_MONTHS[this.periodKey] - 1)];
    }

    async render() {
        const data = this.payload;
        if (!data) {
            return;
        }
        this.syncButtons();
        if (this.scopeValue === 'loan' && !this.focus) {
            this.summaryTarget.textContent = '';
            this.setStatus("Ce prêt n'a ni échéance réalisée ni échéancier : il n'y a rien à tracer.");
            return;
        }
        if (this.budget() && !data.has_accounts) {
            this.summaryTarget.textContent = '';
            this.setStatus('Aucun compte courant : il n\'y a rien à tracer.');
            return;
        }
        if (!this.budget() && !this.focus && data.loans.length === 0) {
            this.summaryTarget.textContent = '';
            this.setStatus('Aucun prêt à afficher.');
            return;
        }

        const [start, end] = this.windowRange();
        const indexes = [];
        for (let index = start; index <= end; index += 1) {
            indexes.push(index);
        }
        const dark = document.documentElement.dataset.theme === 'dark';
        const ink = dark ? INK.dark : INK.light;
        const colors = Object.assign({}, dark ? PALETTE.dark : PALETTE.light, { ink: ink.legend, surface: ink.surface });
        const specs = this.specs(indexes, colors);
        this.currentSpecs = specs;
        this.currentIndexes = indexes;

        this.renderSummary();
        this.renderNote();
        this.renderLegend(specs);
        this.renderEnds();
        this.renderTable(indexes);

        const { default: Chart } = await import('chart.js/auto');
        // Fenêtre retirée de la page pendant le chargement de Chart.js : aucun graphique à créer (il ne serait jamais détruit).
        if (!this.connected) {
            return;
        }
        if (this.chart) {
            this.chart.destroy();
            this.chart = null;
        }
        this.setStatus(null);

        const narrow = window.matchMedia('(max-width: 639px)').matches;
        const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const todayPosition = indexes.indexOf(data.today_index);
        const ratioValues = specs.filter((spec) => spec.unit === 'pct').flatMap((spec) => spec.data).filter((value) => value !== null);
        const showRatio = ratioValues.length > 0;
        const limit = this.focus || !showRatio ? null : data.limit;
        const ratioTop = Math.ceil(Math.max(limit === null ? 0 : limit + 5, 5, ...ratioValues) / 5) * 5;
        const tickFont = { size: narrow ? 10 : 12 };
        const axisTitle = (text) => ({ display: !narrow, text, color: ink.tick, font: { size: 11 } });
        // Panneau des €/mois : barres empilées, reste à vivre et repères, avec un peu de place pour les triangles.
        const monthlyTop = Math.max(1, ...indexes.map((index, position) => specs.filter((spec) => spec.axis === 'y1' && spec.kind === 'bar').reduce((sum, spec) => sum + zero(spec.data[position]), 0)), ...specs.filter((spec) => spec.axis === 'y1' && spec.kind === 'line').flatMap((spec) => spec.data.map(zero)));
        const euroTick = (value, index, ticks) => (ticks.some((tick) => Math.abs(tick.value) >= 10000) ? euroCompact.format(value) : euroWhole.format(value));
        const percentTick = (value) => String(value).replace('.', ',') + NBSP + '%';
        // Panneau du dessous : sa graduation du haut tomberait sur le « 0 » du panneau du dessus, elle n'est pas écrite.
        const belowPanel = (format) => (value, index, ticks) => (index === ticks.length - 1 ? '' : format(value, index, ticks));
        const self = this;

        const marks = {
            id: 'loanEvolutionMarks',
            afterDatasetsDraw(chart) {
                const { ctx, chartArea: area, scales } = chart;
                ctx.save();
                ctx.font = '12px system-ui, -apple-system, "Segoe UI", sans-serif';
                ctx.lineWidth = 1;
                const label = (text, x, y, align, baseline) => {
                    ctx.textAlign = align;
                    ctx.textBaseline = baseline;
                    const width = ctx.measureText(text).width;
                    const left = align === 'right' ? x - width : x;
                    const top = baseline === 'bottom' ? y - 14 : y;
                    ctx.fillStyle = ink.surface;
                    ctx.fillRect(left - 3, top, width + 6, 15);
                    ctx.fillStyle = ink.legend;
                    ctx.fillText(text, x, y + (baseline === 'top' ? 1 : -1));
                };
                // Séparation des panneaux : un trait plein au-dessus de chaque panneau, sauf le premier.
                ctx.strokeStyle = ink.axis;
                ['y1', 'y2'].filter((id) => scales[id] && scales[id].top > area.top + 1).forEach((id) => {
                    ctx.beginPath();
                    ctx.moveTo(area.left, scales[id].top);
                    ctx.lineTo(area.right, scales[id].top);
                    ctx.stroke();
                });
                ctx.setLineDash([4, 4]);
                ctx.strokeStyle = ink.tick;
                if (todayPosition >= 0) {
                    const x = scales.x.getPixelForValue(todayPosition);
                    ctx.beginPath();
                    ctx.moveTo(x, area.top);
                    ctx.lineTo(x, area.bottom);
                    ctx.stroke();
                    const text = "Aujourd'hui";
                    const fits = x + 6 + ctx.measureText(text).width < area.right;
                    label(text, fits ? x + 6 : x - 6, area.top + 2, fits ? 'left' : 'right', 'top');
                }
                if (limit !== null && scales.y2) {
                    const y = scales.y2.getPixelForValue(limit);
                    if (y >= scales.y2.top && y <= scales.y2.bottom) {
                        ctx.beginPath();
                        ctx.moveTo(area.left, y);
                        ctx.lineTo(area.right, y);
                        ctx.stroke();
                        label('Repère ' + String(limit).replace('.', ',') + NBSP + '%', area.right - 6, y - 3, 'right', 'bottom');
                    }
                }
                ctx.restore();
            },
        };

        // Panneaux superposés sur le même axe du temps : un axe par panneau, tous à gauche ;
        // capital restant dû en haut (pages Prêts), €/mois au milieu, taux d'endettement en bas.
        const panel = (weight) => ({ position: 'left', stack: 'panels', stackWeight: weight, grid: { color: ink.grid }, border: { display: false } });
        const scales = {
            x: { stacked: true, grid: { display: false }, border: { color: ink.axis }, ticks: { color: ink.tick, font: tickFont, maxRotation: 0, autoSkip: true, autoSkipPadding: 12 } },
        };
        if (showRatio) {
            scales.y2 = Object.assign(panel(1), {
                beginAtZero: true,
                suggestedMax: ratioTop,
                ticks: { color: ink.tick, font: tickFont, maxTicksLimit: 4, callback: belowPanel(percentTick) },
                title: axisTitle(this.focus ? 'Part du taux (%)' : 'Taux (%)'),
            });
        }
        scales.y1 = Object.assign(panel(this.budget() ? 3 : 2.2), {
            stacked: true,
            beginAtZero: true,
            suggestedMax: monthlyTop * 1.08,
            ticks: { color: ink.tick, font: tickFont, callback: this.budget() ? euroTick : belowPanel(euroTick) },
            title: axisTitle('€ par mois'),
        });
        if (!this.budget()) {
            scales.y = Object.assign(panel(1.2), {
                stacked: !this.focus && this.viewKey === 'loans',
                beginAtZero: true,
                ticks: { color: ink.tick, font: tickFont, maxTicksLimit: 4, callback: euroTick },
                title: axisTitle('Capital dû (€)'),
            });
        }

        this.chart = new Chart(this.canvasTarget, {
            data: { labels: indexes.map((index) => monthShort.format(toDate(data.months[index]))), datasets: specs.map((spec) => this.chartDataset(spec, ink)) },
            plugins: [marks],
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: reduced ? false : { duration: 300 },
                interaction: { mode: 'index', intersect: false, axis: 'x' },
                scales,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: ink.tooltip,
                        padding: 10,
                        filter: (item) => self.tooltipKeeps(item),
                        callbacks: {
                            title: (items) => (items.length ? self.tooltipTitle(indexes[items[0].dataIndex]) : ''),
                            label: (item) => self.tooltipLabel(item),
                            footer: (items) => (items.length ? self.tooltipFooter(indexes[items[0].dataIndex]) : ''),
                        },
                    },
                },
            },
        });
        this.canvasTarget.setAttribute('aria-label', 'Graphique. ' + this.summaryTarget.textContent + ' Valeurs détaillées dans le tableau « Valeurs mois par mois ».');
    }

    /* Séries du graphique, décrites une fois pour le graphique, la légende et l'info-bulle. */
    specs(indexes, colors) {
        const data = this.payload;
        const take = (values) => indexes.map((index) => values[index]);
        if (this.budget()) {
            const total = data.total;
            const list = [
                { kind: 'bar', label: 'Mensualités des prêts', axis: 'y1', stack: 'payment', color: colors.blue, data: take(total.loans), unit: 'month' },
                { kind: 'bar', label: 'Charges fixes, récurrences et autres', axis: 'y1', stack: 'payment', color: colors.orange, data: take(total.charges), unit: 'month' },
            ];
            list.push(...this.livingSpecs('Reste à vivre', take(total.living), colors));
            if (total.ratio.some((value) => value !== null)) {
                list.push({ kind: 'line', label: "Taux d'endettement", axis: 'y2', stack: 'ratio', color: colors.ink, width: 2.5, data: take(total.ratio), unit: 'pct' });
            }
            list.push(...this.markers(indexes, take(total.loans.map((value, index) => value + total.charges[index])), colors));

            return list;
        }
        const source = this.focus || data.total;
        const perLoan = !this.focus && this.viewKey === 'loans';
        const list = [];
        if (perLoan) {
            this.groups.forEach((group, position) => list.push({ kind: 'area', label: group.name, axis: 'y', stack: 'capital', fill: position === 0 ? 'origin' : '-1', color: colors[group.slot], data: take(group.capital), unit: 'eur', group }));
            this.groups.forEach((group) => list.push({ kind: 'bar', label: group.name, axis: 'y1', stack: 'payment', color: colors[group.slot], data: take(group.payment), unit: 'month', group, legend: false, tooltip: false }));
        } else {
            list.push({ kind: 'area', label: this.focus ? 'Capital restant dû de ce prêt' : 'Capital restant dû', axis: 'y', stack: 'capital', color: colors.blue, data: take(source.capital), unit: 'eur' });
            const suffix = this.focus ? ' (mensualité)' : ' (mensualités)';
            list.push({ kind: 'bar', label: 'Capital remboursé' + suffix, axis: 'y1', stack: 'payment', color: colors.aqua, data: take(source.principal), unit: 'month' });
            if (this.hasInterest) {
                list.push({ kind: 'bar', label: 'Intérêts' + suffix, axis: 'y1', stack: 'payment', color: colors.orange, data: take(source.interest), unit: 'month' });
            }
            if (this.hasInsurance) {
                list.push({ kind: 'bar', label: 'Assurance' + suffix, axis: 'y1', stack: 'payment', color: colors.violet, data: take(source.insurance), unit: 'month' });
            }
        }
        list.push(...this.livingSpecs(this.focus ? 'Reste à vivre (tous prêts)' : 'Reste à vivre', take(data.total.living), colors));
        if (source.ratio.some((value) => value !== null)) {
            list.push({ kind: 'line', label: this.focus ? "Part de ce prêt dans le taux d'endettement" : "Taux d'endettement", axis: 'y2', stack: 'ratio', color: colors.ink, width: 2.5, data: take(source.ratio), unit: 'pct' });
        }
        list.push(...this.markers(indexes, take(source.payment), colors));

        return list;
    }

    /* Reste à vivre : ligne pleine et épaisse, posée sur un liseré de la couleur du fond (série sans légende ni info-bulle). */
    livingSpecs(label, values, colors) {
        if (!values.some((value) => value !== null && value !== undefined)) {
            return [];
        }

        return [
            { kind: 'halo', label: label + ' (liseré)', axis: 'y1', stack: 'living-halo', color: colors.surface, width: 7, data: values, legend: false, tooltip: false },
            { kind: 'line', label, axis: 'y1', stack: 'living', color: colors.green, width: 3, data: values, unit: 'month', living: true },
        ];
    }

    /* Triangles des débuts (pointe en haut) et des fins de prêt (pointe en bas), au sommet des barres du mois
       (heights : une valeur par mois affiché). Détail au survol et dans la liste « Débuts et fins de prêt ». */
    markers(indexes, heights, colors) {
        const byPosition = (items) => {
            const map = new Map();
            items.forEach((item) => {
                const position = indexes.indexOf(item.index);
                if (position >= 0) {
                    map.set(position, (map.get(position) || []).concat([item]));
                }
            });
            return map;
        };
        const list = [];
        const starts = byPosition(this.payload.starts || []);
        if (starts.size > 0) {
            list.push({ kind: 'marker', direction: 'up', label: "Début d'un prêt", axis: 'y1', stack: 'starts', color: colors.ink, data: indexes.map((index, position) => (starts.has(position) ? heights[position] : null)), unit: 'starts', items: starts });
        }
        const ends = byPosition(this.payload.ends);
        if (ends.size > 0) {
            list.push({ kind: 'marker', direction: 'down', label: "Fin d'un prêt", axis: 'y1', stack: 'ends', color: colors.ink, data: indexes.map((index, position) => (ends.has(position) ? heights[position] : null)), unit: 'ends', items: ends });
        }

        return list;
    }

    /* Début d'un prêt, en une phrase (info-bulle). */
    startText(start) {
        const name = '« ' + start.name + ' »';
        if (start.kind === 'funds') {
            return name + ' : fonds versés le ' + dayText(start.date) + (start.amount > 0.005 ? ', différé à ' + eur(start.amount) + '/mois' : ', différé sans prélèvement');
        }
        if (start.kind === 'repayment') {
            return name + ' : début du remboursement le ' + dayText(start.date) + ', mensualité ' + eur(start.amount) + '/mois';
        }

        return 'Début de ' + name + ' : première échéance le ' + dayText(start.date) + ', mensualité ' + eur(start.amount) + '/mois';
    }

    budget() {
        return this.scopeValue === 'budget';
    }

    chartDataset(spec, ink) {
        const base = { label: spec.label, data: spec.data, yAxisID: spec.axis, stack: spec.stack };
        if (spec.kind === 'area') {
            return Object.assign(base, {
                type: 'line',
                fill: spec.fill || 'origin',
                backgroundColor: this.fade(spec.color, spec.group ? 0.22 : 0.12),
                borderColor: spec.color,
                borderWidth: 2,
                pointRadius: 0,
                pointHoverRadius: 4,
                pointHoverBackgroundColor: spec.color,
                pointHoverBorderColor: ink.surface,
                pointHoverBorderWidth: 2,
                tension: 0,
                order: 3,
            });
        }
        if (spec.kind === 'bar') {
            return Object.assign(base, {
                type: 'bar',
                backgroundColor: spec.color,
                borderColor: ink.surface,
                borderWidth: { top: 2, right: 0, bottom: 0, left: 0 },
                maxBarThickness: 24,
                categoryPercentage: 0.9,
                barPercentage: 0.6,
                order: 2,
            });
        }
        if (spec.kind === 'halo') {
            return Object.assign(base, {
                type: 'line',
                fill: false,
                borderColor: ink.surface,
                backgroundColor: ink.surface,
                borderWidth: spec.width,
                borderJoinStyle: 'round',
                pointRadius: 0,
                pointHoverRadius: 0,
                pointHitRadius: 0,
                tension: 0,
                order: 1.5,
            });
        }
        if (spec.kind === 'marker') {
            return Object.assign(base, {
                type: 'line',
                showLine: false,
                pointStyle: 'triangle',
                rotation: spec.direction === 'up' ? 0 : 180,
                pointRadius: 7,
                pointHoverRadius: 9,
                pointBackgroundColor: spec.color,
                pointBorderColor: ink.surface,
                pointBorderWidth: 2,
                borderColor: spec.color,
                backgroundColor: spec.color,
                order: 0,
            });
        }

        return Object.assign(base, {
            type: 'line',
            fill: false,
            borderColor: spec.color,
            backgroundColor: spec.color,
            borderWidth: spec.width || 2,
            borderJoinStyle: 'round',
            borderDash: spec.dashed ? [6, 4] : [],
            pointRadius: 0,
            pointHoverRadius: 4,
            pointHoverBackgroundColor: spec.color,
            pointHoverBorderColor: ink.surface,
            pointHoverBorderWidth: 2,
            tension: 0,
            order: 1,
        });
    }

    tooltipKeeps(item) {
        const spec = this.currentSpecs[item.datasetIndex];
        if (!spec || spec.tooltip === false || item.raw === null || item.raw === undefined) {
            return false;
        }
        if (spec.kind === 'bar' && Math.abs(item.raw) < 0.005) {
            return false;
        }
        if (spec.group && spec.kind === 'area') {
            return item.raw > 0.005 || spec.group.payment[this.currentIndexes[item.dataIndex]] > 0.005;
        }

        return true;
    }

    tooltipTitle(index) {
        const today = this.payload.today_index;
        const when = index < today ? 'réalisé' : (index === today ? 'mois en cours' : 'prévu');

        return monthLong.format(toDate(this.payload.months[index])) + ' (' + when + ')';
    }

    tooltipLabel(item) {
        const spec = this.currentSpecs[item.datasetIndex];
        const value = item.raw;
        if (spec.unit === 'ends') {
            return spec.items.get(item.dataIndex).map((end) => 'Fin de « ' + end.name + ' » : mensualité libérée ' + eur(end.freed) + '/mois');
        }
        if (spec.unit === 'starts') {
            return spec.items.get(item.dataIndex).map((start) => this.startText(start));
        }
        if (spec.group && spec.kind === 'area') {
            return spec.label + ' : ' + eur(value) + ' restant dû, mensualité ' + eur(spec.group.payment[this.currentIndexes[item.dataIndex]]) + '/mois';
        }
        if (spec.unit === 'pct') {
            return spec.label + ' : ' + pct(value);
        }
        if (spec.unit === 'month') {
            // Mois passés : sans les courses ni les autres dépenses ponctuelles.
            const past = spec.living && this.currentIndexes[item.dataIndex] < this.payload.today_index;
            return (past ? spec.label.replace('Reste à vivre', 'Reste à vivre réalisé, hors courses') : spec.label) + ' : ' + eur(value) + '/mois';
        }

        return spec.label + ' : ' + eur(value);
    }

    tooltipFooter(index) {
        const total = this.payload.total;
        if (this.budget()) {
            return 'Revenus : ' + eur(total.income[index]) + '/mois';
        }
        const lines = [];
        if (this.focus) {
            if (this.hasInterest || this.hasInsurance) {
                lines.push('Mensualité de ce prêt : ' + eur(this.focus.payment[index]) + '/mois');
            }
        } else if (this.viewKey === 'loans') {
            lines.push('Total : ' + eur(total.capital[index]) + ' restant dû, mensualités ' + eur(total.payment[index]) + '/mois');
        } else if (this.hasInterest || this.hasInsurance) {
            lines.push('Mensualités : ' + eur(total.payment[index]) + '/mois');
        }
        if (total.income[index] !== null && total.income[index] !== undefined) {
            lines.push('Revenus (comptes courants) : ' + eur(total.income[index]) + '/mois');
        }

        return lines;
    }

    renderSummary() {
        const data = this.payload;
        const today = data.today_index;
        const month = monthLong.format(toDate(data.months[Math.min(today, data.months.length - 1)]));
        let text;
        if (this.budget()) {
            const total = data.total;
            text = 'Ce mois-ci (' + month + ', réel et prévu) : revenus ' + eur(total.income[today]) + '/mois · mensualités des prêts ' + eur(total.loans[today]) + '/mois'
                + ' · charges fixes, récurrences et autres ' + eur(total.charges[today]) + '/mois · reste à vivre ' + eur(total.living[today]) + '/mois'
                + (total.ratio[today] !== null ? " · taux d'endettement " + pct(total.ratio[today]) : '') + '.';
        } else if (this.focus) {
            const focus = this.focus;
            if (today > this.range[1]) {
                text = 'Prêt terminé : la période affichée va de sa première à sa dernière échéance.';
            } else {
                text = 'Fin ' + month + ' : capital restant dû ' + eur(zero(focus.capital[today])) + ' · mensualité ' + eur(focus.payment[today]) + '/mois'
                    + (focus.ratio[today] !== null ? " · part du taux d'endettement " + pct(focus.ratio[today]) : '')
                    + (data.total.living[today] !== null ? ' · reste à vivre du mois, tous prêts (réel et prévu) ' + eur(data.total.living[today]) + '/mois' : '') + '.';
            }
        } else {
            const total = data.total;
            text = 'Fin ' + month + ' : capital restant dû ' + eur(total.capital[today]) + ' · mensualités ' + eur(total.payment[today]) + '/mois'
                + (total.ratio[today] !== null ? " · taux d'endettement " + pct(total.ratio[today]) : '')
                + (total.living[today] !== null ? ' · reste à vivre du mois (réel et prévu) ' + eur(total.living[today]) + '/mois' : '') + '.';
        }
        this.summaryTarget.textContent = text;
    }

    renderNote() {
        const data = this.payload;
        const lines = [];
        if (this.budget()) {
            lines.push('Comptes courants de tout le foyer. Reste à vivre = revenus − mensualités des prêts − charges fixes, récurrences et autres. Taux d\'endettement = mensualités des prêts ÷ revenus.');
            lines.push('Mois passés (réel) : revenus = entrées de nature « revenu » ; charges = opérations issues d\'une récurrence et tous les virements vers l\'épargne. Les autres dépenses (courses, sorties…) ne sont pas comptées.');
            lines.push('Mois en cours : le réel, plus ce qui est encore prévu d\'ici la fin du mois (revenus, échéances, récurrences, virements vers l\'épargne, dépenses ponctuelles prévues).');
            lines.push('Mois à venir : récurrences de revenu et de dépense et virements récurrents vers l\'épargne ramenés au mois (une récurrence annuelle compte pour un douzième chaque mois), dépenses ponctuelles prévues, échéanciers des prêts.');
            if (data.has_anticipated) {
                lines.push('Charges anticipées : chacune compte dans le mois où se termine sa période de paie. Mois passés : la dépense réelle rattachée ; mois en cours : la dépense rattachée, sinon la réservation ; mois à venir : le montant de la charge, en entier dans son mois pour une charge annuelle (pas un douzième), sauf « N\'aura pas lieu ».');
            }
            lines.push('Ne comptent pas : virements entre vos comptes courants, retraits d\'épargne, emprunts reçus. Taux « — » : aucun revenu ce mois-là.');
            if (data.partial_month && data.history_start) {
                lines.push('Historique de vos comptes courants commencé le ' + dayText(data.history_start) + ' : ' + monthLong.format(toDate(data.partial_month)) + ', incomplet, n\'est pas affiché.');
            }
            if (data.end_index === null) {
                lines.push('« Jusqu\'à la fin » n\'est pas disponible : aucun prêt en cours n\'a de date de fin connue.');
            } else if (data.open_ended > 0) {
                lines.push('« Jusqu\'à la fin » va jusqu\'à la fin connue la plus tardive : ' + openEndedText(data.open_ended) + '.');
            }
            if (data.truncated) {
                lines.push('Affichage limité aux 40 prochaines années.');
            }
            this.noteTarget.replaceChildren(...lines.map((line) => {
                const span = document.createElement('span');
                span.className = 'block';
                span.textContent = line;
                return span;
            }));
            return;
        }
        const budget = data.budget || { has_accounts: false, first: null };
        if (!budget.has_accounts) {
            lines.push("Taux d'endettement et reste à vivre non calculés : aucun compte courant.");
        } else {
            lines.push("Taux d'endettement et reste à vivre : les mêmes que dans « Évolution : revenus, charges et prêts » de l'accueil Banque (comptes courants de tout le foyer ; mois passés : réel ; mois en cours : réel et prévu ; mois à venir : récurrences" + (budget.has_anticipated ? ', charges anticipées' : '') + " et échéanciers). Reste à vivre = revenus − mensualités des prêts − charges fixes, récurrences et autres. Taux d'endettement = mensualités des prêts ÷ revenus" + (this.focus ? ' ; part de ce prêt = sa mensualité ÷ revenus.' : '.'));
            if (budget.first && data.months[this.windowRange()[0]] < budget.first) {
                lines.push('Avant ' + monthLong.format(toDate(budget.first)) + ", taux d'endettement et reste à vivre ne sont pas tracés : l'historique complet de vos comptes courants commence ce mois-là.");
            }
        }
        lines.push('Avant aujourd\'hui : échéances réalisées, prêts terminés et clôturés compris. Après : échéancier des prêts en cours.');
        // Prets sans taux (ou a 0 %): leur mensualite entiere compte en capital rembourse.
        const unrated = this.focus ? (this.focus.rated ? [] : [this.focus.name]) : data.loans.filter((loan) => !loan.rated).map((loan) => loan.name);
        if (unrated.length > 0) {
            lines.push({
                text: (this.focus
                    ? 'Sans taux renseigné ou à 0 % : chaque mensualité de ce prêt compte entièrement en capital remboursé.'
                    : 'Sans taux renseigné ou à 0 %, la mensualité compte entièrement en capital remboursé : ' + unrated.join(', ') + '.')
                    + (this.hasInsurance ? '' : ' Aucune assurance n\'est renseignée.'),
                link: this.hasTermsValue && this.termsValue ? { href: this.termsValue, label: 'Taux, assurance et dates de fin' } : null,
            });
        }
        if (!this.focus && this.viewKey === 'loans' && this.others.length > 0) {
            lines.push('Autres prêts : ' + this.others.map((loan) => loan.name).join(', ') + '.');
        }
        if (!this.focus && data.loans.some((loan) => loan.status === 'incomplete')) {
            lines.push("Prêts à compléter (sans échéancier) : seules leurs échéances passées comptent.");
        }
        if (data.unknown_capital.length > 0 && !this.focus) {
            lines.push('Sans capital constaté, donc absents du capital restant dû : ' + data.unknown_capital.join(', ') + '.');
        }
        if (data.truncated) {
            lines.push('Affichage limité aux 40 prochaines années.');
        }
        this.noteTarget.replaceChildren(...lines.map((line) => {
            const span = document.createElement('span');
            span.className = 'block';
            if (typeof line === 'string') {
                span.textContent = line;
                return span;
            }
            span.textContent = line.text;
            if (line.link) {
                const link = document.createElement('a');
                link.href = line.link.href;
                link.className = 'font-medium text-brand-700 underline hover:text-brand-900';
                link.textContent = line.link.label;
                span.append(' (', link, ')');
            }
            return span;
        }));
    }

    renderLegend(specs) {
        const list = this.legendTarget;
        list.replaceChildren();
        if (!this.focus && this.viewKey === 'loans') {
            const hint = document.createElement('li');
            hint.className = 'w-full text-slate-600';
            hint.textContent = 'En haut, aires : capital restant dû de chaque prêt. Au milieu, barres de la même couleur : sa mensualité.';
            list.append(hint);
        }
        specs.filter((spec) => spec.legend !== false).forEach((spec) => {
            const item = document.createElement('li');
            item.className = 'inline-flex items-center gap-1.5';
            item.append(this.swatch(spec), document.createTextNode(spec.label));
            list.append(item);
        });
    }

    swatch(spec) {
        const ns = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('width', '16');
        svg.setAttribute('height', '12');
        svg.setAttribute('viewBox', '0 0 16 12');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('class', 'shrink-0');
        let shape;
        if (spec.kind === 'line') {
            shape = document.createElementNS(ns, 'line');
            [['x1', '0'], ['y1', '6'], ['x2', '16'], ['y2', '6'], ['stroke', spec.color], ['stroke-width', String(Math.min(3, spec.width || 2))]].forEach(([key, value]) => shape.setAttribute(key, value));
            if (spec.dashed) {
                shape.setAttribute('stroke-dasharray', '4 3');
            }
        } else if (spec.kind === 'marker') {
            shape = document.createElementNS(ns, 'polygon');
            shape.setAttribute('points', spec.direction === 'up' ? '8,1 14,11 2,11' : '2,1 14,1 8,11');
            shape.setAttribute('fill', spec.color);
        } else {
            shape = document.createElementNS(ns, 'rect');
            [['x', '1'], ['y', '1'], ['width', '14'], ['height', '10'], ['rx', '2'], ['fill', spec.kind === 'area' ? this.fade(spec.color, 0.3) : spec.color]].forEach(([key, value]) => shape.setAttribute(key, value));
            if (spec.kind === 'area') {
                shape.setAttribute('stroke', spec.color);
                shape.setAttribute('stroke-width', '2');
            }
        }
        svg.append(shape);

        return svg;
    }

    /* Liste « Débuts et fins de prêt », dans l'ordre des dates ; triangles comme sur le graphique. */
    renderEnds() {
        const data = this.payload;
        const list = this.endsTarget;
        list.replaceChildren();
        const entries = (data.starts || []).map((start) => ({ index: start.index, rank: start.kind === 'funds' ? 0 : 1, start }))
            .concat(data.ends.map((end) => ({ index: end.index, rank: 2, end })))
            .sort((left, right) => left.index - right.index || left.rank - right.rank);
        this.endsCountTarget.textContent = '(' + entries.length + ')';
        if (entries.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'px-3 py-2 text-slate-600';
            empty.textContent = 'Aucun début ni aucune fin de prêt connus.';
            list.append(empty);
            return;
        }
        entries.forEach((entry) => {
            const item = document.createElement('li');
            item.className = 'flex flex-wrap items-baseline justify-between gap-x-3 px-3 py-1.5';
            const left = document.createElement('span');
            left.className = 'inline-flex items-center gap-1.5';
            const text = document.createElement('span');
            const right = document.createElement('span');
            right.className = 'tabular-nums text-slate-600';
            if (entry.end) {
                const end = entry.end;
                const status = this.focus ? this.focus.status : this.statusById[end.loan];
                text.textContent = end.name + (status === 'closed' ? ' (clôturé)' : '') + ' : ' + (end.past ? 'terminé en ' : 'fin prévue en ') + monthLong.format(toDate(data.months[end.index]));
                right.textContent = 'mensualité libérée : ' + eur(end.freed) + '/mois';
            } else {
                const start = entry.start;
                if (start.kind === 'funds') {
                    text.textContent = start.name + ' : fonds versés le ' + dayText(start.date) + (start.until ? ", différé jusqu'au " + dayText(start.until) : '');
                    right.textContent = start.amount > 0.005 ? 'prélèvement de différé : ' + eur(start.amount) + '/mois' : 'différé sans prélèvement';
                } else if (start.kind === 'repayment') {
                    text.textContent = start.name + ' : ' + (start.past ? 'remboursement commencé le ' : 'début du remboursement le ') + dayText(start.date);
                    right.textContent = 'mensualité : ' + eur(start.amount) + '/mois';
                } else {
                    text.textContent = start.name + ' : ' + (start.past ? 'a commencé le ' : 'commence le ') + dayText(start.date) + ' (première échéance)';
                    right.textContent = 'mensualité ajoutée : ' + eur(start.amount) + '/mois';
                }
            }
            left.append(this.swatch({ kind: 'marker', direction: entry.end ? 'down' : 'up', color: 'currentColor' }), text);
            item.append(left, right);
            list.append(item);
        });
    }

    renderTable(indexes) {
        const data = this.payload;
        const total = data.total;
        const today = data.today_index;
        const columns = [];
        const ratio = (value) => (value === null ? '—' : pct(value));
        // Mois passés : la ligne dit déjà « réalisé » ; le reste à vivre n'y déduit pas les courses.
        const livingCell = (index) => (index < today && total.living[index] !== null && total.living[index] !== undefined ? [money(total.living[index]), 'hors courses'] : money(total.living[index]));
        if (this.budget()) {
            columns.push(['Revenus (€/mois)', (index) => eur(total.income[index])]);
            columns.push(['Mensualités des prêts (€/mois)', (index) => eur(total.loans[index])]);
            columns.push(['Charges fixes, récurrences et autres (€/mois)', (index) => eur(total.charges[index])]);
            // Mois passés : la ligne dit déjà « réalisé » ; le reste à vivre n'y déduit pas les courses.
            columns.push(['Reste à vivre (€/mois)', (index) => (index < today ? [eur(total.living[index]), 'hors courses'] : eur(total.living[index]))]);
            columns.push(["Taux d'endettement", (index) => ratio(total.ratio[index])]);
        } else if (this.focus) {
            const focus = this.focus;
            columns.push(['Capital restant dû en fin de mois', (index) => (focus.capital[index] === null ? '—' : eur(focus.capital[index]))]);
            columns.push(['Mensualité (€/mois)', (index) => eur(focus.payment[index])]);
            if (this.hasInterest || this.hasInsurance) {
                columns.push(['dont capital remboursé', (index) => eur(focus.principal[index])]);
                if (this.hasInterest) {
                    columns.push(['dont intérêts', (index) => eur(focus.interest[index])]);
                }
                if (this.hasInsurance) {
                    columns.push(['dont assurance', (index) => eur(focus.insurance[index])]);
                }
            }
            columns.push(["Part du taux d'endettement", (index) => ratio(focus.ratio[index])]);
            columns.push(['Reste à vivre, tous prêts (€/mois)', livingCell]);
        } else if (this.viewKey === 'loans') {
            this.groups.forEach((group) => columns.push([group.name, (index) => [eur(group.capital[index]), eur(group.payment[index]) + '/mois'], 'capital restant dû · mensualité']));
            columns.push(['Mensualités, total (€/mois)', (index) => eur(total.payment[index])]);
            columns.push(["Taux d'endettement", (index) => ratio(total.ratio[index])]);
            columns.push(['Reste à vivre (€/mois)', livingCell]);
        } else {
            columns.push(['Capital restant dû en fin de mois', (index) => eur(total.capital[index])]);
            columns.push(['Mensualités (€/mois)', (index) => eur(total.payment[index])]);
            if (this.hasInterest || this.hasInsurance) {
                columns.push(['dont capital remboursé', (index) => eur(total.principal[index])]);
                if (this.hasInterest) {
                    columns.push(['dont intérêts', (index) => eur(total.interest[index])]);
                }
                if (this.hasInsurance) {
                    columns.push(['dont assurance', (index) => eur(total.insurance[index])]);
                }
            }
            columns.push(["Taux d'endettement", (index) => ratio(total.ratio[index])]);
            columns.push(['Reste à vivre (€/mois)', livingCell]);
        }

        const head = document.createElement('tr');
        const first = document.createElement('th');
        first.scope = 'col';
        first.className = 'bg-slate-50 px-3 py-2';
        first.textContent = 'Mois';
        head.append(first);
        columns.forEach(([label, , hint]) => {
            const cell = document.createElement('th');
            cell.scope = 'col';
            cell.className = 'bg-slate-50 px-3 py-2 text-right';
            cell.textContent = label;
            if (hint) {
                const small = document.createElement('span');
                small.className = 'block font-normal';
                small.textContent = hint;
                cell.append(small);
            }
            head.append(cell);
        });
        this.headTarget.replaceChildren(head);

        this.rowsTarget.replaceChildren(...indexes.map((index) => {
            const row = document.createElement('tr');
            if (index === today) {
                row.className = 'bg-brand-50 font-semibold';
            }
            const month = document.createElement('th');
            month.scope = 'row';
            month.className = 'whitespace-nowrap px-3 py-1.5 text-left font-medium';
            month.textContent = monthShort.format(toDate(data.months[index]));
            const when = document.createElement('span');
            when.className = 'block text-xs font-normal text-slate-600';
            when.textContent = index < today ? 'réalisé' : (index === today ? 'mois en cours' : 'prévu');
            month.append(when);
            row.append(month);
            columns.forEach(([, value]) => {
                const cell = document.createElement('td');
                cell.className = 'whitespace-nowrap px-3 py-1.5 text-right tabular-nums';
                const content = value(index);
                if (Array.isArray(content)) {
                    content.forEach((part, position) => {
                        const span = document.createElement('span');
                        span.className = position === 0 ? 'block' : 'block text-xs text-slate-600';
                        span.textContent = part;
                        cell.append(span);
                    });
                } else {
                    cell.textContent = content;
                }
                row.append(cell);
            });
            return row;
        }));
    }

    syncButtons() {
        const finished = this.payload.today_index > this.range[1];
        this.periodTargets.forEach((button) => {
            this.press(button, button.dataset.period === this.periodKey);
            // Prêt terminé : plus rien à venir, seule « Depuis le début » a un sens.
            if (this.budget()) {
                // Accueil : « Jusqu'à la fin » suit la fin du dernier prêt en cours, s'il y en a une.
                button.disabled = button.dataset.period === 'end' && this.payload.end_index === null;
                button.title = button.disabled ? 'Aucun prêt en cours n\'a de date de fin connue'
                    : (button.dataset.period === 'end' && this.payload.open_ended > 0 ? openEndedText(this.payload.open_ended) : '');
                return;
            }
            button.disabled = finished && button.dataset.period !== 'all';
            button.title = button.disabled ? "Prêt terminé : aucune échéance à venir" : '';
        });
        this.viewTargets.forEach((button) => this.press(button, button.dataset.view === this.viewKey));
    }

    /* Bouton enfoncé : couleur de marque, sans le survol gris (que le thème sombre ferait passer devant). */
    press(button, pressed) {
        button.setAttribute('aria-pressed', String(pressed));
        button.classList.toggle('bg-brand-700', pressed);
        button.classList.toggle('text-white', pressed);
        button.classList.toggle('text-slate-700', !pressed);
        button.classList.toggle('hover:bg-slate-100', !pressed);
    }

    setStatus(text) {
        if (text === null) {
            this.statusTarget.classList.add('hidden');
            return;
        }
        this.statusTarget.textContent = text;
        this.statusTarget.classList.remove('hidden');
    }

    fade(hex, alpha) {
        const value = hex.replace('#', '');
        const red = parseInt(value.slice(0, 2), 16);
        const green = parseInt(value.slice(2, 4), 16);
        const blue = parseInt(value.slice(4, 6), 16);

        return 'rgba(' + red + ', ' + green + ', ' + blue + ', ' + alpha + ')';
    }
}
