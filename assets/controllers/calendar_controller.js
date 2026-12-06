/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { parseTime } from './time_input_controller.js';

/*
 * Planning des gardes d'une nounou.
 *
 * - Le calendrier ne charge que la periode affichee (les evenements viennent du serveur par intervalle).
 * - Saisie: clic ou selection dans la grille, bouton "Nouvelle garde" (un ou plusieurs jours), ou vignette glissee
 *   sur un jour. Les heures passent par le champ rapide (time-input).
 * - Une modification qui chevauche une autre garde, ou qui touche un mois deja solde, revient du serveur
 *   avec une demande d'accord: elle n'est enregistree qu'apres confirmation.
 * - Un bandeau resume le mois affiche (realise, prevu, etat du paiement).
 */
const WEEKDAYS = [['1', 'L'], ['2', 'M'], ['3', 'M'], ['4', 'J'], ['5', 'V'], ['6', 'S'], ['0', 'D']];
const FIELD = 'field';
const LABEL = 'field-label';
// Heures affichees par defaut dans les vues Semaine et Jour; elles s'elargissent pour montrer toutes les gardes.
const DEFAULT_FIRST_HOUR = 6;
const DEFAULT_LAST_HOUR = 19;

export default class extends Controller {
    static targets = ['calendar', 'calendarPanel', 'listPanel', 'list', 'title', 'summary', 'viewButton', 'modeButton', 'presets', 'notes'];

    static values = {
        nannyId: String,
        currentDate: String,
        csrfToken: String,
        defaultStart: String,
        defaultEnd: String,
        defaultMeals: Number,
        eventsUrl: String,
        summaryUrl: String,
        children: Array,
        defaultChild: String,
        suggestions: Array,
        presetUrl: String,
        presetToken: String,
        severalNannies: Boolean,
    };

    async connect() {
        if (!this.hasCalendarTarget) {
            return;
        }

        const [
            { Calendar },
            { default: dayGridPlugin },
            { default: timeGridPlugin },
            { default: interactionPlugin, Draggable },
            { default: frLocale },
            { Notyf },
            { default: Swal },
        ] = await Promise.all([
            import('@fullcalendar/core'),
            import('@fullcalendar/daygrid'),
            import('@fullcalendar/timegrid'),
            import('@fullcalendar/interaction'),
            import('@fullcalendar/core/locales/fr'),
            import('notyf'),
            import('sweetalert2'),
        ]);

        this.Swal = Swal;
        this.notyf = new Notyf({ duration: 3500, position: { x: 'right', y: 'top' } });
        this.listMode = false;
        const isMobile = window.matchMedia('(max-width: 767px)').matches;
        this.lastDrop = 0;

        this.calendar = new Calendar(this.calendarTarget, {
            plugins: [dayGridPlugin, timeGridPlugin, interactionPlugin],
            initialView: isMobile ? 'timeGridDay' : 'timeGridWeek',
            timeZone: 'local',
            firstDay: 1,
            initialDate: this.currentDateValue,
            locale: frLocale,
            headerToolbar: false,
            slotMinTime: String(DEFAULT_FIRST_HOUR).padStart(2, '0') + ':00:00',
            slotMaxTime: String(DEFAULT_LAST_HOUR).padStart(2, '0') + ':00:00',
            slotDuration: '00:30:00',
            // Hauteur libre: la grille prend la place de ses heures, sans defilement interne ni espace perdu.
            contentHeight: 'auto',
            expandRows: false,
            dayMaxEvents: 4,
            // Telephone: on glisse et on selectionne apres un appui court, pas apres une seconde.
            longPressDelay: 300,
            eventLongPressDelay: 300,
            selectLongPressDelay: 300,
            selectable: true,
            editable: true,
            droppable: true,
            nowIndicator: true,
            allDaySlot: false,
            eventOverlap: true,
            eventDisplay: 'block',
            // Les jours feries existent en deux exemplaires: journee entiere (vue Mois) et horaire (vues Semaine et Jour).
            eventClassNames: (arg) => (arg.event.extendedProps.timed && arg.view.type === 'dayGridMonth' ? ['hidden'] : []),
            events: (info, success, failure) => this.loadEvents(info).then(success).catch(failure),
            select: (info) => this.openCreateDialog(info.start, info.allDay ? null : info.end),
            dateClick: (info) => this.openCreateDialog(info.date, null),
            drop: (info) => this.dropPreset(info),
            eventContent: (arg) => this.renderEvent(arg),
            eventDidMount: (arg) => this.describeEvent(arg),
            eventDrop: (info) => this.persistEventMove(info),
            eventResize: (info) => this.persistEventMove(info),
            eventClick: (info) => this.openEditDialog(info.event),
            datesSet: () => this.afterDatesChange(),
            eventsSet: () => this.afterEventsChange(),
        });

        if (this.hasPresetsTarget) {
            this.draggable = new Draggable(this.presetsTarget, {
                itemSelector: '[data-preset-start]',
                longPressDelay: 250,
                eventData: (element) => ({ title: element.dataset.presetStart + ' - ' + element.dataset.presetEnd, duration: '01:00', create: false, backgroundColor: '#0f766e', borderColor: '#115e59' }),
            });
        }
        this.calendar.render();
        this.showPanels();
    }

    disconnect() {
        if (this.draggable) {
            this.draggable.destroy();
        }
        if (this.calendar) {
            this.calendar.destroy();
        }
    }

    // ------------------------------------------------------------------ Chargement

