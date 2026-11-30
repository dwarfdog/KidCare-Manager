import Alpine from 'alpinejs';
import { parseTime } from '../controllers/time_input_controller.js';

/*
 * Composants Alpine de la page "Templates" de la partie Nounou.
 *
 * - presetTable: le tableau des vignettes (lignes nouvelles, lignes a retirer, duree affichee).
 * - templateWeek: le formulaire d'une semaine type, en une seule grille de sept jours, avec les vignettes
 *   a poser sur un jour (clic ou glisser) et l'estimation des heures et du cout.
 */

const minutesOf = (time) => {
    const clean = parseTime(time);
    if (clean === null) {
        return null;
    }
    const [hours, minutes] = clean.split(':').map((part) => Number.parseInt(part, 10));

    return hours * 60 + minutes;
};

/** Duree d'un creneau en minutes; une fin avant le debut signifie "le lendemain". */
export const slotMinutes = (start, end) => {
    const from = minutesOf(start);
    const to = minutesOf(end);
    if (from === null || to === null || from === to) {
        return null;
    }

    return to > from ? to - from : to - from + 1440;
};

/** Heures comptees pour un creneau: arrondies au centieme, comme pour une garde. */
export const slotHours = (start, end) => {
    const minutes = slotMinutes(start, end);

    return minutes === null ? null : Math.round((minutes / 60) * 100) / 100;
};

const decimal = (value) => value.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/** "1 h 20 (1,33 h)": la duree lisible, puis les heures comptees. */
export const durationLabel = (start, end) => {
    const minutes = slotMinutes(start, end);
    if (minutes === null) {
        return '';
    }
    const rest = minutes % 60;

    return Math.floor(minutes / 60) + ' h' + (rest > 0 ? ' ' + String(rest).padStart(2, '0') : '') + ' (' + decimal(slotHours(start, end)) + ' h)';
};

Alpine.data('presetTable', () => ({
    fresh: [{ uid: 1 }],
    next: 2,

    addRow() {
        this.fresh.push({ uid: this.next });
        this.next += 1;
    },

    dropRow(uid) {
        this.fresh = this.fresh.filter((row) => row.uid !== uid);
        if (this.fresh.length === 0) {
            this.addRow();
        }
    },

    duration(start, end) {
        return durationLabel(start, end);
    },
}));

