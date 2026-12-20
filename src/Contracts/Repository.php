<?php

namespace Ahmed3bead\Settings\Contracts;

use Ahmed3bead\Settings\EntryFilter;

interface Repository
{
    /**
     * Retrieve settings entry for the given key.
     * The configured values of entry filter will be used to filter the settings entries.
     */
    public function get(string|array $key, mixed $default = null): mixed;

    /**
     * Store settings entry for the given key.
     * The configured values of entry filter will be used to filter the settings entries.
     */
    public function set(string|array $key, mixed $value = null): void;

    /**
     * Destroy the settings entry for the given key.
     */
    public function forget(string|array $key): void;

    /**
     * Retrieve all settings entry.
     * The configured values of entry filter will be used to filter the settings entries.
     */
    public function all(): array;

    /**
     * Determine whether a settings entry for the given key exists.
     */
    public function exists(string $key): bool;

    /**
     * Set the entry filter for the repository.
     */
    public function withFilter(EntryFilter $filter): static;
}
