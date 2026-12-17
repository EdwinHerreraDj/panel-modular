<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\ContentTooLong;
use App\Support\HtmlSanitizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * El HTML se puede limpiar entero y, una vez limpio, cabe donde se va a guardar.
 *
 * Se mide en bytes, como la base de datos: una letra con tilde ocupa dos y un
 * emoji, cuatro. Y se mide el resultado, no lo que llega, porque la limpieza
 * puede añadir texto (el `rel` de los enlaces): sin esto, un texto que pasa la
 * validación acabaría en un error de la base de datos, o no se podría volver a
 * guardar al editarlo.
 */
class SanitizedHtmlFits implements ValidationRule
{
    /** Capacidad de una columna `TEXT` de MySQL. */
    public const TEXT_COLUMN = 65_535;

    public function __construct(private readonly int $maxBytes = self::TEXT_COLUMN) {}

    /**
     * Para los contenidos largos, guardados en una columna `LONGTEXT`. La columna
     * admite 4 GB: aquí el límite lo pone lo que se puede limpiar.
     */
    public static function longText(): self
    {
        return new self(HtmlSanitizer::maxBytes());
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return; // De esto ya se encarga la regla `string`.
        }

        try {
            $bytes = strlen(app(HtmlSanitizer::class)->sanitize($value));
        } catch (ContentTooLong $exception) {
            $fail($exception->getMessage());

            return;
        }

        if ($bytes <= $this->maxBytes) {
            return;
        }

        $fail(sprintf(
            'El campo :attribute es demasiado largo: con su formato ocupa %d KB y el máximo son %d KB. '
            .'Acórtalo un poco; las tildes y los emojis cuentan más que una letra normal.',
            (int) ceil($bytes / 1024),
            intdiv($this->maxBytes, 1024),
        ));
    }
}
