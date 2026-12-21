<?php

declare(strict_types=1);

namespace App\Support;

use DOMDocument;
use DOMXPath;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer as SymfonySanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Limpieza del HTML del contenido antes de guardarlo.
 *
 * El editor del panel produce HTML correcto, pero eso no significa nada: la
 * petición puede venir de cualquier sitio. Se aplica una lista blanca estricta
 * de elementos, atributos y dominios, y se descarta todo lo demás.
 *
 * Lo que nunca se hace es perder texto en silencio: o se limpia entero o se lanza
 * `ContentTooLong`, que llega a quien escribe como un aviso del formulario.
 */
final class HtmlSanitizer
{
    /**
     * Lo que cuesta limpiar, medido con HTML de todo tipo en PHP 8.3 y 8.5. Manda
     * el número de etiquetas, no el peso: cada una son varios objetos en memoria,
     * y el peor caso medido ronda los 1.200 bytes.
     */
    private const MEMORY_PER_TAG = 1_300;

    private const MEMORY_PER_BYTE = 8;

    /** Lo que se deja libre para terminar la petición: historial, caché, respuesta. */
    private const MEMORY_RESERVE = 16 * 1024 * 1024;

    /** No tienen contenido, así que no anidan nada. */
    private const VOID_TAGS = 'area|base|br|col|embed|hr|img|input|link|meta|source|track|wbr';

    private const OPTIONAL_END_TAGS = 'p|li|dt|dd|tr|td|th|thead|tbody|tfoot|option|optgroup|colgroup';

    private static ?SymfonySanitizer $sanitizer = null;

    /**
     * @throws ContentTooLong si no se puede limpiar entero con garantías
     */
    public function sanitize(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        // Con un solo byte mal codificado, Symfony devuelve una cadena vacía: se
        // perdería el texto entero. Se sustituye ese byte y se conserva el resto.
        if (! mb_check_encoding($html, 'UTF-8')) {
            $html = mb_scrub($html, 'UTF-8');
        }

        // Un «<» que no abre ninguna etiqueta es texto («3 < 5»), pero el
        // analizador de PHP 8.3 se lo come. Escapado dice lo mismo en todas.
        $html = preg_replace('~<(?![a-z/!?])~i', '&lt;', $html) ?? $html;

        $this->ensureItCanBeProcessed($html);

        // Antes, porque analizar miles de niveles puede llevar medio minuto. Aquí no
        // cuentan las etiquetas que HTML permite dejar sin cerrar.
        $this->ensureItIsNotTooNested($html, self::VOID_TAGS.'|'.self::OPTIONAL_END_TAGS);

        $clean = self::sanitizer()->sanitize($html);

        // Y después, ya con todo cerrado, contando todas.
        $this->ensureItIsNotTooNested($clean, self::VOID_TAGS);

        return $this->removeGuttedElements($clean);
    }

    /**
     * Comprueba, antes de empezar, que hay memoria para terminar.
     *
     * Quedarse sin memoria es un error fatal: ni se guarda el texto ni se puede
     * avisar. Los dos topes fijos caben en 128 MB; el cálculo final es para los
     * alojamientos con menos, o para cuando ya se ha gastado buena parte.
     */
    private function ensureItCanBeProcessed(string $html): void
    {
        $bytes = strlen($html);
        $maxBytes = self::maxBytes();

        if ($bytes > $maxBytes) {
            throw ContentTooLong::forBytes($bytes, $maxBytes);
        }

        $tags = substr_count($html, '<');
        $maxTags = (int) config('sanitizer.max_tags', 50_000);

        if ($tags > $maxTags) {
            throw ContentTooLong::forTags($tags, $maxTags);
        }

        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        $needed = $tags * self::MEMORY_PER_TAG + $bytes * self::MEMORY_PER_BYTE + self::MEMORY_RESERVE;

        if ($limit > 0 && memory_get_usage() + $needed > $limit) {
            throw ContentTooLong::forMemory();
        }
    }

    /**
     * libxml deja de leer a los 256 niveles y descarta todo lo que viene detrás,
     * también lo que no estaba anidado. Nadie escribe así: se rechaza y se dice.
     *
     * @param  string  $ignored  Etiquetas que no cuentan como un nivel, separadas por «|»
     */
    private function ensureItIsNotTooNested(string $html, string $ignored): void
    {
        $max = (int) config('sanitizer.max_depth', 100);
        $depth = 0;

        preg_match_all('~<(/?)(?!(?:'.$ignored.')\b)[a-z]~i', $html, $matches);

        foreach ($matches[1] as $slash) {
            $depth = $slash === '' ? $depth + 1 : max(0, $depth - 1);

            if ($depth > $max) {
                throw ContentTooLong::forDepth($max);
            }
        }
    }

    /**
     * Tamaño máximo del HTML de un texto, en bytes.
     *
     * De aquí sale el límite de los formularios, el del editor y el de la
     * limpieza, para que no puedan contradecirse.
     */
    public static function maxBytes(): int
    {
        return (int) config('sanitizer.max_bytes', 500_000);
    }

