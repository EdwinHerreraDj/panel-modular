<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\TruncatedContentFinder;
use Illuminate\Console\Command;

/**
 * Localiza textos que pudieron guardarse a medias.
 *
 * No tiene ninguna opción que escriba, y es deliberado: lo que se perdió no está
 * en la base de datos, así que no hay nada que el comando pueda recomponer.
 */
class DetectTruncatedContent extends Command
{
    protected $signature = 'panel:detectar-recortes
                            {--margen=1000 : Bytes de diferencia admitidos alrededor del corte}
                            {--vacios : Incluye todos los contenidos sin texto, aunque no haya indicios}
                            {--json : Devuelve el resultado en JSON, para procesarlo}';

    protected $description = 'Busca contenido posiblemente recortado o vaciado por el antiguo límite de 20.000 bytes (solo lectura)';

    public function handle(TruncatedContentFinder $finder): int
    {
        $margin = filter_var($this->option('margen'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => TruncatedContentFinder::LIMIT],
        ]);

        if ($margin === false) {
            $this->components->error('--margen tiene que ser un número entre 0 y '.TruncatedContentFinder::LIMIT.'.');

            return self::INVALID;
        }

        $found = iterator_to_array($finder->find($margin, (bool) $this->option('vacios')), false);

        if ($this->option('json')) {
            $this->line((string) json_encode(
                $found,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
            ));

            return self::SUCCESS;
        }

        if ($found === []) {
            $this->components->info('No hay contenido con indicios de estar recortado.');
            $this->mentionEmpty($finder);

            return self::SUCCESS;
        }

        $this->table(
            ['Motivo', 'Indicio', 'Tipo', 'ID', 'Título', 'Bytes', 'Modificado', 'Cómo acaba'],
            array_map(fn (array $item): array => [
                $item['motivo'],
                $item['indicio'],
                $item['tipo'].($item['en_papelera'] ? ' (papelera)' : ''),
                $item['id'],
                mb_strimwidth($item['titulo'], 0, 40, '…'),
                $item['bytes'],
                $item['actualizado'] ?? '—',
                $item['final'] === '' ? '—' : '…'.$item['final'],
            ], $found),
        );

        $this->components->warn(count($found).' contenido(s) que conviene revisar a mano.');
        $this->line('  Recortado: mide lo que dejaba el corte; el indicio es alto si además acaba a media frase.');
        $this->line('  Vacío: no tiene texto; el indicio es alto si alguna versión anterior sí lo tenía.');
        $this->line('  No se ha modificado nada. El historial puede tener una versión anterior, pero nunca la');
        $this->line('  parte que se perdió: esa hay que buscarla en el texto original.');
        $this->mentionEmpty($finder);

        return self::SUCCESS;
    }

    /**
     * Un texto vaciado la primera vez que se guardó no deja rastro, así que se
     * dice cuántos hay sin texto para que alguien pueda echarles un vistazo.
     */
    private function mentionEmpty(TruncatedContentFinder $finder): void
    {
        $empty = $finder->countEmpty();

        if ($empty > 0 && ! $this->option('vacios')) {
            $this->line("  Hay {$empty} contenido(s) sin texto en total. Si alguno debería tenerlo, míralos con --vacios.");
        }
    }
}
