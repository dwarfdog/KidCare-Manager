/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import Cropper from 'cropperjs';
import { holdFocus, isTop } from '../lib/dialog';
import { isOffline } from '../lib/courses_queue';
import { decimalText } from '../lib/money-text';
import { WORK_SHORT_SIDE, canvasToJpeg, decodeImage, drawScaled, isImageFile, isTooTallToReduce, jpegName, putFile, receiptSize, sizeLabel } from '../lib/image';

// Plus grand cote lu par la lecture optique, comme CourseReceiptFilePreparer::READ_MAX_SIDE. Part de l'ecran que l'image
// occupe a l'ouverture: les poignees du cadre, posees sur ses bords, restent a portee du doigt.
const READ_MAX_SIDE = 32767;
const SHOWN_SHARE = 0.96;
const sizeText = (width, height) => width + ' × ' + height + ' pixels';

// Envoi d'un ticket en photo (templates/courses/upload.html.twig):
//  - « Photographier » ouvre l'appareil photo du telephone; le champ fichier du formulaire choisit une photo ou un
//    fichier;
//  - la photo s'ouvre dans un ecran de recadrage (tourner, redresser, cadrer) puis part en JPEG reduit;
//  - une photo que le navigateur ne sait pas lire (HEIC hors Safari) part telle quelle: l'envoi n'echoue jamais;
//  - un fichier partage vers l'application (service worker, public/sw.js) arrive ici aussi;
//  - sans reseau au moment d'envoyer, le fichier est garde sur l'appareil (assets/lib/offline.js) et part seul au
//    retour du reseau, puis en est retire (ecran « Hors ligne »: combien attendent, en retirer un).
// Le formulaire reste celui de Symfony: ce controleur ne fait que remplacer le fichier du champ.
export default class extends Controller {
    static targets = ['input', 'camera', 'dialog', 'stage', 'angle', 'angleLabel', 'status', 'validate', 'busy'];
    static values = { shared: Boolean };

    connect() {
        this.cropper = null;
        this.original = null;
        this.fineAngle = 0;
        // Le champ emet aussi « change » quand le JPEG y est replace: seul un fichier choisi a la main ouvre le
        // recadrage.
        this.ignoreChange = false;
        this.onSubmit = (event) => this.keepOffline(event);
        this.element.addEventListener('submit', this.onSubmit);
        if (this.sharedValue) this.takeShared(new URL(window.location.href).searchParams.get('partage') === 'perdu');
    }

    disconnect() {
        this.element.removeEventListener('submit', this.onSubmit);
        this.close();
    }

    // Sans reseau au moment d'envoyer: le ticket attend sur l'appareil au lieu d'etre perdu.
    async keepOffline(event) {
        const file = this.hasInputTarget ? this.inputTarget.files?.[0] : null;
        if (!isOffline() || !file || event.defaultPrevented) return;
        event.preventDefault();
        let offline = null;
        try {
            offline = await import('../lib/offline');
            // Le compte et le profil d'import choisis partent avec lui (leurs identifiants seuls restent sur
            // l'appareil).
            const chosen = (field) => this.element.querySelector('select[name$="[' + field + ']"]')?.value || '';
            const choices = { bankAccount: chosen('account'), profile: chosen('importProfile'), asSent: this.element.querySelector('input[name$="[asSent]"]')?.value === '1' };
            await offline.addPhoto(file, choices);
            this.inputTarget.value = '';
            const kept = [choices.bankAccount ? 'le compte choisi' : '', choices.profile ? 'le profil d\'import choisi' : ''].filter(Boolean).join(' et ');
            this.status('Sans réseau : le ticket est gardé sur cet appareil' + (kept ? ', avec ' + kept : '') + '. Il partira seul au retour du réseau, puis sera retiré de l\'appareil.');
        } catch (error) {
            const what = 'Sans réseau, et ce ticket n\'a pas pu être gardé sur cet appareil';
            const otherwise = ' : réessayez quand le réseau sera revenu.';
            this.status(error && error.code === 'trop-lourd'
                ? 'Ce fichier dépasse 20 Mo : le serveur le refuserait, il n\'a pas été gardé sur cet appareil.'
                : (offline ? await offline.notKept(what, error, otherwise) : what + otherwise), true);
        }
    }