    /**
     * Retira los elementos que se han quedado inservibles tras la limpieza.
     *
     * Al descartar un `src` o un `href` peligroso, el sanitizador conserva la
     * etiqueta vacía: un `<iframe>` sin origen se vería como un recuadro en
     * blanco y un `<a>` sin destino, como un enlace que no lleva a ninguna
     * parte. Aquí se elimina el envoltorio y se conserva el texto.
     */
    private function removeGuttedElements(string $html): string
    {
        if (trim($html) === '') {
            return $html;
        }

        $document = new DOMDocument;

        // El HTML ya viene normalizado por el sanitizador; se silencian los
        // avisos de libxml sobre etiquetas sueltas del fragmento.
        $previous = libxml_use_internal_errors(true);

        $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="raiz">'.$html.'</div>',
            LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED,
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($document);

        // Sin origen no hay nada que mostrar: fuera el elemento entero.
        foreach ($xpath->query('//iframe[not(@src)] | //img[not(@src)]') ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }

        // Un enlace sin destino se sustituye por su propio texto.
        foreach (iterator_to_array($xpath->query('//a[not(@href)]') ?: []) as $node) {
            while ($node->firstChild !== null) {
                $node->parentNode?->insertBefore($node->firstChild, $node);
            }

            $node->parentNode?->removeChild($node);
        }

        $root = $document->getElementById('raiz');

        if ($root === null) {
            return $html;
        }

        $result = '';

        foreach ($root->childNodes as $child) {
            $result .= $document->saveHTML($child);
        }

        return $result;
    }

    /**
     * Texto plano del contenido, para el buscador y el tiempo de lectura.
     */
    public function toPlainText(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        // Los bloques se separan con un espacio para que no se peguen palabras
        // de párrafos distintos al quitar las etiquetas.
        $spaced = preg_replace('/<(\/?)(p|br|div|li|h[1-6]|tr|blockquote)[^>]*>/i', ' ', $html) ?? $html;

        $text = html_entity_decode(strip_tags($spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Tiempo estimado de lectura, en minutos. Nunca menos de uno.
     */
    public function readingMinutes(?string $html): int
    {
        $text = $this->toPlainText($html);

        if ($text === '') {
            return 0;
        }

        $words = count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $perMinute = max(1, (int) config('sanitizer.words_per_minute', 200));

        return max(1, (int) ceil($words / $perMinute));
    }

    private static function sanitizer(): SymfonySanitizer
    {
        if (self::$sanitizer !== null) {
            return self::$sanitizer;
        }

        // Symfony corta la entrada a 20.000 bytes si no se le dice otra cosa, y lo
        // hace sin avisar. Los topes son los nuestros, que lanzan un error.
        $config = (new HtmlSanitizerConfig)->withMaxInputLength(-1);

        /** @var array<string, list<string>> $elements */
        $elements = config('sanitizer.allowed_elements', []);

        foreach ($elements as $element => $attributes) {
            $config = $config->allowElement($element, $attributes);
        }

        // Se quita la etiqueta y se conserva lo que hay dentro. Sin esto, Symfony
        // tira también el texto.
        /** @var list<string> $unwrapped */
        $unwrapped = config('sanitizer.unwrapped_elements', []);

        foreach ($unwrapped as $element) {
            $config = $config->blockElement($element);
        }

        /** @var list<string>|null $linkHosts */
        $linkHosts = config('sanitizer.link_hosts');
        $config = $config->allowLinkHosts($linkHosts);

        /** @var list<string>|null $mediaHosts */
        $mediaHosts = config('sanitizer.media_hosts');

        // Las imágenes de la biblioteca. En el propio disco se guardan con una
        // dirección relativa, que ya se admite; un almacenamiento externo tiene
        // su dominio, y ese también vale.
        if ($mediaHosts !== null && ($storageHost = self::storageHost()) !== null) {
            $mediaHosts[] = $storageHost;
        }

        $config = $config->allowMediaHosts($mediaHosts);

        // Solo esquemas que no ejecutan nada: fuera `javascript:` y `data:`.
        $config = $config
            ->allowLinkSchemes(['https', 'http', 'mailto', 'tel'])
            ->allowMediaSchemes(['https'])
            ->allowRelativeLinks()
            ->allowRelativeMedias()
            ->forceHttpsUrls()
            // Los enlaces externos no deben poder manipular la ventana de origen.
            ->forceAttribute('a', 'rel', 'noopener noreferrer');

        return self::$sanitizer = new SymfonySanitizer($config);
    }

    /**
     * Dominio de las imágenes de la biblioteca cuando no están en este panel.
     */
    private static function storageHost(): ?string
    {
        $disk = (array) config('filesystems.disks.'.config('media.disk'));
        $host = parse_url((string) ($disk['url'] ?? ''), PHP_URL_HOST);
        $own = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) && $host !== '' && $host !== $own ? $host : null;
    }

    /**
     * Reinicia la instancia cacheada. Solo lo necesitan las pruebas que
     * cambian la configuración en caliente.
     */
    public static function flush(): void
    {
        self::$sanitizer = null;
    }
}
