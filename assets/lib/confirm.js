// Pose une question avant un geste: la boite de dialogue de l'application, ou celle du navigateur quand son
// morceau n'a pas pu etre charge (reseau coupe), plutot qu'un bouton qui ne fait rien.
// Un geste destructif (supprimer, retirer, archiver...) a un bouton rouge, et le focus part sur « Annuler »:
// un Entree machinal ne detruit rien. Les autres gestes ont le bouton principal de l'application.
const DESTRUCTIVE = /^(supprimer|retirer|archiver|arrêter|arreter|détacher|detacher|révoquer|revoquer|annuler la|annuler les|effacer|vider)/i;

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
        cancelButtonText: 'Annuler',
        focusCancel: danger,
        reverseButtons: true,
        customClass: { confirmButton: danger ? 'is-danger' : '' },
    });

    return result.isConfirmed;
}
