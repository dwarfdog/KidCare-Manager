// Ecran maintenu allume en mode magasin (proposition A). L'API demande un contexte sur (https, localhost,
// 127.0.0.1) et le navigateur relache le verrou quand la page est cachee: il est repris au retour.

let sentinel = null;
let wanted = false;

export function supported() {
    return window.isSecureContext && 'wakeLock' in navigator;
}

async function acquire() {
    if (!wanted || !supported() || sentinel || document.visibilityState !== 'visible') return false;
    try {
        sentinel = await navigator.wakeLock.request('screen');
        sentinel.addEventListener('release', () => { sentinel = null; });
        return true;
    } catch (error) {
        sentinel = null;
        return false;
    }
}

document.addEventListener('visibilitychange', () => { acquire(); });

/** Demande a garder l'ecran allume. Rend vrai si c'est obtenu. */
export async function keepAwake() {
    wanted = true;
    return acquire();
}

/** Rend l'ecran au telephone. */
export async function release() {
    wanted = false;
    const current = sentinel;
    sentinel = null;
    if (current) await current.release().catch(() => null);
}

export function active() {
    return sentinel !== null;
}
