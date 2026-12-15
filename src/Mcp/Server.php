<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\ConfigException;
use EnrolmentSync\Csv\CsvException;
use EnrolmentSync\Db\DatabaseException;
use EnrolmentSync\Import\ImportFailed;
use EnrolmentSync\Output\Fanout;
use EnrolmentSync\Services;

/**
 * MCP server over stdio (newline-delimited JSON-RPC 2.0) exposing the import
 * core as two tools. apply_import only runs with a token from preview_import
 * for the same file content, so a person or agent has to see the preview first.
 *
 * stdout carries protocol messages only.
 */
final class Server
{
    private const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
    private const DEFAULT_SAMPLE = 50;
    private const MAX_SAMPLE = 200;

    private ?Services $services = null;
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param \Closure(): Services $servicesFactory
     * @param (\Closure(): int)|null $clock
     */
    public function __construct(
        private readonly \Closure $servicesFactory,
        private readonly PreviewTokens $tokens,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * @param resource $input
     * @param resource $output
     */
    public function serve($input, $output): void
    {
        while (($line = fgets($input)) !== false) {
            if (trim($line) === '') {
                continue;
            }
            $response = $this->handle($line);
            if ($response !== null) {
                fwrite($output, json_encode($response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
                fflush($output);
            }
        }
    }

    /** @return array<string, mixed>|null the response, or null for notifications */
    public function handle(string $line): ?array
    {
        try {
            $message = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::error(null, -32700, 'Parse error: not valid JSON.');
        }
        if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0' || !is_string($message['method'] ?? null)) {
            return self::error(is_array($message) ? ($message['id'] ?? null) : null, -32600, 'Invalid request: expected a JSON-RPC 2.0 message.');
        }
        if (!array_key_exists('id', $message)) {
            return null; // notifications (e.g. notifications/initialized) need no reply
        }

        $id = $message['id'];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        try {
            $result = match ($message['method']) {
                'initialize' => $this->initialize($params),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => self::tools()],
                'tools/call' => $this->callTool($params),
                default => throw new \DomainException('Method not found: ' . $message['method'], -32601),
            };
        } catch (\DomainException $e) {
            return self::error($id, $e->getCode(), $e->getMessage());
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => new \stdClass()],
            'serverInfo' => ['name' => 'enrolment-sync', 'version' => '1.0.0'],
            'instructions' => 'Call preview_import first and show the result to a person. apply_import needs the token it returns.',
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function tools(): array
    {
        return [
            [
                'name' => 'preview_import',
                'description' => 'Validate an enrolment CSV and classify every row (create, update, unchanged, skip, conflict) '
                    . 'against the database without changing anything. Returns counts, the rows needing attention, '
                    . 'stored enrolments that would be deleted, and a token that apply_import requires.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file' => ['type' => 'string', 'description' => 'Path to the CSV file on the machine running this server.'],
                        'max_rows' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'maximum' => self::MAX_SAMPLE,
                            'description' => sprintf('How many rows needing attention to list (default %d).', self::DEFAULT_SAMPLE),
                        ],
                    ],
                    'required' => ['file'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'apply_import',
                'description' => 'Apply an enrolment CSV that was previewed with preview_import. Refuses to run without that '
                    . 'preview\'s token, if the file changed since, or if the database changed since the preview.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file' => ['type' => 'string', 'description' => 'The same file that was previewed.'],
                        'token' => ['type' => 'string', 'description' => 'The token preview_import returned for this file.'],
                    ],
                    'required' => ['file', 'token'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function callTool(array $params): array
    {
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $name = $params['name'] ?? null;
        if ($name !== 'preview_import' && $name !== 'apply_import') {
            throw new \DomainException(sprintf('Unknown tool "%s".', is_string($name) ? $name : ''), -32602);
        }

        try {
            return self::toolResult($name === 'preview_import' ? $this->preview($arguments) : $this->apply($arguments));
        } catch (InvalidToken | ToolInputError | CsvException | ImportFailed | ConfigException | DatabaseException $e) {
            return self::toolResult(['error' => $e->getMessage()], isError: true);
        } catch (\PDOException $e) {
            return self::toolResult(['error' => 'Database error: ' . \EnrolmentSync\Db\Database::firstLine($e->getMessage())], isError: true);
        }
    }

    /**
     * @param array<mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function preview(array $arguments): array
    {
        $file = self::stringArgument($arguments, 'file');
        $limit = $arguments['max_rows'] ?? self::DEFAULT_SAMPLE;
        if (!is_int($limit) || $limit < 1 || $limit > self::MAX_SAMPLE) {
            throw new ToolInputError(sprintf('max_rows must be an integer from 1 to %d.', self::MAX_SAMPLE));
        }

        $sample = new SamplingListener($limit);
        $report = $this->services()->importService()->preview($file, $sample);

        return [
            'file' => $file,
            'summary' => $report->summary->toArray(),
            'schema_missing' => $report->schemaMissing,
            'rows_needing_attention' => $sample->rows,
            'removals' => $sample->removals,
            'truncated' => $sample->truncated,
            'token' => $this->tokens->issue($report->fileSha256, $report->revisionAfter, ($this->clock)()),
            'next_step' => 'Nothing was written. Show this preview to a person; to apply it, call apply_import with the same file and this token.',
        ];
    }

    /**
     * @param array<mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function apply(array $arguments): array
    {
        $file = self::stringArgument($arguments, 'file');
        $token = self::stringArgument($arguments, 'token');

        // Apply a private copy, so the bytes that were checked against the token
        // are the bytes that get imported even if the original is edited meanwhile.
        $copy = tempnam(sys_get_temp_dir(), 'sync-mcp-');
        if ($copy === false || !is_file($file) || !is_readable($file) || !copy($file, $copy)) {
            if ($copy !== false) {
                @unlink($copy);
            }
            throw new ToolInputError(sprintf('File "%s" does not exist or is not readable.', $file));
        }
        try {
            $revision = $this->tokens->redeem($token, (string) hash_file('sha256', $copy), ($this->clock)());
            $report = $this->services()->importService()->apply($copy, new Fanout(), $revision, basename($file));
        } finally {
            @unlink($copy);
        }

        return [
            'file' => $file,
            'applied' => true,
            'summary' => $report->summary->toArray(),
            'revision' => $report->revisionAfter,
        ];
    }

    /** @param array<mixed> $arguments */
    private static function stringArgument(array $arguments, string $name): string
    {
        $value = $arguments[$name] ?? null;
        if (!is_string($value) || $value === '') {
            throw new ToolInputError(sprintf('"%s" is required.', $name));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function toolResult(array $data, bool $isError = false): array
    {
        return [
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]],
            'structuredContent' => $data,
            'isError' => $isError,
        ];
    }

    /** @return array<string, mixed> */
    private static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    private function services(): Services
    {
        return $this->services ??= ($this->servicesFactory)();
    }
}
