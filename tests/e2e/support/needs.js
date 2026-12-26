const { spawnSync } = require('node:child_process');
const fs = require('node:fs');

/**
 * Arrete la suite tout de suite, avec la raison, quand le programme de lecture optique ou une de ses langues manque.
 * Le serveur de l'essai ne voit pas le PATH du poste: le chemin complet vient de TESSERACT_BINARY_PATH.
 */
exports.needTesseract = (languages) => {
    const binary = process.env.TESSERACT_BINARY_PATH || '';
    const how = ' Donnez son chemin complet, par exemple : TESSERACT_BINARY_PATH="C:/Program Files/Tesseract-OCR/tesseract.exe" npx playwright test ...';
    if (binary === '') throw new Error('Tesseract est nécessaire à cette suite : TESSERACT_BINARY_PATH n\'est pas défini.' + how);
    if (!fs.existsSync(binary)) throw new Error('Tesseract est nécessaire à cette suite : aucun fichier à l\'adresse donnée par TESSERACT_BINARY_PATH (' + binary + ').' + how);
    const found = spawnSync(binary, ['--list-langs'], { encoding: 'utf8' });
    if (found.error || found.status !== 0) throw new Error('Tesseract est nécessaire à cette suite : ' + binary + ' ne répond pas.' + how);
    const installed = (found.stdout + '\n' + found.stderr).split(/\s+/);
    const missing = languages.filter((language) => !installed.includes(language));
    if (missing.length > 0) throw new Error('Langues à installer dans Tesseract pour cette suite : ' + missing.join(', ') + '.');
};
