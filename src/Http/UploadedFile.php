<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final readonly class UploadedFile
{
    /** @param \Closure(string, string): bool $mover */
    private function __construct(
        public string $clientName,
        public int $error,
        private string $tmpPath,
        private \Closure $mover,
    ) {
    }

    /**
     * One entry of $_FILES. Only files PHP itself received can be moved, so a
     * forged tmp_name can never point the import at an arbitrary server file.
     *
     * @param array<string, mixed> $entry
     */
    public static function fromSapi(array $entry): self
    {
        if (is_array($entry['error'] ?? null)) {
            throw new HttpError(400, 'one_file_only', 'Upload a single CSV file in the "file" field.');
        }

        return new self(
            basename((string) ($entry['name'] ?? 'upload.csv')),
            (int) ($entry['error'] ?? UPLOAD_ERR_NO_FILE),
            (string) ($entry['tmp_name'] ?? ''),
            static fn (string $from, string $to): bool => move_uploaded_file($from, $to),
        );
    }

    /** For tests and in-process callers that already have the file on disk. */
    public static function fromPath(string $path, string $clientName): self
    {
        return new self($clientName, UPLOAD_ERR_OK, $path, static fn (string $from, string $to): bool => copy($from, $to));
    }

    public function moveTo(string $target): bool
    {
        return ($this->mover)($this->tmpPath, $target);
    }
}
