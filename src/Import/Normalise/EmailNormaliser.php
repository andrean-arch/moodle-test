<?php

declare(strict_types=1);

namespace EnrolmentSync\Import\Normalise;

final class EmailNormaliser
{
    /**
     * Trims and lower-cases the whole address. The local part is technically
     * case-sensitive, but no institutional mail system treats it that way and the
     * brief says emails identify people, so `USER@X` and `user@x` are one person.
     * Provider-specific rewriting (Gmail dots, `+tags`) is deliberately not done:
     * those can be genuinely different mailboxes elsewhere.
     */
    public function normalise(string $email): string
    {
        return mb_strtolower(TextCleaner::clean($email), 'UTF-8');
    }

    public function isValid(string $normalisedEmail): bool
    {
        if ($normalisedEmail === '' || substr_count($normalisedEmail, '@') !== 1) {
            return false;
        }
        [, $domain] = explode('@', $normalisedEmail);
        if (!str_contains($domain, '.')) {
            return false;
        }

        return filter_var($normalisedEmail, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false;
    }
}
