<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class IdentityKey
{
    /**
     * A compact 16-byte key for (email, course). Kept binary so an index over a
     * few hundred thousand rows fits comfortably inside a 128M memory limit.
     */
    public static function of(string $normalisedEmail, string $courseCode): string
    {
        return md5($normalisedEmail . "\0" . $courseCode, true);
    }
}
