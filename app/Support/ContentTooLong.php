<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use LengthException;

/**
 * El HTML no se puede limpiar entero con garantías.
 *
 * Se lanza en lugar de recortar: perder la mitad de un artículo sin decir nada
 * es peor que no guardarlo. El mensaje lo lee quien escribe, así que dice qué
 * hacer y no habla de bytes ni de nodos.
 */
final class ContentTooLong extends LengthException
{
    public static function forBytes(int $bytes, int $max): self
    {
        return new self(sprintf(
            'El texto es demasiado largo: con su formato ocupa %d KB y el máximo son %d KB. '
            .'Acórtalo o repártelo en varios.',
            (int) ceil($bytes / 1024),
            intdiv($max, 1024),
        ));
    }

    public static function forTags(int $tags, int $max): self
    {
        return new self(sprintf(
            'El texto tiene demasiado formato: %s etiquetas y el máximo son %s. '
            .'Suele pasar al pegar desde otro programa: pégalo sin formato o repártelo en varios.',
            number_format($tags, 0, ',', '.'),
            number_format($max, 0, ',', '.'),
        ));
    }

    public static function forDepth(int $max): self
    {
        return new self(
            "El texto tiene listas o citas metidas unas dentro de otras más de {$max} veces. "
            .'Simplifica esa parte y vuelve a guardarlo.',
        );
    }

    public static function forMemory(): self
    {
        return new self(
            'El texto es demasiado grande para la memoria de este servidor. '
            .'Repártelo en varios, o pide que se suba el `memory_limit` de PHP a 128M.',
        );
    }

    /**
     * Si se escapa de la validación —al restaurar una versión antigua, por
     * ejemplo— se explica en la misma pantalla en lugar de dar un error 500.
     */
    public function render(Request $request): JsonResponse|RedirectResponse
    {
        return $request->expectsJson()
            ? response()->json(['message' => $this->getMessage()], 422)
            : back()->with('error', $this->getMessage());
    }
}
