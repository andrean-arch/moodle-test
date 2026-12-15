<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/** A stored enrolment that no row in the file refers to. */
final readonly class Removal
{
    public function __construct(
        public int $id,
        public string $email,
        public string $courseCode,
    ) {
    }

    /** @return array{id: int, email: string, course_code: string} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'email' => $this->email, 'course_code' => $this->courseCode];
    }
}