    // Entrees.

    openCamera() {
        this.cameraTarget.click();
    }

    // Photo prise ou choisie: elle passe par le recadrage.
    picked(event) {
        if (this.ignoreChange) return;
        const file = event.currentTarget.files?.[0];
        if (!file) return;
        this.handle(file);
    }

    async handle(file) {
        this.original = file;
        this.originalSize = null;
        this.markAsSent(false);
        if (!isImageFile(file)) {
            // PDF, texte, tableur: rien a preparer, le fichier part tel quel.
            this.keepAsIs(file, '');
            return;
        }
        this.status('Lecture de la photo…');
        let decoded;
        try {
            decoded = await decodeImage(file);
        } catch (error) {
            this.keepAsIs(file, 'Ce format de photo n\'est pas lisible par votre navigateur : elle sera envoyée telle quelle, sans réduction ni recadrage.');
            return;
        }
        this.status('');
        this.originalSize = { width: decoded.width, height: decoded.height };
        const tall = isTooTallToReduce(decoded.width, decoded.height);
        const work = receiptSize(decoded.width, decoded.height, WORK_SHORT_SIDE);
        if (this.isTooLong(tall ? this.originalSize : work)) {
            decoded.source.close?.();
            this.refuseTooLong();
            return;
        }
        if (tall) {
            decoded.source.close?.();
            this.keepAsIs(file, 'Image très haute (' + decoded.width + ' × ' + decoded.height + ' pixels) : réduite, elle se lirait moins bien. Elle sera envoyée telle quelle, sans réduction ni recadrage.');
            return;
        }
        this.work = drawScaled(decoded, work);
        decoded.source.close?.();
        this.openCrop();
    }

    isTooLong(size) {
        return size !== null && Math.max(size.width, size.height) > READ_MAX_SIDE;
    }

    // Le serveur refuserait ce fichier: il n'est pas envoye, et le motif reste ecrit sur la page.
    refuseTooLong() {
        const { width, height } = this.originalSize;
        this.cancel();
        this.markAsSent(false);
        this.status('Cette image fait ' + sizeText(width, height) + ' : la lecture optique s\'arrête à ' + decimalText(READ_MAX_SIDE, 0) + ' pixels de côté. Envoyez plutôt le ticket en PDF.', true);
    }

    // Champ cache du formulaire: « 1 » quand le serveur doit garder l'image telle quelle.
    markAsSent(value) {
        const field = this.element.querySelector('input[name$="[asSent]"]');
        if (field) field.value = value ? '1' : '';
    }

    // Le fichier du champ est celui choisi, sans retouche.
    keepAsIs(file, message) {
        if (this.hasInputTarget && this.inputTarget.files?.[0] !== file) {
            this.ignoreChange = true;
            putFile(this.inputTarget, file);
            this.ignoreChange = false;
        }
        this.status(message || ('Fichier prêt : ' + file.name + ' (' + sizeLabel(file.size) + ').'), Boolean(message));
    }

    // Fichier partage vers l'application: le service worker l'a garde en cache, il est repris ici. lost: il n'a pas pu
    // l'etre.
    async takeShared(lost) {
        if (lost) {
            this.status('Le fichier partagé n\'a pas pu être repris : il n\'y a peut-être plus assez de place sur cet appareil. Choisissez-le ici.', true);
            return;
        }
        try {
            const cache = await caches.open('courses-partage');
            const response = await cache.match('/partage/fichier');
            if (!response) return;
            const blob = await response.blob();
            const name = decodeURIComponent(response.headers.get('X-Nom') || 'ticket');
            await cache.delete('/partage/fichier');
            this.handle(new File([blob], name, { type: blob.type || response.headers.get('Content-Type') || '' }));
        } catch (error) {
            this.status('Le fichier partagé n\'a pas pu être retrouvé : choisissez-le à nouveau.', true);
        }
    }

