<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\ConfigException;
use EnrolmentSync\Csv\CsvException;
use EnrolmentSync\Db\DatabaseException;
use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\ImportFailed;
use EnrolmentSync\Import\Reason;
use EnrolmentSync\Output\Fanout;
use EnrolmentSync\Output\JsonLinesWriter;
use EnrolmentSync\Output\RejectsCsvWriter;
use EnrolmentSync\Services;
use EnrolmentSync\Storage\PreviewStore;

/**
 * The HTTP API used by the web UI. Same import core as the CLI:
 *
 *   GET  /api/health
 *   POST /api/previews                     multipart "file"; validates, classifies, stores the preview
 *   GET  /api/previews/{id}                preview report (and apply result once applied)
 *   GET  /api/previews/{id}/rows           ?action=&reason=&offset=&limit=
 *   GET  /api/previews/{id}/removals       ?offset=&limit=
 *   GET  /api/previews/{id}/rejects.csv
 *   POST /api/previews/{id}/apply          applies exactly the previewed file, or 409 if data changed since
 *
 * Errors are JSON: {"error": {"code": "...", "message": "..."}}.
 */
final class Api
{
    private const MAX_PAGE = 500;
    private const ROW_PREFIX = '/^\{"line":\d+,"action":"([a-z_]+)","reason":"([a-z_]+)"/';

    private ?Services $services = null;
    private ?PreviewStore $store = null;

    /** @param \Closure(): Services $servicesFactory */
    public function __construct(private readonly \Closure $servicesFactory)
    {
    }

