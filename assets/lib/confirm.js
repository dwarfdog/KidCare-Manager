// Pose une question avant un geste: la boite de dialogue de l'application, ou celle du navigateur quand son morceau n'a
// pas pu etre charge (reseau coupe), plutot qu'un bouton qui ne fait rien. Un geste destructif (supprimer, retirer,
// archiver...) a un bouton rouge, et le focus part sur le bouton qui renonce: un appui involontaire sur Entree ne
// detruit rien. Les autres gestes ont le bouton principal de l'application.
const DESTRUCTIVE = /^(supprimer|retirer|archiver|arrêter|arreter|détacher|detacher|révoquer|revoquer|annuler l|effacer|vider)/i;

export const isDestructive = (confirmText) => DESTRUCTIVE.test(String(confirmText || '').trim());

export async function ask(title, text = '', confirmText = 'Confirmer', options = {}) {
    const danger = options.danger ?? isDestructive(confirmText);
    let Swal = null;
    try {
        ({ default: Swal } = await import('sweetalert2'));
    } catch (error) {
        return window.confirm(title + (text ? '\n' + text : ''));
    }
    const result = await Swal.fire({
        title,
        text,
        icon: danger ? 'warning' : 'question',
        showCancelButton: true,
        confirmButtonText: confirmText,
        // « Annuler » a cote de « Annuler l'import » se lirait comme le geste lui-meme.
        cancelButtonText: /^annuler/i.test(String(confirmText).trim()) ? 'Ne pas annuler' : 'Annuler',
        focusCancel: danger,
        reverseButtons: true,
        customClass: { confirmButton: danger ? 'is-danger' : '' },
    });

    return result.isConfirmed;
}

/** Un message a lire: il reste jusqu'a son bouton (ni Echap, ni un clic a cote). */
export async function tell(title, text, buttonText = 'J\'ai compris') {
    let Swal = null;
    try {
        ({ default: Swal } = await import('sweetalert2'));
    } catch (error) {
        window.alert(title + '\n' + text);
        return true;
    }
    const result = await Swal.fire({ title, text, icon: 'info', confirmButtonText: buttonText, allowOutsideClick: false, allowEscapeKey: false });

    return result.isConfirmed;
}
