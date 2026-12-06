// Session expiree: un seul bandeau pour tous les ecrans, avec le bouton pour se reconnecter.
// Le serveur repond 401 a une requete de fond sans session (App\Security\SessionExpiredEntryPoint).

/** Vrai quand la reponse dit que la session n'est plus valable. */
export function sessionExpired(response) {
    return response.status === 401;
}

/**
 * Affiche le bandeau, une seule fois. « Se reconnecter » recharge la page: sans session, le serveur
 * renvoie vers la connexion, puis ramene sur cette page.
 */
export function showSessionExpired(lost = true) {
    if (document.getElementById('session-expired')) return;
    const banner = document.createElement('div');
    banner.id = 'session-expired';
    banner.setAttribute('role', 'alert');
    // En haut de l'ecran: en bas, la barre de developpement de Symfony le recouvre.
    banner.className = 'fixed inset-x-0 top-0 z-[70] flex flex-wrap items-center justify-center gap-3 border-b border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 shadow-lg';
    const text = document.createElement('span');
    text.textContent = 'Votre session a expiré' + (lost ? ' : votre dernier geste n\'a pas été enregistré.' : '.');
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'rounded-md bg-brand-700 px-3 py-1.5 font-medium text-white hover:bg-brand-800 focus:outline-none focus:ring-2 focus:ring-brand-500';
    button.textContent = 'Se reconnecter';
    button.addEventListener('click', () => window.location.reload());
    banner.append(text, button);
    document.body.append(banner);
    button.focus();
}
