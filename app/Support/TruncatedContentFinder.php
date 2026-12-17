<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Revision;
use App\Modules\ModuleRegistry;
use App\Modules\Values\ContentType;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Busca contenido que pudo perderse, entero o en parte, al guardarlo. Solo lee.
 *
 * Hasta que se corrigió, el sanitizador cortaba la entrada a 20.000 bytes. Según
 * dónde cayera el corte pasaban dos cosas:
 *
 * - Lo normal: quedaban los primeros 20.000 bytes. Se delata por medir casi
 *   exactamente eso y, casi siempre, por acabar a media frase.
 * - Si partía una letra con tilde o un emoji, **se guardaba vacío**. Eso solo se
 *   distingue de un texto vacío a propósito si alguna versión anterior lo tenía.
 *
 * Son indicios, no pruebas: un texto completo también puede medir 20.000 bytes.
 * Por eso aquí no se corrige nada y la decisión queda en manos de una persona.
 *
 * @phpstan-type Finding array{tipo: string, id: int|string, titulo: string, columna: string, bytes: int, motivo: string, indicio: string, final: string, actualizado: string|null, en_papelera: bool}
 */
final class TruncatedContentFinder
{
    /** Donde cortaba el sanitizador, en bytes. */
    public const LIMIT = 20_000;

    public const DEFAULT_MARGIN = 1_000;

    public function __construct(private readonly ModuleRegistry $registry) {}

    /**
     * @param  bool  $allEmpty  Incluye también los vacíos de los que no hay ningún indicio
     * @return Generator<int, Finding>
     */
    public function find(int $margin = self::DEFAULT_MARGIN, bool $allEmpty = false): Generator
    {
        foreach ($this->types() as $type) {
            foreach ($type->htmlColumns as $column) {
                yield from $this->truncated($type, $column, $margin);
                yield from $this->emptied($type, $column, $allEmpty);
            }
        }
    }

    /**
     * Cuántos contenidos no tienen texto, con indicios o sin ellos.
     */
    public function countEmpty(): int
    {
        $total = 0;

        foreach ($this->types() as $type) {
            foreach ($type->htmlColumns as $column) {
                $total += $this->emptyQuery($type, $column)->count();
            }
        }

        return $total;
    }

    /**
     * Tipos con HTML de todos los módulos, también de los desactivados: su
     * contenido sigue en la base de datos y volverá a verse al activarlos.
     *
     * @return list<ContentType>
     */
    public function types(): array
    {
        $types = [];

        foreach ($this->registry->available() as $key) {
            foreach ($this->registry->describe($key)?->contentTypes() ?? [] as $type) {
                if ($type->htmlColumns !== [] && Schema::hasTable((new $type->model)->getTable())) {
                    $types[] = $type;
                }
            }
        }

        return $types;
    }

    /**
     * @return Generator<int, Finding>
     */
    private function truncated(ContentType $type, string $column, int $margin): Generator
    {
        $query = (new $type->model)->newQueryWithoutScopes();

        $records = $query
            ->whereRaw(
                'OCTET_LENGTH('.$query->getGrammar()->wrap($column).') BETWEEN ? AND ?',
                [self::LIMIT - $margin, self::LIMIT + $margin],
            )
            ->lazyById(50);

        foreach ($records as $record) {
            $text = app(HtmlSanitizer::class)->toPlainText((string) $record->getAttribute($column));

            yield $this->finding($type, $record, $column, 'recortado', $this->endsAbruptly($text), $text);
        }
    }

    /**
     * @return Generator<int, Finding>
     */
    private function emptied(ContentType $type, string $column, bool $all): Generator
    {
        foreach ($this->emptyQuery($type, $column)->lazyById(50) as $record) {
            $hadText = $this->hadText($type, $record, $column);

            if ($hadText || $all) {
                yield $this->finding($type, $record, $column, 'vacío', $hadText, '');
            }
        }
    }

    /**
     * @return Builder<Model>
     */
    private function emptyQuery(ContentType $type, string $column): Builder
    {
        return (new $type->model)->newQueryWithoutScopes()
            ->where(fn (Builder $query) => $query->whereNull($column)->orWhere($column, ''));
    }

    /**
     * ¿Tenía texto en alguna versión anterior?
     */
    private function hadText(ContentType $type, Model $record, string $column): bool
    {
        return Revision::query()
            ->where('revisionable_type', $type->alias)
            ->where('revisionable_id', $record->getKey())
            ->lazyById(20)
            ->contains(fn (Revision $revision): bool => trim((string) ($revision->snapshot[$column] ?? '')) !== '');
    }

    /**
     * @return Finding
     */
    private function finding(
        ContentType $type,
        Model $record,
        string $column,
        string $reason,
        bool $strong,
        string $text,
    ): array {
        /** @var int|string $id */
        $id = $record->getKey();

        return [
            'tipo' => $type->singular,
            'id' => $id,
            'titulo' => $type->nameOf($record),
            'columna' => $record->getTable().'.'.$column,
            'bytes' => strlen((string) $record->getAttribute($column)),
            'motivo' => $reason,
            'indicio' => $strong ? 'alto' : 'medio',
            'final' => Str::substr($text, -40),
            'actualizado' => $record->getAttribute('updated_at')?->toDateTimeString(),
            'en_papelera' => $this->isTrashed($record),
        ];
    }

    /**
     * ¿Acaba sin un signo de cierre? Es lo que deja un corte a media frase.
     */
    private function endsAbruptly(string $text): bool
    {
        return preg_match('/[.!?…:;)\]»”"’\']$/u', $text) !== 1;
    }

    private function isTrashed(Model $record): bool
    {
        return ($record->getAttributes()['deleted_at'] ?? null) !== null;
    }
}
