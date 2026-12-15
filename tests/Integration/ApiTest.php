<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Config;
use EnrolmentSync\Http\Api;
use EnrolmentSync\Http\Request;
use EnrolmentSync\Http\Response;
use EnrolmentSync\Http\UploadedFile;
use EnrolmentSync\Services;
use EnrolmentSync\Tests\Support\CsvFixture;
use EnrolmentSync\Tests\Support\DatabaseTestCase;

final class ApiTest extends DatabaseTestCase
{
    private const SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    private string $storage;
    private Api $api;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . '/sync-api-test-' . bin2hex(random_bytes(4));
        $config = new Config(
            dbHost: $this->config->dbHost,
            dbPort: $this->config->dbPort,
            dbName: $this->config->dbName,
            dbUser: $this->config->dbUser,
            dbPassword: $this->config->dbPassword,
            sourceTimezone: $this->config->sourceTimezone,
            storageDir: $this->storage,
            lockTimeoutMs: 2000,
            chunkSize: 1000,
        );
        $this->api = new Api(static fn (): Services => new Services($config));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storage . '/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->storage . '/*') ?: [] as $dir) {
            rmdir($dir);
        }
        @rmdir($this->storage);
        parent::tearDown();
    }

    public function testPreviewClassifiesTheUploadWithoutWritingToTheDatabase(): void
    {
        $response = $this->upload(self::SAMPLE);

        self::assertSame(201, $response->status);
        $preview = $response->decoded();
        self::assertSame('enrolments_sample.csv', $preview['file_name']);
        self::assertSame(36, $preview['preview']['summary']['rows']);
        self::assertSame(
            ['create' => 32, 'update' => 0, 'unchanged' => 0, 'skip' => 2, 'conflict' => 2],
            $preview['preview']['summary']['actions'],
        );
        self::assertNull($preview['apply']);
        self::assertSame([], $this->enrolmentsSnapshot());
    }

    public function testRowsCanBeFilteredAndPaged(): void
    {
        $id = $this->upload(self::SAMPLE)->decoded()['id'];

        $conflicts = $this->get("/api/previews/{$id}/rows", ['action' => 'conflict'])->decoded();
        self::assertSame(2, $conflicts['total']);
        self::assertSame([15, 16], array_column($conflicts['items'], 'line'));
        self::assertSame('USER15@EXAMPLE.COM', $conflicts['items'][1]['raw']['email'], 'rejected rows keep their original values');

        $invalid = $this->get("/api/previews/{$id}/rows", ['reason' => 'invalid_email'])->decoded();
        self::assertSame([5], array_column($invalid['items'], 'line'));

        $page = $this->get("/api/previews/{$id}/rows", ['offset' => '10', 'limit' => '5'])->decoded();
        self::assertSame(36, $page['total']);
        self::assertSame([11, 12, 13, 14, 15], array_column($page['items'], 'line'));
    }

    public function testRejectsCsvListsRowsThatWereNotImported(): void
    {
        $id = $this->upload(self::SAMPLE)->decoded()['id'];

        $response = $this->get("/api/previews/{$id}/rejects.csv");

        self::assertSame(200, $response->status);
        self::assertStringContainsString('enrolments_sample-rejects.csv', $response->headers['Content-Disposition']);
        $lines = array_map(
            static fn (string $row): string => str_getcsv($row, ',', '"', '')[0],
            array_slice(file((string) $response->filePath, FILE_IGNORE_NEW_LINES) ?: [], 1),
        );
        self::assertSame(['5', '10', '15', '16'], $lines);
    }

    public function testApplyWritesWhatWasPreviewedOnlyOnce(): void
    {
        $id = $this->upload(self::SAMPLE)->decoded()['id'];

        $applied = $this->post("/api/previews/{$id}/apply");

        self::assertSame(200, $applied->status);
        self::assertSame(32, $applied->decoded()['apply']['summary']['actions']['create']);
        self::assertCount(32, $this->enrolmentsSnapshot());

        $again = $this->post("/api/previews/{$id}/apply");
        self::assertSame(409, $again->status);
        self::assertSame('already_applied', $again->decoded()['error']['code']);
    }

    public function testApplyRefusesAPreviewMadeBeforeTheDataChanged(): void
    {
        $stale = $this->upload(self::SAMPLE)->decoded()['id'];
        $other = $this->upload($this->tempFile(CsvFixture::csv([[]])))->decoded()['id'];
        self::assertSame(200, $this->post("/api/previews/{$other}/apply")->status);

        $response = $this->post("/api/previews/{$stale}/apply");

        self::assertSame(409, $response->status);
        self::assertSame('preview_outdated', $response->decoded()['error']['code']);
        self::assertCount(1, $this->enrolmentsSnapshot(), 'the outdated preview wrote nothing');
    }

    public function testUnusableUploadsAreRejectedClearly(): void
    {
        $noHeader = $this->upload($this->tempFile("just,some,columns\n1,2,3\n"));
        self::assertSame(422, $noHeader->status);
        self::assertSame('invalid_file', $noHeader->decoded()['error']['code']);
        self::assertStringContainsString('missing required column', $noHeader->decoded()['error']['message']);
        self::assertSame([], glob($this->storage . '/*') ?: [], 'a failed preview leaves nothing behind');

        $missing = $this->api->handle(new Request('POST', '/api/previews'));
        self::assertSame(400, $missing->status);
        self::assertSame('file_required', $missing->decoded()['error']['code']);
    }

    public function testRoutingErrors(): void
    {
        self::assertSame(404, $this->get('/api/previews/' . str_repeat('a', 32))->status);
        self::assertSame(404, $this->get('/api/previews/..%2F..%2Fetc/rows')->status);
        self::assertSame(404, $this->get('/api/nothing-here')->status);
        self::assertSame(405, $this->get('/api/previews')->status);

        $id = $this->upload(self::SAMPLE)->decoded()['id'];
        $badFilter = $this->get("/api/previews/{$id}/rows", ['action' => 'delete']);
        self::assertSame(400, $badFilter->status);
        self::assertSame(400, $this->get("/api/previews/{$id}/rows", ['limit' => '100000'])->status);
    }

    public function testHealthReportsTheRevision(): void
    {
        $response = $this->get('/api/health');

        self::assertSame(200, $response->status);
        self::assertSame(['status' => 'ok', 'revision' => 0], $response->decoded());
    }

    private function upload(string $path): Response
    {
        return $this->api->handle(new Request('POST', '/api/previews', files: [
            'file' => UploadedFile::fromPath($path, basename($path)),
        ]));
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): Response
    {
        return $this->api->handle(new Request('GET', $path, $query));
    }

    private function post(string $path): Response
    {
        return $this->api->handle(new Request('POST', $path));
    }
}
