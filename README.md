# Enrolment Sync

Imports student enrolments from a CSV file into PostgreSQL.
The same import core is used by a web UI, a command-line tool and an HTTP API.

**Flow:** Upload → Parse → Validate → Diff preview → Apply

Every row is classified before anything is written:

| Action | Meaning |
|---|---|
| `create` | New enrolment |
| `update` | Existing enrolment, some values change (the preview shows old → new) |
| `unchanged` | Already stored exactly like this |
| `skip` | Invalid, duplicate, or older than what is stored |
| `conflict` | Same person and course with different roles in the file |

Each row also has a reason code: `ok`, `invalid_email`, `missing_field`, `bad_date`,
`ends_before_start`, `role_conflict_in_file`, `stale_source`, `duplicate_in_file`.

See [DECISIONS.md](DECISIONS.md) for how unclear parts of the brief were handled,
and [AI_USAGE.md](AI_USAGE.md) for how AI tools were used.

## How it works

```
Web UI (React) ──▶ HTTP API ──┐
CLI (bin/sync) ───────────────┼──▶ Import core ──▶ PostgreSQL
                              │    read → validate → classify → apply
```

- The CSV is read **one row at a time**, so memory stays flat for any file size
  (a 200,000-row file peaks at about 4 MB of PHP memory).
- Valid rows are loaded into a staging table, and **duplicates and conflicts are found in SQL**.
- Apply runs in **one transaction with a Postgres lock**, so two imports at the same time
  wait for each other, and a failed import writes nothing.
- Writes only happen when the file has newer or different data, so
  **importing the same file twice changes nothing**.
- Data in the database that is not in the file is **left untouched**.

## Requirements

- Docker and Docker Compose

To run without Docker: PHP 8.4 (with `pdo_pgsql`, `intl`, `mbstring`), Composer,
PostgreSQL 16 and Node 22.

## Setup

```bash
cp .env.example .env      # optional: change ports or credentials
docker compose up --build
```

This starts:

| Service | URL |
|---|---|
| Web UI | http://localhost:5173 |
| API | http://localhost:8080 |
| PostgreSQL | localhost:5432 |

The database schema is created automatically when the API starts.

## Web UI

Open http://localhost:5173, then:

1. Upload a CSV file.
2. Review the preview. Filter by action and reason. Updates show which fields change.
3. Click **Apply**.
4. See the result and download `rejects.csv` with the rows that need fixing.

## CLI

Run commands inside the API container:

```bash
docker compose exec api php bin/sync create-schema
docker compose exec api php bin/sync import --file tests/fixtures/sample.csv --dry-run
docker compose exec api php bin/sync import --file tests/fixtures/sample.csv --dry-run --format=json
docker compose exec api php bin/sync import --file tests/fixtures/sample.csv
```

| Option | Meaning |
|---|---|
| `--file <csv>` | Path to the CSV file (required) |
| `--dry-run` | Show what would happen. The database is not changed |
| `--format=text` | Human-readable rows and a summary (default) |
| `--format=json` | `{"rows":[{"line":1,"action":"create","reason":"ok"}, ...]}` |

`line` is the 1-based data row (the header is not counted).
In JSON mode, stdout contains only the JSON. Errors go to stderr.

Exit codes: `0` success, `1` failure (bad file, database error), `2` invalid arguments.

## HTTP API

| Method | Path | Description |
|---|---|---|
| `POST` | `/imports` | Upload a CSV (multipart field `file`). Builds the preview. Returns `201` |
| `GET` | `/imports/{id}` | Summary: status and counts |
| `GET` | `/imports/{id}/rows` | Preview rows. Query: `action`, `reason`, `after`, `limit` |
| `POST` | `/imports/{id}/apply` | Apply a previewed import. `409` if already applied |
| `GET` | `/imports/{id}/rejects.csv` | Rows that were skipped or in conflict, with the reason |
| `GET` | `/health` | Health check |

Errors are JSON: `{"error": "message"}` with status `400`, `404`, `409`, `422` or `503`.

Example:

```bash
curl -F file=@backend/tests/fixtures/sample.csv http://localhost:8080/imports
```

## Tests

Backend unit and integration tests (integration tests need the database running):

```bash
docker compose exec api vendor/bin/phpunit
docker compose exec api vendor/bin/phpunit --testsuite unit
docker compose exec api vendor/bin/phpunit --testsuite integration
```

What they cover:

- CSV reading: BOM, `;` and tab separators, header order and case, Windows encoding, quoted line breaks
- Validation: every reason code, the order of checks, New Zealand daylight-saving edge cases
- The exact JSON dry-run output for the sample file (golden file)
- Dry run writes nothing
- Duplicates, stale rows and role conflicts
- Importing the same file twice changes nothing
- Older data never overwrites newer data
- Two imports running at the same time
- The HTTP API, including error responses

Frontend tests:

```bash
docker compose exec web npm test
```

To check the 200,000-row memory limit:

```bash
docker compose exec api php -d memory_limit=128M bin/sync import --file <200k-row file> --dry-run --format=json > /dev/null
```

## Configuration

All settings are environment variables. Defaults match `docker-compose.yml`.

| Variable | Default | Used by |
|---|---|---|
| `DB_HOST` | `127.0.0.1` (`db` in Docker) | API, CLI |
| `DB_PORT` | `5432` | API, CLI |
| `DB_NAME` | `sync` | API, CLI, database |
| `DB_USER` | `sync` | API, CLI, database |
| `DB_PASSWORD` | `sync` | API, CLI, database |
| `INSTITUTION_TIMEZONE` | `Pacific/Auckland` | Time zone of the dates in the CSV |
| `UPLOAD_DIR` | `backend/var/uploads` | Where uploaded files are kept |
| `IMPORT_LOG_PATH` | `backend/var/log/import.log` | JSON import log |
| `API_PORT` | `8080` | Docker port for the API |
| `WEB_PORT` | `5173` | Docker port for the UI |
| `API_URL` | `http://api:8080` | Where the UI's dev server sends `/api` requests |
| `PHP_CLI_SERVER_WORKERS` | `4` | Parallel requests for the PHP server |

## Project structure

```
backend/
  bin/sync                 CLI entry point
  public/index.php         HTTP API entry point
  migrations/              Database schema
  src/Core/                Import core shared by CLI and API
    Csv/                   Streaming CSV reader
    Validation/            Normaliser and validator
    Classification/        Staging and SQL classification
    Apply/                 Writes to the database
    ImportService.php      Entry point to the core
  src/Cli/                 CLI commands
  src/Http/                HTTP API
  tests/                   Unit and integration tests, fixtures
web/                       React + TypeScript UI (Vite)
```