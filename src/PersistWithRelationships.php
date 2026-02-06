<?php

declare(strict_types=1);

namespace NLD\PersistRelationships;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class PersistWithRelationships
{
    /**
     * Persist a model (create or update) and sync relationships from validated payload.
     *
     * @param  Model  $model  New (unsaved) or existing instance.
     * @param  array<string, mixed>  $validated  Request::validated()
     * @param  array<string, array<string, mixed>>  $relationships  Per relationship config keyed by relationship name.
     */
    public function run(Model $model, array $validated, array $relationships = []): Model
    {
        $relationshipKeys = array_keys($relationships);

        return DB::transaction(function () use ($model, $validated, $relationshipKeys, $relationships) {
            // Save parent attributes first (exclude relationship payloads)
            $model->fill(Arr::except($validated, $relationshipKeys));
            $model->save();

            foreach ($relationshipKeys as $key) {
                if (! array_key_exists($key, $validated)) {
                    // Key not sent at all => don't touch relationship
                    continue;
                }

                $payload = $validated[$key];

                // null means clear all
                if ($payload === null) {
                    $this->clearRelationship($model, $key);

                    continue;
                }

                $relation = $model->{$key}();
                $cfg = $relationships[$key] ?? [];

                if ($relation instanceof HasMany || $relation instanceof MorphMany) {
                    $this->syncHasMany(
                        relation: $relation,
                        rows: $payload,
                        columns: $cfg['columns'] ?? [],
                        deleteMissing: $cfg['deleteMissing'] ?? true,
                        enforceOwnership: $cfg['enforceOwnership'] ?? true,
                        useEloquent: $cfg['useEloquent'] ?? false,
                    );

                    continue;
                }

                if ($relation instanceof BelongsToMany) {
                    $this->syncBelongsToMany(
                        relation: $relation,
                        payload: $payload,
                        detachMissing: $cfg['detachMissing'] ?? true,
                        allowedPivotKeys: $cfg['pivot'] ?? null
                    );

                    continue;
                }

                throw new \InvalidArgumentException("Relationship [$key] is not supported.");
            }

            return $model->refresh();
        });
    }

