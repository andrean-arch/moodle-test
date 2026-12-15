<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Normalise;

final class NameNormaliser
{
    /**
     * Normalises representation, not spelling: see TextCleaner. Letter case is
     * preserved because no casing rule is correct for real names (O'Brien,
     * McDonald, van der Berg, de la Cruz, single-letter or all-caps given names).
     */
    public function normalise(string $name): string
    {
        return TextCleaner::clean($name);
    }
}
