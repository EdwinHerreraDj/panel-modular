<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\HtmlSanitizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * El HTML, una vez limpio, cabe en la columna donde se va a guardar.
 *
 * `max` cuenta caracteres y la columna cuenta bytes: una letra con tilde ocupa
 * dos y un emoji, cuatro. Además, la limpieza puede añadir texto (el `rel` de
 * los enlaces). Por eso se mide el resultado y no lo que llega: sin esto, un
 * texto que pasa la validación acabaría en un error de la base de datos.
 */
class SanitizedHtmlFits implements ValidationRule
{
    /** Capacidad de una columna `TEXT` de MySQL. */
    public const TEXT_COLUMN = 65_535;

    public function __construct(private readonly int $maxBytes = self::TEXT_COLUMN) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return; // De esto ya se encarga la regla `string`.
        }

        $bytes = strlen(app(HtmlSanitizer::class)->sanitize($value));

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
