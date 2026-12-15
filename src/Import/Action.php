<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

enum Action: string
{
    case Create = 'create';
    case Update = 'update';
    case Unchanged = 'unchanged';
    case Skip = 'skip';
    case Conflict = 'conflict';

    public function writes(): bool
    {
        return $this === self::Create || $this === self::Update;
    }

    /** Rows a person has to look at: they were not imported. */
    public function isRejected(): bool
    {
        return $this === self::Skip || $this === self::Conflict;
    }
}
