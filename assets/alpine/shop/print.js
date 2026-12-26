// « Mes courses », la feuille a imprimer (templates/courses/_prepare_print.html.twig, assets/styles/shop-print.css):
// les blocs du mode « En magasin », articles pris compris. Elle est construite depuis l'etat de l'ecran: elle marche
// sans reseau et montre les gestes qui attendent d'etre envoyes. Une partie du composant Alpine « courseShop »
// (assets/alpine/course_shop.js): « this » est le composant entier.
export default {
    printedOn: new Date().toLocaleDateString('fr-FR'),

    // Une page restee ouverte la nuit: la date est celle de l'impression, meme lancee par le menu du navigateur.
    watchPrint() {
        window.addEventListener('beforeprint', () => { this.printedOn = new Date().toLocaleDateString('fr-FR'); });
    },

    print() {
        this.printedOn = new Date().toLocaleDateString('fr-FR');
        this.$nextTick(() => window.print());
    },

    // Un bloc par magasin, puis les lignes dont un prix est connu sans etre compte (autre magasin, prix ancien,
    // quantite non chiffrable), puis celles qui n'ont de prix nulle part.
    get printSheets() {
        const sheets = [];
        for (const section of this.sections) {
            if (section.id) {
                sheets.push({ ...section, groups: this.printGroups(section.lines, section.id) });
                continue;
            }
            const known = (line) => [line.prices, line.uncosted, line.olds].some((rows) => Object.keys(rows || {}).length > 0);
            const uncounted = section.lines.filter(known);
            const nowhere = section.lines.filter((line) => !known(line));
            if (uncounted.length) sheets.push({ ...section, id: 'uncounted', name: 'Sans prix compté dans les magasins choisis', lines: uncounted, groups: this.printGroups(uncounted, '') });
            if (nowhere.length) sheets.push({ ...section, id: 'nowhere', name: 'Sans magasin connu', lines: nowhere, groups: this.printGroups(nowhere, '') });
        }
        return sheets;
    },

    // Rayon par rayon, chaque ligne avec ce qu'elle montre de son prix. Calcule ici et non par un second x-for dans le
    // premier: Alpine ne deplacerait pas les lignes du tableau quand la repartition change, et leur ordre serait faux.
    printGroups(lines, store) {
        return this.groupLines(lines, store).map((group) => ({ name: group.name, rows: group.lines.map((line) => ({ line, v: this.printView(line, store) })) }));
    },

    // Ce qu'une ligne montre sur le papier: comme a l'ecran (lineView), en plus court. L'article sans « Article le
    // moins cher : » (dit une fois en tete de feuille; « Article choisi » et « Article connu » restent ecrits), la
    // source du prix en quelques lettres sous le prix (« rayon 20/12 ») au lieu d'une ligne entiere, et rien de ce
    // qui n'apprend rien (« 1 paquet de 1 l compté pour 1 l », « 1 × 2,72 € »). Un prix ancien garde sa remarque.
    printView(line, store) {
        const view = this.lineView(line, store);
        const price = view.price;
        if (!price) return { ...view, article: this.printTie(view.article), detail: this.printTie(view.detail), source: '' };
        const kind = this.articleKind(line, price);
        const day = String(price.date || '').slice(0, 5);
        const short = { shelf: 'rayon', ticket: 'ticket', public: 'relevé public', offer: 'offre' }[price.src];
        // Une promotion datee et un prix ancien sont deja dits, en entier, par leur remarque.
        const source = short && day && !price.old && !(price.src === 'offer' && price.promo) ? short + ' ' + day : '';
        const replaced = source === '' ? [] : ['Prix vu en rayon le ', 'Relevé public du '];
        const single = /^1 paquet de (.+) compté pour \1$/;
        return {
            ...view,
            article: this.printTie(price.article ? (kind === 'Article le moins cher : ' ? '' : kind) + price.article : ''),
            detail: this.printTie(view.detail),
            source,
            // Dans la colonne etroite du prix, en deux mots.
            weighed: view.weighed.replace('vendu ', ''),
            calc: /^1 × /.test(view.calc) || (price.weighed && line.qty === 1) ? '' : view.calc,
            notes: view.notes.filter((note) => !single.test(note.text) && !replaced.some((start) => note.text.startsWith(start))).map((note) => ({ ...note, text: this.printTie(note.text) })),
        };
    },

    // « 6 × 1 l », « 350 g »: jamais coupes entre le nombre et l'unite en fin de ligne (espaces insecables).
    printTie(text) {
        return String(text || '').replace(/(\d) (?=(?:kg|g|ml|cl|l|pièces?|paquets?|×)(?![\wÀ-ÿ]))/g, '$1\xa0').replace(/× (?=\d)/g, '×\xa0');
    },

    // La legende de tete de feuille n'a de sens que si un bloc au moins est celui d'un magasin.
    get printLegend() {
        return this.printSheets.some((sheet) => this.sheetStore(sheet) !== '');
    },

    // Le magasin d'un bloc imprime, vide pour les blocs sans magasin choisi.
    sheetStore(sheet) {
        return ['uncounted', 'nowhere'].includes(sheet.id) ? '' : sheet.id;
    },
};
