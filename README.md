# Enrolment Sync

Loads student information system (SIS) enrolment exports (CSV) into PostgreSQL.
One import core, three ways in: a CLI, an HTTP API with a React UI on top, and an
MCP server for agents.

Every import is **upload → parse → validate → diff preview → apply**. Each row is
classified as `create`, `update`, `unchanged`, `skip` or `conflict` with a reason
code before anything is written, and applying is all-or-nothing.

Design choices and every ambiguity found in the brief are in
[DECISIONS.md](DECISIONS.md). How AI tools were used is in [AI_USAGE.md](AI_USAGE.md).

## Quick start (Docker)

```sh
docker compose up --build
```

This starts:

| Service | URL | What it does |
| --- | --- | --- |
| `web` | http://localhost:5173 | React UI (Vite), proxies `/api` to the API |
| `api` | http://localhost:8080/api/health | PHP 8.4 HTTP API; installs dependencies and creates the schema on start |
| `db`  | `localhost:5432` | PostgreSQL 16 |

If a port is taken, set `WEB_HOST_PORT`, `API_HOST_PORT` or `DB_HOST_PORT` (in the
shell or in `.env`), e.g. `API_HOST_PORT=18080 docker compose up`.

### Web UI

Open http://localhost:5173, choose a CSV and press **Preview**. Nothing is written
yet. The page shows counts per action (click one to filter), the rows with their
reason codes and, for updates, the field-by-field changes. Stored enrolments that
would be deleted are listed separately. **Apply import** writes exactly what was
previewed; if the data changed in the meantime the API refuses (409) and the UI
offers to preview again. **Download rejects.csv** gives every row that was not
imported, with the reason and the original values.

### CLI

Inside the container (the repository is mounted at `/app`, so files must be inside
the repository, e.g. in `sample/` or `var/`):

```sh
docker compose exec -T api php bin/sync create-schema
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv
```

```
php bin/sync import --file <csv> [--dry-run] [--format=json|text] [--rejects=<csv>]
php bin/sync create-schema
```

- `--dry-run` never writes. It works even before `create-schema` has been run
  (it then compares against an empty database).
- `--format=json` prints exactly `{"rows":[{"line":1,"action":"create","reason":"ok"},...]}`
  on stdout, streamed, nothing else. The summary goes to stderr.
- `--format=text` (default) prints one line per row with the detail, then
  the stored enrolments that would be deleted.
- `--rejects=<csv>` also writes the rows that were not imported.
- Exit codes: `0` success (rows may still have been rejected), `1` the import
  failed and nothing was changed, `2` invalid arguments.

### HTTP API

| Method and path | |
| --- | --- |
| `GET /api/health` | `{"status":"ok","revision":N}` |
| `POST /api/previews` | multipart field `file`; validates, classifies and stores the preview (201) |
| `GET /api/previews/{id}` | the preview report, and the apply result once applied |
| `GET /api/previews/{id}/rows?action=&reason=&offset=&limit=` | classified rows, filtered and paged (limit ≤ 500) |
| `GET /api/previews/{id}/removals?offset=&limit=` | stored enrolments the file no longer contains |
| `GET /api/previews/{id}/rejects.csv` | rows that were not imported, with reasons |
| `POST /api/previews/{id}/apply` | applies the stored file; 409 if the data changed since the preview or it was already applied |

Errors are `{"error":{"code":"...","message":"..."}}` with a matching status
(400, 404, 405, 409, 413, 422, 503).

### MCP server (optional extra)

`bin/mcp` speaks MCP over stdio with two tools:

- `preview_import {file, max_rows?}` classifies the file without writing and
  returns the counts, the rows needing attention, the deletions and a token.
- `apply_import {file, token}` refuses to run without a token from
  `preview_import` for the same file content. Tokens are single-use, expire after
  15 minutes and are refused if the database changed since the preview.

Example client configuration:

```json
{
  "mcpServers": {
    "enrolment-sync": {
      "command": "docker",
      "args": ["compose", "-f", "/absolute/path/to/docker-compose.yml", "exec", "-T", "api", "php", "bin/mcp"]
    }
  }
}
```

## Running on the host

Requires PHP 8.4 with `pdo_pgsql`, `intl` and `mbstring`, Composer, Node 22+ and a
PostgreSQL 16 database (e.g. `docker compose up db`).

```sh
cp .env.example .env          # then adjust; real environment variables override it
composer install
php bin/sync create-schema
php -d memory_limit=128M -d upload_max_filesize=64M -d post_max_size=68M \
    -S 127.0.0.1:8080 -t public public/index.php
cd web && npm install && npm run dev   # http://localhost:5173
```

## Tests

```sh
composer test         # unit + integration (about 2 s)
composer test:slow    # 200,000 messy rows through the real binary under memory_limit=128M (about 40 s)
docker compose exec -T api vendor/bin/phpunit   # same, inside the container
cd web && npm run build && npm run lint         # type-check (strict) and lint the UI
```

Integration tests use a separate database (`TEST_DB_NAME`, default `sync_test`),
create it if needed and wipe it before every test. They refuse to run if it has
the same name as `DB_NAME`, and are skipped if PostgreSQL is unreachable.

What the tests cover, briefly: the exact JSON contract for the sample; every
reason code and their precedence; DST gaps and overlaps; CSV dialects (BOM,
UTF-16, CRLF, `;`, quoted newlines, Windows-1252); dry runs and previews never
writing; re-importing changing nothing; older data never overwriting newer;
deletions; a preview refused after the data changed; a concurrent import waiting
for the lock and then failing without writing; a failed apply rolling back
completely; the HTTP API; the MCP token rules; and the 200,000 row memory limit.

## Configuration

All settings are environment variables; on the host they can also come from `.env`.

| Variable | Default | |
| --- | --- | --- |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | port `5432`; others required | PostgreSQL connection |
| `TEST_DB_NAME` | `sync_test` | database the integration tests wipe |
| `SOURCE_TIMEZONE` | `Pacific/Auckland` | time zone of the timestamps in the files |
| `IMPORT_LOCK_TIMEOUT_MS` | `30000` | how long an import waits for another one before failing |
| `IMPORT_CHUNK_SIZE` | `1000` | rows per database round trip |
| `STORAGE_DIR` | `var/imports` | where the API keeps uploads and previews |
| `MCP_TOKEN_SECRET` | random per process | HMAC key for MCP preview tokens |
| `DB_HOST_PORT`, `API_HOST_PORT`, `WEB_HOST_PORT` | `5432`, `8080`, `5173` | ports docker compose publishes |

## Layout

```
bin/sync, bin/mcp        entry points
public/index.php         HTTP entry point
src/Csv                  streaming CSV reader (dialects, encodings, header mapping)
src/Import               the core: validation, normalisation, planning, applying
src/Db                   connection, schema, enrolment store
src/Output               plan listeners: JSON contract, text, rejects CSV, JSON lines
src/Cli, src/Http, src/Mcp   thin adapters over the core
src/Storage              on-disk previews for the API
web/                     React + TypeScript UI
docker/                  PHP image (pdo_pgsql, intl, 128M)
tests/                   PHPUnit unit and integration tests
```

## Performance

On a laptop, a messy 200,000 row file: dry run about 9 s, import about 12 s,
peak PHP memory about 30 MB (limit 128 MB). The file is streamed twice; the only
per-row state kept is one integer per (email, course) key.
