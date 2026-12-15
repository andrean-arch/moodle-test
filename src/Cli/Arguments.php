<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

/**
 * Strict parser for `<command> [--option value | --option=value | --flag]`.
 * Unknown, repeated or malformed options are errors rather than being ignored,
 * so a typo such as `--dryrun` can never turn a dry run into a real import.
 */
final readonly class Arguments
{
    /** @param array<string, string|true> $options */
    private function __construct(
        public ?string $command,
        private array $options,
    ) {
    }

    /**
     * @param list<string>               $argv    without the script name
     * @param array<string, list<string>> $allowed command => options taking a value; flags are prefixed with '!'
     */
    public static function parse(array $argv, array $allowed): self
    {
        $command = null;
        $options = [];
        for ($i = 0, $n = count($argv); $i < $n; $i++) {
            $token = $argv[$i];
            if ($token === '-h' || $token === '--help') {
                $options['help'] = true;
                continue;
            }
            if (!str_starts_with($token, '--')) {
                if ($command !== null) {
                    throw new UsageError(sprintf('Unexpected argument "%s".', $token));
                }
                if (!array_key_exists($token, $allowed)) {
                    throw new UsageError(sprintf('Unknown command "%s".', $token));
                }
                $command = $token;
                continue;
            }
            if ($command === null) {
                throw new UsageError(sprintf('Option "%s" must come after a command.', $token));
            }

            [$name, $value] = str_contains($token, '=') ? explode('=', substr($token, 2), 2) : [substr($token, 2), null];
            $isFlag = in_array('!' . $name, $allowed[$command], true);
            if (!$isFlag && !in_array($name, $allowed[$command], true)) {
                throw new UsageError(sprintf('Unknown option "--%s" for "%s".', $name, $command));
            }
            if (array_key_exists($name, $options)) {
                throw new UsageError(sprintf('Option "--%s" given more than once.', $name));
            }
            if ($isFlag) {
                if ($value !== null) {
                    throw new UsageError(sprintf('Option "--%s" does not take a value.', $name));
                }
                $options[$name] = true;
                continue;
            }
            if ($value === null) {
                $value = $argv[++$i] ?? null;
                if ($value === null || str_starts_with($value, '--')) {
                    throw new UsageError(sprintf('Option "--%s" needs a value.', $name));
                }
            }
            if ($value === '') {
                throw new UsageError(sprintf('Option "--%s" needs a non-empty value.', $name));
            }
            $options[$name] = $value;
        }

        return new self($command, $options);
    }

    public function flag(string $name): bool
    {
        return ($this->options[$name] ?? false) === true;
    }

    public function value(string $name): ?string
    {
        $value = $this->options[$name] ?? null;

        return is_string($value) ? $value : null;
    }
}
