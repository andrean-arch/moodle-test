<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Normalise;

final class TextCleaner
{
    /**
     * Unicode NFC; zero-width spaces, word joiners, BOMs and soft hyphens removed;
     * control characters and any run of whitespace (including non-breaking and
     * ideographic spaces) collapsed to a single space; trimmed.
     *
     * ZWJ/ZWNJ are kept on purpose: they are meaningful in several scripts.
     */
    public static function clean(string $value): string
    {
        $normalised = \Normalizer::normalize($value, \Normalizer::FORM_C);
        $text = $normalised === false ? $value : $normalised;
        $text = (string) preg_replace('/[\x{200B}\x{2060}\x{FEFF}\x{00AD}]/u', '', $text);
        $text = (string) preg_replace('/[\p{Cc}\s\p{Z}]+/u', ' ', $text);

        return trim($text);
    }
}
