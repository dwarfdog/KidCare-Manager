// Des jours, sans heure ni fuseau: « AAAA-MM-JJ » et le jour de l'appareil, en jours entiers.
const DAY = 86400000;

export const dayOf = (text) => {
    const [year, month, day] = text.split('-').map(Number);
    return Date.UTC(year, month - 1, day) / DAY;
};

export const today = () => {
    const now = new Date();
    return Date.UTC(now.getFullYear(), now.getMonth(), now.getDate()) / DAY;
};

// Le jour d'une date (maintenant par defaut) sur l'appareil, en « AAAA-MM-JJ ».
export const dayText = (date = new Date()) => [date.getFullYear(), date.getMonth() + 1, date.getDate()].map((part) => String(part).padStart(2, '0')).join('-');

export const frenchDay = (text) => text.split('-').reverse().join('/');
