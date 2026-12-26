// Decimales des prix d'un graphique, pour que deux graduations voisines ne s'ecrivent jamais de la meme facon.

// Meme regle que CourseUnits::amount(): sous dix centimes, quand le prix n'est pas un centime rond, trois decimales, et
// quatre au gramme ou au millilitre. unit: l'unite du prix, ou le nom de l'unite comptee.
export const priceDecimals = (value, unit = '') => {
    if (Math.abs(value) >= 0.1 || Math.abs(Math.round(value * 100) / 100 - value) < 0.00005) return 2;
    return unit === 'g' || unit === 'ml' ? 4 : 3;
};

// Le plus petit nombre de decimales, de deux a cinq, qui ecrit exactement l'ecart entre deux graduations.
export const stepDecimals = (ticks) => {
    const step = ticks.length > 1 ? Math.abs(ticks[1].value - ticks[0].value) : 0;
    for (let decimals = 2; decimals < 5; decimals += 1) {
        const scaled = step * 10 ** decimals;
        if (Math.abs(scaled - Math.round(scaled)) < 1e-6) return decimals;
    }
    return 5;
};
