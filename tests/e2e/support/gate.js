const http = require('node:http');

// Porte entre le navigateur et le serveur de test: elle laisse passer, refuse, ou ne repond plus. Elle sert a jouer
// « le telephone a du reseau (4G) mais le serveur local est injoignable »: le navigateur se croit en ligne
// (navigator.onLine reste vrai), ce que context.setOffline ne sait pas faire.
//   const gate = await openGate(8191, 8091); gate.close(); gate.hang(); gate.open(); await gate.stop();
// Deux reglages plus fins, chacun avec une fonction qui reconnait une requete (request.method, request.url):
//   gate.hold(match): ces requetes-la attendent a la porte (les autres passent) jusqu'a gate.release();
//   gate.hangAfter(match): des que la reponse a cette requete est partie, le serveur devient muet.
//   gate.cut(match, times): les prochaines de ces requetes sont coupees sans reponse, puis tout repasse (incident d'un
//   instant).
// gate.drop(name): cet en-tete de reponse est retire (navigateur qui ne le connait pas); gate.drop(null): plus aucun.
async function openGate(port, upstreamPort) {
    let mode = 'open';
    let held = null;
    let after = null;
    let dropped = null;
    let broken = null;
    const waiting = [];
    const sockets = new Set();
    const server = http.createServer((request, response) => {
        if (mode === 'refuse') {
            request.socket.destroy();
            return;
        }
        if (mode === 'hang') {
            return;
        }
        if (broken && broken.match(request)) {
            broken.times -= 1;
            if (broken.times <= 0) broken = null;
            request.socket.destroy();
            return;
        }
        const pass = () => {
            const forward = http.request({ host: '127.0.0.1', port: upstreamPort, method: request.method, path: request.url, headers: request.headers }, (answer) => {
                // Muet pour les requetes suivantes: celle-ci recoit sa reponse entiere (le navigateur n'attend pas la
                // fin du corps d'une redirection pour demander la page suivante).
                if (after && after(request)) {
                    after = null;
                    mode = 'hang';
                }
                if (dropped) delete answer.headers[dropped];
                response.writeHead(answer.statusCode, answer.headers);
                answer.pipe(response);
            });
            forward.on('error', () => response.destroy());
            request.pipe(forward);
        };
        if (held && held(request)) {
            // Le corps de la requete reste dans le tuyau jusqu'a release().
            request.pause();
            waiting.push(pass);
            return;
        }
        pass();
    });
    server.on('connection', (socket) => {
        sockets.add(socket);
        socket.on('close', () => sockets.delete(socket));
    });
    await new Promise((resolve, reject) => { server.once('error', reject); server.listen(port, '127.0.0.1', resolve); });
    const cut = () => sockets.forEach((socket) => socket.destroy());

    return {
        url: `http://127.0.0.1:${port}`,
        // Serveur injoignable: toute connexion est coupee aussitot.
        close() { mode = 'refuse'; cut(); },
        // Serveur muet: la connexion s'ouvre, rien ne revient (mauvais reseau).
        hang() { mode = 'hang'; cut(); },
        open() { mode = 'open'; after = null; broken = null; cut(); },
        hold(match) { held = match; },
        release() { held = null; waiting.splice(0).forEach((pass) => pass()); },
        hangAfter(match) { after = match; },
        // Deux fois par defaut: le navigateur refait de lui-meme une demande coupee sur une connexion deja ouverte.
        cut(match, times = 2) { broken = { match, times }; },
        drop(name) { dropped = name ? name.toLowerCase() : null; },
        stop() { cut(); return new Promise((resolve) => server.close(resolve)); },
    };
}

module.exports = { openGate };
