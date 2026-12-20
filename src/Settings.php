<?php

namespace Ahmed3bead\Settings;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Model;
use Ahmed3bead\Settings\Contracts\Castable;
use Ahmed3bead\Settings\Contracts\Repository;
use Ahmed3bead\Settings\Exceptions\CastHandlerException;

class Settings
{
    /**
     * Stored value envelope keys, current format first: [value key, cast key].
     */
    protected const ENVELOPE_KEYS = [
        ['__sv__', '__sc__'],
        ['$value', '$cast'],
    ];

    /**
     * Settings repository instance.
     */
    protected Repository $repository;

    /**
     * Application cache repository instance.
     */
    protected CacheRepository $cache;

    /**
     * Settings entry filter instance.
     */
    protected EntryFilter $filter;

    /**
     * Create a new settings manager instance.
     */
    public function __construct(Repository $repository, CacheRepository $cache)
    {
        $this->repository = $repository;

        $this->cache = $cache;

        $this->filter = app(EntryFilter::class);
    }

    /**
     * Store settings entry for the given key.
     * The configured values of entry filter will be used to filter the settings entries.
     */
    public function set(string|array $key, mixed $value = null): void
    {
        $this->forgetCacheIfEnabled($key);

        $this->repository
            ->withFilter($this->filter)
            ->set($key, $value);
    }

    /**
     * Retrieve settings entry for the given key.
     * The configured values of entry filter will be used to filter the settings entries.
     */
    public function get(string|array $key, mixed $default = null): mixed
    {
        if (config('settings.cache.enabled')) {
            return $this->cache->rememberForever($this->resolveCacheKey($key), function () use ($key, $default) {
                return $this->getEntries($key, $default);
            });
        }

        return $this->getEntries($key, $default);
    }

    /**
     * Destroy the settings entry for the given key.
     */
    public function forget(string|array $key): void
    {
        $this->forgetCacheIfEnabled($key);

        $this->repository
            ->withFilter($this->filter)
            ->forget($key);
    }

    /**
     * Retrieve all settings entry.
     * The configured values of entry filter will be used to filter the settings entries.
     */
    public function all(): array
    {
        if (config('settings.cache.enabled')) {
            return $this->cache->rememberForever($this->resolveCacheKey(null), function () {
                return $this->getAllEntries();
            });
        }

        return $this->getAllEntries();
    }

    /**
     * Determines whether the given settings entry exists or not.
     */
    public function exists(string $key): bool
    {
        return $this->repository
            ->withFilter($this->filter)
            ->exists($key);
    }

    /**
     * Return a copy scoped to the given model owner. This instance is left unchanged,
     * and the copy keeps its scope for every call made on it.
     */
    public function for(Model $model): Settings
    {
        $settings = clone $this;

        $settings->filter->setModel($model);

        return $settings;
    }

    /**
     * Return a copy scoped to the given group. This instance is left unchanged,
     * and the copy keeps its scope for every call made on it.
     */
    public function group(string $name): Settings
    {
        $settings = clone $this;

        $settings->filter->setGroup($name);

        return $settings;
    }

    /**
     * Return a copy that leaves out the given entries. This instance is left unchanged,
     * and the copy keeps its scope for every call made on it.
     */
    public function except(string|array ...$excepts): Settings
    {
        $settings = clone $this;

        $settings->filter->setExcepts(...$excepts);

        return $settings;
    }

    /**
     * A scoped copy owns its filter and repository, so scoping one instance
     * can never change the scope of another (including the shared facade instance).
     */
    public function __clone()
    {
        $this->filter = clone $this->filter;

        $this->repository = clone $this->repository;
    }

    /**
     * Resolve settings entry caching key.
     */
    protected function resolveCacheKey(string|null|array $keys): string
    {
        $prefix = config('settings.cache.prefix');

        $keys = is_array($keys) ? implode(',', $keys) : $keys;

        $group = $this->filter->getGroup();

        $model = $this->filter->getModel();
        $for = $model ? get_class($model) . ':' . $model->getKey() : null;

        $excepts = implode(',', $this->filter->getExcepts());

        return "{$prefix}settings.keys={$keys}&group={$group}&excepts={$excepts}&for={$for}";
    }

    /**
     * Retrieve the evalulated settings entries for the given key.
     */
    protected function getEntries(string|array $key, mixed $default): mixed
    {
        $payload = $this->repository
            ->withFilter($this->filter)
            ->get($key, $default);

        $this->stripSettingsPayload($payload);

        return $payload;
    }

    /**
     * Retrieve all settings entries.
     */
    protected function getAllEntries(): array
    {
        $payload = $this->repository
            ->withFilter($this->filter)
            ->all();

        $this->stripSettingsPayload($payload);

        return $payload;
    }

    /**
     * Clear the given caching key values.
     */
    protected function forgetCacheIfEnabled(string|array $key): void
    {
        if (config('settings.cache.enabled')) {
            $cacheKey = $this->resolveCacheKey(is_array($key) ? array_keys($key) : $key);

            if ($this->cache->has($cacheKey)) {
                $this->cache->forget($cacheKey);
            }

            $allCacheKey = $this->resolveCacheKey(null);

            if ($this->cache->has($allCacheKey)) {
                $this->cache->forget($allCacheKey);
            }
        }
    }

    /**
     * Evaluate the payload and strip additional attributes.
     *
     * Typed mixed so a default returned for a missing key keeps its type: a narrower
     * by-reference type coerced it in place (5 became "5", true became "1", false became "").
     */
    protected function stripSettingsPayload(mixed &$payload): void
    {
        if (is_array($payload)) {
            $envelope = $this->unwrapEnvelope($payload);

            if ($envelope !== null) {
                [$value, $castType] = $envelope;

                $payload = $castType ? $this->resolveCast($castType)->get($value) : $value;

                return;
            }

            array_walk($payload, [$this, 'stripSettingsPayload']);
        }
    }

    /**
     * Read a stored value envelope in either format and return [value, cast type],
     * or null when the array is user data rather than an envelope.
     *
     * 2.x writes {"__sv__": value, "__sc__": cast}; 1.x wrote {"$value": value, "$cast": cast}.
     * Both are read so rows written by 1.x keep working. A real envelope has exactly
     * these two keys and a cast that is null or a class name, while user data stored
     * by 2.x always holds envelopes (arrays) in those keys, so the two cannot be confused.
     */
    protected function unwrapEnvelope(array $payload): ?array
    {
        foreach (self::ENVELOPE_KEYS as [$valueKey, $castKey]) {
            if (count($payload) === 2
                && array_key_exists($valueKey, $payload)
                && array_key_exists($castKey, $payload)
                && (is_null($payload[$castKey]) || is_string($payload[$castKey]))) {
                return [$payload[$valueKey], $payload[$castKey]];
            }
        }

        return null;
    }

    /**
     * Resolve the cast handler for a stored cast type: the configured type itself,
     * otherwise the first configured type it extends (1.x could store the value's class).
     */
    protected function resolveCast(string $castType): Castable
    {
        $casts = config('settings.casts', []);

        $handler = $casts[$castType] ?? null;

        if ($handler === null) {
            foreach ($casts as $type => $candidate) {
                if (is_a($castType, $type, true)) {
                    $handler = $candidate;

                    break;
                }
            }
        }

        if ($handler === null) {
            throw CastHandlerException::missing($castType);
        }

        return is_object($handler) ? $handler : app($handler);
    }
}
