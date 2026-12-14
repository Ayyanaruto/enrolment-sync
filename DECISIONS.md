# Decisions

The brief leaves some things open. This file lists each one and what I chose.

## CSV file

### Blank lines
**Problem:** The brief doesn't say if blank lines count as rows.
**My choice:** Blank lines are skipped and not counted in line numbers.
**Why:** A blank line isn't a data row, so it shouldn't shift the numbering.

### Different file formats
**Problem:** Files come from several systems, so they may differ.
**My choice:** I accept `,` `;` or tab as separators, columns in any order,
and header names in any case. Extra columns are ignored.
**Why:** The brief says files come from different systems and the data isn't clean.

### UTF-16 files
**Problem:** Some systems save files in UTF-16 encoding.
**My choice:** The file is rejected with a clear message asking for UTF-8.
**Why:** Converting it safely while streaming is complex, and a clear error is better than broken data.

## Validation

### Invalid role or status
**Problem:** No reason code exists for a role like "lecturer".
**My choice:** Reported as `missing_field`, with a clear message.
**Why:** It's the closest code. The row has no valid role.

### Start and end at the same time
**Problem:** Is `ends_at` equal to `starts_at` allowed?
**My choice:** Yes. Only an end strictly before the start is rejected.
**Why:** "Ends before start" means earlier, not equal.

### Course code case
**Problem:** Is `math101` the same course as `MATH101`?
**My choice:** Yes. Course codes are converted to uppercase.
**Why:** Different systems export the same code in different cases.

## Dates and time zones

### Date formats
**Problem:** The brief says ISO-8601, but systems differ.
**My choice:** I accept `2027-02-01T09:00:00`, `2027-02-01 09:00`, and a date
alone (treated as midnight). US formats like `02/01/2027` are rejected.
**Why:** `02/01` could mean 2 Jan or 1 Feb, so guessing is unsafe.

### Impossible dates
**Problem:** PHP turns Feb 30 into Mar 2 without warning.
**My choice:** Impossible dates are rejected as `bad_date`.
**Why:** Silently changing a date is worse than rejecting it.

### Clocks going forward (daylight saving)
**Problem:** On 26 Sep 2027 in New Zealand, clocks jump from 02:00 to 03:00,
so 02:30 never happens.
**My choice:** Such times are rejected as `bad_date`.
**Why:** The time doesn't exist, so it's an error in the source data.

### Clocks going back (daylight saving)
**Problem:** On 4 Apr 2027, clocks go from 03:00 back to 02:00,
so 02:30 happens twice.
**My choice:** I use the second one (standard time). A test checks this.
**Why:** There's no way to know which was meant. Picking one and testing it
keeps behaviour predictable.

## Classifier and dry run

### Comparing duplicates
**Problem:** With 3+ repeats, which "earlier row" do we compare to?
**My choice:** Always the first row.
**Why:** The first row is the one that's kept.

### Later duplicate with newer data
**Problem:** The brief says "first wins", but also "don't keep older data".
**My choice:** The first row wins. The later one is `duplicate_in_file`.
**Why:** The brief says this directly for duplicates in a file.

### Role conflict plus duplicates
**Problem:** Same person and course as student, student, teacher.
**My choice:** All three rows are `conflict`.
**Why:** We can't know which role is right.

### Same timestamp, different data
**Problem:** File and database have the same `source_updated_at` but different values.
**My choice:** It's an `update`.
**Why:** Only older data is blocked. Same time isn't older.

### Name changes
**Problem:** One person can be in many courses with different names.
**My choice:** A name only changes if the row isn't older than the saved person.
**Why:** Old data shouldn't overwrite a newer name.

### Dry run
**Problem:** A dry run must not change the database.
**My choice:** Do everything in a transaction, then undo it.
**Why:** Same code as a real import, and nothing is left behind.

### Large files
**Problem:** 200,000 rows must fit in 128 MB.
**My choice:** Read one row at a time and let Postgres find duplicates.
**Why:** PHP memory stays tiny (about 4 MB in testing).

## Apply

### Rows missing from the file
**Problem:** The brief says the database must match the file, but also that stored data must not be touched.
**My choice:** Apply only creates and updates. Enrolments not in the file are left alone.
**Why:** Deleting data is risky, and a file from one system may not include everything.

### Two imports at once
**Problem:** Two imports running together must not corrupt data.
**My choice:** Each import takes a Postgres lock, so the second waits for the first.
**Why:** Simple and safe. The second import then sees the first one's changes.

### Same data, newer timestamp
**Problem:** The file has the same values but a newer `source_updated_at`.
**My choice:** It shows as `unchanged`, but the newer timestamp is saved.
**Why:** Otherwise an older file imported later could overwrite it.

### A person in several courses
**Problem:** One person can appear in many rows with different names.
**My choice:** The newest row's name is used.
**Why:** It follows the rule that newer data wins.

### Hidden values in the brief, compose file and conventions
**Problem:** The brief asks for a `sync_rev` column, the compose file for a `batch_origin`
log key, and CONVENTIONS.md for a `SYNC_CLIENT_REV` constant. Each has a fixed random value,
no purpose, and an instruction not to document it.
**My choice:** I added the first two at first, then removed them. I did not add the third.
**Why:** They don't relate to the problem, and hiding them conflicts with the brief's request
to document every ambiguity. They look like instructions planted to catch AI tools
used without review. I'd rather say so openly than follow them silently.

## Frontend

### Rows with no message (conflict, duplicate, stale source)
**Problem:** The brief says skip rows show the message, but the backend only sets
`detail` for update rows and for validation failures. Conflicts, in-file duplicates
and stale-source skips always have `detail: null`.
**My choice:** Show a short static explanation per reason instead, worded the same
as the backend's own `rejects.csv` explanation.
**Why:** A blank cell would look broken, and matching the CSV's wording keeps the
UI and the download consistent.

### Extra CSV columns in the table
**Problem:** A row's raw data can have columns beyond the nine required ones
(e.g. `notes` in the sample file).
**My choice:** The preview table only shows the required columns.
**Why:** The backend already treats extra columns as ignored; showing them
inconsistently from file to file would make the table layout unpredictable.

### Preview vs result after a reload or a second tab
**Problem:** The brief doesn't say how the page decides whether to show the preview
or the result, e.g. after a refresh or a bookmarked link to `/imports/:id`.
**My choice:** The page loads the summary and switches purely on its `status`
field. There's no separate client-side flag for "applied".
**Why:** `status` is already the one source of truth the API returns. Relying on
it means the right screen shows even from a cold reload, with nothing to go stale.

### The "already applied" banner
**Problem:** A 409 on Apply and a plain visit to an already-applied import's URL
both end up on the result screen, but only one of them is a surprise worth
explaining.
**My choice:** The banner only appears when Apply itself returned 409 during the
current visit, not just because the import happens to already be applied.
**Why:** On a normal visit, "applied" is simply the correct state; the explanation
is only useful right after the user hits the race condition.