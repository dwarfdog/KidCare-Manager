const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { signIn } = require('./support/typing');

// Recadrage d'un ticket (assets/controllers/course_receipt_capture_controller.js) des la premiere ouverture de la page:
// le cadre entoure l'image et elle seule, l'image envoyee garde la largeur du ticket, la page dit sa vraie taille.
const root = path.resolve(__dirname, '../..');
test.use({ serviceWorkers: 'block', hasTouch: true, isMobile: true });
test.beforeAll(() => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_catalogue_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + result.stderr);
});

// Image blanche; tous les 100 points, un trait noir dont la longueur depend de la ligne. Bord gauche et droit noirs.
function ticket(file, width, height) {
    const code = '$w=(int)$argv[2];$h=(int)$argv[3];$i=imagecreate($w,$h);imagecolorallocate($i,255,255,255);$k=imagecolorallocate($i,0,0,0);'
        + 'for($y=50;$y<$h;$y+=100){imagefilledrectangle($i,40,$y,40+(int)(($y/100)%10+1)*(int)($w/14),$y+20,$k);}imagefilledrectangle($i,0,0,5,$h,$k);imagefilledrectangle($i,$w-6,0,$w,$h,$k);imagepng($i,$argv[1]);';
    const made = spawnSync(process.env.PHP_BINARY || 'php', ['-d', 'memory_limit=1G', '-r', code, file, String(width), String(height)], { encoding: 'utf8' });
    if (made.status !== 0) throw new Error(made.stdout + made.stderr);
    return file;
}
const input = (page) => page.locator('[data-course-receipt-capture-target="input"]');
const status = (page) => page.locator('[data-course-receipt-capture-target="status"]');
const cropped = async (page, file, act = async () => {}) => {
    await input(page).setInputFiles(file);
    const dialog = page.getByRole('dialog', { name: 'Recadrer la photo du ticket' });
    await expect(dialog).toBeVisible();
    await page.waitForTimeout(800);
    await act(dialog);
    await dialog.getByRole('button', { name: 'Valider' }).click();
    await expect(dialog).toBeHidden({ timeout: 30_000 });
};
// Taille envoyee et, contre l'original, part des points dont la clarte differe nettement.
const compared = (page, original) => page.evaluate(async (source) => {
    const pixels = async (blob) => {
        const image = await createImageBitmap(blob);
        const canvas = document.createElement('canvas');
        [canvas.width, canvas.height] = [image.width, image.height];
        const context = canvas.getContext('2d', { willReadFrequently: true });
        context.drawImage(image, 0, 0);
        return { width: image.width, height: image.height, data: context.getImageData(0, 0, image.width, image.height).data };
    };
    const sent = await pixels(document.querySelector('[data-course-receipt-capture-target="input"]').files[0]);
    const first = await pixels(new Blob([Uint8Array.from(atob(source), (letter) => letter.charCodeAt(0))]));
    let [points, wrong] = [0, 0];
    if (sent.width === first.width && sent.height === first.height) {
        for (let index = 0; index < sent.data.length; index += 4 * 7) { ++points; if (Math.abs(sent.data[index] - first.data[index]) > 90) ++wrong; }
    }
    return { width: sent.width, height: sent.height, wrong: points ? wrong / points : 1 };
}, fs.readFileSync(original).toString('base64'));

for (const [width, height] of [[360, 740], [393, 851]]) {
    test(`ticket de 1080 x 9000 à la première ouverture, écran de ${width} px : il garde sa largeur`, async ({ page }, info) => {
        test.setTimeout(120_000);
        await page.setViewportSize({ width, height });
        await signIn(page, 'e2e-catalogue');
        await page.goto('/courses/upload', { waitUntil: 'networkidle' });
        const file = ticket(info.outputPath('ticket.png'), 1080, 9000);
        await cropped(page, file);
        const sent = await compared(page, file);
        expect([sent.width, sent.height]).toEqual([1080, 9000]);
        expect(sent.wrong).toBeLessThan(0.005);
        await expect(status(page)).toContainText('Photo prête : 1080 × 9000 pixels');
    });
}

test('photo tournée d\'un quart de tour : le cadre suit l\'image, rien n\'est coupé', async ({ page }, info) => {
    await page.setViewportSize({ width: 393, height: 851 });
    await signIn(page, 'e2e-catalogue');
    await page.goto('/courses/upload', { waitUntil: 'networkidle' });
    await cropped(page, ticket(info.outputPath('couche.png'), 1400, 700), async (dialog) => {
        await dialog.locator('button[data-turn="90"]').click();
        await page.waitForTimeout(400);
    });
    await expect(status(page)).toContainText('Photo prête : 700 × 1400 pixels');
});

test('un cadre plus large que l\'image n\'envoie que l\'image', async ({ page }, info) => {
    await page.setViewportSize({ width: 393, height: 851 });
    await signIn(page, 'e2e-catalogue');
    await page.goto('/courses/upload', { waitUntil: 'networkidle' });
    await cropped(page, ticket(info.outputPath('etroit.png'), 600, 3000), async (dialog) => {
        await dialog.locator('cropper-selection').evaluate((frame) => { frame.$change(0, frame.y, frame.parentElement.clientWidth, frame.height); });
    });
    await expect(status(page)).toContainText('Photo prête : 600 × 3000 pixels');
});

for (const [name, width, height, choice] of [['très haute', 800, 33000, null], ['étroite, « Sans retouche »', 300, 33000, 'Sans retouche']]) {
    test('image de plus de 32 767 points, ' + name + ' : refusée avant l\'envoi, le motif reste sur la page', async ({ page }, info) => {
        test.setTimeout(90_000);
        await page.setViewportSize({ width: 393, height: 851 });
        await signIn(page, 'e2e-catalogue');
        await page.goto('/courses/upload', { waitUntil: 'networkidle' });
        await input(page).setInputFiles(ticket(info.outputPath('trop-haut.png'), width, height));
        if (choice) {
            const button = page.getByRole('dialog', { name: 'Recadrer la photo du ticket' }).getByRole('button', { name: choice });
            if (await button.waitFor({ timeout: 4000 }).then(() => true, () => false)) await button.click();
        }
        await expect(status(page)).toContainText(width + ' × ' + height + ' pixels', { timeout: 30_000 });
        await expect(status(page)).toContainText('la lecture optique s\'arrête à 32 767 pixels de côté. Envoyez plutôt le ticket en PDF.');
        await expect(status(page)).not.toContainText('Elle sera envoyée');
        expect(await input(page).evaluate((field) => field.files.length)).toBe(0);
        await page.waitForTimeout(500);
        await expect(status(page)).toBeVisible();
    });
}
