// Pose une question avant un geste: la boite de dialogue de l'application, ou celle du navigateur quand son
// morceau n'a pas pu etre charge (reseau coupe), plutot qu'un bouton qui ne fait rien.
export async function ask(title, text = '', confirmText = 'Confirmer') {
    let Swal = null;
    try {
        ({ default: Swal } = await import('sweetalert2'));
    } catch (error) {
        return window.confirm(title + (text ? '\n' + text : ''));
    }
    const result = await Swal.fire({
        title,
        text,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: confirmText,
        cancelButtonText: 'Annuler',
        confirmButtonColor: '#dc2626',
    });

    return result.isConfirmed;
}
