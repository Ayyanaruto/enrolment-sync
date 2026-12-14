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