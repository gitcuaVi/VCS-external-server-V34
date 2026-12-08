<?php

namespace App\Services\Settings;

use App\Models\SystemSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Lets an admin override whitelisted .env values from the UI.
 *
 * Overrides are written over config() at boot and again, at most every
 * REFRESH_SECONDS, before each queue job, so long-running workers pick up a
 * change without a restart. The .env value is kept as the baseline: saving a
 * value equal to the baseline removes the override.
 */
class RuntimeSettingsService
{
    private const REFRESH_SECONDS = 15;

    /** @var array<string, mixed> config value from .env, captured before any override */
    private array $baseline = [];

    private ?int $lastLoadedAt = null;

    /** Apply stored overrides to config(). Safe to call before the table exists. */
    public function apply(bool $force = false): void
    {
        $this->captureBaseline();

        if (! $force && $this->lastLoadedAt !== null && (time() - $this->lastLoadedAt) < self::REFRESH_SECONDS) {
            return;
        }

        try {
            if (! Schema::hasTable('system_settings')) {
                return;
            }

            $stored = SystemSetting::query()->pluck('value', 'key')->all();
        } catch (\Throwable $exception) {
            Log::warning('Runtime settings could not be loaded; using .env values', [
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        $this->lastLoadedAt = time();

        foreach (array_keys(SettingsRegistry::definitions()) as $key) {
            $value = array_key_exists($key, $stored)
                ? $this->decode($key, $stored[$key])
                : $this->baseline[$key];
            config([$key => $value]);
        }
    }

    /**
     * Rows for the settings page: current value, the .env value and whether it is overridden.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rows(): array
    {
        $this->captureBaseline();
        $stored = SystemSetting::query()->get()->keyBy('key');

        $rows = [];
        foreach (SettingsRegistry::definitions() as $key => $definition) {
            $override = $stored->get($key);
            $rows[] = $definition + [
                'key' => $key,
                'current' => $override ? $this->decode($key, $override->value) : $this->baseline[$key],
                'default' => $this->baseline[$key],
                'overridden' => $override !== null,
                'updated_by' => $override?->updated_by,
                'updated_at' => $override?->updated_at,
            ];
        }

        return $rows;
    }

    /**
     * Validate every submitted value, then save them together.
     *
     * @param  array<string, mixed>  $input  key => raw value (booleans arrive as "1"/"0")
     * @return array<string, array{old: mixed, new: mixed}> only the settings that changed
     *
     * @throws \InvalidArgumentException on the first invalid value; nothing is saved
     */
    public function save(array $input, string $actor): array
    {
        $this->captureBaseline();

        $typed = [];
        foreach ($input as $key => $raw) {
            $typed[$key] = SettingsRegistry::cast((string) $key, $raw);
        }

        $changes = [];
        DB::transaction(function () use ($typed, $actor, &$changes): void {
            $current = SystemSetting::query()->get()->keyBy('key');

            foreach ($typed as $key => $value) {
                $old = $current->has($key) ? $this->decode($key, $current[$key]->value) : $this->baseline[$key];
                if ($old === $value) {
                    continue;
                }

                $changes[$key] = ['old' => $old, 'new' => $value];

                if ($value === $this->baseline[$key]) {
                    SystemSetting::query()->whereKey($key)->delete();

                    continue;
                }

                SystemSetting::query()->updateOrCreate(
                    ['key' => $key],
                    ['value' => json_encode($value), 'updated_by' => $actor]
                );
            }
        });

        $this->apply(force: true);

        return $changes;
    }

    /** Remove one override so the .env value applies again. */
    public function reset(string $key, string $actor): bool
    {
        if (SettingsRegistry::find($key) === null) {
            throw new \InvalidArgumentException("Cấu hình không được phép chỉnh: {$key}");
        }

        $deleted = SystemSetting::query()->whereKey($key)->delete() > 0;
        $this->apply(force: true);

        return $deleted;
    }

    private function captureBaseline(): void
    {
        if ($this->baseline !== []) {
            return;
        }

        foreach (array_keys(SettingsRegistry::definitions()) as $key) {
            $this->baseline[$key] = $this->normalize($key, config($key));
        }
    }

    private function decode(string $key, ?string $stored): int|bool|null
    {
        return $this->normalize($key, $stored === null ? null : json_decode($stored, true));
    }

    /** Lenient cast of a config / stored value to the setting's type (no range check). */
    private function normalize(string $key, mixed $value): int|bool|null
    {
        $type = SettingsRegistry::find($key)['type'];

        if ($type === SettingsRegistry::TYPE_BOOL) {
            return (bool) filter_var($value, FILTER_VALIDATE_BOOL);
        }
        if ($type === SettingsRegistry::TYPE_NULLABLE_INT && ($value === null || $value === '')) {
            return null;
        }

        return (int) $value;
    }
}
