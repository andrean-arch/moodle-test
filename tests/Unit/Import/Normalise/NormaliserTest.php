<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Import\Normalise;

use EnrolmentSync\Import\Normalise\EmailNormaliser;
use EnrolmentSync\Import\Normalise\NameNormaliser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NormaliserTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'trims and collapses spaces' => ["  Mary   Jane\t", 'Mary Jane'];
        yield 'non-breaking space' => ["Jean\u{00A0}Luc", 'Jean Luc'];
        yield 'zero-width space removed' => ["Ar\u{200B}oha", 'Aroha'];
        yield 'decomposed macron composed (NFC)' => ["Ma\u{0304}ori", "M\u{0101}ori"];
        yield 'case preserved: apostrophe' => ["O'Brien", "O'Brien"];
        yield 'case preserved: particles' => ['van der Berg', 'van der Berg'];
        yield 'newline inside quoted cell' => ["Anne\nMarie", 'Anne Marie'];
    }

    #[DataProvider('names')]
    public function testNormalisesNames(string $input, string $expected): void
    {
        self::assertSame($expected, (new NameNormaliser())->normalise($input));
    }

    public function testNormalisesEmailCaseAndWhitespace(): void
    {
        self::assertSame('user15@example.com', (new EmailNormaliser())->normalise(" USER15@Example.COM\u{00A0}"));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function emails(): iterable
    {
        yield 'plain' => ['user1@example.com', true];
        yield 'plus tag' => ['user+tag@example.co.nz', true];
        yield 'double at (from sample)' => ['john@example.com@example.com', false];
        yield 'no at' => ['user.example.com', false];
        yield 'no domain dot' => ['user@localhost', false];
        yield 'space inside' => ['us er@example.com', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('emails')]
    public function testValidatesEmails(string $email, bool $valid): void
    {
        self::assertSame($valid, (new EmailNormaliser())->isValid($email));
    }
}