    // Recadrage.

    openCrop() {
        this.dialogTarget.classList.remove('hidden');
        this.dialogTarget.classList.add('flex');
        document.documentElement.classList.add('overflow-hidden');
        this.stageTarget.replaceChildren();
        this.fineAngle = 0;
        this.angleTarget.value = '0';
        this.angleLabelTarget.textContent = '0°';
        const holder = document.createElement('div');
        holder.className = 'h-full w-full';
        this.stageTarget.append(holder);
        this.cropper = new Cropper(this.work, {
            container: holder,
            template: '<cropper-canvas background style="width:100%;height:100%">'
                + '<cropper-image rotatable translatable initial-center-size="contain"></cropper-image>'
                + '<cropper-shade hidden></cropper-shade>'
                + '<cropper-handle action="select" plain></cropper-handle>'
                + '<cropper-selection precise movable resizable>'
                + '<cropper-grid role="grid" covered></cropper-grid>'
                + '<cropper-handle action="move" theme-color="rgba(255,255,255,0.2)"></cropper-handle>'
                + ['n', 's', 'e', 'w', 'ne', 'nw', 'se', 'sw'].map((side) => '<cropper-handle action="' + side + '-resize"></cropper-handle>').join('')
                + '</cropper-selection></cropper-canvas>',
        });
        this.recenter();
        if (!this.release) this.release = holdFocus(this.dialogTarget, this.validateTarget, () => this.cancel());
    }

    quarter(event) {
        const turn = Number(event.currentTarget.dataset.turn || 90);
        this.cropper?.getCropperImage()?.$rotate(turn + 'deg');
        this.recenter();
    }

    // Curseur d'inclinaison fine: la rotation appliquee est l'ecart avec la valeur precedente.
    tilt() {
        const wanted = Number(this.angleTarget.value);
        const delta = wanted - this.fineAngle;
        this.fineAngle = wanted;
        this.angleLabelTarget.textContent = (wanted > 0 ? '+' : '') + String(wanted).replace('.', ',') + '°';
        if (delta !== 0) this.cropper?.getCropperImage()?.$rotate(delta + 'deg');
    }

    // Image entiere a l'ecran, cadre pose sur ses bords. Le cadre se mesure sur l'image une fois chargee et centree.
    async recenter() {
        const cropper = this.cropper;
        const image = cropper?.getCropperImage();
        if (!image) return;
        await image.$ready();
        if (this.cropper !== cropper) return;
        image.$center('contain');
        image.$transform(SHOWN_SHARE, 0, 0, SHOWN_SHARE, 0, 0);
        this.setFrame(this.imageBox());
    }

    // Rectangle de l'image dans le repere du cadre. Sa taille vient de la matrice: celle que donne le navigateur est
    // arrondie, ce qui ferait perdre une rangee de points a une grande image montree en petit.
    imageBox() {
        const image = this.cropper.getCropperImage();
        const shown = image.getBoundingClientRect();
        const canvas = this.cropper.getCropperCanvas().getBoundingClientRect();
        const [a, b, c, d] = image.$getTransform();
        const width = Math.abs(a) * this.work.width + Math.abs(c) * this.work.height;
        const height = Math.abs(b) * this.work.width + Math.abs(d) * this.work.height;
        return { x: (shown.left + shown.right - width) / 2 - canvas.left, y: (shown.top + shown.bottom - height) / 2 - canvas.top, width, height };
    }

    setFrame({ x, y, width, height }) {
        this.cropper.getCropperSelection().$change(x, y, width, height);
    }

