const { spawn, spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

module.exports = async () => {
    const projectDirectory = path.join(__dirname, '..', '..');
    // Le noyau des tests de bout en bout demarre toujours sur un conteneur compile a partir du code courant: le cache
    // de test est supprime d'abord.
    const cacheDirectory = process.env.APP_CACHE_DIR ? path.resolve(projectDirectory, process.env.APP_CACHE_DIR) : path.join(projectDirectory, 'var', 'cache');
    fs.rmSync(path.join(cacheDirectory, 'test'), { recursive: true, force: true });
    const port = process.env.E2E_PORT || '8091';
    const result = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_e2e.php')], {
        cwd: projectDirectory,
        env: process.env,
        encoding: 'utf8',
    });
    if (result.status !== 0) {
        throw new Error(`Preparation E2E impossible:\n${result.stdout}\n${result.stderr}`);
    }

    const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/e2e/router.php'], {
        cwd: projectDirectory,
        env: process.env,
        stdio: 'ignore',
        windowsHide: true,
    });

    for (let attempt = 0; attempt < 50; attempt += 1) {
        if (server.exitCode !== null) {
            throw new Error(`Le serveur E2E s'est arrete avec le code ${server.exitCode}.`);
        }

        try {
            const response = await fetch(`http://127.0.0.1:${port}/login`);
            // Reponse lue en entier: une reponse laissee en suspens arrete le programme quand le serveur ferme la connexion.
            await response.arrayBuffer();
            if (response.ok) {
                return async () => {
                    if (server.exitCode !== null) {
                        return;
                    }

                    server.kill();
                    await new Promise((resolve) => {
                        const timeout = setTimeout(resolve, 2_000);
                        server.once('exit', () => {
                            clearTimeout(timeout);
                            resolve();
                        });
                    });
                };
            }
        } catch {
            // Le serveur est encore en cours de demarrage.
        }

        await new Promise((resolve) => setTimeout(resolve, 100));
    }

    server.kill();
    throw new Error('Le serveur E2E ne repond pas apres 5 secondes.');
};
