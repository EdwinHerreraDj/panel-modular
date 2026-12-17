<?php

declare(strict_types=1);

namespace App\Support;

use LengthException;

/**
 * El HTML supera lo que se acepta limpiar.
 *
 * Se lanza en lugar de recortar: perder la mitad de un artículo sin decir nada
 * es peor que no guardarlo.
 */
final class ContentTooLong extends LengthException
{
    public static function forBytes(int $bytes, int $max): self
    {
        return new self("El contenido ocupa {$bytes} bytes y el máximo que se procesa son {$max}. No se ha guardado.");
    }
}