    private function clearRelationship(Model $model, string $key): void
    {
        $relation = $model->{$key}();

        if ($relation instanceof HasMany || $relation instanceof MorphMany) {
            $relation->getQuery()->delete();

            return;
        }

        if ($relation instanceof BelongsToMany) {
            $relation->detach();

            return;
        }

        throw new \InvalidArgumentException("Relationship [$key] is not supported.");
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>  $columns  Allowed child columns to write
     */
    private function syncHasMany(
        HasMany|MorphMany $relation,
        array $rows,
        array $columns,
        bool $deleteMissing,
        bool $enforceOwnership,
        bool $useEloquent = false,
    ): void {
        $parent = $relation->getParent();
        $related = $relation->getRelated();
        $fkName = $relation->getForeignKeyName();
        $parentKey = $parent->getKey();
        $now = Carbon::now();
        $hasTimestamps = $related->usesTimestamps();
        $createdAtCol = $hasTimestamps ? $related->getCreatedAtColumn() : null;
        $updatedAtCol = $hasTimestamps ? $related->getUpdatedAtColumn() : null;

        // Build base constraints for scoping queries to this parent
        $baseConstraints = [$fkName => $parentKey];
        if ($relation instanceof MorphMany) {
            $baseConstraints[$relation->getMorphType()] = $relation->getMorphClass();
        }

        // Helper to create a fresh query scoped to this parent's children
        $scopedQuery = fn () => $related->newQuery()->where($baseConstraints);

        $mapped = collect($rows)->map(function (array $row) use ($columns, $fkName, $parentKey, $baseConstraints) {
            $data = Arr::only($row, array_merge(['id'], $columns));
            $data[$fkName] = $parentKey;

            // Include morph type columns in data
            return array_merge($data, $baseConstraints);
        });

        $existing = $mapped->filter(fn ($r) => ! empty($r['id']))->values();
        $new = $mapped->filter(fn ($r) => empty($r['id']))->values();

        // Bulk path needs manual timestamps; Eloquent handles them automatically
        if (! $useEloquent && $hasTimestamps) {
            if ($updatedAtCol) {
                $existing = $existing->map(fn ($r) => array_merge($r, [$updatedAtCol => $now]));
                $new = $new->map(fn ($r) => array_merge($r, [$updatedAtCol => $now]));
            }
            if ($createdAtCol) {
                $new = $new->map(fn ($r) => array_merge($r, [$createdAtCol => $now]));
            }
        }

        if ($enforceOwnership && $existing->isNotEmpty()) {
            $allowedIds = $scopedQuery()
                ->whereIn('id', $existing->pluck('id')->all())
                ->pluck('id')
                ->all();

            $existing = $existing->whereIn('id', $allowedIds)->values();
        }

        if ($deleteMissing) {
            $deleteQuery = $scopedQuery();
            $keepIds = $existing->pluck('id')->filter()->values();

            if ($keepIds->isNotEmpty()) {
                $deleteQuery->whereNotIn('id', $keepIds->all())->delete();
            } else {
                $deleteQuery->delete();
            }
        }

        if ($useEloquent) {
            $this->syncHasManyWithEloquent(
                relation: $relation,
                existing: $existing,
                new: $new,
                columns: $columns,
                baseConstraints: $baseConstraints,
                enforceOwnership: $enforceOwnership
            );

            return;
        }

        $this->syncHasManyWithBulk(
            related: $related,
            existing: $existing,
            new: $new,
            columns: $columns,
            fkName: $fkName,
            hasTimestamps: $hasTimestamps,
            updatedAtCol: $updatedAtCol,
        );
    }

    /**
     * Bulk insert/upsert — fast, but bypasses model events, mutators, and observers.
     */
    private function syncHasManyWithBulk(
        Model $related,
        \Illuminate\Support\Collection $existing,
        \Illuminate\Support\Collection $new,
        array $columns,
        string $fkName,
        bool $hasTimestamps,
        ?string $updatedAtCol,
    ): void {
        if ($existing->isNotEmpty()) {
            $updateColumns = array_merge($columns, [$fkName]);
            if ($hasTimestamps && $updatedAtCol) {
                $updateColumns[] = $updatedAtCol;
            }
            $related->newQuery()->upsert(
                $existing->all(),
                ['id'],
                array_values(array_unique($updateColumns))
            );
        }

        if ($new->isNotEmpty()) {
            $insertRows = $new->map(function (array $r) {
                unset($r['id']);

                return $r;
            })->all();

            $related->newQuery()->insert($insertRows);
        }
    }

    /**
     * Per-model save/create — slower, but fires model events, mutators, and observers.
     */
    private function syncHasManyWithEloquent(
        HasMany|MorphMany $relation,
        \Illuminate\Support\Collection $existing,
        \Illuminate\Support\Collection $new,
        array $columns,
        array $baseConstraints,
        bool $enforceOwnership,
    ): void {

        foreach ($existing as $row) {
            $query = $relation->getRelated()->newQuery();

            if ($enforceOwnership) {
                $query->where($baseConstraints);
            }

            $model = $query->find($row['id']);
            if ($model) {
                $model->fill(Arr::only($row, $columns));

                // Keep Eloquent mode consistent with bulk mode by applying relation constraints.
                foreach ($baseConstraints as $constraintKey => $constraintValue) {
                    $model->setAttribute($constraintKey, $constraintValue);
                }

                $model->save();
            }
        }

        foreach ($new as $row) {
            $attributes = Arr::only($row, $columns);
            $relation->create($attributes);
        }
    }

    /**
     * @param  array<int, mixed>  $payload
     * @param  array<int, string>|null  $allowedPivotKeys
     */
    private function syncBelongsToMany(
        BelongsToMany $relation,
        array $payload,
        bool $detachMissing,
        ?array $allowedPivotKeys
    ): void {
        // Support [1,2,3]
        if (! is_array($payload[0] ?? null)) {
            $ids = collect($payload)->filter()->unique()->values()->all();
            $detachMissing ? $relation->sync($ids) : $relation->syncWithoutDetaching($ids);

            return;
        }

        // Support [{id: 1, ...pivot}, ...]
        $map = collect($payload)
            ->filter(fn ($r) => isset($r['id']))
            ->mapWithKeys(function (array $r) use ($allowedPivotKeys) {
                $id = $r['id'];
                $pivot = $allowedPivotKeys ? Arr::only($r, $allowedPivotKeys) : [];

                return [$id => $pivot];
            })
            ->all();

        $detachMissing ? $relation->sync($map) : $relation->syncWithoutDetaching($map);
    }
}
