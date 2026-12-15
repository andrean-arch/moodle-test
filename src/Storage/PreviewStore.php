<?php

declare(strict_types=1);

namespace EnrolmentSync\Storage;

/**
 * Keeps each uploaded file with its preview on disk (not in the database, so a
 * preview never writes to it):
 *
 *   <id>/source.csv     the uploaded file, applied later exactly as previewed
 *   <id>/rows.jsonl     one classified row per line, in file order
 *   <id>/removals.jsonl stored enrolments the file no longer contains
 *   <id>/rejects.csv    rows that were not imported, with reasons
 *   <id>/meta.json      file name, preview report and, once applied, the result
 */
final class PreviewStore
{
    public const SOURCE = 'source.csv';
    public const ROWS = 'rows.jsonl';
    public const REMOVALS = 'removals.jsonl';
    public const REJECTS = 'rejects.csv';
    private const META = 'meta.json';

    public function __construct(private readonly string $root)
    {
    }

    public function create(): string
    {
        $id = bin2hex(random_bytes(16));
        $dir = $this->root . '/' . $id;
        if (!is_dir($this->root) && !@mkdir($this->root, 0o770, true) && !is_dir($this->root)) {
            throw new \RuntimeException(sprintf('Storage directory "%s" cannot be created.', $this->root));
        }
        if (!@mkdir($dir, 0o770)) {
            throw new \RuntimeException(sprintf('Storage directory "%s" is not writable.', $this->root));
        }

        return $id;
    }

    /** Ids are generated here; anything else (e.g. "../") is treated as unknown. */
    public function exists(string $id): bool
    {
        return self::isValidId($id) && is_file($this->root . '/' . $id . '/' . self::META);
    }

    public function path(string $id, string $file): string
    {
        if (!self::isValidId($id)) {
            throw new \InvalidArgumentException('Invalid preview id.');
        }

        return $this->root . '/' . $id . '/' . $file;
    }

    /** @return array<string, mixed> */
    public function readMeta(string $id): array
    {
        $json = file_get_contents($this->path($id, self::META));
        if ($json === false) {
            throw new \RuntimeException('Preview metadata could not be read.');
        }

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $meta */
    public function writeMeta(string $id, array $meta): void
    {
        // Write then rename, so a reader never sees half a file.
        $target = $this->path($id, self::META);
        $temp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($temp, json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        rename($temp, $target);
    }

    public function delete(string $id): void
    {
        if (!self::isValidId($id)) {
            return;
        }
        $dir = $this->root . '/' . $id;
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    private static function isValidId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $id) === 1;
    }
}
