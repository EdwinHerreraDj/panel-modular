<?php

declare(strict_types=1);

namespace App\Models;

use App\Modules\ModuleRegistry;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Registro de dónde se usa un archivo de la biblioteca.
 *
 * Sirve para avisar antes de eliminar algo que está publicado, en lugar de
 * dejar imágenes rotas repartidas por el blog.
 *
 * @property int $id
 * @property int $media_id
 * @property string $usable_type
 * @property int $usable_id
 * @property string $role
 */
class MediaUsage extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'media_id',
        'usable_type',
        'usable_id',
        'role',
    ];

    /**
     * @return BelongsTo<Media, $this>
     */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function usable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * ¿Se puede saber qué contenido es?
     *
     * Un archivo puede tener registrado un uso de un módulo que ya no está
     * activo. Resolver esa relación polimórfica lanza un error, así que hay que
     * preguntarlo antes.
     */
    public function isResolvable(): bool
    {
        return array_key_exists($this->usable_type, app(ModuleRegistry::class)->morphMap());
    }

    /**
     * Carga el contenido de los usos que se pueden resolver, y solo de esos.
     *
     * Los demás se quedan en la lista: el archivo sigue en uso aunque el módulo
     * esté apagado, y quien vaya a borrarlo tiene que verlo.
     *
     * @param  Collection<int, MediaUsage>  $usages
     * @return Collection<int, MediaUsage>
     */
    public static function loadUsables(Collection $usages): Collection
    {
        $usages->filter(fn (MediaUsage $usage): bool => $usage->isResolvable())->load('usable');

        return $usages;
    }

    /**
     * Nombre legible del elemento que usa el archivo.
     *
     * Lo decide el tipo de contenido que declara el núcleo o el módulo, no un
     * `match` con las clases dentro: así un módulo nuevo se describe solo.
     */
    public function describeUsable(): string
    {
        if (! $this->isResolvable()) {
            return 'Contenido de un módulo desactivado';
        }

        $usable = $this->usable;

        if ($usable === null) {
            return 'Elemento eliminado';
        }

        return app(ModuleRegistry::class)->contentType($this->usable_type)?->describeOne($usable)
            ?? 'Elemento eliminado';
    }

    public function roleLabel(): string
    {
        return match ($this->role) {
            'featured' => 'Imagen destacada',
            'logo' => 'Logotipo',
            'logo_dark' => 'Logotipo (modo oscuro)',
            'favicon' => 'Favicon',
            'og_image' => 'Imagen para redes',
            'content' => 'Dentro del texto',
            default => 'Contenido',
        };
    }
}
