/**
 * Marca de la página para la política de contenido (CSP).
 *
 * La necesita lo que añade etiquetas `<style>` sobre la marcha: la barra de
 * progreso de Inertia y el editor. Se lee de la propiedad y no del atributo
 * porque el navegador lo oculta para que un script ajeno no pueda copiarlo.
 */
export function cspNonce(): string | undefined {
    const meta = document.querySelector<HTMLMetaElement>('meta[property="csp-nonce"]')

    return meta?.nonce || undefined
}
