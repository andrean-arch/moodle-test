<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final readonly class Response
{
    /** @param array<string, string> $headers */
    private function __construct(
        public int $status,
        public array $headers,
        public string $body,
        public ?string $filePath = null,
    ) {
    }

    public static function json(int $status, mixed $data): self
    {
        return new self(
            $status,
            ['Content-Type' => 'application/json'],
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    public static function error(int $status, string $code, string $message): self
    {
        return self::json($status, ['error' => ['code' => $code, 'message' => $message]]);
    }

    /** Streamed from disk when sent, so large files are never loaded into memory. */
    public static function download(string $path, string $contentType, string $fileName): self
    {
        return new self(200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => sprintf('attachment; filename="%s"', str_replace(['"', "\r", "\n"], '', $fileName)),
            'Content-Length' => (string) filesize($path),
        ], '', $path);
    }

    /** @return mixed the decoded JSON body (tests and in-process callers) */
    public function decoded(): mixed
    {
        return json_decode($this->body, true, flags: JSON_THROW_ON_ERROR);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers + ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store'] as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($this->filePath !== null) {
            readfile($this->filePath);

            return;
        }
        echo $this->body;
    }
}
