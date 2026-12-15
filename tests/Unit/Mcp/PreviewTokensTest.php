<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Mcp;

use EnrolmentSync\Mcp\InvalidToken;
use EnrolmentSync\Mcp\PreviewTokens;
use PHPUnit\Framework\TestCase;

final class PreviewTokensTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef';
    private const FILE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const NOW = 1_800_000_000;

    public function testATokenReturnsTheRevisionThePreviewSaw(): void
    {
        $tokens = new PreviewTokens(self::SECRET);

        self::assertSame(7, $tokens->redeem($tokens->issue(self::FILE, 7, self::NOW), self::FILE, self::NOW + 60));
    }

    public function testATokenCanOnlyBeUsedOnce(): void
    {
        $tokens = new PreviewTokens(self::SECRET);
        $token = $tokens->issue(self::FILE, 7, self::NOW);
        $tokens->redeem($token, self::FILE, self::NOW);

        $this->expectExceptionObject(new InvalidToken('The token has already been used. Run preview_import again.'));
        $tokens->redeem($token, self::FILE, self::NOW);
    }

    public function testATokenIsBoundToTheFileContent(): void
    {
        $tokens = new PreviewTokens(self::SECRET);
        $token = $tokens->issue(self::FILE, 7, self::NOW);

        $this->expectException(InvalidToken::class);
        $this->expectExceptionMessage('different file, or the file changed');
        $tokens->redeem($token, str_repeat('b', 64), self::NOW);
    }

    public function testATokenExpires(): void
    {
        $tokens = new PreviewTokens(self::SECRET, ttlSeconds: 60);
        $token = $tokens->issue(self::FILE, 7, self::NOW);

        $this->expectExceptionMessage('expired');
        $tokens->redeem($token, self::FILE, self::NOW + 61);
    }

    public function testAnEditedTokenIsRejected(): void
    {
        $tokens = new PreviewTokens(self::SECRET);
        $parts = explode('.', $tokens->issue(self::FILE, 7, self::NOW));
        $parts[2] = '8'; // claim a different revision

        $this->expectExceptionMessage('not one preview_import issued');
        $tokens->redeem(implode('.', $parts), self::FILE, self::NOW);
    }

    public function testATokenFromAnotherSecretIsRejected(): void
    {
        $token = (new PreviewTokens(str_repeat('x', 32)))->issue(self::FILE, 7, self::NOW);

        $this->expectExceptionMessage('not one preview_import issued');
        (new PreviewTokens(self::SECRET))->redeem($token, self::FILE, self::NOW);
    }

    public function testGarbageIsRejected(): void
    {
        $this->expectException(InvalidToken::class);
        (new PreviewTokens(self::SECRET))->redeem('trust-me', self::FILE, self::NOW);
    }
}
