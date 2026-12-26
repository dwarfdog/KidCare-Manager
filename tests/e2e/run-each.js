// Joue chaque fichier de tests de bout en bout dans son propre processus: chacun repart d'une base neuve. Lances
// ensemble (npx playwright test), certains fichiers se genent (meme base, meme serveur). Usage: npm run test:e2e:each.
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

const only = process.argv.slice(2);
const specs = fs.readdirSync(__dirname).filter((name) => name.endsWith('.spec.js') && (only.length === 0 || only.some((part) => name.includes(part)))).sort();
const failed = [];
for (const spec of specs) {
    console.log('\n=== ' + spec + ' ===');
    const run = spawnSync('npx', ['playwright', 'test', path.posix.join('tests/e2e', spec), '--workers=1', '--reporter=line'], { cwd: path.join(__dirname, '..', '..'), stdio: 'inherit', shell: true, env: process.env });
    if (run.status !== 0) failed.push(spec);
}
console.log('\n' + (specs.length - failed.length) + ' fichier(s) sur ' + specs.length + ' sans échec.' + (failed.length ? ' En échec : ' + failed.join(', ') : ''));
process.exit(failed.length ? 1 : 0);
