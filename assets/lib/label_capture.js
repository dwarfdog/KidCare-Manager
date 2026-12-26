import { canvasToJpeg, decodeImage, drawScaled } from './image';
import { reasonOf, support } from './barcode';
import { holdFocus, isTop } from './dialog';

// Prise de vue d'une etiquette de rayon: l'appareil photo en plein ecran avec un cadre de visee. Seul ce qui est dans
// le cadre est garde; il n'y a pas d'etape de recadrage. Sans appareil photo utilisable (adresse non sure, acces
// refuse), une photo se choisit: elle est alors envoyee entiere, et l'ecran le dit.

// Cote le plus long de la photo envoyee: assez pour lire un prix au kilo en petits caracteres.
export const LABEL_MAX_SIDE = 1600;

/**
 * La partie de l'image d'origine que montre le cadre, la video remplissant sa boite sans se deformer (object-fit:
 * cover).
 * box: taille de la boite a l'ecran; frame: place du cadre dans cette boite.
 */
export function frameArea(video, box, frame) {
    const scale = Math.max(box.width / video.width, box.height / video.height);
    const left = (box.width - video.width * scale) / 2;
    const top = (box.height - video.height * scale) / 2;
    const x = Math.max(0, (frame.x - left) / scale);
    const y = Math.max(0, (frame.y - top) / scale);
    return { x, y, width: Math.min(video.width - x, frame.width / scale), height: Math.min(video.height - y, frame.height / scale) };
}

async function cropped(video, frame) {
    const box = video.getBoundingClientRect();
    const mark = frame.getBoundingClientRect();
    const area = frameArea({ width: video.videoWidth, height: video.videoHeight }, box, { x: mark.left - box.left, y: mark.top - box.top, width: mark.width, height: mark.height });
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(area.width));
    canvas.height = Math.max(1, Math.round(area.height));
    canvas.getContext('2d').drawImage(video, area.x, area.y, area.width, area.height, 0, 0, canvas.width, canvas.height);
    return (await canvasToJpeg(canvas, LABEL_MAX_SIDE)).blob;
}

const WHY = {
    insecure: 'L\'appareil photo demande une adresse sécurisée (https). Choisissez une photo : elle sera envoyée entière.',
    unsupported: 'Ce navigateur ne sait pas ouvrir l\'appareil photo ici. Choisissez une photo : elle sera envoyée entière.',
    denied: 'L\'accès à l\'appareil photo est refusé. Autorisez-le dans les réglages du navigateur, ou choisissez une photo : elle sera envoyée entière.',
    nocamera: 'Aucun appareil photo n\'a été trouvé. Choisissez une photo : elle sera envoyée entière.',
    busy: 'L\'appareil photo est utilisé par une autre application. Fermez-la, ou choisissez une photo : elle sera envoyée entière.',
    unknown: 'L\'appareil photo ne s\'est pas ouvert. Choisissez une photo : elle sera envoyée entière.',
};

