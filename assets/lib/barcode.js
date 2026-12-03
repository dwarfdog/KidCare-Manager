// Lecture d'un code-barres par l'appareil photo (proposition D).
// Moteur du navigateur (BarcodeDetector: Chrome sur Android, Safari recent) quand il existe, sinon la librairie
// ZXing, chargee seulement a ce moment-la. Un code n'est rendu qu'apres deux lectures identiques de suite et une
// cle de controle juste: une lecture de travers ne mene pas a un mauvais produit.
//
// L'appareil photo demande un contexte sur: https, ou http://localhost et http://127.0.0.1. Une adresse du reseau
// local en http (http://192.168...) ne l'est pas, et le navigateur refuse sans appel possible.

const FORMATS = ['ean_13', 'ean_8', 'upc_a', 'upc_e'];
// Deux lectures identiques dans cette fenetre (millisecondes) valident le code.
const CONFIRM_WINDOW = 1500;

/** Cle de controle GS1 (EAN-8, UPC-A, EAN-13, ITF-14): la meme regle pour toutes les longueurs. */
export function validCode(code) {
    if (!/^\d{8}$|^\d{12,14}$/.test(code)) return false;
    const digits = code.split('').map(Number);
    const check = digits.pop();
    let sum = 0;
    digits.reverse().forEach((digit, index) => { sum += digit * (index % 2 === 0 ? 3 : 1); });
    return (10 - (sum % 10)) % 10 === check;
}

/** Nettoie ce qui a ete tape ou lu: chiffres seulement. */
export function cleanCode(text) {
    return String(text || '').replace(/\D+/g, '');
}

/** Dit si l'appareil photo peut etre ouvert, et sinon pourquoi (« insecure », « unsupported »). */
export function support() {
    if (!window.isSecureContext) return { ok: false, reason: 'insecure' };
    if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') return { ok: false, reason: 'unsupported' };
    return { ok: true, reason: null };
}

/** Traduit l'erreur du navigateur en cause claire: « denied », « nocamera », « busy », « unknown ». */
export function reasonOf(error) {
    const name = error && error.name;
    if (name === 'NotAllowedError' || name === 'SecurityError') return 'denied';
    if (name === 'NotFoundError' || name === 'OverconstrainedError') return 'nocamera';
    if (name === 'NotReadableError' || name === 'AbortError') return 'busy';
    return 'unknown';
}

async function nativeEngine() {
    if (!('BarcodeDetector' in window)) return null;
    try {
        const formats = await window.BarcodeDetector.getSupportedFormats();
        const wanted = FORMATS.filter((format) => formats.includes(format));
        return wanted.length > 0 ? new window.BarcodeDetector({ formats: wanted }) : null;
    } catch (error) {
        return null;
    }
}

/**
 * Ouvre l'appareil photo dans la balise video et appelle onCode(code) pour chaque code sur.
 * Rend { engine, stop(), torch(on) | null }. Lance une erreur (voir reasonOf) si l'appareil ne s'ouvre pas.
 * options.engine = 'zxing' force la librairie (essais).
 */
export async function startScan(video, onCode, options = {}) {
    const constraints = { audio: false, video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } } };
    let lastCode = '';
    let lastAt = 0;
    const seen = (raw) => {
        const code = cleanCode(raw);
        if (!validCode(code)) return;
        const now = Date.now();
        if (code === lastCode && now - lastAt <= CONFIRM_WINDOW) {
            lastCode = '';
            onCode(code);
            return;
        }
        lastCode = code;
        lastAt = now;
    };

    const detector = options.engine === 'zxing' ? null : await nativeEngine();
    if (detector) {
        const stream = await navigator.mediaDevices.getUserMedia(constraints);
        video.srcObject = stream;
        video.setAttribute('playsinline', 'true');
        await video.play().catch(() => null);
        let running = true;
        let busy = false;
        const timer = window.setInterval(async () => {
            if (!running || busy || video.readyState < 2) return;
            busy = true;
            try {
                const found = await detector.detect(video);
                if (found.length > 0) seen(found[0].rawValue);
            } catch (error) { /* image pas prete: au prochain tour */ } finally {
                busy = false;
            }
        }, 160);
        const track = stream.getVideoTracks()[0];
        const torchable = Boolean(track && track.getCapabilities && track.getCapabilities().torch);
        return {
            engine: 'navigateur',
            stop() {
                running = false;
                window.clearInterval(timer);
                stream.getTracks().forEach((one) => one.stop());
                video.srcObject = null;
            },
            torch: torchable ? (on) => track.applyConstraints({ advanced: [{ torch: on }] }) : null,
        };
    }

    const [{ BrowserMultiFormatReader }, library] = await Promise.all([import('@zxing/browser'), import('@zxing/library')]);
    const hints = new Map();
    hints.set(library.DecodeHintType.POSSIBLE_FORMATS, [library.BarcodeFormat.EAN_13, library.BarcodeFormat.EAN_8, library.BarcodeFormat.UPC_A, library.BarcodeFormat.UPC_E]);
    hints.set(library.DecodeHintType.TRY_HARDER, true);
    const reader = new BrowserMultiFormatReader(hints, { delayBetweenScanAttempts: 120 });
    video.setAttribute('playsinline', 'true');
    const controls = await reader.decodeFromConstraints(constraints, video, (result) => {
        if (result) seen(result.getText());
    });
    return {
        engine: 'ZXing',
        stop() {
            controls.stop();
            video.srcObject = null;
        },
        torch: typeof controls.switchTorch === 'function' ? (on) => controls.switchTorch(on) : null,
    };
}
