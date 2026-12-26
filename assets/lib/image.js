// Preparation d'une photo de ticket dans le navigateur: orientation de l'appareil appliquee,
// image reduite, convertie en JPEG. Une photo de telephone pese 3 a 12 Mo et arrive parfois couchee ou en
// HEIC; le serveur recoit ainsi un JPEG leger, a l'endroit.
// Aucune de ces fonctions ne touche a la page: elles se testent seules.

// Petit cote de l'image envoyee (en pixels: la largeur d'un ticket en hauteur) et qualite du JPEG. La hauteur seule n'est
// jamais bornee: ramener un long ticket a une hauteur fixe retrecit aussi sa largeur, et ses lignes ne se lisent plus.
export const SENT_SHORT_SIDE = 1500;
export const SENT_QUALITY = 0.85;
// Image de travail du recadrage: un peu plus grande que celle envoyee pour ne pas perdre de finesse en tournant.
export const WORK_SHORT_SIDE = 1800;
// Pixels d'une image de ticket, au plus: la limite des canevas des telephones.
export const RECEIPT_MAX_PIXELS = 16000000;

/** Vrai quand le fichier est une image dont la lecture peut etre tentee (HEIC compris: Safari sait le lire). */
export function isImageFile(file) {
    if (!file) return false;
    if ((file.type || '').startsWith('image/')) return true;
    // Certains telephones ne donnent pas de type pour une photo partagee: l'extension fait foi.
    return /\.(jpe?g|png|webp|gif|bmp|heic|heif|tiff?)$/i.test(file.name || '');
}

/** Taille lisible: « 540 Ko », « 3,2 Mo ». */
export function sizeLabel(bytes) {
    if (bytes >= 1024 * 1024) return (bytes / 1024 / 1024).toLocaleString('fr-FR', { maximumFractionDigits: 1 }) + ' Mo';
    return Math.max(1, Math.round(bytes / 1024)).toLocaleString('fr-FR') + ' Ko';
}

/**
 * Lit l'image en tenant compte de l'orientation de l'appareil (EXIF). Rend { source, width, height } ou
 * lance une erreur quand le navigateur ne sait pas la decoder (HEIC sous Chrome ou Firefox, fichier abime).
 */
export async function decodeImage(file) {
    if (typeof createImageBitmap === 'function') {
        try {
            const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
            return { source: bitmap, width: bitmap.width, height: bitmap.height };
        } catch (error) { /* Repli sur la balise image, qui applique aussi l'orientation. */ }
    }
    const url = URL.createObjectURL(file);
    try {
        const image = new Image();
        image.decoding = 'async';
        image.src = url;
        await image.decode();
        if (!image.naturalWidth) throw new Error('image vide');
        return { source: image, width: image.naturalWidth, height: image.naturalHeight };
    } finally {
        URL.revokeObjectURL(url);
    }
}

/** Dimensions reduites pour que le plus grand cote ne depasse pas max (jamais d'agrandissement). */
export function fitSize(width, height, max) {
    const scale = Math.min(1, max / Math.max(width, height));
    return { width: Math.max(1, Math.round(width * scale)), height: Math.max(1, Math.round(height * scale)) };
}

/** Dimensions reduites d'un ticket: petit cote et nombre de pixels bornes (jamais d'agrandissement). */
export function receiptSize(width, height, shortSide = SENT_SHORT_SIDE) {
    const scale = Math.min(1, shortSide / Math.min(width, height), Math.sqrt(RECEIPT_MAX_PIXELS / (width * height)));
    return { width: Math.max(1, Math.floor(width * scale)), height: Math.max(1, Math.floor(height * scale)) };
}

/**
 * Vrai quand le ticket est si haut que le nombre de pixels retrecirait encore sa largeur: les montants s'y liraient moins
 * bien, il est envoye tel quel.
 */
export function isTooTallToReduce(width, height) {
    const size = receiptSize(width, height);
    return Math.min(size.width, size.height) < 0.9 * Math.min(width, height, SENT_SHORT_SIDE);
}

/**
 * Dessine l'image, reduite, sur un canevas a fond blanc (un JPEG n'a pas de transparence). max: le plus grand cote, ou
 * les dimensions voulues.
 */
export function drawScaled(decoded, max) {
    const size = typeof max === 'number' ? fitSize(decoded.width, decoded.height, max) : max;
    const canvas = document.createElement('canvas');
    canvas.width = size.width;
    canvas.height = size.height;
    const context = canvas.getContext('2d');
    context.fillStyle = '#fff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.imageSmoothingQuality = 'high';
    context.drawImage(decoded.source, 0, 0, size.width, size.height);
    return canvas;
}

/** Recopie un canevas (eventuellement transparent) sur fond blanc, reduit si besoin, puis le rend en JPEG. */
export async function canvasToJpeg(canvas, max = receiptSize(canvas.width, canvas.height), quality = SENT_QUALITY) {
    const size = typeof max === 'number' ? fitSize(canvas.width, canvas.height, max) : max;
    const flat = document.createElement('canvas');
    flat.width = size.width;
    flat.height = size.height;
    const context = flat.getContext('2d');
    context.fillStyle = '#fff';
    context.fillRect(0, 0, flat.width, flat.height);
    context.imageSmoothingQuality = 'high';
    context.drawImage(canvas, 0, 0, size.width, size.height);
    const blob = await new Promise((resolve) => flat.toBlob(resolve, 'image/jpeg', quality));
    if (!blob) throw new Error('conversion impossible');
    return { blob, width: size.width, height: size.height };
}

/** Nom du fichier envoye: ticket-AAAAMMJJ-HHMM.jpg (l'heure de l'envoi, pas celle de la prise de vue). */
export function jpegName(date = new Date()) {
    const two = (n) => String(n).padStart(2, '0');
    return `ticket-${date.getFullYear()}${two(date.getMonth() + 1)}${two(date.getDate())}-${two(date.getHours())}${two(date.getMinutes())}.jpg`;
}

/** Met un fichier dans un champ <input type=file> (le seul moyen est un DataTransfer). Aucun evenement n'est emis. */
export function putFile(input, file) {
    const transfer = new DataTransfer();
    transfer.items.add(file);
    input.files = transfer.files;
}