    loadEvents(info) {
        const url = new URL(this.eventsUrlValue, window.location.origin);
        url.searchParams.set('start', this.formatDate(info.start));
        url.searchParams.set('end', this.formatDate(info.end));
        return fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }).then(async (response) => {
            const data = await response.json().catch(() => null);
            if (!response.ok || !Array.isArray(data)) {
                throw new Error((data && data.error) || 'Le planning n\'a pas pu être chargé.');
            }
            return data;
        }).catch((error) => {
            this.notyf.error(error.message);
            throw error;
        });
    }

    reload() {
        this.calendar.refetchEvents();
        this.refreshSummary();
    }

    afterDatesChange() {
        if (this.hasTitleTarget) {
            this.titleTarget.textContent = this.calendar.view.title;
        }
        this.viewButtonTargets.forEach((button) => {
            const active = !this.listMode && button.dataset.view === this.calendar.view.type;
            this.press(button, active);
        });
        this.refreshSummary();
    }

    afterEventsChange() {
        this.renderList();
        this.renderNotes();
        this.fitHours();
    }

    /**
     * Les vues Semaine et Jour montrent les heures utiles: de 6 h a 19 h au moins, plus tot ou plus tard
     * quand une garde de la periode le demande (jamais de garde coupee).
     */
    fitHours() {
        if (!this.calendar || this.calendar.view.type === 'dayGridMonth') {
            return;
        }
        let first = DEFAULT_FIRST_HOUR;
        let last = DEFAULT_LAST_HOUR;
        this.calendar.getEvents()
            .filter((event) => event.display !== 'background' && !event.allDay && event.start)
            .forEach((event) => {
                first = Math.min(first, event.start.getHours());
                const end = event.end || this.addMinutes(event.start, 30);
                const sameDay = this.formatDate(end) === this.formatDate(event.start);
                last = Math.max(last, sameDay ? end.getHours() + (end.getMinutes() > 0 ? 1 : 0) : 24);
            });
        const min = String(first).padStart(2, '0') + ':00:00';
        const max = (last >= 24 ? '24' : String(last).padStart(2, '0')) + ':00:00';
        if (this.calendar.getOption('slotMinTime') !== min || this.calendar.getOption('slotMaxTime') !== max) {
            this.calendar.setOption('slotMinTime', min);
            this.calendar.setOption('slotMaxTime', max);
        }
    }

    /** Mois que le bandeau resume: celui du milieu de la periode affichee. */
    summaryMonth() {
        const view = this.calendar.view;
        const middle = new Date((view.currentStart.getTime() + view.currentEnd.getTime()) / 2);
        return middle.getFullYear() + '-' + String(middle.getMonth() + 1).padStart(2, '0');
    }

    refreshSummary() {
        if (!this.hasSummaryTarget || !this.summaryUrlValue) {
            return;
        }
        const url = new URL(this.summaryUrlValue, window.location.origin);
        url.searchParams.set('month', this.summaryMonth());
        fetch(url, { headers: { Accept: 'application/json' } })
            .then((response) => (response.ok ? response.json() : null))
            .then((data) => {
                if (data) {
                    this.renderSummary(data);
                }
            })
            .catch(() => {});
    }

    renderSummary(data) {
        const money = (value) => new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value) + ' ' + data.currency;
        const hours = (value) => new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value) + ' h';
        const cell = (label, value, hint) => '<div class="min-w-0"><p class="text-xs font-medium text-slate-600">' + label + '</p><p class="text-lg font-semibold tabular-nums text-slate-900">' + value + '</p><p class="text-xs text-slate-600">' + hint + '</p></div>';
        let payment = '<div class="min-w-0"><p class="text-xs font-medium text-slate-600">Paiement du mois</p><p class="text-sm text-slate-600">Aucune garde réalisée ce mois</p></div>';
        if (data.payment) {
            const remaining = Math.round((data.payment.due - data.payment.paid) * 100) / 100;
            let state;
            if (data.payment.settled) {
                state = 'Soldé';
            } else if (!data.monthEnded) {
                // Un mois qui n'est pas fini n'est pas encore a solder.
                state = 'En cours';
            } else {
                state = data.payment.paid > 0 ? 'Reste ' + money(Math.max(remaining, 0)) + ' à verser' : 'À solder';
            }
            const hint = (data.payment.adjustment !== 0 ? 'dont reliquat ' + (data.payment.adjustment > 0 ? '+' : '−') + money(Math.abs(data.payment.adjustment)) + ' · ' : '') + 'versé ' + money(data.payment.paid);
            payment = '<div class="min-w-0"><p class="text-xs font-medium text-slate-600">Paiement du mois</p><p class="text-lg font-semibold text-slate-900">' + state + '</p><p class="text-xs text-slate-600">' + hint + ' · <a class="font-medium text-brand-700 hover:text-brand-900" href="' + data.payment.url + '">voir le paiement</a></p></div>';
        }
        this.summaryTarget.innerHTML =
            '<p class="text-base font-semibold capitalize-first text-slate-900 lg:w-36">' + this.escapeHtml(data.month) + '</p>'
            + '<div class="grid flex-1 grid-cols-2 gap-x-6 gap-y-3 lg:grid-cols-4">'
            + cell('Réalisé', money(data.realized.amount), hours(data.realized.hours) + (data.realized.meals > 0 ? ' · ' + data.realized.meals + ' repas' : ''))
            + cell('Encore prévu', money(data.planned.amount), data.planned.count + ' garde' + (data.planned.count > 1 ? 's' : '') + ' · ' + hours(data.planned.hours))
            + cell('Attendu pour le mois', money(data.expected), 'réalisé + prévu + reliquats')
            + payment
            + '</div>';
    }

    /** Jours feries et vacances de la periode affichee, en clair sous le calendrier. */
    renderNotes() {
        if (!this.hasNotesTarget) {
            return;
        }
        const short = new Intl.DateTimeFormat('fr-FR', { weekday: 'short', day: '2-digit', month: '2-digit' });
        const day = new Intl.DateTimeFormat('fr-FR', { day: '2-digit', month: '2-digit' });
        const seen = new Set();
        const parts = [];
        this.calendar.getEvents()
            .filter((event) => event.display === 'background' && event.allDay && !event.extendedProps.timed)
            .sort((a, b) => a.start - b.start)
            .forEach((event) => {
                const key = event.title + event.startStr;
                if (seen.has(key)) {
                    return;
                }
                seen.add(key);
                if (event.extendedProps.kind === 'school') {
                    const last = this.addDays(event.end || event.start, -1);
                    parts.push(this.escapeHtml(event.title) + ' du ' + day.format(event.start) + ' au ' + day.format(last));
                } else {
                    parts.push(short.format(event.start) + ' : ' + this.escapeHtml(event.title));
                }
            });
        this.notesTarget.innerHTML = parts.length > 0 ? '<i class="fa-regular fa-calendar mr-1" aria-hidden="true"></i>' + parts.join(' · ') : '';
        this.notesTarget.classList.toggle('hidden', parts.length === 0);
    }

    // ------------------------------------------------------------------ Barre d'outils

    previous() {
        this.calendar.prev();
    }

    next() {
        this.calendar.next();
    }

    today() {
        this.calendar.today();
    }

    setView(event) {
        this.listMode = false;
        this.showPanels();
        this.calendar.changeView(event.currentTarget.dataset.view);
    }

    showCalendar() {
        this.listMode = false;
        this.showPanels();
        this.afterDatesChange();
        this.calendar.updateSize();
    }

    /** La liste montre un mois entier, et se parcourt avec les memes fleches que le calendrier. */
    showList() {
        this.listMode = true;
        this.showPanels();
        if (this.calendar.view.type !== 'dayGridMonth') {
            this.calendar.changeView('dayGridMonth');
        } else {
            this.afterDatesChange();
        }
        this.renderList();
    }

    showPanels() {
        if (this.hasCalendarPanelTarget) {
            this.calendarPanelTarget.classList.toggle('hidden', this.listMode);
        }
        if (this.hasListPanelTarget) {
            this.listPanelTarget.classList.toggle('hidden', !this.listMode);
        }
        this.modeButtonTargets.forEach((button) => {
            this.press(button, (button.dataset.mode === 'list') === this.listMode);
        });
    }

    /** Bouton d'un groupe exclusif: sombre quand il est actif. */
    press(button, active) {
        button.classList.toggle('bg-brand-700', active);
        button.classList.toggle('text-white', active);
        button.classList.toggle('text-slate-700', !active);
        button.classList.toggle('hover:bg-slate-50', !active);
        button.setAttribute('aria-pressed', active ? 'true' : 'false');
    }

    /** Affiche une erreur, sauf quand l'utilisateur a lui-meme renonce a la modification. */
    fail(error) {
        if (!error || !error.abandoned) {
            this.notyf.error(error ? error.message : 'La demande a échoué.');
        }
    }

    // ------------------------------------------------------------------ Saisie

    /** Clic ou selection dans la grille: une garde ce jour-la. */
    async openCreateDialog(start, end) {
        const timed = this.calendar.view.type !== 'dayGridMonth';
        const startTime = timed ? this.formatTime(start) : (this.defaultStartValue || '08:00');
        const endTime = timed ? this.formatTime(end || this.addMinutes(start, 60)) : (this.defaultEndValue || '17:00');
        await this.createFromDialog({ date: this.formatDate(start), startTime, endTime, repeat: false });
    }

    /** Bouton "Nouvelle garde": la date se choisit, et la garde peut etre repetee sur plusieurs jours. */
    async openQuickAdd() {
        const base = this.calendar.view.type === 'timeGridDay' ? this.calendar.view.currentStart : new Date();
        await this.createFromDialog({ date: this.formatDate(base), startTime: this.defaultStartValue || '08:00', endTime: this.defaultEndValue || '17:00', repeat: true, editableDate: true });
    }

    async createFromDialog(options) {
        const result = await this.careDialog('Nouvelle garde', {
            date: options.date,
            startTime: options.startTime,
            endTime: options.endTime,
            meals: options.meals ?? (this.defaultMealsValue || 0),
            member: this.defaultChildValue || '',
            editableDate: options.editableDate === true,
            repeat: options.repeat === true,
            confirmText: 'Créer',
        });
        if (!result.isConfirmed) {
            return;
        }
        const values = result.value;
        const days = this.repeatDays(values);
        let created = 0;
        for (const day of days) {
            try {
                await this.request('/care/create', 'POST', this.payload(day, values));
                created += 1;
            } catch (error) {
                if (!error.abandoned) {
                    this.notyf.error(this.formatReadableDate(this.parseDate(day)) + ' : ' + error.message);
                }
            }
        }
        if (created > 0) {
            this.notyf.success(created > 1 ? created + ' gardes créées.' : 'La garde a été créée.');
        }
        this.reload();
    }

    /** Jours concernes par une saisie: le jour choisi, ou chaque jour coche jusqu'a la date de fin. */
    repeatDays(values) {
        if (!values.until || values.until <= values.date) {
            return [values.date];
        }
        const days = [];
        const last = this.parseDate(values.until);
        for (let cursor = this.parseDate(values.date); cursor <= last && days.length < 62; cursor = this.addDays(cursor, 1)) {
            if (values.weekdays.length === 0 || values.weekdays.includes(String(cursor.getDay()))) {
                days.push(this.formatDate(cursor));
            }
        }
        return days;
    }

    /** Petite fenetre de creation d'une vignette, sans quitter le planning. La gestion complete est dans "Modeles". */
    async newPreset() {
        if (!this.Swal || !this.presetUrlValue) {
            return;
        }
        const suggestions = this.escapeHtml(JSON.stringify(this.suggestionsValue || []));
        const scope = this.severalNanniesValue
            ? '<label class="flex items-center gap-2 text-sm text-slate-700"><input id="preset-all" type="checkbox" checked class="rounded border-slate-300"> Pour toutes les nounous</label>'
            : '';
        const result = await this.Swal.fire({
            title: 'Nouvelle vignette',
            width: '34rem',
            html: '<div class="space-y-4 text-left"><p class="text-sm text-slate-500">Un créneau prêt à l\'emploi, à glisser ensuite sur les jours concernés.</p>'
                + '<div class="grid grid-cols-1 gap-4 sm:grid-cols-2"><div><label class="' + LABEL + '" for="preset-start">Début</label><input id="preset-start" type="text" value="' + this.escapeHtml(this.defaultStartValue) + '" class="' + FIELD + ' mt-1" data-controller="time-input" data-time-input-suggestions-value="' + suggestions + '"></div>'
                + '<div><label class="' + LABEL + '" for="preset-end">Fin</label><input id="preset-end" type="text" value="' + this.escapeHtml(this.defaultEndValue) + '" class="' + FIELD + ' mt-1" data-controller="time-input" data-time-input-suggestions-value="' + suggestions + '"></div></div>'
                + '<div class="grid grid-cols-1 gap-4 sm:grid-cols-2"><div><label class="' + LABEL + '" for="preset-meals">Repas</label><input id="preset-meals" type="number" min="0" max="9" step="1" value="0" class="' + FIELD + ' mt-1"></div>'
                + '<div><label class="' + LABEL + '" for="preset-label">Nom (facultatif)</label><input id="preset-label" type="text" maxlength="80" class="' + FIELD + ' mt-1"></div></div>'
                + scope + '</div>',
            confirmButtonText: 'Ajouter la vignette',
            showCancelButton: true,
            cancelButtonText: 'Annuler',
            focusConfirm: false,
            preConfirm: () => {
                const startTime = parseTime(document.getElementById('preset-start').value);
                const endTime = parseTime(document.getElementById('preset-end').value);
                const meals = Number.parseInt(document.getElementById('preset-meals').value, 10);
                if (startTime === null || endTime === null) {
                    this.Swal.showValidationMessage('Saisissez les heures comme 06:45, 645 ou 6h45.');
                    return false;
                }
                if (startTime === endTime) {
                    this.Swal.showValidationMessage('La fin doit différer du début.');
                    return false;
                }
                if (!Number.isInteger(meals) || meals < 0 || meals > 9) {
                    this.Swal.showValidationMessage('Le nombre de repas doit être un entier entre 0 et 9.');
                    return false;
                }
                const all = document.getElementById('preset-all');
                return { startTime, endTime, meals, label: document.getElementById('preset-label').value, all: all ? all.checked : true };
            },
        });
        if (!result.isConfirmed) {
            return;
        }
        // Envoi classique: la page se recharge sur la meme periode, la vignette a sa place dans la liste.
        const form = document.createElement('form');
        form.method = 'post';
        form.action = this.presetUrlValue;
        const fields = {
            _token: this.presetTokenValue,
            nanny: this.nannyIdValue,
            current_date: this.formatDate(this.calendar.getDate()),
            start_time: result.value.startTime,
            end_time: result.value.endTime,
            meals: String(result.value.meals),
            label: result.value.label,
        };
        if (result.value.all) {
            fields.all_nannies = '1';
        }
        Object.entries(fields).forEach(([name, value]) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            form.appendChild(input);
        });
        document.body.appendChild(form);
        form.submit();
    }

    /**
     * Vignette touchee ou cliquee (sans la glisser): la fenetre de creation s'ouvre aux horaires de la vignette,
     * sur le jour affiche. C'est le geste du telephone, ou glisser une vignette reste possible apres un appui long.
     */
    async usePreset(event) {
        if (event.type === 'keydown' && ![' ', 'Enter'].includes(event.key)) {
            return;
        }
        if (Date.now() - this.lastDrop < 600) {
            return;
        }
        event.preventDefault();
        const data = event.currentTarget.dataset;
        const base = this.calendar.view.type === 'timeGridDay' ? this.calendar.view.currentStart : (this.calendar.view.type === 'dayGridMonth' ? this.calendar.getDate() : new Date());
        await this.createFromDialog({ date: this.formatDate(base), startTime: data.presetStart, endTime: data.presetEnd, meals: Number.parseInt(data.presetMeals || '0', 10), repeat: true, editableDate: true });
    }

    /** Vignette lachee sur un jour: une garde aux horaires de la vignette. */
    dropPreset(info) {
        const data = info.draggedEl.dataset;
        if (!data.presetStart) {
            return;
        }
        this.lastDrop = Date.now();
        const day = this.formatDate(info.date);
        this.request('/care/create', 'POST', this.payload(day, { startTime: data.presetStart, endTime: data.presetEnd, meals: Number.parseInt(data.presetMeals || '0', 10), member: this.defaultChildValue || '' }))
            .then(() => this.notyf.success('Garde ajoutée le ' + this.formatReadableDate(this.parseDate(day)) + '.'))
            .catch((error) => this.fail(error))
            .finally(() => this.reload());
    }

    async openEditDialog(event) {
        if (event.display === 'background') {
            return;
        }
        if (event.extendedProps.displayOnly) {
            await this.Swal.fire({
                title: event.title,
                text: event.extendedProps.notes || 'Période d’indisponibilité. La modification se fait depuis l’écran Indisponibilités.',
                icon: 'info',
                confirmButtonText: 'Fermer',
            });
            return;
        }
        const start = new Date(event.start);
        const end = event.end ? new Date(event.end) : this.addMinutes(start, 30);
        const result = await this.careDialog('Modifier la garde', {
            date: this.formatDate(start),
            startTime: this.formatTime(start),
            endTime: this.formatTime(end),
            meals: Number.parseInt(event.extendedProps.meals || 0, 10),
            member: event.extendedProps.member || '',
            editableDate: true,
            repeat: false,
            confirmText: 'Enregistrer',
            event,
        });
        if (result.isDenied) {
            await this.statusDialog(event);
            return;
        }
        if (result.dismiss === 'duplicate') {
            await this.duplicateDialog(event);
            return;
        }
        if (result.dismiss === 'delete') {
            await this.handleEventDelete(event);
            return;
        }
        if (result.dismiss === 'state') {
            await this.quickStatus(event, result.state);
            return;
        }
        if (!result.isConfirmed) {
            return;
        }
        const values = result.value;
        this.request('/care/update/' + event.id, 'PATCH', this.payload(values.date, values))
            .then(() => this.notyf.success('La garde a été mise à jour.'))
            .catch((error) => this.fail(error))
            .finally(() => this.reload());
    }

    async duplicateDialog(event) {
        const start = new Date(event.start);
        const end = event.end ? new Date(event.end) : this.addMinutes(start, 30);
        const result = await this.Swal.fire({
            title: 'Dupliquer la garde',
            html: '<div class="space-y-3 text-left"><p class="text-sm text-slate-600">' + this.formatTime(start) + ' - ' + this.formatTime(end) + ' · mêmes repas</p>'
                + '<label class="' + LABEL + '" for="care-copy-date">Le</label><input id="care-copy-date" type="date" value="' + this.formatDate(this.addDays(start, 1)) + '" class="' + FIELD + '"></div>',
            showCancelButton: true,
            confirmButtonText: 'Dupliquer',
            cancelButtonText: 'Annuler',
            preConfirm: () => {
                const date = document.getElementById('care-copy-date').value;
                if (!date) {
                    this.Swal.showValidationMessage('Choisissez la date de la copie.');
                    return false;
                }
                return date;
            },
        });
        if (!result.isConfirmed) {
            return;
        }
        this.request('/care/create', 'POST', this.payload(result.value, { startTime: this.formatTime(start), endTime: this.formatTime(end), meals: Number.parseInt(event.extendedProps.meals || 0, 10), member: event.extendedProps.member || '' }))
            .then(() => this.notyf.success('Garde dupliquée.'))
            .catch((error) => this.fail(error))
            .finally(() => this.reload());
    }

    persistEventMove(info) {
        const event = info.event;
        if (event.extendedProps.displayOnly || event.display === 'background') {
            info.revert();
            return;
        }
        const end = event.end || this.addMinutes(event.start, 30);
        const payload = {
            nanny: this.nannyIdValue,
            start: this.formatDateTime(event.start),
            end: this.formatDateTime(end),
            meals: Number.parseInt(event.extendedProps.meals || 0, 10),
        };
        this.request('/care/update/' + event.id, 'PATCH', payload)
            .then(() => this.notyf.success('La garde a été déplacée.'))
            .catch((error) => {
                info.revert();
                this.fail(error);
            })
            .finally(() => this.reload());
    }

    async handleEventDelete(event) {
        if (event.extendedProps.displayOnly) {
            return;
        }
        const result = await this.Swal.fire({
            title: 'Supprimer la garde ?',
            text: this.formatReadableDate(event.start) + ' de ' + this.formatTime(event.start) + ' à ' + this.formatTime(event.end),
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Supprimer',
            cancelButtonText: 'Annuler',
            customClass: { confirmButton: 'is-danger' },
            focusCancel: true,
        });
        if (!result.isConfirmed) {
            return;
        }
        this.request('/care/delete/' + event.id, 'DELETE', {})
            .then(() => this.notyf.success('La garde a été supprimée.'))
            .catch((error) => this.fail(error))
            .finally(() => this.reload());
    }

    // ------------------------------------------------------------------ Templates

    async applyTemplate(event) {
        const button = event.currentTarget;
        const startDate = this.templateStartDate(button);
        const preview = await this.previewTemplate(button, startDate).catch((error) => {
            this.notyf.error(error.message);
            return null;
        });
        if (!preview) {
            return;
        }
        const created = preview.accepted_count;
        const refusedCount = preview.rejected_count;
        const plural = (count, one, many) => count + ' ' + (count > 1 ? many : one);
        // Chaque creneau refuse est montre avec son motif; sans motif detaille, on garde la liste des conflits.
        const details = preview.rejected.length > 0 ? preview.rejected : preview.conflicts;
        const refused = details.length > 0
            ? '<div class="mt-3 max-h-72 overflow-y-auto text-left text-sm"><p class="mb-1 font-medium text-slate-800">Créneaux qui ne seront pas créés :</p><ul class="space-y-1 text-slate-700">' + details.map((item) => '<li><span class="font-medium tabular-nums">' + this.escapeHtml(item.label) + '</span>' + (item.reason ? ' <span class="text-slate-600">— ' + this.escapeHtml(item.reason) + '</span>' : '') + '</li>').join('') + '</ul></div>'
            : '';
        const summary = created === 0
            ? 'Aucun créneau ne peut être créé' + (refusedCount > 0 ? ' : ' + plural(refusedCount, 'créneau refusé', 'créneaux refusés') + '.' : '.')
            : plural(created, 'créneau sera créé', 'créneaux seront créés') + (refusedCount > 0 ? ', ' + plural(refusedCount, 'refusé', 'refusés') + '.' : '.');
        const result = await this.Swal.fire({
            title: 'Appliquer cette semaine type ?',
            html: '<div class="space-y-1 text-left"><p class="text-sm text-slate-600">Semaine du ' + this.escapeHtml(this.formatReadableDate(startDate)) + '</p>'
                + '<p class="text-sm font-semibold text-slate-900">' + summary + '</p>' + refused + '</div>',
            icon: created === 0 ? 'info' : 'question',
            showCancelButton: true,
            showConfirmButton: created > 0,
            confirmButtonText: 'Appliquer',
            cancelButtonText: created > 0 ? 'Annuler' : 'Fermer',
        });
        if (!result.isConfirmed) {
            return;
        }
        const form = document.createElement('form');
        form.method = 'post';
        form.action = button.dataset.templateUrl;
        form.className = 'hidden';
        form.appendChild(this.hiddenInput('_token', button.dataset.templateToken));
        form.appendChild(this.hiddenInput('start', this.formatDate(startDate)));
        document.body.appendChild(form);
        form.submit();
    }

    previewTemplate(button, startDate) {
        const body = new FormData();
        body.append('_token', button.dataset.templateToken);
        body.append('start', this.formatDate(startDate));
        return fetch(button.dataset.templatePreviewUrl, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body,
        }).then(async (response) => {
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(data.error || 'La prévisualisation a échoué.');
            }
            return { accepted_count: data.accepted_count || 0, rejected_count: data.rejected_count || 0, conflicts: data.conflicts || [], rejected: data.rejected || [] };
        });
    }

    templateStartDate(button) {
        const offset = Number.parseInt(button.dataset.templateWeekOffset || '0', 10);
        const monday = this.addDays(this.calendar.getDate(), -((this.calendar.getDate().getDay() + 6) % 7));
        return this.addDays(monday, Number.isInteger(offset) ? offset * 7 : 0);
    }

    // ------------------------------------------------------------------ Dialogues

    careDialog(title, options) {
        const suggestions = this.escapeHtml(JSON.stringify(this.suggestionsValue || []));
        const children = this.childrenValue || [];
        const childField = children.length === 0 ? '' : '<div><label class="' + LABEL + '" for="care-member">Enfant</label><select id="care-member" class="' + FIELD + ' mt-1"><option value="">Non précisé</option>'
            + children.map((child) => '<option value="' + this.escapeHtml(child.id) + '"' + (child.id === options.member ? ' selected' : '') + '>' + this.escapeHtml(child.name) + '</option>').join('') + '</select></div>';
        const dateField = options.editableDate
            ? '<div><label class="' + LABEL + '" for="care-date">Date</label><input id="care-date" type="date" value="' + options.date + '" class="' + FIELD + ' mt-1"></div>'
            : '<p class="text-sm font-medium text-slate-700">' + this.escapeHtml(this.formatReadableDate(this.parseDate(options.date))) + '</p><input id="care-date" type="hidden" value="' + options.date + '">';
        const repeatField = !options.repeat ? '' : '<details class="rounded-md border border-slate-200 p-3"><summary class="cursor-pointer text-sm font-medium text-slate-700">Répéter sur plusieurs jours</summary>'
            + '<div class="mt-3 space-y-3"><div><label class="' + LABEL + '" for="care-until">Jusqu\'au (inclus)</label><input id="care-until" type="date" class="' + FIELD + ' mt-1"></div>'
            + '<div><p class="' + LABEL + '">Jours concernés</p><div class="mt-1 flex flex-wrap gap-2">' + WEEKDAYS.map(([value, label], index) => '<label class="flex items-center gap-1 text-sm text-slate-700"><input type="checkbox" class="care-weekday rounded border-slate-300" value="' + value + '"' + (index < 5 ? ' checked' : '') + '>' + label + '</label>').join('') + '</div></div></div></details>';
        const presets = this.hasPresetsTarget ? Array.from(this.presetsTarget.querySelectorAll('[data-preset-start]')) : [];
        const presetField = presets.length === 0 ? '' : '<div><p class="' + LABEL + '">Vignettes</p><div class="mt-1 flex flex-wrap gap-1">' + presets.map((node) => '<button type="button" class="care-preset-pick rounded-md border border-brand-300 bg-brand-50 px-2 py-1 text-xs font-semibold text-brand-800 hover:bg-brand-100" data-start="' + node.dataset.presetStart + '" data-end="' + node.dataset.presetEnd + '" data-meals="' + (node.dataset.presetMeals || '0') + '">' + node.dataset.presetStart + ' - ' + node.dataset.presetEnd + '</button>').join('') + '</div></div>';

        const status = options.event ? (options.event.extendedProps.status || 'planned') : null;
        const stateButton = (value, label, first) => '<button type="button" class="care-state ' + (first ? '' : 'border-l border-slate-300 ') + 'min-h-[40px] px-3 py-2 text-sm font-medium ' + (status === value ? 'bg-brand-700 text-white' : 'text-slate-700 hover:bg-slate-50') + '" data-state="' + value + '" aria-pressed="' + (status === value ? 'true' : 'false') + '">' + label + '</button>';
        const stateField = !options.event ? '' : '<div><p class="' + LABEL + '">État de la garde</p><div class="mt-1 inline-flex overflow-hidden rounded-md border border-slate-300" role="group" aria-label="État de la garde">'
            + stateButton('planned', 'Prévue', true) + stateButton('realized', 'Réalisée', false) + stateButton('cancelled', 'Non réalisée', false) + '</div>'
            + '<p class="field-help">Prévue et Réalisée s\'appliquent tout de suite ; Non réalisée demande le motif.</p></div>';

        return this.Swal.fire({
            title,
            width: '34rem',
            html: '<div class="space-y-4 text-left">' + stateField + dateField + presetField
                + '<div class="grid grid-cols-1 gap-4 sm:grid-cols-2"><div><label class="' + LABEL + '" for="care-start-time">Début</label><input id="care-start-time" type="text" value="' + options.startTime + '" class="' + FIELD + ' mt-1" data-controller="time-input" data-time-input-suggestions-value="' + suggestions + '"></div>'
                + '<div><label class="' + LABEL + '" for="care-end-time">Fin</label><input id="care-end-time" type="text" value="' + options.endTime + '" class="' + FIELD + ' mt-1" data-controller="time-input" data-time-input-suggestions-value="' + suggestions + '"></div></div>'
                + '<div class="grid grid-cols-1 gap-4 sm:grid-cols-2"><div><label class="' + LABEL + '" for="care-meals">Repas</label><input id="care-meals" type="number" min="0" step="1" value="' + options.meals + '" class="' + FIELD + ' mt-1"></div>' + childField + '</div>'
                + repeatField
                + (options.event ? '<p class="flex flex-wrap items-center gap-x-5 gap-y-2 text-sm"><button type="button" id="care-duplicate" class="min-h-[32px] font-medium text-brand-700 underline decoration-brand-300 underline-offset-4 hover:text-brand-900">Dupliquer sur un autre jour</button><button type="button" id="care-delete" class="min-h-[32px] font-medium text-rose-700 underline decoration-rose-300 underline-offset-4 hover:text-rose-900">Supprimer cette garde</button></p>' : '')
                + '</div>',
            confirmButtonText: options.confirmText,
            showCancelButton: true,
            showDenyButton: Boolean(options.event),
            denyButtonText: 'Notes et détails',
            cancelButtonText: 'Annuler',
            focusConfirm: false,
            didOpen: (popup) => {
                popup.querySelectorAll('.care-preset-pick').forEach((button) => button.addEventListener('click', () => {
                    this.setField('care-start-time', button.dataset.start);
                    this.setField('care-end-time', button.dataset.end);
                    document.getElementById('care-meals').value = button.dataset.meals;
                }));
                const duplicate = popup.querySelector('#care-duplicate');
                if (duplicate) {
                    duplicate.addEventListener('click', () => this.Swal.close({ dismiss: 'duplicate' }));
                }
                const remove = popup.querySelector('#care-delete');
                if (remove) {
                    remove.addEventListener('click', () => this.Swal.close({ dismiss: 'delete' }));
                }
                popup.querySelectorAll('.care-state').forEach((button) => button.addEventListener('click', () => {
                    if (button.dataset.state !== status) {
                        this.Swal.close({ dismiss: 'state', state: button.dataset.state });
                    }
                }));
            },
            preConfirm: () => {
                const startTime = parseTime(document.getElementById('care-start-time').value);
                const endTime = parseTime(document.getElementById('care-end-time').value);
                const meals = Number.parseInt(document.getElementById('care-meals').value, 10);
                const date = document.getElementById('care-date').value;
                if (!date) {
                    this.Swal.showValidationMessage('La date est obligatoire.');
                    return false;
                }
                if (startTime === null || endTime === null) {
                    this.Swal.showValidationMessage('Saisissez les heures comme 06:45, 645 ou 6h45.');
                    return false;
                }
                if (startTime === endTime) {
                    this.Swal.showValidationMessage('La fin doit différer du début.');
                    return false;
                }
                if (!Number.isInteger(meals) || meals < 0) {
                    this.Swal.showValidationMessage('Le nombre de repas doit être un entier positif ou zéro.');
                    return false;
                }
                const member = document.getElementById('care-member');
                const until = document.getElementById('care-until');
                return {
                    date,
                    startTime,
                    endTime,
                    meals,
                    member: member ? member.value : '',
                    hasMember: Boolean(member),
                    until: until ? until.value : '',
                    weekdays: Array.from(document.querySelectorAll('.care-weekday:checked')).map((box) => box.value),
                };
            },
        });
    }

    setField(id, value) {
        const field = document.getElementById(id);
        field.value = value;
        field.dispatchEvent(new Event('input', { bubbles: true }));
    }

    /** Etat en un geste: « Prevue » et « Realisee » s'appliquent tout de suite; « Non realisee » demande son motif. */
    async quickStatus(event, state) {
        if (state === 'cancelled') {
            await this.statusDialog(event, 'cancelled');
            return;
        }
        this.request('/care/status/' + event.id, 'PATCH', {
            status: state,
            reason: event.extendedProps.reason || 'other',
            remunerated: false,
            notes: event.extendedProps.notes || '',
        })
            .then(() => this.notyf.success(state === 'realized' ? 'Garde marquée comme réalisée.' : 'Garde remise en prévue.'))
            .catch((error) => this.fail(error))
            .finally(() => this.reload());
    }

    async statusDialog(event, forcedStatus = null) {
        const currentStatus = forcedStatus || event.extendedProps.status || 'planned';
        const currentReason = event.extendedProps.reason || 'other';
        const currentNotes = event.extendedProps.notes || '';
        const reasons = [['child_absence', 'Absence enfant'], ['nanny_absence', 'Absence nounou'], ['paid_leave', 'Congé payé'], ['unpaid_leave', 'Congé non payé'], ['child_sick_leave', 'Arrêt maladie enfant'], ['nanny_sick_leave', 'Arrêt maladie nounou'], ['closure', 'Fermeture'], ['other', 'Autre']];
        const result = await this.Swal.fire({
            title: 'État et notes de la garde',
            html: '<div class="space-y-4 text-left">'
                + '<div><label class="' + LABEL + '" for="care-status">État</label>'
                + '<select id="care-status" class="' + FIELD + ' mt-1">'
                + '<option value="planned"' + (currentStatus === 'planned' ? ' selected' : '') + '>Prévue</option>'
                + '<option value="realized"' + (currentStatus === 'realized' ? ' selected' : '') + '>Réalisée</option>'
                + '<option value="cancelled"' + (currentStatus === 'cancelled' ? ' selected' : '') + '>Non réalisée (annulée)</option></select>'
                + '<p class="field-help">Une garde prévue le reste même une fois passée, tant que vous ne la marquez pas comme réalisée.</p></div>'
                + '<div id="care-cancel-fields" class="space-y-4"' + (currentStatus === 'cancelled' ? '' : ' hidden') + '>'
                + '<div><label class="' + LABEL + '" for="care-reason">Motif de non-réalisation</label>'
                + '<select id="care-reason" class="' + FIELD + ' mt-1">' + reasons.map(([value, label]) => '<option value="' + value + '"' + (currentReason === value ? ' selected' : '') + '>' + label + '</option>').join('') + '</select></div>'
                + '<label class="flex items-start gap-2 text-sm text-slate-700"><input id="care-remunerated" type="checkbox" class="mt-0.5 rounded border-slate-300"' + (event.extendedProps.remunerated && currentStatus === 'cancelled' ? ' checked' : '') + '><span><span class="font-medium">Rémunérer malgré la non-réalisation.</span> <span class="block text-xs text-slate-500">La garde annulée reste comptée dans le paiement du mois.</span></span></label></div>'
                + '<div><label class="' + LABEL + '" for="care-notes">Notes privées</label>'
                + '<textarea id="care-notes" rows="3" class="' + FIELD + ' mt-1">' + this.escapeHtml(currentNotes) + '</textarea></div></div>',
            showCancelButton: true,
            confirmButtonText: 'Enregistrer',
            cancelButtonText: 'Annuler',
            didOpen: (popup) => {
                const select = popup.querySelector('#care-status');
                const fields = popup.querySelector('#care-cancel-fields');
                select.addEventListener('change', () => {
                    fields.hidden = select.value !== 'cancelled';
                });
            },
            preConfirm: () => ({
                status: document.getElementById('care-status').value,
                reason: document.getElementById('care-reason').value,
                remunerated: document.getElementById('care-status').value === 'cancelled' && document.getElementById('care-remunerated').checked,
                notes: document.getElementById('care-notes').value,
            }),
        });
        if (!result.isConfirmed) {
            return;
        }
        this.request('/care/status/' + event.id, 'PATCH', result.value)
            .then(() => this.notyf.success('État de la garde mis à jour.'))
            .catch((error) => this.fail(error))
            .finally(() => this.reload());
    }

    // ------------------------------------------------------------------ Echanges avec le serveur

    payload(day, values) {
        const start = this.dateWithTime(this.parseDate(day), values.startTime);
        let end = this.dateWithTime(this.parseDate(day), values.endTime);
        if (end <= start) {
            end = this.addDays(end, 1);
        }
        const payload = { nanny: this.nannyIdValue, start: this.formatDateTime(start), end: this.formatDateTime(end), meals: values.meals };
        if (values.hasMember || values.member) {
            payload.member = values.member || '';
        }
        return payload;
    }

    /**
     * Envoie une modification. Si le serveur demande un accord (chevauchement, mois solde), la question est
     * posee et la demande repart avec l'accord; un refus abandonne la modification.
     */
    async request(url, method, payload = null, confirmed = []) {
        const options = {
            method,
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': this.csrfTokenValue },
        };
        if (payload !== null) {
            options.headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify({ ...payload, confirm: confirmed });
        }
        const response = await fetch(url, options);
        const data = await response.json().catch(() => ({}));
        if (response.status === 409 && data.confirm && !confirmed.includes(data.confirm)) {
            const answer = await this.Swal.fire({
                title: data.confirm === 'settled' ? 'Mois déjà soldé' : 'Gardes qui se chevauchent',
                text: data.error,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: data.confirm === 'settled' ? 'Enregistrer et reporter l\'écart' : 'Enregistrer quand même',
                cancelButtonText: 'Annuler',
            });
            if (!answer.isConfirmed) {
                const abandoned = new Error('Modification abandonnée.');
                abandoned.abandoned = true;
                throw abandoned;
            }
            return this.request(url, method, payload ?? {}, [...confirmed, data.confirm]);
        }
        if (!response.ok) {
            throw new Error(data.error || 'La demande a échoué.');
        }
        return data;
    }

    // ------------------------------------------------------------------ Affichage

    renderList() {
        if (!this.hasListTarget || !this.calendar) {
            return;
        }
        const view = this.calendar.view;
        const events = this.calendar.getEvents()
            .filter((event) => event.display !== 'background' && event.start >= view.currentStart && event.start < view.currentEnd)
            .sort((a, b) => a.start - b.start);
        this.listTarget.innerHTML = '';
        if (events.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'rounded-md border border-dashed border-slate-300 p-6 text-center text-sm text-slate-600';
            empty.textContent = 'Aucune garde sur cette période.';
            this.listTarget.appendChild(empty);
            return;
        }
        const tones = { Réalisée: 'bg-emerald-50 text-emerald-800 ring-emerald-200', Prévue: 'bg-sky-50 text-sky-800 ring-sky-200', Annulée: 'bg-slate-100 text-slate-700 ring-slate-300' };
        let lastDay = '';
        events.forEach((event) => {
            const day = this.formatDate(event.start);
            if (day !== lastDay) {
                lastDay = day;
                const heading = document.createElement('h3');
                heading.className = 'pt-2 text-sm font-semibold capitalize-first text-slate-700';
                heading.textContent = this.formatReadableDate(event.start);
                this.listTarget.appendChild(heading);
            }
            const row = document.createElement('div');
            row.className = 'flex items-stretch justify-between gap-2 rounded-md border border-slate-200 bg-white';
            if (event.extendedProps.conflict) {
                row.classList.add('border-rose-300', 'bg-rose-50');
            }
            const content = document.createElement('button');
            content.type = 'button';
            content.className = 'min-h-[44px] min-w-0 flex-1 rounded-md p-3 text-left hover:bg-slate-50';
            content.addEventListener('click', () => this.openEditDialog(event));
            const title = document.createElement('p');
            title.className = 'flex flex-wrap items-center gap-x-2 gap-y-1 font-semibold tabular-nums text-slate-900';
            title.append(this.formatTime(event.start) + ' - ' + this.formatTime(event.end));
            if (event.extendedProps.statusLabel) {
                const badge = document.createElement('span');
                badge.className = 'badge ' + (tones[event.extendedProps.statusLabel] || tones['Prévue']);
                badge.textContent = event.extendedProps.statusLabel;
                title.appendChild(badge);
            }
            const meta = document.createElement('p');
            meta.className = 'mt-1 text-sm text-slate-600';
            const meals = Number.parseInt(event.extendedProps.meals || 0, 10);
            meta.textContent = [
                this.hoursLabel(event),
                meals > 0 ? meals + ' repas' : null,
                event.extendedProps.memberName || null,
            ].filter(Boolean).join(' · ');
            content.append(title, meta);
            if (event.extendedProps.conflict) {
                const warning = document.createElement('p');
                warning.className = 'mt-1 text-xs font-semibold text-rose-700';
                warning.textContent = 'Chevauche une autre garde ou une indisponibilité';
                content.appendChild(warning);
            }
            row.appendChild(content);
            if (!event.extendedProps.displayOnly) {
                const deleteButton = document.createElement('button');
                deleteButton.type = 'button';
                deleteButton.className = 'btn-icon m-1 shrink-0 self-center text-rose-700 hover:bg-rose-50 hover:text-rose-800';
                deleteButton.setAttribute('aria-label', 'Supprimer la garde du ' + this.formatReadableDate(event.start) + ' de ' + this.formatTime(event.start) + ' à ' + this.formatTime(event.end));
                deleteButton.innerHTML = '<i class="fa-solid fa-trash-can" aria-hidden="true"></i>';
                deleteButton.addEventListener('click', () => this.handleEventDelete(event));
                row.appendChild(deleteButton);
            }
            this.listTarget.appendChild(row);
        });
    }

    /** Duree d'une garde, « 1,08 h »: le titre qui vient du serveur sert de repli. */
    hoursLabel(event) {
        const hours = Number.parseFloat(event.extendedProps.hours);
        if (Number.isFinite(hours)) {
            return new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(hours) + ' h';
        }

        return event.title;
    }

    /** Infobulle d'une garde du calendrier: duree, repas, enfant, etat. */
    describeEvent(arg) {
        const event = arg.event;
        if (event.display === 'background') {
            // Jour ferie ou vacances: teinte propre (sans opacite, qui grise aussi le texte), libelle lisible.
            arg.el.style.opacity = '1';
            arg.el.style.backgroundColor = event.extendedProps.kind === 'school' ? 'rgba(14, 165, 233, .2)' : 'rgba(244, 63, 94, .22)';
            return;
        }
        if (event.extendedProps.displayOnly) {
            return;
        }
        const meals = Number.parseInt(event.extendedProps.meals || 0, 10);
        arg.el.setAttribute('title', [
            this.formatTime(event.start) + ' - ' + this.formatTime(event.end),
            this.hoursLabel(event),
            meals > 0 ? meals + ' repas' : null,
            event.extendedProps.memberName || null,
            event.extendedProps.statusLabel || null,
        ].filter(Boolean).join(' · '));
    }

    renderEvent(arg) {
        if (arg.event.display === 'background') {
            return true;
        }
        const event = arg.event;
        const container = document.createElement('div');
        container.className = 'relative leading-tight' + (event.extendedProps.displayOnly ? '' : ' pr-[1.5rem]');
        // Premiere ligne: l'horaire, ce que l'on cherche d'abord. La duree est dans l'infobulle et la liste.
        const title = document.createElement('div');
        title.className = 'text-xs font-semibold leading-[15px]';
        title.textContent = event.extendedProps.displayOnly ? event.title : this.formatTime(event.start) + ' - ' + this.formatTime(event.end);
        container.appendChild(title);
        const details = [];
        if (event.extendedProps.conflict) {
            details.push('⚠ Chevauchement');
        }
        const meals = Number.parseInt(event.extendedProps.meals || 0, 10);
        if (meals > 0) {
            details.push(meals + ' repas');
        }
        if (event.extendedProps.memberName) {
            details.push(event.extendedProps.memberName);
        }
        if (details.length > 0) {
            const node = document.createElement('div');
            node.className = 'text-xs leading-[14px] opacity-95';
            node.textContent = details.join(' · ');
            container.appendChild(node);
        }
        if (!event.extendedProps.displayOnly) {
            // Sur ecran tactile la croix disparait (trop petite): « Supprimer cette garde » est dans la fenetre de la garde.
            const deleteButton = document.createElement('button');
            deleteButton.type = 'button';
            deleteButton.className = 'care-event-delete absolute right-0 top-0 inline-flex h-6 w-6 items-center justify-center rounded text-white/90 hover:bg-white/20';
            deleteButton.setAttribute('aria-label', 'Supprimer la garde du ' + this.formatReadableDate(event.start) + ' de ' + this.formatTime(event.start) + ' à ' + this.formatTime(event.end));
            deleteButton.innerHTML = '<i class="fa-solid fa-xmark text-xs" aria-hidden="true"></i>';
            deleteButton.addEventListener('click', (click) => {
                click.stopPropagation();
                this.handleEventDelete(event);
            });
            container.appendChild(deleteButton);
        }
        return { domNodes: [container] };
    }

    // ------------------------------------------------------------------ Outils

    hiddenInput(name, value) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value || '';
        return input;
    }

    escapeHtml(value) {
        const node = document.createElement('span');
        node.textContent = value || '';
        return node.innerHTML.replace(/"/g, '&quot;');
    }

    parseDate(day) {
        const [year, month, date] = day.split('-').map((part) => Number.parseInt(part, 10));
        return new Date(year, month - 1, date);
    }

    dateWithTime(date, time) {
        const [hours, minutes] = time.split(':').map((part) => Number.parseInt(part, 10));
        const copy = new Date(date);
        copy.setHours(hours, minutes, 0, 0);
        return copy;
    }

    addMinutes(date, minutes) {
        const copy = new Date(date);
        copy.setMinutes(copy.getMinutes() + minutes);
        return copy;
    }

    addDays(date, days) {
        const copy = new Date(date);
        copy.setDate(copy.getDate() + days);
        return copy;
    }

    formatDateTime(date) {
        return this.formatDate(date) + 'T' + this.formatTime(date) + ':00';
    }

    formatDate(date) {
        return date.getFullYear() + '-' + String(date.getMonth() + 1).padStart(2, '0') + '-' + String(date.getDate()).padStart(2, '0');
    }

    formatTime(date) {
        const safeDate = date ? new Date(date) : new Date();
        return String(safeDate.getHours()).padStart(2, '0') + ':' + String(safeDate.getMinutes()).padStart(2, '0');
    }

    formatReadableDate(date) {
        return new Intl.DateTimeFormat('fr-FR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).format(date);
    }
}
