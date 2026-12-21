<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Media;

/**
 * Imágenes de la biblioteca colocadas dentro de un texto con formato.
 *
 * En el texto se guardan con una dirección relativa (`/storage/…`): así no
 * dependen del dominio con el que se haya escrito, y el panel las ve igual en
 * local que en producción. La API las completa con el dominio del panel al
 * servirlas, porque la web que las pinta vive en otro.
 */
final class ContentImages
{
    /** Ancho de la variante que se coloca en el texto: la grande. */
    private const SIZE = 'large';

    /**
     * Dirección con la que se coloca una imagen en el texto.
     */
    public static function src(Media $media): string
    {
        return self::relative($media->variantUrl(self::SIZE, preferWebp: true));
    }

    /**
     * Medidas de esa misma variante, para que la página reserve el hueco antes
     * de que llegue la imagen.
     *
     * @return array{width: int, height: int}|null
     */
    public static function dimensions(Media $media): ?array
    {
        if ($media->width === null || $media->height === null || $media->width < 1) {
            return null;
        }

        $variants = $media->variants ?? [];
        $limit = (int) config('media.variants.'.self::SIZE, 0);

        // Sin variante grande se usa el original, con sus medidas.
        if ($limit < 1 || ! (isset($variants[self::SIZE]) || isset($variants[self::SIZE.'.webp']))) {
            return ['width' => $media->width, 'height' => $media->height];
        }

        return [
            'width' => $limit,
            'height' => (int) round($media->height * $limit / $media->width),
        ];
    }

    /**
     * El texto tal y como lo recibe la web.
     *
     * Cada imagen de la biblioteca sale en su variante grande, aunque se
     * colocara antes de que existiera (al subirla desde el propio editor las
     * variantes llegan después), y todas con la dirección completa.
     */
    public static function forPublic(?string $html): ?string
    {
        if ($html === null || $html === '' || ! str_contains($html, '<img')) {
            return $html;
        }

        $library = Media::query()->whereKey(self::mediaIds($html))->get()
            ->keyBy(fn (Media $media): string => pathinfo($media->path, PATHINFO_FILENAME));

        // El saneador siempre escribe los atributos con comillas dobles.
        return preg_replace_callback('~<img\b[^>]*>~i', function (array $tag) use ($library): string {
            $img = $tag[0];

            if (! preg_match('~\ssrc="([^"]*)"~', $img, $src)) {
                return $img;
            }

            $media = $library->get((string) self::fileName($src[1]));

            if ($media instanceof Media) {
                $img = self::setAttribute($img, 'src', self::src($media));

                foreach (self::dimensions($media) ?? [] as $attribute => $value) {
                    $img = self::setAttribute($img, $attribute, (string) $value);
                }
            }

            return self::setAttribute($img, 'src', self::absolute((string) self::attribute($img, 'src')));
        }, $html) ?? $html;
    }

    /**
     * Archivos de la biblioteca que aparecen en el texto.
     *
     * Se reconocen por el nombre: el original y todas sus variantes llevan el
     * mismo identificador.
     *
     * @return list<int>
     */
    public static function mediaIds(?string $html): array
    {
        if ($html === null || ! preg_match_all('~<img\b[^>]*?\ssrc="([^"]+)"~i', $html, $matches)) {
            return [];
        }

        $names = [];

        foreach ($matches[1] as $src) {
            if (($name = self::fileName($src)) !== null) {
                $names[$name] = true;
            }
        }

        if ($names === []) {
            return [];
        }

        return Media::withTrashed()
            ->where(function ($query) use ($names): void {
                foreach (array_keys($names) as $name) {
                    $query->orWhere('path', 'like', "%/{$name}.%");
                }
            })
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Identificador del archivo de la biblioteca al que apunta una dirección:
     * el original y sus variantes comparten el mismo.
     */
    private static function fileName(string $src): ?string
    {
        $file = pathinfo((string) parse_url(html_entity_decode($src), PHP_URL_PATH), PATHINFO_FILENAME);

        return preg_match('~^([0-9a-z]{26})(?:-[a-z]+)?$~', $file, $name) ? $name[1] : null;
    }

    private static function attribute(string $tag, string $name): ?string
    {
        return preg_match('~\s'.$name.'="([^"]*)"~', $tag, $match) ? $match[1] : null;
    }

    private static function setAttribute(string $tag, string $name, string $value): string
    {
        $value = htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);

        if (self::attribute($tag, $name) !== null) {
            return (string) preg_replace_callback(
                '~(\s'.$name.'=")[^"]*"~',
                fn (array $match): string => $match[1].$value.'"',
                $tag,
                1,
            );
        }

        return (string) preg_replace('~^<img\b~i', '<img '.$name.'="'.$value.'"', $tag, 1);
    }

    /**
     * Dirección completa de una de este panel; las demás se quedan como están.
     */
    private static function absolute(string $url): string
    {
        if (! str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return $url;
        }

        return rtrim((string) config('app.url'), '/').$url;
    }

    /**
     * Quita el dominio a una dirección de este mismo panel.
     */
    private static function relative(string $url): string
    {
        $origin = rtrim((string) config('app.url'), '/');

        if ($origin !== '' && str_starts_with($url, $origin.'/')) {
            return substr($url, strlen($origin));
        }

        return $url;
    }
}
