# AI usage

I used Claude (chat) for the backend plan to use Claude Code for the React UI.
I reviewed every file before committing it and can explain each part.

## Where AI helped

### Learning PHP
I had never written PHP before this challenge. I used AI to map PHP ideas to ones I already know
from Go and TypeScript: Composer is like npm, PDO is like `database/sql`, generators (`yield`)
are like iterators, and `readonly` classes are like structs. I asked it to explain files line by line
until I understood them.

### Planning the design
AI helped me plan the architecture: one shared import core used by the CLI and the API,
I made the final decisions, including letting Postgres find duplicates with SQL so PHP memory stays small and
leaving rows that are not in the file untouched.

### Writing code and tests

I used AI extensively throughout the development process as a coding assistant. We worked iteratively, with AI helping generate code, suggestions, and explanations, which I reviewed, refined, and validated at each step.
I took primary ownership of the implementation. I personally wrote most of the core PHP components, including the CSV reader, normaliser, validator, classifier SQL, apply logic, and HTTP API.
For the frontend, I used AI to generate the TypeScript and React code. Although AI wrote the frontend code, I maintained ownership of the implementation by reviewing and understanding the generated code, validating its behaviour, and ensuring it met the requirements. My understanding of TypeScript and React allowed me to do this effectively.
I ran the tests on my machine after each step, verified the changes, and committed the work in small, incremental steps.

### Finding edge cases
AI helped list messy-data cases to handle and test: BOMs, `;` separators, Windows encoding,
uppercase emails, and New Zealand daylight-saving times that don't exist or happen twice.

## Where AI was wrong, and how it was caught

### Main example: a 200,000-row upload hung for minutes
**What went wrong:** The command-line dry run handled 200,000 rows in about 12 seconds,
so the AI's code looked fine. But uploading the same file through the API hung for minutes.

**How it was noticed:** It only showed up when testing at full size through the API,
after a few small imports had already run. The database showed the role-conflict query
had been running for over 3 minutes.

**Why:** Postgres chooses how to run a query from saved statistics about each table.
The rows loaded during the import were not in those statistics yet. Earlier, the table had
never been analysed, so Postgres used safe defaults and the CLI run was fast. After a few small
imports, Postgres "knew" the table was tiny and picked a plan that compares every row with
every other row: 200,000 × 200,000.

**Fix:** Run `ANALYZE import_rows` after loading the rows and before classifying them.
The same upload now takes about 11 seconds.

**What I learned:** A fast first test can hide a problem. Testing at full size in a realistic state matters.

### Other mistakes caught by tests
- **Names with tabs:** `"van der\tBerg"` became `van derBerg`. The cleaner removed control
  characters (a tab is one) before turning whitespace into spaces. Swapped the two steps.
- **Test helper name:** a helper was called `count()`, which clashes with PHPUnit's own
  `count()` method and would cause a fatal error. Renamed it to `rowCount()`.
- **JSON key order:** a test compared JSON from Postgres with `assertSame`, but Postgres's
  `jsonb` changes key order. Switched to `assertEquals`, which compares contents only.
- **Empty rejects file:** downloading rejects.csv when there were no rejected rows wrote
  an error message into the CSV. Caused by reusing a PHP generator in a way PHP doesn't allow.
- **Upload while the database is down:** the uploaded file was left on disk. Now the API
  connects to the database before saving the file.
- **Error messages showed server paths:** "File is empty" showed the internal upload path.
  It now shows the user's own file name.
- **API routing in Docker:** with `php -S -t public`, the built-in server treated
  `/rejects.csv` as a static file and returned 404. Fixed by using `public/index.php` as the router.

## How I checked AI output
- Ran the tests after every step (79 tests at the end of the backend).
- Compared the dry-run JSON for the sample file with the expected output, character by character.
- Tested 200,000 rows with `memory_limit=128M` (peak PHP memory about 4 MB).
- Ran two imports at the same time to check the lock.
- Asked "why?" about any line I didn't understand before committing it.