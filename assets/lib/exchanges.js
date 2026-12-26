// Les envois au serveur en cours ou finis depuis l'ouverture de la page: ils datent un geste fait pendant un envoi.
//
// Le serveur note un geste a l'heure ou il le recoit, moins le temps ecoule sur l'appareil avant l'envoi: le trajet y
// compte. Un geste fait pendant un trajet de trois secondes paraitrait donc plus ancien que celui qui voyageait, et
// serait refuse. Il est date de la fin de cet envoi: apres ce que le serveur vient de recevoir, et toujours dans
// l'ordre des gestes.

const past = [];

/** Fait un envoi, et retient quand il a commence et fini (repondu, coupe ou abandonne). */
export async function during(run) {
    const from = Date.now();
    try {
        return await run();
    } finally {
        past.push({ from, to: Date.now() });
        if (past.length > 100) past.shift();
    }
}

/** L'heure (ISO 8601) a donner a un geste fait a « at ». */
export function dated(at) {
    const made = Date.parse(at);
    if (Number.isNaN(made)) return at;
    const time = past.reduce((value, one) => (value > one.from && value < one.to ? one.to : value), made);
    return time === made ? at : new Date(time).toISOString();
}
