<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final readonly class Request
{
    /**
     * @param array<string, string>       $query
     * @param array<string, UploadedFile> $files
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public array $files = [],
        public bool $bodyTooLarge = false,
    ) {
    }

    public static function fromGlobals(): self
    {
        $files = [];
        foreach ($_FILES as $field => $entry) {
            if (is_array($entry)) {
                $files[(string) $field] = UploadedFile::fromSapi($entry);
            }
        }
        $query = array_filter($_GET, static fn (mixed $v): bool => is_string($v));

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH),
            $query,
            $files,
            self::exceedsPostMaxSize(),
        );
    }

    public function query(string $name): ?string
    {
        $value = $this->query[$name] ?? null;

        return $value === null || $value === '' ? null : $value;
    }

    /** PHP silently drops the whole body when it exceeds post_max_size. */
    private static function exceedsPostMaxSize(): bool
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        $limit = ini_parse_quantity((string) ini_get('post_max_size'));

        return $limit > 0 && $length > $limit;
    }
}
