/** A partir de aquí se enseña cuánto queda: antes solo distraería. */
const WARN_FROM = 0.8;

export interface ContentSize {
    message: string;
    isOver: boolean;
}

/**
 * Cuánto ocupa el texto, si ya conviene decirlo.
 *
 * Se mide en bytes y con las etiquetas, igual que en el servidor: una letra con
 * tilde ocupa dos y un emoji, cuatro o más. Es solo un aviso. Quien decide es el
 * servidor, que mide el texto después de limpiarlo.
 */
export function contentSize(
    html: string,
    maxBytes: number | undefined,
): ContentSize | null {
    if (!maxBytes) {
        return null;
    }

    const bytes = new TextEncoder().encode(html).length;

    if (bytes < maxBytes * WARN_FROM) {
        return null;
    }

    const used = Math.ceil(bytes / 1024);
    const max = Math.floor(maxBytes / 1024);

    return bytes > maxBytes
        ? {
              message: `El texto ocupa ${used} KB y el máximo son ${max} KB. Acórtalo antes de guardar.`,
              isOver: true,
          }
        : {
              message: `El texto ocupa ${used} KB de los ${max} KB que admite.`,
              isOver: false,
          };
}
