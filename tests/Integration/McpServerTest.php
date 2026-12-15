<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Mcp\PreviewTokens;
use EnrolmentSync\Mcp\Server;
use EnrolmentSync\Services;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\DatabaseTestCase;

final class McpServerTest extends DatabaseTestCase
{
    private const SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    private Server $server;
    private int $requestId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $config = $this->config;
        $this->server = new Server(static fn (): Services => new Services($config), new PreviewTokens(str_repeat('k', 32)));
    }

    public function testHandshakeAndToolList(): void
    {
        $init = $this->request('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']]);
        self::assertSame('2025-06-18', $init['result']['protocolVersion']);
        self::assertNull($this->server->handle('{"jsonrpc":"2.0","method":"notifications/initialized"}'));

        $tools = $this->request('tools/list')['result']['tools'];
        self::assertSame(['preview_import', 'apply_import'], array_column($tools, 'name'));
    }

    public function testApplyRefusesToRunWithoutAPreviewToken(): void
    {
        $result = $this->callTool('apply_import', ['file' => self::SAMPLE, 'token' => 'made-up']);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('Run preview_import first', $result['structuredContent']['error']);
        self::assertSame([], $this->enrolmentsSnapshot());
    }

    public function testPreviewThenApplyWithItsToken(): void
    {
        $preview = $this->callTool('preview_import', ['file' => self::SAMPLE, 'max_rows' => 3]);

        self::assertFalse($preview['isError']);
        $data = $preview['structuredContent'];
        self::assertSame(32, $data['summary']['actions']['create']);
        self::assertSame([5, 10, 15], array_column($data['rows_needing_attention'], 'line'));
        self::assertTrue($data['truncated']);
        self::assertSame([], $this->enrolmentsSnapshot(), 'previewing writes nothing');

        $applied = $this->callTool('apply_import', ['file' => self::SAMPLE, 'token' => $data['token']]);

        self::assertFalse($applied['isError'], json_encode($applied, JSON_THROW_ON_ERROR));
        self::assertCount(32, $this->enrolmentsSnapshot());
    }

    public function testATokenForOneFileCannotApplyAnother(): void
    {
        $token = $this->callTool('preview_import', ['file' => self::SAMPLE])['structuredContent']['token'];
        $other = $this->tempFile(CsvFixture::csv([[]]));

        $result = $this->callTool('apply_import', ['file' => $other, 'token' => $token]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('different file', $result['structuredContent']['error']);
        self::assertSame([], $this->enrolmentsSnapshot());
    }

    public function testATokenIsRefusedOnceTheDataChanged(): void
    {
        $token = $this->callTool('preview_import', ['file' => self::SAMPLE])['structuredContent']['token'];
        $this->service()->apply($this->tempFile(CsvFixture::csv([[]])), new \EnrolmentSync\Output\Fanout());

        $result = $this->callTool('apply_import', ['file' => self::SAMPLE, 'token' => $token]);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('changed since the preview', $result['structuredContent']['error']);
        self::assertCount(1, $this->enrolmentsSnapshot());
    }

    public function testProtocolErrors(): void
    {
        self::assertSame(-32700, $this->server->handle('{not json')['error']['code'] ?? null);
        self::assertSame(-32601, $this->request('resources/list')['error']['code']);
        self::assertSame(-32602, $this->request('tools/call', ['name' => 'drop_tables'])['error']['code']);

        $missing = $this->callTool('preview_import', ['file' => '/nonexistent.csv']);
        self::assertTrue($missing['isError']);
        self::assertStringContainsString('does not exist', $missing['structuredContent']['error']);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function callTool(string $name, array $arguments): array
    {
        return $this->request('tools/call', ['name' => $name, 'arguments' => $arguments])['result'];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function request(string $method, array $params = []): array
    {
        $response = $this->server->handle(json_encode(
            ['jsonrpc' => '2.0', 'id' => ++$this->requestId, 'method' => $method, 'params' => $params],
            JSON_THROW_ON_ERROR,
        ));
        self::assertNotNull($response);
        self::assertSame($this->requestId, $response['id']);

        return $response;
    }
}
