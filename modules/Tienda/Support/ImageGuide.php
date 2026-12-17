<?php

declare(strict_types=1);

namespace Modules\Tienda\Support;

use App\Support\ImageConstraints;

/**
 * Qué imagen conviene subir en cada sitio de la tienda.
 *
 * Salen de dos hechos. La web enseña las fotos en un cuadrado y recorta lo que
 * sobra, así que una foto apaisada pierde los lados. Y el panel nunca agranda
 * una imagen: por debajo del tamaño más grande que sirve, la web recibe el
 * original y se ve borrosa. Las medidas se calculan con los tamaños reales de
 * `media.variants`, para que no se queden atrás si cambian.
 *
 * El formulario usa el ancho y el alto para avisar al elegir una foto que no
 * encaja. Solo avisa: la biblioteca es compartida y la foto puede servir igual.
 *
 * @phpstan-type Guide array{width: int, height: int, hint: string}
 */
final class ImageGuide
{
    /**
     * Fotos de un artículo, y por tanto también las de sus variantes, que se
     * eligen entre ellas. La web las sirve hasta el tamaño grande.
     *
     * @return Guide
     */
    public static function product(): array
    {
        $size = self::variant('large', 1400);

        return [
            'width' => $size,
            'height' => $size,
            'hint' => "Cuadradas, de {$size} × {$size} px o más: la web las enseña en un cuadrado "
                .'y recorta lo que sobre. La primera es la portada. '
                .ImageConstraints::for('library')->hint().'.',
        ];
    }

    /**
     * Imagen de una categoría: sale más pequeña, en tarjetas y cabeceras.
     *
     * @return Guide
     */
    public static function category(): array
    {
        $size = self::variant('medium', 768);

        return [
            'width' => $size,
            'height' => $size,
            'hint' => "Cuadrada, de {$size} × {$size} px o más, con el motivo en el centro. "
                .ImageConstraints::for('library')->hint().'.',
        ];
    }

    private static function variant(string $name, int $fallback): int
    {
        $width = config("media.variants.{$name}");

        return is_numeric($width) ? (int) $width : $fallback;
    }
}
