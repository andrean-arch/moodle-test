<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

/**
 * Proof that a preview was shown before an apply. A token is an HMAC-signed
 * (file sha256, database revision, expiry) triple, so it is bound to the file's
 * content rather than its path, cannot be forged or edited, and goes stale.
 * The core's revision check then refuses it if the data changed since.
 */
final class PreviewTokens
{
    /** @var array<string, true> */
    private array $used = [];

    public function __construct(
        private readonly string $secret,
        private readonly int $ttlSeconds = 900,
    ) {
        if (strlen($secret) < 32) {
            throw new \InvalidArgumentException('The token secret must be at least 32 bytes.');
        }
    }

    public function issue(string $fileSha256, int $revision, int $now): string
    {
        $payload = sprintf('v1.%s.%d.%d', $fileSha256, $revision, $now + $this->ttlSeconds);

        return $payload . '.' . $this->sign($payload);
    }

    /**
     * @return int the database revision the preview saw
     *
     * @throws InvalidToken
     */
    public function redeem(string $token, string $fileSha256, int $now): int
    {
        $parts = explode('.', $token);
        if (count($parts) !== 5 || $parts[0] !== 'v1' || !ctype_digit($parts[2]) || !ctype_digit($parts[3])) {
            throw new InvalidToken('The token is not one preview_import issued. Run preview_import first.');
        }
        [, $tokenSha, $revision, $expires, $signature] = $parts;
        $payload = implode('.', array_slice($parts, 0, 4));
        if (!hash_equals($this->sign($payload), $signature)) {
            throw new InvalidToken('The token is not one preview_import issued. Run preview_import first.');
        }
        if ((int) $expires < $now) {
            throw new InvalidToken('The preview token has expired. Run preview_import again.');
        }
        if (!hash_equals($tokenSha, $fileSha256)) {
            throw new InvalidToken('The token was issued for a different file, or the file changed since the preview. Run preview_import again.');
        }
        if (isset($this->used[$signature])) {
            throw new InvalidToken('The token has already been used. Run preview_import again.');
        }
        $this->used[$signature] = true;

        return (int) $revision;
    }

    private function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, $this->secret);
    }
}