/** Ouvre la prise de vue. Rend la photo (JPEG), ou null si l'utilisateur ferme. */
export function captureLabel() {
    return new Promise((resolve) => {
        const dialog = document.createElement('div');
        dialog.className = 'fixed inset-0 z-[80] flex flex-col bg-slate-900 text-white';
        dialog.setAttribute('role', 'dialog');
        dialog.setAttribute('aria-modal', 'true');
        dialog.setAttribute('aria-label', 'Photographier l\'étiquette');
        dialog.dataset.labelCapture = '';
        dialog.innerHTML = '<div class="flex shrink-0 items-center gap-2 bg-slate-800 px-3 py-2">'
            + '<button type="button" data-close class="min-h-[2.75rem] rounded-md border border-slate-500 px-4 py-2 text-sm font-semibold hover:bg-slate-700">Fermer</button>'
            + '<p class="grow px-1 text-center text-sm" role="status" data-status>Ouverture de l\'appareil photo…</p>'
            + '<button type="button" data-torch aria-label="Allumer ou éteindre la lampe" class="hidden h-11 w-11 items-center justify-center rounded-md border border-slate-500 hover:bg-slate-700"><i class="fa-solid fa-lightbulb" aria-hidden="true"></i></button></div>'
            + '<div class="relative min-h-0 flex-1 overflow-hidden bg-black" data-stage><video class="absolute inset-0 h-full w-full object-cover" muted playsinline autoplay></video>'
            // L'ombre du cadre couvre tout ce qui ne sera pas envoye.
            + '<div data-frame class="pointer-events-none absolute left-1/2 top-1/2 w-[min(92%,44rem)] -translate-x-1/2 -translate-y-1/2 rounded-lg border-2 border-white" style="aspect-ratio:16/10;max-height:90%;box-shadow:0 0 0 100vmax rgba(15,23,42,.6)"></div></div>'
            + '<div class="flex shrink-0 flex-wrap items-center justify-center gap-2 bg-slate-800 px-3 py-3">'
            + '<button type="button" data-shoot disabled class="min-h-[3rem] rounded-md bg-brand-600 px-6 py-2 text-base font-semibold hover:bg-brand-500 disabled:opacity-40"><i class="fa-solid fa-camera" aria-hidden="true"></i> Prendre la photo</button>'
            + '<button type="button" data-choose class="min-h-[3rem] rounded-md border border-slate-500 px-4 py-2 text-sm font-semibold hover:bg-slate-700">Choisir une photo</button>'
            + '<input type="file" accept="image/*" capture="environment" class="hidden" tabindex="-1" aria-hidden="true" data-file></div>';
        document.body.append(dialog);
        const part = (name) => dialog.querySelector('[data-' + name + ']');
        const video = dialog.querySelector('video');
        const say = (text) => { part('status').textContent = text; };
        const release = holdFocus(dialog, undefined, () => finish(null));
        let stream = null;
        let closed = false;
        let lit = false;
        const stop = () => {
            if (stream) stream.getTracks().forEach((track) => track.stop());
            stream = null;
        };
        const finish = (photo) => {
            if (closed) return;
            closed = true;
            stop();
            document.removeEventListener('keydown', onKey, true);
            release();
            dialog.remove();
            resolve(photo);
        };
        // Echap ferme la prise de vue, pas la fenetre qui l'a ouverte.
        const onKey = (event) => {
            if (event.key !== 'Escape' || !isTop(dialog)) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            finish(null);
        };
        document.addEventListener('keydown', onKey, true);
        part('close').addEventListener('click', () => finish(null));
        part('choose').addEventListener('click', () => part('file').click());
        part('file').addEventListener('change', async (event) => {
            const file = event.target.files[0];
            event.target.value = '';
            if (!file) return;
            say('Préparation de la photo…');
            try {
                finish((await canvasToJpeg(drawScaled(await decodeImage(file), LABEL_MAX_SIDE), LABEL_MAX_SIDE)).blob);
            } catch (error) {
                say('Cette photo ne se lit pas dans ce navigateur : choisissez-en une autre (JPEG ou PNG).');
            }
        });
        part('shoot').addEventListener('click', async () => {
            part('shoot').disabled = true;
            try {
                finish(await cropped(video, part('frame')));
            } catch (error) {
                part('shoot').disabled = false;
                say('La photo n\'a pas pu être prise : réessayez.');
            }
        });
        const failed = (reason) => {
            part('stage').querySelector('[data-frame]').classList.add('hidden');
            say(WHY[reason] || WHY.unknown);
        };
        const can = support();
        if (!can.ok) {
            failed(can.reason);
            return;
        }
        navigator.mediaDevices.getUserMedia({ audio: false, video: { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1080 } } }).then(async (opened) => {
            stream = opened;
            if (closed) {
                stop();
                return;
            }
            video.srcObject = stream;
            await video.play().catch(() => null);
            const ready = () => {
                if (closed) return;
                part('shoot').disabled = false;
                part('shoot').focus();
                say('Placez l\'étiquette dans le cadre : seul le cadre est envoyé.');
            };
            if (video.videoWidth) ready();
            else video.addEventListener('loadeddata', ready, { once: true });
            const track = stream.getVideoTracks()[0];
            if (track && track.getCapabilities && track.getCapabilities().torch) {
                part('torch').classList.replace('hidden', 'flex');
                part('torch').addEventListener('click', () => {
                    lit = !lit;
                    track.applyConstraints({ advanced: [{ torch: lit }] }).catch(() => { lit = !lit; });
                });
            }
        }, (error) => failed(reasonOf(error)));
    });
}
