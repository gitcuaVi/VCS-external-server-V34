<?php

namespace App\Services\Admin;

use InvalidArgumentException;

/**
 * Deletes application log files (storage/logs/*.log) on request.
 *
 * Only plain *.log files directly in the log directory are touched, and never a
 * file written to during the last 24 hours: that one may still be open by a
 * worker. Business data, the admin audit trail, spool files and the database
 * are out of scope on purpose.
 */
class SystemLogCleaner
{
    /** A log modified within this many hours is treated as the active one. */
    public const ACTIVE_HOURS = 24;

    public const MIN_AGE_DAYS = 7;

    public const MAX_AGE_DAYS = 365;

    public function __construct(private readonly ?string $directory = null) {}

    /**
     * @return array<string, array{size: int, modified_at: int, deletable: bool}> keyed by file name
     */
    public function files(): array
    {
        $directory = $this->directory();
        $activeAfter = time() - self::ACTIVE_HOURS * 3600;
        $files = [];

        foreach (glob($directory.DIRECTORY_SEPARATOR.'*.log') ?: [] as $path) {
            if (! is_file($path) || is_link($path)) {
                continue;
            }
            $modifiedAt = (int) filemtime($path);
            $files[basename($path)] = [
                'size' => (int) filesize($path),
                'modified_at' => $modifiedAt,
                'deletable' => $modifiedAt < $activeAfter,
            ];
        }

        return $files;
    }

    /**
     * @return array{deleted: list<string>, bytes: int}
     *
     * @throws InvalidArgumentException when the file is unknown or still active
     */
    public function deleteFile(string $name): array
    {
        $files = $this->files();
        if (! isset($files[$name])) {
            throw new InvalidArgumentException('File log không tồn tại.');
        }
        if (! $files[$name]['deletable']) {
            throw new InvalidArgumentException('File log được ghi trong 24 giờ qua nên chưa thể xoá.');
        }

        return $this->delete([$name], $files);
    }

    /**
     * @return array{deleted: list<string>, bytes: int}
     *
     * @throws InvalidArgumentException when the age is outside the allowed range
     */
    public function deleteOlderThan(int $days): array
    {
        if ($days < self::MIN_AGE_DAYS || $days > self::MAX_AGE_DAYS) {
            throw new InvalidArgumentException(
                'Số ngày phải từ '.self::MIN_AGE_DAYS.' đến '.self::MAX_AGE_DAYS.'.'
            );
        }

        $files = $this->files();
        $cutoff = time() - $days * 86400;
        $names = array_keys(array_filter(
            $files,
            static fn (array $file): bool => $file['deletable'] && $file['modified_at'] < $cutoff
        ));

        return $this->delete($names, $files);
    }

    /** @param list<string> $names */
    private function delete(array $names, array $files): array
    {
        $deleted = [];
        $bytes = 0;

        foreach ($names as $name) {
            if (@unlink($this->directory().DIRECTORY_SEPARATOR.$name)) {
                $deleted[] = $name;
                $bytes += $files[$name]['size'];
            }
        }

        return ['deleted' => $deleted, 'bytes' => $bytes];
    }

    private function directory(): string
    {
        return rtrim($this->directory ?? storage_path('logs'), '/\\');
    }
}
