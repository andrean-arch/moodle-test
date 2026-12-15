<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use PHPUnit\Framework\Attributes\After;

trait TempFiles
{
    /** @var list<string> */
    private array $tempPaths = [];

    protected function tempFile(string $contents, string $suffix = '.csv'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sync-test-');
        if ($path === false) {
            throw new \RuntimeException('Could not create a temporary file.');
        }
        $target = $path . $suffix;
        rename($path, $target);
        file_put_contents($target, $contents);
        $this->tempPaths[] = $target;

        return $target;
    }

    #[After]
    protected function removeTempFiles(): void
    {
        foreach ($this->tempPaths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->tempPaths = [];
    }
}
