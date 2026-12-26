const { defineConfig } = require('@playwright/test');
const path = require('node:path');

// Plusieurs suites peuvent tourner en meme temps sur le poste: E2E_PORT, E2E_DATABASE et E2E_FIXTURE donnent a
// chacune son serveur, sa base et son fichier d'identifiants (APP_CACHE_DIR, lu par Symfony, son cache).
const port = process.env.E2E_PORT || '8091';
const databasePath = (process.env.E2E_DATABASE || path.join(__dirname, 'var', 'e2e.db')).replaceAll('\\', '/');
const environment = {
    ...process.env,
    APP_ENV: 'test',
    APP_DEBUG: '0',
    E2E_PORT: port,
    E2E_DATABASE: databasePath,
    DATABASE_URL: `sqlite:///${databasePath}`,
    // Chemin absolu: le serveur de test tourne dans public/, un chemin relatif y creerait le cache.
    ...(process.env.APP_CACHE_DIR ? { APP_CACHE_DIR: path.resolve(__dirname, process.env.APP_CACHE_DIR).replaceAll('\\', '/') } : {}),
    BANK_ENCRYPTION_KEY: 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=',
    DOCUMENT_ENCRYPTION_KEY: 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=',
    MESSENGER_TRANSPORT_DSN: 'doctrine://default?auto_setup=0',
};
Object.assign(process.env, environment);

module.exports = defineConfig({
    testDir: './tests/e2e',
    timeout: 30_000,
    use: {
        baseURL: `http://127.0.0.1:${port}`,
        trace: 'retain-on-failure',
    },
    globalSetup: require.resolve('./tests/e2e/global-setup'),
});
