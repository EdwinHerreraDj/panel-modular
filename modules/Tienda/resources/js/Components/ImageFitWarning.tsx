import type { ImageGuide } from '../types'

interface Props {
    width: number | null
    height: number | null
    guide: ImageGuide
}

/** Cuánto puede apartarse la proporción antes de que el recorte se note. */
const TOLERANCE = 0.05

/**
 * Avisa si una foto elegida no encaja con lo recomendado y qué pasará en la web.
 *
 * Solo avisa, no impide guardar: la foto es de la biblioteca, que es
 * compartida, y a veces sirve igual. Sin medidas (imágenes antiguas o aún sin
 * procesar) no dice nada.
 */
export default function ImageFitWarning({ width, height, guide }: Props) {
    const problems = imageProblems(width, height, guide)

    if (problems.length === 0) {
        return null
    }

    return (
        <p className="mb-0 mt-1 flex items-start gap-1 text-xs text-warning-800 dark:text-warning-300" role="status">
            <i className="ri-error-warning-line mt-px" aria-hidden="true" />
            <span>
                Mide {width} × {height} px. {problems.join(' ')}
            </span>
        </p>
    )
}

export function imageProblems(width: number | null, height: number | null, guide: ImageGuide): string[] {
    if (!width || !height) {
        return []
    }

    const problems: string[] = []
    const ratio = width / height
    const expected = guide.width / guide.height

    if (Math.abs(ratio - expected) / expected > TOLERANCE) {
        problems.push(
            ratio > expected
                ? 'No es cuadrada: en la web se recortarán los lados.'
                : 'No es cuadrada: en la web se recortará por arriba y por abajo.',
        )
    }

    if (Math.min(width, height) < Math.min(guide.width, guide.height)) {
        problems.push(`Es pequeña y puede verse borrosa: lo ideal es ${guide.width} × ${guide.height} px o más.`)
    }

    return problems
}