    public function handle(Request $request): Response
    {
        try {
            return $this->route($request);
        } catch (HttpError $e) {
            return Response::error($e->status, $e->errorCode, $e->getMessage());
        } catch (ImportFailed $e) {
            $status = match ($e->errorCode) {
                ImportFailed::IN_PROGRESS, ImportFailed::PREVIEW_OUTDATED => 409,
                default => 503,
            };

            return Response::error($status, $e->errorCode, $e->getMessage());
        } catch (CsvException $e) {
            return Response::error(422, 'invalid_file', $e->getMessage());
        } catch (ConfigException | DatabaseException $e) {
            return Response::error(503, 'database_unavailable', $e->getMessage());
        } catch (\PDOException $e) {
            return Response::error(503, 'database_error', 'Database error: ' . \EnrolmentSync\Db\Database::firstLine($e->getMessage()));
        } catch (\Throwable $e) {
            error_log(sprintf('enrolment-sync: %s: %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));

            return Response::error(500, 'internal_error', 'Unexpected server error; see the server log.');
        }
    }

    private function route(Request $request): Response
    {
        $segments = array_values(array_filter(explode('/', $request->path), static fn (string $s): bool => $s !== ''));
        if (($segments[0] ?? null) !== 'api') {
            throw new HttpError(404, 'not_found', 'Not found.');
        }
        $route = array_slice($segments, 1);
        $id = $route[1] ?? '';

        return match (true) {
            $route === ['health'] => $this->expect($request, 'GET', $this->health(...)),
            $route === ['previews'] => $this->expect($request, 'POST', fn (): Response => $this->createPreview($request)),
            count($route) === 2 && $route[0] === 'previews' => $this->expect($request, 'GET', fn (): Response => Response::json(200, $this->meta($id))),
            count($route) === 3 && $route[0] === 'previews' => match ($route[2]) {
                'rows' => $this->expect($request, 'GET', fn (): Response => $this->rows($request, $id)),
                'removals' => $this->expect($request, 'GET', fn (): Response => $this->removals($request, $id)),
                'rejects.csv' => $this->expect($request, 'GET', fn (): Response => $this->rejects($id)),
                'apply' => $this->expect($request, 'POST', fn (): Response => $this->apply($id)),
                default => throw new HttpError(404, 'not_found', 'Not found.'),
            },
            default => throw new HttpError(404, 'not_found', 'Not found.'),
        };
    }

    /** @param \Closure(): Response $handler */
    private function expect(Request $request, string $method, \Closure $handler): Response
    {
        if ($request->method !== $method) {
            throw new HttpError(405, 'method_not_allowed', sprintf('Use %s for this endpoint.', $method));
        }

        return $handler();
    }

    private function health(): Response
    {
        return Response::json(200, ['status' => 'ok', 'revision' => $this->services()->importService()->currentRevision()]);
    }

    private function createPreview(Request $request): Response
    {
        if ($request->bodyTooLarge) {
            throw new HttpError(413, 'file_too_large', sprintf('The upload is larger than the server allows (%s).', ini_get('post_max_size')));
        }
        $upload = $request->files['file'] ?? throw new HttpError(400, 'file_required', 'Upload a CSV file in the "file" field.');
        match ($upload->error) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => throw new HttpError(413, 'file_too_large', sprintf(
                'The file is larger than the server allows (%s).',
                ini_get('upload_max_filesize'),
            )),
            UPLOAD_ERR_NO_FILE => throw new HttpError(400, 'file_required', 'Upload a CSV file in the "file" field.'),
            default => throw new HttpError(500, 'upload_failed', sprintf('The upload failed (PHP upload error %d).', $upload->error)),
        };

        $store = $this->store();
        $id = $store->create();
        try {
            if (!$upload->moveTo($store->path($id, PreviewStore::SOURCE))) {
                throw new HttpError(500, 'upload_failed', 'The uploaded file could not be stored.');
            }
            $report = $this->writePreview($id);
        } catch (\Throwable $e) {
            $store->delete($id);
            throw $e;
        }

        $meta = [
            'id' => $id,
            'file_name' => $upload->clientName,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'preview' => $report,
            'apply' => null,
        ];
        $store->writeMeta($id, $meta);

        return Response::json(201, $meta);
    }

    /** @return array<string, mixed> */
    private function writePreview(string $id): array
    {
        $store = $this->store();
        $rows = fopen($store->path($id, PreviewStore::ROWS), 'wb');
        $removals = fopen($store->path($id, PreviewStore::REMOVALS), 'wb');
        $rejects = fopen($store->path($id, PreviewStore::REJECTS), 'wb');
        if ($rows === false || $removals === false || $rejects === false) {
            throw new \RuntimeException('Preview files could not be created.');
        }
        try {
            $listener = new Fanout(new JsonLinesWriter($rows, $removals), new RejectsCsvWriter($rejects));

            return $this->services()->importService()->preview($store->path($id, PreviewStore::SOURCE), $listener)->toArray();
        } finally {
            fclose($rows);
            fclose($removals);
            fclose($rejects);
        }
    }

    private function apply(string $id): Response
    {
        $meta = $this->meta($id);
        if ($meta['apply'] !== null) {
            throw new HttpError(409, 'already_applied', 'This preview has already been applied; upload the file again to re-import it.');
        }

        $report = $this->services()->importService()->apply(
            $this->store()->path($id, PreviewStore::SOURCE),
            new Fanout(),
            (int) $meta['preview']['revision_after'],
            (string) $meta['file_name'],
        );

        $meta['apply'] = $report->toArray() + ['applied_at' => gmdate('Y-m-d\TH:i:s\Z')];
        $this->store()->writeMeta($id, $meta);

        return Response::json(200, $meta);
    }

    private function rows(Request $request, string $id): Response
    {
        $this->meta($id);
        $action = $this->enumFilter($request->query('action'), array_column(Action::cases(), 'value'), 'action');
        $reason = $this->enumFilter($request->query('reason'), array_column(Reason::cases(), 'value'), 'reason');
        [$offset, $limit] = $this->page($request);

        $matches = function (string $line) use ($action, $reason): bool {
            if ($action === null && $reason === null) {
                return true;
            }
            preg_match(self::ROW_PREFIX, $line, $m);

            return ($action === null || ($m[1] ?? null) === $action) && ($reason === null || ($m[2] ?? null) === $reason);
        };

        return Response::json(200, $this->pageOfLines($this->store()->path($id, PreviewStore::ROWS), $matches, $offset, $limit));
    }

    private function removals(Request $request, string $id): Response
    {
        $this->meta($id);
        [$offset, $limit] = $this->page($request);

        return Response::json(200, $this->pageOfLines(
            $this->store()->path($id, PreviewStore::REMOVALS),
            static fn (string $line): bool => true,
            $offset,
            $limit,
        ));
    }

    private function rejects(string $id): Response
    {
        $meta = $this->meta($id);
        $name = pathinfo((string) $meta['file_name'], PATHINFO_FILENAME);

        return Response::download($this->store()->path($id, PreviewStore::REJECTS), 'text/csv; charset=utf-8', ($name !== '' ? $name : 'import') . '-rejects.csv');
    }

    /**
     * Streams the file once, decoding only the requested page, so memory stays
     * flat however many rows the preview has.
     *
     * @param \Closure(string): bool $matches
     *
     * @return array{total: int, offset: int, limit: int, items: list<mixed>}
     */
    private function pageOfLines(string $path, \Closure $matches, int $offset, int $limit): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Preview data could not be read.');
        }
        $total = 0;
        $items = [];
        try {
            while (($line = fgets($handle)) !== false) {
                if (!$matches($line)) {
                    continue;
                }
                if ($total >= $offset && count($items) < $limit) {
                    $items[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                }
                $total++;
            }
        } finally {
            fclose($handle);
        }

        return ['total' => $total, 'offset' => $offset, 'limit' => $limit, 'items' => $items];
    }

    /** @return array<string, mixed> */
    private function meta(string $id): array
    {
        if (!$this->store()->exists($id)) {
            throw new HttpError(404, 'preview_not_found', 'No preview with that id.');
        }

        return $this->store()->readMeta($id);
    }

    /** @param list<string> $allowed */
    private function enumFilter(?string $value, array $allowed, string $name): ?string
    {
        if ($value !== null && !in_array($value, $allowed, true)) {
            throw new HttpError(400, 'invalid_filter', sprintf('%s must be one of: %s.', $name, implode(', ', $allowed)));
        }

        return $value;
    }

    /** @return array{int, int} */
    private function page(Request $request): array
    {
        $offset = $request->query('offset') ?? '0';
        $limit = $request->query('limit') ?? '100';
        if (!ctype_digit($offset) || !ctype_digit($limit) || (int) $limit < 1 || (int) $limit > self::MAX_PAGE) {
            throw new HttpError(400, 'invalid_page', sprintf('offset must be >= 0 and limit between 1 and %d.', self::MAX_PAGE));
        }

        return [(int) $offset, (int) $limit];
    }

    private function services(): Services
    {
        return $this->services ??= ($this->servicesFactory)();
    }

    private function store(): PreviewStore
    {
        return $this->store ??= new PreviewStore($this->services()->config->storageDir);
    }
}