Alpine.data('templateWeek', (config) => ({
    days: config.days,
    week: {},
    presets: config.presets,
    rates: config.rates || {},
    nanny: config.nanny || '',
    defaults: config.defaults,
    currency: config.currency,
    armed: null,
    editing: null,
    notice: '',
    counter: 0,

    init() {
        const week = {};
        this.days.forEach((day) => {
            week[day.key] = (config.week[day.key] || []).map((slot) => this.make(slot.startTime, slot.endTime, slot.mealsCount));
        });
        this.week = week;
    },

    make(startTime, endTime, mealsCount) {
        this.counter += 1;

        return { uid: this.counter, startTime, endTime, mealsCount: Number.parseInt(mealsCount, 10) || 0 };
    },

    /** Vignettes de la nounou choisie, et celles communes a toutes. */
    visiblePresets() {
        return this.presets.filter((preset) => preset.nanny === null || preset.nanny === String(this.nanny));
    },

    /** Creneaux d'un jour, du plus tot au plus tard. */
    sorted(day) {
        return [...this.week[day]].sort((a, b) => (minutesOf(a.startTime) ?? 9999) - (minutesOf(b.startTime) ?? 9999) || (minutesOf(a.endTime) ?? 9999) - (minutesOf(b.endTime) ?? 9999));
    },

    arm(index) {
        this.armed = this.armed === index ? null : index;
        this.notice = '';
    },

    armedPreset() {
        return this.armed === null ? null : this.visiblePresets()[this.armed] || null;
    },

    /** Clic sur un jour: pose la vignette choisie, s'il y en a une. */
    clickDay(day) {
        const preset = this.armedPreset();
        if (preset !== null) {
            this.place(day, preset);
        }
    },

    dropOn(day, event) {
        const preset = this.visiblePresets()[Number.parseInt(event.dataTransfer.getData('text/plain'), 10)];
        if (preset) {
            this.place(day, preset);
        }
    },

    place(day, preset) {
        const label = this.days.find((item) => item.key === day).label;
        const clash = this.week[day].find((slot) => this.overlap(slot, { startTime: preset.start, endTime: preset.end }));
        if (clash) {
            this.notice = label + ' : ' + preset.start + ' - ' + preset.end + ' chevauche ' + clash.startTime + ' - ' + clash.endTime + '. La vignette n\'a pas été posée.';
            return;
        }
        this.notice = '';
        this.week[day].push(this.make(preset.start, preset.end, preset.meals));
    },

    /** Creneau libre: aux horaires par defaut, ouvert tout de suite pour etre ajuste. */
    addFree(day) {
        const slot = this.make(this.defaults.start, this.defaults.end, this.defaults.meals);
        this.week[day].push(slot);
        this.notice = '';
        this.armed = null;
        this.open(day, slot.uid);
    },

    open(day, uid) {
        this.editing = { day, uid };
        this.$nextTick(() => {
            if (this.$refs.editor) {
                this.$refs.editor.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            }
        });
    },

    current() {
        return this.editing === null ? null : this.week[this.editing.day].find((slot) => slot.uid === this.editing.uid) || null;
    },

    currentLabel() {
        return this.editing === null ? '' : this.days.find((item) => item.key === this.editing.day).label;
    },

    setField(name, value) {
        const slot = this.current();
        if (slot === null) {
            return;
        }
        slot[name] = name === 'mealsCount' ? Math.max(0, Number.parseInt(value, 10) || 0) : value;
    },

    remove(day, uid) {
        this.week[day] = this.week[day].filter((slot) => slot.uid !== uid);
        if (this.editing !== null && this.editing.uid === uid) {
            this.editing = null;
        }
    },

    isEditing(uid) {
        return this.editing !== null && this.editing.uid === uid;
    },

    interval(slot) {
        const from = minutesOf(slot.startTime);
        const length = slotMinutes(slot.startTime, slot.endTime);

        return from === null || length === null ? null : [from, from + length];
    },

    overlap(a, b) {
        const first = this.interval(a);
        const second = this.interval(b);

        return first !== null && second !== null && first[0] < second[1] && second[0] < first[1];
    },

    /** Vrai quand le creneau est illisible ou en chevauche un autre du meme jour. */
    faulty(day, slot) {
        return this.interval(slot) === null || this.week[day].some((other) => other.uid !== slot.uid && this.overlap(slot, other));
    },

    dayFault(day) {
        return this.week[day].some((slot) => this.faulty(day, slot));
    },

    dayHours(day) {
        return this.week[day].reduce((sum, slot) => sum + (slotHours(slot.startTime, slot.endTime) || 0), 0);
    },

    totals() {
        let hours = 0;
        let meals = 0;
        let slots = 0;
        this.days.forEach((day) => {
            hours += this.dayHours(day.key);
            this.week[day.key].forEach((slot) => {
                meals += slot.mealsCount;
                slots += 1;
            });
        });
        const rate = this.rates[String(this.nanny)];

        return { hours, meals, slots, cost: rate ? Math.round((hours * rate.hourly + meals * rate.meal) * 100) / 100 : null };
    },

    summary() {
        const totals = this.totals();
        if (totals.slots === 0) {
            return 'Aucun créneau pour l\'instant.';
        }
        let text = totals.slots + ' créneau' + (totals.slots > 1 ? 'x' : '') + ' · ' + decimal(totals.hours) + ' h';
        if (totals.meals > 0) {
            text += ' · ' + totals.meals + ' repas';
        }
        if (totals.cost !== null) {
            text += ' · ' + decimal(totals.cost) + ' ' + this.currency + ' par semaine, au tarif en vigueur aujourd\'hui';
        } else if (this.nanny !== '') {
            text += ' · aucun tarif en vigueur pour cette nounou';
        }

        return text;
    },

    /** A l'envoi: "645" devient "06:45"; une ecriture illisible est laissee telle quelle, le serveur la refuse. */
    normalizeAll() {
        this.days.forEach((day) => {
            this.week[day.key].forEach((slot) => {
                slot.startTime = parseTime(slot.startTime) ?? slot.startTime;
                slot.endTime = parseTime(slot.endTime) ?? slot.endTime;
            });
        });
    },

    hours(value) {
        return decimal(value);
    },

    duration(slot) {
        return durationLabel(slot.startTime, slot.endTime);
    },
}));
