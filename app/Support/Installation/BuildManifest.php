<?php

declare(strict_types=1);

namespace App\Support\Installation;

/**
 * La compilación del frontend y los archivos de los que depende.
 *
 * `public/build` no va en el repositorio: se genera en cada despliegue. Así que
 * hay que poder decir si está y si está entera, porque a una compilación a
 * medias solo se le nota en el navegador, con el panel en blanco.
 */
final class BuildManifest
{
    /** @var list<string> Puntos de entrada que pide la plantilla del panel. */
    public const ENTRIES = ['resources/scss/app.scss', 'resources/js/app.tsx'];

    /** @var array<array-key, array<array-key, mixed>>|null */
    private ?array $chunks = null;

    public function __construct(public readonly string $directory) {}

    public function path(): string
    {
        return $this->directory.DIRECTORY_SEPARATOR.'manifest.json';
    }

    public function exists(): bool
    {
        return is_file($this->path());
    }

    public function hash(): ?string
    {
        return $this->exists() ? (hash_file('sha256', $this->path()) ?: null) : null;
    }

    /**
     * Qué le falta para poder servirse, o null si está completa.
     */
    public function problem(): ?string
    {
        if (! $this->exists()) {
            return 'No hay compilación: falta '.$this->path();
        }

        $chunks = $this->chunks();

        if ($chunks === []) {
            return 'El manifest está vacío o no es un JSON válido';
        }

        $missingEntries = array_values(array_diff(self::ENTRIES, array_keys($chunks)));

        if ($missingEntries !== []) {
            return 'El manifest no incluye '.implode(' ni ', $missingEntries);
        }

        $missing = array_values(array_filter(
            $this->files(),
            fn (string $file): bool => (@filesize($this->directory.'/'.$file) ?: 0) === 0,
        ));

        if ($missing !== []) {
            return 'Faltan '.count($missing).' archivo(s) de la compilación: '
                .implode(', ', array_slice($missing, 0, 3)).(count($missing) > 3 ? '…' : '');
        }

        return null;
    }

    /**
     * Archivos que menciona, con la ruta relativa a la carpeta.
     *
     * Se descarta lo que salga de ella: la lista se usa para copiar y borrar.
     *
     * @return list<string>
     */
    public function files(): array
    {
        $files = [];

        foreach ($this->chunks() as $chunk) {
            $mentioned = [$chunk['file'] ?? null, ...(array) ($chunk['css'] ?? []), ...(array) ($chunk['assets'] ?? [])];

            foreach ($mentioned as $file) {
                if (is_string($file) && $file !== '' && ! str_contains($file, '..') && $file[0] !== '/') {
                    $files[$file] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($files));
    }

    /**
     * @return array<array-key, array<array-key, mixed>>
     */
    private function chunks(): array
    {
        if ($this->chunks !== null) {
            return $this->chunks;
        }

        $decoded = $this->exists() ? json_decode((string) file_get_contents($this->path()), true) : null;

        return $this->chunks = is_array($decoded) ? array_filter($decoded, is_array(...)) : [];
    }
}