    // Un cadre qui depasse l'image est ramene a ses bords; sans rien de commun avec elle, il la reprend entiere.
    clipFrame() {
        const box = this.imageBox();
        const frame = this.cropper.getCropperSelection();
        const x = Math.max(box.x, frame.x);
        const y = Math.max(box.y, frame.y);
        const width = Math.min(box.x + box.width, frame.x + frame.width) - x;
        const height = Math.min(box.y + box.height, frame.y + frame.height) - y;
        const kept = width > 0 && height > 0 ? { x, y, width, height } : box;
        // En points entiers de l'image: une fraction de point ferait retrecir l'autre cote d'une rangee au dessin.
        const [a, b] = this.cropper.getCropperImage().$getTransform();
        const shown = Math.hypot(a, b) || 1;
        const points = { width: Math.max(1, Math.floor(kept.width / shown + 0.01)), height: Math.max(1, Math.floor(kept.height / shown + 0.01)) };
        this.setFrame({ x: kept.x, y: kept.y, width: points.width * shown, height: points.height * shown });
        return points;
    }

    // « Valider »: la partie cadree, a l'endroit, part en JPEG reduit.
    async validate() {
        const selection = this.cropper?.getCropperSelection();
        const image = this.cropper?.getCropperImage();
        if (!selection || !image) return;
        this.validateTarget.disabled = true;
        this.busyTarget.classList.remove('hidden');
        try {
            await image.$ready();
            const { width, height } = this.clipFrame();
            // Partie cadree, ressortie a la finesse de l'image de travail. La marge evite que l'arrondi de la librairie,
            // toujours vers le bas, retire une rangee de points.
            const canvas = await selection.$toCanvas({ width: width + 0.01, height: height + 0.01 });
            const { blob, width: w, height: h } = await canvasToJpeg(canvas);
            const file = new File([blob], jpegName(), { type: 'image/jpeg', lastModified: Date.now() });
            this.ignoreChange = true;
            putFile(this.inputTarget, file);
            this.ignoreChange = false;
            const before = this.original ? ' (photo d\'origine : ' + sizeLabel(this.original.size) + ')' : '';
            this.status('Photo prête : ' + sizeText(w, h) + ', ' + sizeLabel(blob.size) + before + '.');
            this.close();
        } catch (error) {
            this.status('La photo n\'a pas pu être préparée : elle sera envoyée telle quelle.', true);
            if (this.original) this.keepAsIs(this.original, 'La photo n\'a pas pu être préparée : elle sera envoyée telle quelle.');
            this.close();
        } finally {
            this.validateTarget.disabled = false;
            this.busyTarget.classList.add('hidden');
        }
    }

    // « Sans retouche »: le fichier d'origine.
    asIs() {
        if (this.originalSize && this.isTooLong(this.originalSize)) {
            this.refuseTooLong();
            return;
        }
        if (this.original) this.keepAsIs(this.original, '');
        this.markAsSent(true);
        this.close();
    }

    cancel() {
        // Annuler vide le champ: aucun fichier choisi, donc aucun envoi involontaire.
        if (this.hasInputTarget) this.inputTarget.value = '';
        if (this.hasCameraTarget) this.cameraTarget.value = '';
        this.original = null;
        this.status('');
        this.close();
    }

    close() {
        this.cropper?.destroy();
        this.cropper = null;
        this.work = null;
        if (this.hasStageTarget) this.stageTarget.replaceChildren();
        if (this.hasDialogTarget) {
            this.dialogTarget.classList.add('hidden');
            this.dialogTarget.classList.remove('flex');
        }
        document.documentElement.classList.remove('overflow-hidden');
        if (this.release) this.release();
        this.release = null;
    }

    escape(event) {
        if (event.key === 'Escape' && this.cropper && isTop(this.dialogTarget)) this.cancel();
    }

    status(text, warning = false) {
        if (!this.hasStatusTarget) return;
        this.statusTarget.textContent = text;
        this.statusTarget.classList.toggle('hidden', text === '');
        this.statusTarget.classList.toggle('text-amber-700', warning);
        this.statusTarget.classList.toggle('text-slate-600', !warning);
    }
}
