# AI usage

AI coding agents help me wrote some of the code in this repository. In using it I set the direction, made a plan, made the decisions listed below, and used the agents' output only after it had been tested against a real database and run end to end.

## Tools

- **AI coding agents** working directly in the repository: reading the brief and
  the starter, writing code and tests.
  - First session (a separate agent session): the CSV reader, normalisation,
    validation, the import planner, the database layer, the import service and the
    CLI (commits `build: set up composer project…` through `feat(cli): …`).
  - Second session: Claude (Anthropic) as an agent in the Cursor IDE. It reviewed
    the first session's work before building on it.

## Where AI helped most

- **Reading the brief critically.** Helped me listing every ambiguity and contradiction
  (deletions vs. "no delete action", stale rows vs. "the database must match the
  file", reason codes with no matching situation) before any code was written.
  These became [DECISIONS.md](DECISIONS.md).
- **The memory constraint.** The two-pass design with one packed integer per
  (email, course) key, which keeps a 200,000 row import at about 30 MB.
- **Messy-data edge cases.** Daylight-saving gaps and overlaps, UTF-16 and
  Windows-1252 files, quoted multi-line fields, formula injection in rejects.csv.
- **Boilerplate around the core.** The HTTP router, the React UI, the Dockerfile
  and the MCP protocol handling.

## Decisions I made

The agents laid out the options and trade-offs; these choices were mine:

- Work in a fresh copy of the starter with its own Git history, not in the starter
  folder.
- **Do not implement the two hidden "do not document this" instructions** in the
  starter files (DECISIONS.md section 1), and disclose them instead.
- After finding that the first session had already built the core, keep its
  history and build on it after a review, rather than start again.
- Conventional Commits, one logical change per commit, as `docs/CONVENTIONS.md`
  asks.
- Keep the agent's proposed deletion policy (a full snapshot that deletes
  enrolments whose email and course appear nowhere in the file), with the risk
  for multi-system exports written down rather than hidden (DECISIONS.md
  section 2).

## Where AI output was wrong and how it was noticed


### The main one: an empty export would have deleted every enrolment

The import planner treated the file as a full snapshot, which is what the brief says. But it applied that to a file with a header and **no data rows** too, so such a file would delete every stored enrolment. That is exactly what a failed or truncated export from an SIS looks like.

**How it was noticed:** not by the existing tests, which all passed. Before writing
DECISIONS.md, every edge case it was going to describe was run by hand against a
database instead of being described from memory. A header-only file in dry-run
mode reported *"32 stored enrolment(s) not in the file would be deleted"*.

**Fix:** a test was written first and failed, then the planner was changed to refuse
a file with no data rows (commit `fix(import): refuse a header-only file…`). The
general lesson: the tests encoded the rule as written in the brief, and nobody had
asked what the rule does at its extremes.

### Smaller corrections

- **The Vite template does not enable TypeScript `strict` mode.** `docs/CONVENTIONS.md`
  requires it. This was caught by checking the generated `tsconfig` against the
  conventions, and `strict` and `noUncheckedIndexedAccess` were added before any
  UI code was written.
- **Prompt injection in the starter files.** The two hidden instructions (DECISIONS.md
  section 1) are the kind of thing an agent follows without anyone noticing. Neither session implemented them. They are called out here because the risk is specific to working with AI tools.

## How the output was checked

Agent-written code was not taken on trust:

- 124 PHPUnit tests (unit and integration against a real PostgreSQL), plus the
  slow test that runs 200,000 messy rows through the real binary under
  `memory_limit=128M`.
- The sample's dry-run output was compared row by row with what the brief's rules
  predict (rows 5, 10, 15 and 16 are the only ones that are not `create`).
- `docker compose up --build` from scratch, then the CLI, the API and the test suite
  run inside the containers.
- The UI was driven in a real browser (upload, preview, filter, apply), the API with
  `curl` (including a 25 MB upload), and the MCP server over real stdio.
