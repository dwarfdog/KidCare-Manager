/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import Cropper from 'cropperjs';
import { holdFocus } from '../lib/dialog';
import { SENT_MAX_SIDE, WORK_MAX_SIDE, canvasToJpeg, decodeImage, drawScaled, isImageFile, jpegName, putFile, sizeLabel } from '../lib/image';

// Envoi d'un ticket en photo (templates/courses/upload.html.twig):
//  - « Photographier » ouvre l'appareil photo du telephone; le champ fichier du formulaire choisit une photo ou un fichier;
//  - la photo s'ouvre dans un ecran de recadrage (tourner, redresser, cadrer) puis part en JPEG reduit;
//  - une photo que le navigateur ne sait pas lire (HEIC hors Safari) part telle quelle: l'envoi n'echoue jamais;
//  - un fichier partage vers l'application (service worker, public/sw.js) arrive ici aussi.
// Le formulaire reste celui de Symfony: ce controleur ne fait que remplacer le fichier du champ.
export default class extends Controller {
    static targets = ['input', 'camera', 'dialog', 'stage', 'angle', 'angleLabel', 'status', 'validate', 'busy'];
    static values = { shared: Boolean };

    connect() {
        this.cropper = null;
        this.original = null;
        this.fineAngle = 0;
        // Le champ change aussi quand on y remet le JPEG: seuls les choix de l'utilisateur ouvrent le recadrage.
        this.ignoreChange = false;
        if (this.sharedValue) this.takeShared();
    }

    disconnect() {
        this.close();
    }

    // --- Entrees ---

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
        this.work = drawScaled(decoded, WORK_MAX_SIDE);
        decoded.source.close?.();
        this.openCrop();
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

    // Fichier partage vers l'application: le service worker l'a garde en cache, on le retrouve ici.
    async takeShared() {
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

    // --- Recadrage ---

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
                + '<cropper-selection initial-coverage="0.96" movable resizable>'
                + '<cropper-grid role="grid" covered></cropper-grid>'
                + '<cropper-handle action="move" theme-color="rgba(255,255,255,0.2)"></cropper-handle>'
                + ['n', 's', 'e', 'w', 'ne', 'nw', 'se', 'sw'].map((side) => '<cropper-handle action="' + side + '-resize"></cropper-handle>').join('')
                + '</cropper-selection></cropper-canvas>',
        });
        if (!this.release) this.release = holdFocus(this.dialogTarget, this.validateTarget);
    }

    quarter(event) {
        const turn = Number(event.currentTarget.dataset.turn || 90);
        this.cropper?.getCropperImage()?.$rotate(turn + 'deg');
        this.recenter();
    }

    // Curseur d'inclinaison fine: on tourne de l'ecart avec la valeur d'avant.
    tilt() {
        const wanted = Number(this.angleTarget.value);
        const delta = wanted - this.fineAngle;
        this.fineAngle = wanted;
        this.angleLabelTarget.textContent = (wanted > 0 ? '+' : '') + String(wanted).replace('.', ',') + '°';
        if (delta !== 0) this.cropper?.getCropperImage()?.$rotate(delta + 'deg');
    }

    recenter() {
        this.cropper?.getCropperImage()?.$center('contain');
    }

    // « Valider »: la partie cadree, a l'endroit, part en JPEG reduit.
    async validate() {
        const selection = this.cropper?.getCropperSelection();
        const image = this.cropper?.getCropperImage();
        if (!selection || !image) return;
        this.validateTarget.disabled = true;
        this.busyTarget.classList.remove('hidden');
        try {
            // La selection est mesuree a l'ecran: la matrice de l'image donne son facteur d'affichage
            // (rotation comprise), pour ressortir la partie cadree a la finesse de l'image de travail.
            const [a, b] = image.$getTransform();
            const shown = Math.hypot(a, b) || 1;
            const width = Math.max(1, Math.round(selection.width / shown));
            const height = Math.max(1, Math.round(selection.height / shown));
            const canvas = await selection.$toCanvas({ width, height });
            const { blob, width: w, height: h } = await canvasToJpeg(canvas, SENT_MAX_SIDE);
            const file = new File([blob], jpegName(), { type: 'image/jpeg', lastModified: Date.now() });
            this.ignoreChange = true;
            putFile(this.inputTarget, file);
            this.ignoreChange = false;
            const before = this.original ? ' (photo d\'origine : ' + sizeLabel(this.original.size) + ')' : '';
            this.status('Photo prête : ' + w + ' × ' + h + ' pixels, ' + sizeLabel(blob.size) + before + '.');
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
        if (this.original) this.keepAsIs(this.original, '');
        this.close();
    }

    cancel() {
        // Annuler vide le champ: pas de fichier choisi, pas d'envoi par megarde.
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
        if (event.key === 'Escape' && this.cropper) this.cancel();
    }

    status(text, warning = false) {
        if (!this.hasStatusTarget) return;
        this.statusTarget.textContent = text;
        this.statusTarget.classList.toggle('hidden', text === '');
        this.statusTarget.classList.toggle('text-amber-700', warning);
        this.statusTarget.classList.toggle('text-slate-600', !warning);
    }
}
