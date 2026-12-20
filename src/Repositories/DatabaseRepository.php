<?php

namespace Ahmed3bead\Settings\Repositories;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Ahmed3bead\Settings\CastHandler;

class DatabaseRepository extends Repository
{
    /**
     * Attempts for a write transaction; extra attempts only run after a deadlock.
     */
    protected const WRITE_ATTEMPTS = 3;

    /**
     * The database connection.
     */
    protected string|null $connection;

    /**
     * The database table name.
     */
    protected string|null $table;

    /**
     * Entries cast handler instance.
     */
    protected CastHandler $castHandler;

    /**
     * Create a new database repository instance.
     */
    public function __construct()
    {
        $this->connection = config('settings.repositories.database.connection');

        $this->table = config('settings.repositories.database.table');

        $this->castHandler = app(CastHandler::class);
    }

    /**
     * Retrieve settings entry for the given key.
     * The configured values of entry filter will be used to filter the settings entries.
     */
    public function get(string|array $key, mixed $default = null): mixed
    {
        $entries = $this->getEntries($key, $default);

        if (is_array($key)) {
            return $entries->toArray();
        }

        if ($entries->isNotEmpty()) {
            return $entries->first();
        }

        return $default;
    }

    /**
     * Store settings entry for the given key.
     * The configured values of entry filter will be used to filter the settings entries.
     */
    public function set(string|array $key, mixed $value = null): void
    {
        $entries = is_array($key) ? $key : [$key => $value];

        // One transaction for the whole call: a key list is stored entirely or not at all, and the
        // row lock taken per key makes two concurrent writers of the same key update one row
        // instead of both inserting. A deadlock between them is retried.
        DB::connection($this->connection)->transaction(function () use ($entries) {
            foreach ($entries as $entryKey => $entryValue) {
                $this->updateOrInsertSettingsEntry((string) $entryKey, $entryValue);
            }
        }, self::WRITE_ATTEMPTS);
    }

    /**
     * Destroy the settings entry for the given key.
     */
    public function forget(string|array $key): void
    {
        $key = collect($key);

        $model = $this->entryFilter->getModel();

        $group = $this->entryFilter->getGroup();

        DB::connection($this->connection)
            ->table($this->table)
            ->whereIn('key', $key->toArray())
            ->where('group', $group)
            ->where(function (Builder $builder) use ($model) {
                if ($model) {
                    return $builder->where('settingable_type', $this->determineModelMorphMapName())
                        ->where('settingable_id', $model->getKey());
                }

                return $builder->where('settingable_type', null)
                    ->where('settingable_id', null);
            })
            ->delete();
    }

    /**
     * Retrieve all settings entry.
     * The configured values of entry filter will be used to filter the settings entries.
     */
    public function all(): array
    {
        return $this->getEntries(null, null)->toArray();
    }

    /**
     * Determine whether a settings entry for the given key exists.
     */
    public function exists(string $key): bool
    {
        $group = $this->entryFilter->getGroup();

        $model = $this->entryFilter->getModel();

        return DB::connection($this->connection)
            ->table($this->table)
            ->where('key', $key)
            ->where('group', $group)
            ->where(function (Builder $builder) use ($model) {
                if ($model) {
                    return $builder->where('settingable_type', $this->determineModelMorphMapName())
                        ->where('settingable_id', $model->getKey());
                }

                return $builder->where('settingable_type', null)
                    ->where('settingable_id', null);
            })
            ->exists();
    }

    /**
     * Retrieve the evalulated settings entries for the given key.
     */
    protected function getEntries(string|null|array $keys, mixed $default): Collection
    {
        $keys = collect($keys);

        $group = $this->entryFilter->getGroup();

        $model = $this->entryFilter->getModel();

        $excepts = $this->entryFilter->getExcepts();

        return DB::connection($this->connection)
            ->table($this->table)
            ->when($keys->count(), function (Builder $builder) use ($keys) {
                $builder->whereIn('key', $keys);
            })
            ->when(count($excepts), function (Builder $builder) use ($excepts) {
                $builder->whereNotIn('key', $excepts);
            })
            ->where('group', $group)
            ->where(function (Builder $builder) use ($model) {
                if ($model) {
                    return $builder->where('settingable_type', $this->determineModelMorphMapName())
                        ->where('settingable_id', $model->getKey());
                }

                return $builder->where('settingable_type', null)
                    ->where('settingable_id', null);
            })
            // Tables without a NULL-safe unique key can hold duplicate rows for one entry;
            // ordering by id makes the newest one win, every time.
            ->orderBy('id')
            ->pluck('payload', 'key')
            ->when($keys->count() === 0, function (Collection $collection) {
                return $collection->flatMap(function ($payload, $key) {
                    return [$key => json_decode($payload, true)];
                });
            })
            ->when($keys->count(), function ($collection) use ($keys, $default) {
                return $collection->pipe(function ($entries) use ($keys, $default) {
                    return $keys->flatMap(function ($key) use ($entries, $default) {
                        if ($entries->has($key)) {
                            return [$key => json_decode($entries->get($key), true)];
                        }

                        return [$key => $default];
                    });
                });
            });
    }

    /**
     * Update the given settings entry or insert when it does not exist.
     */
    protected function updateOrInsertSettingsEntry(string $key, mixed $value): bool
    {
        $uniqueAttributes = [
            'key' => $key,
            'group' => $this->entryFilter->getGroup(),
            'settingable_type' => $this->entryFilter->getModel() ? $this->determineModelMorphMapName() : null,
            'settingable_id' => $this->entryFilter->getModel() ? $this->entryFilter->getModel()->getKey() : null,
        ];

        $payload = json_encode($this->castHandler->handle($value), JSON_THROW_ON_ERROR);

        $exists = DB::connection($this->connection)
            ->table($this->table)
            ->where($uniqueAttributes)
            ->lockForUpdate()
            ->exists();

        if ($exists) {
            return (bool) DB::connection($this->connection)
                ->table($this->table)
                ->where($uniqueAttributes)
                ->update([
                    'payload' => $payload,
                    'updated_at' => now(),
                ]);
        }

        try {
            // Nested transaction = savepoint: a failed insert must not abort the outer
            // transaction (PostgreSQL) before the fallback update below runs.
            return DB::connection($this->connection)->transaction(function () use ($uniqueAttributes, $payload) {
                return DB::connection($this->connection)
                    ->table($this->table)
                    ->insert(array_merge($uniqueAttributes, [
                        'payload' => $payload,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]));
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent writer inserted the same entry first (tables with the unique key).
            return (bool) DB::connection($this->connection)
                ->table($this->table)
                ->where($uniqueAttributes)
                ->update([
                    'payload' => $payload,
                    'updated_at' => now(),
                ]);
        }
    }

    /**
     * Determine the model morph map name if exists, otherwise get model class name.
     */
    private function determineModelMorphMapName(): ?string
    {
        $morphMapName = collect(Relation::$morphMap)
            ->filter(function ($v) {
                return $v === get_class($this->entryFilter->getModel());
            })
            ->keys()
            ->first();

        if (! $morphMapName) {
            $morphMapName = get_class($this->entryFilter->getModel());
        }

        return $morphMapName;
    }
}
