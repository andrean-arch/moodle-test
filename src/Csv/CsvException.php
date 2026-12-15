<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

/**
 * A problem with the file as a whole (unreadable, empty, wrong header).
 * Row-level problems are never reported through this exception.
 */
final class CsvException extends \RuntimeException
{
}
