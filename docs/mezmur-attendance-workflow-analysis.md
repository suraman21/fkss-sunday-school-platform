# The Mezmur Department Attendance Workflow — End-to-End Technical Analysis

**Repository:** `suraman21/fkss-sunday-school-platform`
**Branch analysed:** `arena/51d60384-fkss-sunday-school-platform` @ `e2f373f8` (= `main`)
**Method:** static source archaeology (read-only; no code changed)
**Date:** 2026-12-02

---

## 0. Method, evidence standard, and what this document cannot claim

### 0.1 How the analysis was performed

Every claim below is traced to a named file and symbol at the commit above. Nothing
was executed: this sandbox has **no PHP binary and no MySQL server**, and `apt-get` is
blocked. Therefore:

- **No query was run.** Every SQL statement quoted was read from source, not observed.
- **No endpoint was called.** Request/response shapes are read from the controller code.
- **No migration was applied.** Table shapes are read from `sql/*.sql` and the
  `MezmurSchemaReconciler` column contract.

What *was* verified mechanically in this session: a static include-closure walk over
`MezmurAttendanceService`'s `require_once` graph (§12.3), file/symbol existence, and
call-site enumeration by grep.

### 0.2 Evidence tiers used throughout

| Tag | Meaning |
|---|---|
| **[CODE]** | Read directly from source in this repository. Highest confidence. |
| **[SCHEMA]** | Read from a `sql/*.sql` migration file. Asserts intent + DDL, not that production has run it. |
| **[COMMENT]** | A design rationale stated in a source comment. Valuable, but it is a claim by the author, not a proof of runtime behaviour. |
| **[DERIVED]** | My inference from code structure. Flagged because it is not directly stated anywhere. |
| **[UNKNOWN]** | Cannot be determined from the repository alone. Listed explicitly rather than guessed. |

### 0.3 Scope boundary — what "Mezmur attendance" is *not*

Three other attendance systems exist in this codebase and are deliberately **not**
the subject of this document. They are named here so the reader does not conflate them:

- **Education / class attendance** — `attendance` table, `class_id + attendance_date`,
  `AttendanceRecordService`, `LessonAttendanceService`, `attendance_sessions`
  (sql/076). The template the Mezmur packet workflow was cloned *from*.
- **HR attendance** — `HrAttendanceService`, `sql/026_hr_attendance.sql`.
  **Retired 2026-10-07** for new takers but still serving existing accounts
  (`DeptTakerService::create()` refuses `ROLE_HR_TAKER`).
- **`wbws_groups`** — an unrelated small-group feature. Not a section system.

The Mezmur dataset is `mezmur_attendance` + `mezmur_days` + `mezmur_submissions`,
and it is **never merged** with `attendance` for recording or reporting-as-one
(`sql/027_attendance_rollup.sql` header, explicit).

---

## 1. Executive summary — the workflow in one page

Mezmur attendance is a **date × section** matrix, not a session log. For a given
calendar day there are up to three "sheets" — one per section (ህጻናት / ማዕከላዊያን / ወጣቶች) —
and each sheet is an **independent submission packet** with its own lock, its own
reviewer decision, and its own audit trail.

```
                        ┌──────────────────────────────────────────────┐
   members              │  SECTION RESOLUTION (derived, never stored)   │
   (current_section,    │  MemberCategory::sqlSectionExpr()            │
    age_group)  ───────►│  alias-map CASE → canonical Amharic name     │
                        └───────────────────┬──────────────────────────┘
                                            │
              ┌─────────────────────────────┼─────────────────────────────┐
              ▼                             ▼                             ▼
        ህጻናት (A)                      ማዕከላዊያን (B)                   ወጣቶች (C)
        packet                        packet                         packet
     (date × section)              (date × section)               (date × section)
              │                             │                             │
   ┌──────────┴──────────┐                  │                             │
   ▼                     ▼                  ▼                             ▼
 MOBILE TAKER       WEB (read-only)    ... same three states per sheet ...
   marks P/L/A/E      view sheet
   autosaves draft
        │
        ▼  Submit ─────────────────────────────────────────────────┐
   packet.status = 'submitted'   ← taker loses the editing key      │
        │                                                           │
        ▼                                                           │
   MEZMUR DEPT INBOX (web, frontend/js/mezmur.js §review inbox)     │
        │                                                           │
        ├── Approve  → 'approved'  ← terminal-good; counts in risk  │
        ├── Reject   → 'rejected'  ← reason ≥3 chars; stops counting│
        └── Return   → 'revision_needed' ← taker regains the key ───┘
```

**The three-sentence version:**

1. A member's **section is computed at read time** from `members.current_section`
   through a big alias `CASE`, falling back to `members.age_group`. It is stored
   nowhere as a section.
2. A taker **opens one section for one date**, marks every member, and saves. Autosave
   persists a *partial* draft by upsert; **Submit** requires the sheet to be *complete*
   and replaces the section's marks wholesale inside one transaction with the packet row.
3. The department **reviews that one packet**. Approve locks it; Return hands the key
   back; the risk/warning engine only ever counts `submitted` and `approved` packets.

**The five properties that matter most operationally:**

| # | Property | Where proven |
|---|---|---|
| 1 | Sections are **derived**, never a stored column — one canonicalisation function for PHP and SQL | `MemberCategory::sqlSectionExpr` [CODE] |
| 2 | Sections are **independent per date** — submitting ህጻናት does not lock ማዕከላዊያን on the same day | `tests/smoke/mezmur_same_day_sections.php` [CODE] |
| 3 | There is **one packet per (date, section)**, enforced by a UNIQUE key | `sql/024` [SCHEMA] |
| 4 | Writer and reviewer are **different roles** by design (maker–checker) | `REVIEW_ROLES` vs `WRITE_OVERRIDE_ROLES` [CODE] |
| 5 | A section move **never rewrites the member code or the QR**, and past marks stay with the old section | `MemberSectionChangeService` header + `sql/108` [CODE][SCHEMA] |

---

## 2. The data model

### 2.1 Table inventory (all tables the workflow touches)

| Table | Purpose | Key constraints | Migration |
|---|---|---|---|
| `members` | Roster source of truth. `current_section`, `age_group`, `status` are read on every sheet build. | `id` PK | pre-existing |
| `mezmur_days` | One row per attendance **date**; holds `program_type`, `title`, `notes`, `created_by`. | **UNIQUE(`attendance_date`)** | `sql/023` |
| `mezmur_attendance` | One mark per **member per date**. | **UNIQUE(`attendance_date`,`member_id`)**, `KEY(attendance_date,status)` | `sql/022` → reshaped by `sql/023` |
| `mezmur_submissions` | One **packet** per **(date, section)**; denormalised counts + review trail. | **UNIQUE(`attendance_date`,`section`)** | `sql/024` |
| `mezmur_attendance_audit` | Append-only audit. **Reused as a general Mezmur audit log**, not attendance-only. | none (append) | `sql/022` |
| `member_section_periods` | Point-in-time section membership; makes attendance history per-section. | `KEY(member_id, started_at)` | `sql/108` |
| `member_department_periods` | Per-department active/inactive periods; **excludes** members from sheets. | — | `sql/071` |
| `attendance_warnings` | Open/closed alert rows (`consecutive`, `low_month`). | `dedupe_key` | `sql/072` |
| `attendance_warning_events` | Per-warning event log. | — | `sql/072` |
| `attendance_submission_events` | Append-only packet state history. | — | `sql/073` |
| `attendance_month_rollup` | Derived per-member per-EC-month cache. | PK(`department`,`member_id`,`ec_year`,`ec_month`) | `sql/074` |
| `attendance_policies` | Per-department thresholds. | `department` | (policy svc) |
| `attendance_rollup` | Per-source per-day per-group analytics cache (Info dept). | — | `sql/027` |

### 2.2 `mezmur_attendance` — the mark table, and how it was reshaped

`sql/022` created it **session-based**:

```sql
-- sql/022_mezmur_attendance.sql  [SCHEMA]
mezmur_attendance(
  session_id  BIGINT UNSIGNED NOT NULL,   -- FK mezmur_sessions, ON DELETE CASCADE
  member_id   INT UNSIGNED NOT NULL,      -- FK members, ON DELETE CASCADE
  status      ENUM('present','late','absent'),
  marked_by   INT UNSIGNED,               -- FK users, ON DELETE SET NULL
  marked_at   TIMESTAMP ... ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY (session_id, member_id)
)
```

`sql/023` **pivoted the whole model to dates**. This is the single most consequential
schema decision in the module:

> *"mezmur attendance is NOT session-driven. One attendance sheet per DATE over the
> whole active roster, grouped by section."* — `sql/023` header [SCHEMA]

What 023 does, in order:

1. Creates `mezmur_days` with `UNIQUE(attendance_date)`.
2. Adds `mezmur_attendance.attendance_date DATE NULL`.
3. Backfills `attendance_date` from `mezmur_sessions.session_date` via the FK.
4. Seeds a `mezmur_days` row for every distinct marked date.
5. **Deduplicates** — because the old uniqueness was per-session and the new one is
   per-date, a member marked twice on one day (two sessions) would violate the new key.
   The dedupe **keeps the newest mark** (`ORDER BY ... marked_at DESC`).
6. Drops the old unique key, adds `UNIQUE(attendance_date, member_id)` and
   `KEY(attendance_date, status)`.
7. Leaves `mezmur_sessions` **intact** — deprecated by app code, nothing dropped.

`sql/024` then makes `session_id` **nullable** so new rows can omit it, widens `status`
to `present|late|absent|excused`, and adds per-member `notes VARCHAR(500)`.

**The net effect:** `session_id` is now a **legacy ghost column**. Every writer in the
current code passes `NULL` explicitly (`MezmurAttendanceService::insertRows`:
`INSERT INTO mezmur_attendance (session_id, attendance_date, ...) VALUES (NULL,?,?,?,?,?)`)
[CODE]. Every reader that touches a date uses `COALESCE(x.attendance_date, s.session_date)`
and keeps a `LEFT JOIN mezmur_sessions` purely to keep pre-023 rows readable
(`AttendanceRiskService::eligibleRows`, `AttendanceMonthRollupService::mezmurSourceSql`,
`ReportRegistry` join `'ma'`) [CODE].

> **Operational consequence [DERIVED]:** `mezmur_sessions` cannot be dropped until every
> pre-023 row has a non-NULL `attendance_date`. `scripts/attendance_rollout_2026.php`
> counts exactly those rows (`WHERE x.attendance_date IS NULL AND (x.session_id IS NULL
> OR NOT EXISTS ...)`) — it is the readiness probe for that eventual cleanup.

### 2.3 `mezmur_submissions` — the packet

```sql
-- sql/024_mezmur_submissions.sql  [SCHEMA]
mezmur_submissions(
  id,
  attendance_date DATE NOT NULL,
  section         VARCHAR(64) NOT NULL,
  taker_id        INT UNSIGNED,
  status          VARCHAR(20) DEFAULT 'draft',
  member_count, present_count, late_count, absent_count, excused_count,  -- denormalised
  submitted_at    DATETIME,
  reviewed_by     INT UNSIGNED,
  reviewed_at     DATETIME,
  review_notes    VARCHAR(500),
  client_op_id    VARCHAR(64),        -- idempotency
  updated_at      TIMESTAMP ... ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY (attendance_date, section)
)
```

Three design points worth calling out:

- **The counts are denormalised.** `present_count` etc. are written by the caller from
  `MezmurSubmissionService::countsFromRecords($records)` — i.e. from the *payload*, not
  recomputed from the table. So the packet row is a snapshot of what the taker claimed,
  which is exactly what a review workflow needs, but it means [DERIVED] a packet's counts
  can disagree with `mezmur_attendance` if a later draft partially rewrites marks. The
  authoritative per-member truth is always the `mezmur_attendance` rows (`rows()` re-reads
  them for the review detail screen — `MezmurSubmissionService::detail()`).
- **`status` is `VARCHAR(20)`, not an ENUM**, in the reconciler's contract
  (`MezmurSchemaReconciler::COLUMNS`), even though `sql/024` used an ENUM. The service
  normalises defensively (`normalizeStatus`) so an unexpected column type cannot 500.
- **`client_op_id` is per-packet, not a receipt.** It records the last idempotency key
  that touched the row. Real replay protection lives in the API middleware
  (`apiIdempotencyBegin`, §9.3).

### 2.4 `member_section_periods` — why attendance history is per-section

This is the table that makes "attendance history must be per-section and separated"
true. Its header states the defect it exists to fix:

> *"`members.current_section` / `members.age_group` are a single mutable value. Every
> section-scoped report resolves the section from that value AT READ TIME, so when a
> member moves from ህጻናት to ማዕከላዊያን their ENTIRE attendance history is re-attributed to
> the new section and the old section's figures silently change."* — `sql/108` [SCHEMA]

Design:
- One row per **contiguous stay** in a section. Half-open interval `[started_at, ended_at)`.
- `ended_at IS NULL` = the current period.
- A member with **no rows** is treated as *"current section, all time"* — this is the
  backward-compatibility rule that lets pre-108 deployments work unchanged.
- `source ∈ {backfill, manual, batch, import, rollout}`.
- Backfill in 108 seeds one open period per active member with a resolvable section,
  using the same alias map as `MemberCategory`.

Convention inherited from `member_department_periods` (sql/071): **half-open**. A mark on
the closing date belongs to the *next* period.

---

## 3. Section resolution — the derived axis

Everything hangs off this. There is no `members.section` column.

### 3.1 The PHP canonicaliser

`MemberCategory` (306 lines) defines the whole vocabulary:

```php
// MemberCategory  [CODE]
LETTER_A = 'A' → '7_13'    → ህጻናት     (Children,     7–13,  max 13)
LETTER_B = 'B' → '14_17'   → ማዕከላዊያን  (Intermediate, 14–17, max 17)
LETTER_C = 'C' → '18_plus' → ወጣቶች     (Youth,        18+,   max null)
```

Groups are checked **in order**, and the first group also takes every younger child —
an explicit owner decision of 2026-10-21 recorded in `SECTION_META`'s docblock: *"all
under-age members go to ህጻናት"*.

`SECTION_ALIASES` is a 30-entry map of every historical spelling seen in production:
`ልጆች`, `children`, `ህፃናት`, `ህጻናት (a)`, `a`, `7_13`, `7-13` → ህጻናት; `ማእከላዊ`, `middle`,
`intermediate`, `b`, `14_17` → ማዕከላዊያን; and notably **`ሰበከላ` → ወጣቶች** (documented as *"a
mistranslation of ወጣቶች"* written by the old education class modal).

`canonicalizeSection($section, $ageGroup)`:
1. Try `normalizeSectionAm($section)` — exact meta name, then alias map (case-insensitive).
2. Else derive from `$ageGroup` via `sectionAm()`.
3. Else fall through to the trimmed input, or **`'—'`** (em-dash sentinel) if empty.

The sentinel matters: `'—'` is the "Unassigned" bucket and is **not a section**. It is
excluded from backfill in sql/108 and rejected by `MezmurSubmissionService::upsert`
(`$section === '—'` → fail) [CODE].

### 3.2 The SQL twin — and its duplication risk

`MemberCategory::sqlSectionExpr($tableAlias, $column, $ageGroupCol, $withSentinel)`
generates a `CASE` expression implementing the *same* alias map in SQL:

```sql
CASE
  WHEN NULLIF(TRIM(`m`.`current_section`),'') IN ('ህጻናት','ህፃናት','ልጆች','children',...,'7_13','7-13') THEN 'ህጻናት'
  WHEN ... THEN 'ማዕከላዊያን'
  WHEN ... THEN 'ወጣቶች'
  WHEN `m`.`age_group` = '7_13'    THEN 'ህጻናት'
  WHEN `m`.`age_group` = '14_17'   THEN 'ማዕከላዊያን'
  WHEN `m`.`age_group` IN ('18_plus','18+') THEN 'ወጣቶች'
  WHEN NULLIF(TRIM(`m`.`current_section`),'') IS NOT NULL
       AND NULLIF(TRIM(`m`.`current_section`),'') NOT IN ('—','–','-') THEN TRIM(`m`.`current_section`)
  ELSE '—'
END
```

Note the ordering: **`current_section` wins over `age_group`** in SQL, but
`canonicalizeSection()` tries the *section argument* first and only falls back to the
age group — a caller passing a bare `age_group` code is handled by the alias map
(`'7_13' => 'ህጻናት'`). The two implementations agree for every input in the alias map,
but they are **two hand-maintained copies of one vocabulary**.

> **Risk [DERIVED]:** adding a new section spelling requires editing *both*
> `SECTION_ALIASES` and the `CASE` in `sqlSectionExpr`, plus the duplicate `CASE` in
> `sql/108`'s backfill. Nothing in the codebase enforces that they stay in sync. This is
> the highest-fragility point in the section system.

### 3.3 The four different ways a section is resolved

This is a subtlety that matters when reading the code, because the same logical question
("which section is this member in?") is answered four different ways depending on context:

| Context | Mechanism | Used by |
|---|---|---|
| **Live sheet / roster** | `sqlSectionExpr` at *read time* on `current_section`/`age_group` | `rosterGroupedBySection`, `sectionRoster`, `fetchSectionSheet`, `sectionListWithCounts` |
| **Point-in-time (analytics)** | `MemberSectionPeriodService::sectionOnDateSql` — period covering the mark's date, `COALESCE`d to current section | `analyticsSections` **only** |
| **Stored pre-image** | `member_section_periods` rows + `MemberSectionPeriodService::forMember` | profile "per-section history" view |
| **Department eligibility** | `DepartmentStatusService::exclusionSql` — `NOT EXISTS` an inactive period | every roster/sheet query |

**Critical asymmetry [DERIVED]:** *only* `analyticsSections()` uses point-in-time
attribution. `analyticsMembers()`, `MezmurSubmissionService::rows()`,
`fetchSectionSheet()`'s mark lookup, and `packetHasRows()` all resolve section from
**current** state. So:

- Historical **per-section aggregate** figures are stable across moves. ✅
- The **packet detail screen** (`rows()`) for an old date will show whatever section the
  member is in *today* — if a member moved after the date, their mark for that date can
  appear under the new section's packet detail. ⚠️
- `resolvedStatus`'s "legacy rows" fallback (§6.2) can therefore consider a row "belonging"
  to a section the member has since left. ⚠️

This does **not** corrupt stored data — the marks are on `mezmur_attendance` keyed by
member+date — but it is a genuine reporting inconsistency, and it is **not** documented
next to the readers that lack the period join.

---

## 4. The roster: who appears on a sheet

A sheet is not "all members". Four filters compose, in this order:

```php
// MezmurAttendanceService::rosterGroupedBySection / rosterIds  [CODE]
WHERE status = 'active'
  {$excl}                        // DepartmentStatusService::exclusionSql('mezmur', ...)
ORDER BY section, student_name, father_name
```

### 4.1 Filter 1 — `members.status = 'active'`

Literal. Inactive/graduated/deceased members never appear. Staff (`is_teacher`,
`member_type`) are not excluded from the roster by this query — if they are `active`
members with a section, they are on the sheet.

### 4.2 Filter 2 — department eligibility

`DepartmentStatusService::exclusionSql($conn, 'mezmur', $memberIdExpr, $onDate)` emits:

```sql
AND NOT EXISTS (SELECT 1 FROM member_department_periods dsp
                WHERE dsp.member_id = <expr>
                  AND dsp.department = 'mezmur'
                  AND dsp.status = 'inactive'
                  AND dsp.started_at < '<next day>'
                  AND (dsp.ended_at IS NULL OR dsp.ended_at >= '<next day>'))
```

Two behaviours worth knowing:

- **`$onDate` is half-open-adjusted.** The bound is `nextDay($onDate)`, so a period
  ending *on* the sheet date still excludes (the member was inactive through the end of
  that day). This mirrors the half-open convention everywhere else.
- **It fails open.** `if (!isDepartment($dept) || !available($conn)) return '';` — a
  missing `member_department_periods` table produces **no exclusion at all**, so every
  active member appears. This is deliberate (degrade, don't break) but it means
  "member disappeared from the sheet" is *always* caused by `members.status` or an
  explicit inactive period — never by a schema problem. Note the stricter variant
  `preparationExclusions()` **throws** instead of failing open, but that path is
  education-only (§12.2).

### 4.3 Filter 3 — section match

Two of the methods use a looser match than the others:

```php
// sectionRoster / fetchSectionSheet / saveSectionSheet / rows / packetHasRows [CODE]
WHERE ($secExpr = ? OR current_section = ?)   -- bound: ($canonical, $rawInput)
```

The `OR current_section = ?` arm exists so a caller passing an **alias** (`'14_17'`,
`'B'`, `'Middle'`) still matches rows whose raw column holds that alias but which the
`CASE` might classify differently. Practical effect: a member whose `current_section`
literally equals the raw string is included even if the canonicaliser would map them
elsewhere. It is a belt-and-braces union rather than a strict canonical comparison.

`rosterGroupedBySection` does **not** filter by section at all — it returns the whole
roster grouped, which is what the legacy whole-day sheet needs.

### 4.4 Filter 4 — the "Unassigned" bucket

`sqlSectionExpr`'s final `ELSE '—'` means *no* row is ever `NULL`-sectioned. So:

```php
// admin/api_mezmur.php, action=section_roster  [CODE]
$where[] = "($secExpr = '—' OR $secExpr IS NULL)";
```

with an explicit comment: *"`sqlSectionExpr()` always yields a non-NULL string … so an
`IS NULL` test here would match nothing and the bucket would look empty even when it is
full. The fallback covers installations where the helper is older and does return NULL."*

**Operational consequence:** an unassigned member is **on no sheet**. They appear only in
the Unassigned bucket of the roster screen. They accumulate no attendance and therefore
never accumulate warnings — a real business blind spot [DERIVED].

`sectionListWithCounts()` (the `[Section ▾]` picker source) is `GROUP BY section` over
the same filtered roster, `LIMIT 200` — so the picker *will* list `'—'` as a section with
a count. The mobile UI renders it as a placeholder label rather than a real section
(`mezmur_attendance.dart::_sectionLabel`) [CODE].

### 4.5 The roster query's photo-column defence

`photoSelectExpr()` probes `members` with `SHOW COLUMNS FROM members LIKE ?` for
`photo_url` then `student_photo_path`, caches the answer **per-request** in a static, and
always aliases to `photo_url` or emits `NULL AS photo_url`. This exists because of a
documented production incident: *"the 'Unknown column photo_url' incident"* [COMMENT].

It is a per-connection-free static cache — fine for a single request, and the reconciler
exists precisely because deployed code and deployed schema drift apart.

---

## 5. The complete lifecycle — every step

Below is the full path, from opening the app to a warning firing. Each step names the
file, the symbol, and the exact guard.

### Step 0 — Authentication and capability

**Mobile:** `api/v1/index.php` → `$routeMap['mezmur'] = 'mezmur.php'` →
`api/v1/routes/mezmur.php`.

```php
// api/v1/routes/mezmur.php  [CODE]
$auth = apiRequireAuth();
$MEZMUR_ROLES = ['mezmur_dept','school_admin','super_admin',
                 'attendance_taker','mezmur_attendance_taker'];
$MEZMUR_ANALYTICS_ROLES = ['mezmur_dept','school_admin','super_admin'];
if (!apiRoleIs($auth, $MEZMUR_ROLES)) err('You cannot access the Mezmur module.', 403);
```

Note `'attendance_taker'` is still accepted — *"stays for legacy accounts during
migration"* [COMMENT]. New accounts get `mezmur_attendance_taker`
(`DeptTakerService::ROLE_MEZMUR_TAKER`), created only by a creator whose
`managedRoles()` includes it.

**Web:** `admin/access_control.php` `ROLE_MAP['api_mezmur.php'] =
['super_admin','school_admin','mezmur_dept']` — **takers cannot use the web console.**
Then `admin/api_mezmur.php` re-checks the role itself (defence in depth) and gates the
whole module on `FeatureGate::isEnabled('mezmur')` (`FEATURE_MEZMUR`).

`FeatureGate` fails closed. A disabled module returns 403 from the API and the page is
unreachable — mobile UI filtering is treated as convenience only, explicitly.

### Step 1 — Fetch the section list (`[Section ▾]`)

**Mobile:** `GET /mezmur/sections` → `MezmurAttendanceService::sectionListWithCounts`.

**Web:** `action=sections` → same method.

Returns `[{section, members}]` for every section present on the active, department-eligible
roster. The mobile screen caches this (`_loadSections`, `cached_mezmur_sheet_v2` family)
and auto-selects the first section if none is remembered, or restores `initialSection`.

If the list is empty the mobile screen says: *"No sections found. Assign sections to
members on the website."* — a correct, actionable message pointing at the roster
screen.

### Step 2 — Build the sheet

**Mobile:** `GET /mezmur/sheet?date=YYYY-MM-DD&section=<name>`
**Web (read-only):** `action=sheet&date=&section=`

→ `MezmurAttendanceService::fetchSectionSheet($conn, $date, $section, $auth)`

Sequence inside the method:

1. `validDate($date)` — regex **and** `checkdate()`, so `2026-02-31` is rejected. Throws
   `DomainException`.
2. Section length guard (`SECTION_MAX = 80`), then `canonicalizeSection`.
3. **Load existing marks** in a `try/catch` that *swallows* failure and degrades to an
   unmarked sheet:
   ```php
   SELECT a.member_id, a.status, a.notes
     FROM mezmur_attendance a JOIN members m ON m.id = a.member_id
    WHERE a.attendance_date = ? AND ($secExpr = ? OR m.current_section = ?)
   ```
   (`catch (\Throwable) { $marks = []; }` — *"Degrade to an unmarked sheet rather than a
   500."*)
4. `sectionRoster($conn, $section, $date)` — the authoritative member list for this
   section and date.
5. **Open-warning decoration** — `AttendanceWarningService::openByMembers($conn,'mezmur',ids)`
   behind `class_exists()` + `try/catch`. *"read-only open-warning indicator per row
   (kind/stage only). Empty when the feature is off; never blocks."*
6. **Packet status** — `MezmurSubmissionService::resolvedStatus($conn, $date, $canonical)`.
7. **Lock flag** — `MezmurSubmissionService::isLockedForTaker($packetStatus, $auth)`.
8. **Review note** — only when status is `revision_needed`, via
   `MezmurSubmissionService::review()`, which returns `review_notes`, `reviewed_at`,
   `reviewer_name` to show the taker *why* it came back.

Returns: `{date, section, members[{…, mark, notes, warning}], count,
submission_status, locked, review_notes, reviewed_at, reviewer_name}`.

**PII discipline:** the mobile route strips `full_name_am` from every member row before
responding (`api/v1/routes/mezmur.php`), stated as *"PII discipline: roster rows carry
name/code/photo only."* The web route returns the fuller row.

### Step 3 — Mark members (P / L / A / E + note)

Four statuses: `present`, `late`, `absent`, `excused` (`MezmurAttendanceService::STATUSES`,
matching teachers). Every status change on the phone is:

- mirrored into local SQLite (`pending_mezmur`, §8), and
- **autosaved to the server as a `draft`** after a 10-second debounce
  (`_lastSyncPush > Duration(seconds: 10)` → `_sync.syncAll(force: false)`).

A tap-for-note writes `mezmur_attendance.notes` (≤500 chars, `mb_substr` server-side).

**QR scanning** (`_handleQrScan` → `QrAttendance.extractMemberCode`) has its own rules,
stated in the code and worth listing because they are the front line of identity:

- Unknown QR → `QrFeedback.invalid()`.
- Locked packet → `QrFeedback.locked()`.
- No section/members loaded → `QrFeedback.notFound()`.
- Code not in the open section's list → falls back to `_db.findCachedMemberByCode`;
  if the cached member is not `active`, refused; otherwise a "not in this section"
  style feedback.
- Duplicate → refused.
- Success → marks **Present** and autosaves immediately.

This is why the member code is permanent (§7.3): the QR payload is
`/member.php?code=<member_code>`.

### Step 4 — Save (draft) vs Submit — **two different write semantics**

This is the single most important behavioural distinction in the workflow, and it is
implemented as one boolean.

```php
// api/v1/routes/mezmur.php  [CODE]
$kind = strtolower(trim($input['kind'] ?? 'draft'));
$packetStatus = $kind === 'submitted' ? STATUS_SUBMITTED : STATUS_DRAFT;
$requireComplete = $packetStatus === STATUS_SUBMITTED;
$summary = MezmurAttendanceService::saveSectionSheet(
    $conn, $date, $section, $records, $uid, false, $requireComplete);
```

| | **Draft** (`kind=draft`) | **Submit** (`kind=submitted`) |
|---|---|---|
| `$requireComplete` | `false` | `true` |
| Partial sheet accepted? | **Yes** — only submitted rows touched | **No** — set must equal the whole section roster |
| SQL effect | `INSERT … ON DUPLICATE KEY UPDATE` (upsert / merge) | `DELETE` this section's rows for the date, then `INSERT` |
| Members not in payload | keep their existing marks | deleted (the sheet is the authority) |
| Packet status written | `incomplete` (see below) | `submitted` |
| Taker keeps editing? | yes | **no** — lock engages |

Note: `MezmurSubmissionService::upsert` **rewrites `draft` → `incomplete`**
(`if ($status === STATUS_DRAFT) $status = STATUS_INCOMPLETE;`) — so the `draft` tab in
the inbox is really *"incomplete"*. Both map to the label "Incomplete"
(`statusLabel()`), and both are "open" for the taker (`statusIsOpen`).

#### Validation order in `saveSectionSheet`

```php
1. validDate($date)                          → DomainException 'Invalid attendance date.'
2. $date > today                             → 'Attendance cannot be recorded for a future date.'
3. section non-empty and ≤ 80 chars          → 'A valid section is required.'
4. per record: member_id > 0, status in STATUSES, no duplicate member id
                                             → 'Sheet contains an invalid record.' / 'Duplicate member in sheet.'
5. notes trimmed, ≤500 chars (mb_substr)
6. array_diff(submitted_ids, roster_ids) === [] 
                                             → 'Some members are not on this section roster. Reload and try again.'
7. if requireComplete:
     count(submitted) === count(roster) && array_diff(roster, submitted) === []
                                             → 'The sheet is out of date with the current roster. Reload and try again.'
```

Guards 6 and 7 are the concurrency defence: the roster is **re-read from the database**
at save time, so if a member was moved into or out of the section while the taker was
marking, the save fails loudly with an instruction to reload — it never silently drops
or invents a mark.

#### The transaction boundary

The caller controls the transaction so that **marks and packet commit together**:

```php
$conn->begin_transaction();
try {
    $summary = MezmurAttendanceService::saveSectionSheet($conn, …, false, $requireComplete); // ownTransaction=false
    $packet  = MezmurSubmissionService::upsert($conn, [...]);
    if (empty($packet['ok'])) throw new \DomainException($packet['message']);
    $conn->commit();
} catch (\DomainException $e) { $conn->rollback(); err(..., 409, ['code'=>'WORKFLOW_REJECTED']); }
  catch (\Throwable     $e) { $conn->rollback(); err('Could not save attendance. Nothing was changed. Please try again.', 500); }
```

`MezmurAttendanceService::saveSectionSheet`'s `$ownTransaction` parameter exists exactly
for this. When it is `false` the service never opens, commits, or rolls back.

**Batch recycling:** `insertRows`/`upsertRows` close and re-prepare the statement every
**500** rows *"on very large rosters"* — a self-hoster-friendly guard against statement
handle exhaustion.

### Step 5 — The taker's lock

`MezmurSubmissionService::isLockedForTaker(?string $status, array $auth)`:

```php
if (staffCanOverride($auth)) return false;             // school_admin / super_admin
return $status !== null && $status !== '' && !statusIsOpen($status);
```

`statusIsOpen` = `draft | incomplete | revision_needed` (or empty).

So the sheet is **open** when there is no packet, or the packet is open. It is **locked**
for `submitted`, `approved`, `rejected`.

The same rule is enforced server-side before the write, in the route:

```php
if (!MezmurSubmissionService::takerMayWrite($conn, $auth, $date, $section)) {
    err('This attendance is already submitted. Only administrators can change it.', 409,
        ['code' => 'ALREADY_SUBMITTED']);
}
```

**Two independent clients mirror the rule**, and they must agree:

- Flutter `PacketLock::isLocked(status, {flagged})` — `submitted | approved | rejected`.
  `flagged` corresponds to the server's `locked` field.
- If they disagree, `fetchSectionSheet`'s `locked` wins in the mobile UI
  (`_locked => _submitting || PacketLock.isLocked(_packetStatus)` where `_packetStatus`
  is set from the server response).

> **Discrepancy found [CODE]:** `PacketLock.viewOnlyHint()` and
> `MezmurAttendanceScreen`'s own view-only banner both say *"Only Education can change
> this"* / *"Only administrators can change this"* depending on which one renders. The
> Mezmur screen passes its own string, but `PacketLock.viewOnlyHint` is shared with the
> Education attendance screen and hardcodes "Education". A Mezmur taker who reaches the
> shared hint sees the wrong department named. Cosmetic, but it is a real copy bug.

**A shipped regression test pins the intended semantics** — and it is worth reading
because it is the clearest statement of the requirement:

```php
// tests/smoke/mezmur_same_day_sections.php  [CODE]
check(takerMayWrite($date, $a),  'section A initially writable');
submit($date, $a, [...]);
check(!takerMayWrite($date, $a), 'section A locks after submission');
check(takerMayWrite($date, $b),  'same-day section B remains writable');
check(fetchSectionSheet($date,$a)['members'] === $before['members'] && ...['locked'] === true,
      'section A marks and lock preserved');
check(takerMayWrite('2026-08-26', $a), 'section A on a different date remains open');
check(count(mezmur_submissions WHERE date=…) === 2, 'both same-day packets exist');
```

That is the whole section-independence contract in six assertions.

### Step 6 — Packet upsert (the write path)

`MezmurSubmissionService::upsert(array $opts)` — 130 lines, several defensive layers:

**(a) Input normalisation**
```php
$section = MemberCategory::canonicalizeSection($rawSection);   // aliases → canonical
$status  = normalizeStatus(...);  if ($status === 'draft') $status = 'incomplete';
$counts  = clamped to [0, 1_000_000];
$opId    = mb_substr(client_op_id, 0, 64) ?: null;
```
Rejects when `takerId ≤ 0`, date invalid, section empty, section `'—'`, or section > 80.

**(b) Find the existing packet** — `WHERE attendance_date=? AND (section=? OR section=?)`
(again canonical-or-raw), newest first. This is the second place the raw/canonical union
appears.

**(c) Lock check** — if a row exists and its status is *not* open *and* `force` is not
set → return `ok=false` with *"This attendance is already submitted. Only administrators
can change it."*

`force` comes from `api_mezmur.php` as
`in_array($mezmurRole, ['super_admin','school_admin'])` — i.e. the **web** route grants
override to admins. The **mobile** route (`api/v1/routes/mezmur.php`) passes **no
`force` key at all**, so admins on mobile cannot override. [DERIVED] That is either an
intentional least-privilege choice or an inconsistency; the code does not say.

**(d) Clear stale review trail on *entering the queue***
```php
$entersReviewQueue = $status === SUBMITTED && normalizeStatus($curStatus) !== SUBMITTED;
$clearReviewSql = $entersReviewQueue ? ', review_notes=NULL, reviewed_by=NULL, reviewed_at=NULL' : '';
```
The comment is explicit about why this keys on *entering submitted* rather than on
*was revision_needed*: the real path is
`revision_needed → draft/incomplete (taker editing) → submitted`, so clearing only on
the direct hop would leave the old reviewer's note stamped on a fresh submission. Draft
saves and edits of an already-open packet deliberately **keep** the note visible to the
taker.

**(e) Re-assert the precondition inside the UPDATE** (finding K, 2026-10-02)
```php
$lockGuard = empty($opts['force'])
    ? " AND status IN ('draft','incomplete','revision_needed')" : '';
```
Because the status check in (c) is a `SELECT`, a reviewer could approve between the read
and the write. The guard makes the write itself fail in that case.

**(f) 0-affected-rows disambiguation**
```php
if ($ok && $changed === 0 && empty($force)) { re-read status; if now locked → return failure; }
```
`affected_rows` is 0 for a genuine no-op save, so the code re-reads rather than blaming
the lock.

**(g) On success** — `auditPacket()` (→ `mezmur_attendance_audit`, action
`packet_upsert`) and, **only when entering the queue**, an
`AttendanceSubmissionEventService::record(...)` row with `from_status`/`to_status`.

**(h) Insert path** — same guard sets, plus a schema-missing message that names the
migration: *"The submission tables are not ready on this server. Ask the administrator
to run sql/024_mezmur_submissions.sql."* This is what the web UI surfaces verbatim
(`frontend/js/mezmur.js:307`).

### Step 7 — The review decision

**Web only.** `admin/api_mezmur.php` `action=submission_review`:

```php
if (!MezmurSubmissionService::canReview(['role' => $mezmurRole])) err('You do not have permission to review submissions.');
$result = MezmurSubmissionService::reviewPacket($conn, $id, $new_status, $notes, $adminId, $mezmurRole, 'web');
if (!$result['ok']) { if (($result['code'] ?? '') === 'forbidden') http_response_code(403); … }
```

`reviewPacket` is a nine-stage state machine:

| Stage | Rule |
|---|---|
| 1 | `newStatus ∈ {approved, rejected, revision_needed}` else `'Invalid review parameters.'` |
| 2 | Non-approve decisions require **≥3 characters** of reason — *"Write a short reason so the taker knows what to fix."* Notes truncated to 500. |
| 3 | Load packet; a missing table returns the sql/024 migration hint |
| 4 | `$reopen = normalize(prev) === approved && newStatus !== approved` |
| 5 | **Role gate:** any non-approve decision requires role ∈ `REOPEN_ROLES = ['mezmur_dept']` → else `code=forbidden` with one of *"Only the Mezmur department can reopen an approved packet."* / *"…can return or reject a packet."* |
| 6 | **Transition legality** via `ReviewTransitionPolicy::reopenError(...)` or `::error(prev, target, 'packet', 'taker')` |
| 7 | **Race-safe UPDATE** with the state predicate in the WHERE (`AND status='submitted'`, or `AND status='approved'` for a reopen) |
| 8 | `affected < 1` → `code=conflict` — *"Lost the race — someone else decided it after our SELECT."* |
| 9 | Post-commit effects (below) |

Post-commit effects, all deliberately non-fatal:

1. `SecurityAuditService::record($conn, 'Mezmur Submission Reviewed', {new_status,
   previous_status, reason, section, attendance_date, taker_id, channel?, reopened?},
   'mezmur_submission', $packetId)`.
2. `AttendanceSubmissionEventService::record(...)` — durable per-packet history.
3. `recalculateAttendanceWarnings($date, $section, $actor)` → re-runs the warning engine
   for the section's members so a reopened/rejected sheet stops counting.
4. `notifyTakerOfReview(...)` — **only when `newStatus !== 'approved'`**; an in-app bell
   to the one taker with the reason, EC date in the text and machine date+section in
   `data` for the mobile deep-link.

Returned messages: `approved → 'Approved.'`, `rejected → 'Rejected.'` (or *"Rejected —
the packet no longer counts."* on a reopen), `revision_needed → 'Returned to the taker
for correction.'` (or *"Reopened — returned to the taker for correction."*).

#### The role matrix — the clearest single table

| Actor role | Read sheet | Write sheet | Reviewer inbox | Approve | Reject / Return | Reopen approved | Override a locked write |
|---|---|---|---|---|---|---|---|
| `mezmur_attendance_taker` | ✅ | ✅ (own section, while open) | ❌ | ❌ | ❌ | ❌ | ❌ |
| `attendance_taker` (legacy) | ✅ | ✅ | ❌ | ❌ | ❌ | ❌ | ❌ |
| `mezmur_dept` | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | ❌ |
| `school_admin` | ✅ | ✅ | ✅ | ✅ | ❌ | ❌ | ✅ |
| `super_admin` | ✅ | ✅ | ✅ | ✅ | ❌ | ❌ | ✅ |

Derived from `REVIEW_ROLES`, `WRITE_OVERRIDE_ROLES`, `REOPEN_ROLES`, `canReview`,
`staffCanOverride`, `isLockedForTaker` [CODE].

**This is the maker–checker boundary, and it is asymmetric on purpose.** The code says why:

> *"Least privilege (audit 2026-08-28): REVIEWING a packet stays open to the whole
> department, but OVERRIDING a locked packet (writing through an approved/rejected state)
> is an admin power only — the lock is what makes maker-checker meaningful."* [COMMENT]

And a bug fix is recorded in place:
> *"(Fixed 2026-08-28: previously delegated to staffCanOverride, which locked mezmur_dept
> out of its own review inbox.)"* [COMMENT]

That regression is why `canReview` and `staffCanOverride` are separate functions today.

### Step 8 — Side effects of a decision

**Warning recalculation** (`recalculateAttendanceWarnings`):
```php
$ids = AttendanceWarningService::memberIdsFromRecords(rows($date, $section));
return AttendanceWarningService::safeEvaluateMany($conn, 'mezmur', $ids, $date, $actorId);
```
Wrapped in `try/catch` + `error_log`. *"Never fails the review."*

**Notification** (`notifyTakerOfReview`): one user, bell only, never fails the review.

**Close ≠ delete.** `AttendanceWarningService::close()` records an **outcome**
(`contacted | excused | escalated | deactivated | no_action`) plus a note and an event.
Rows are never deleted (`sql/072` header). So a warning closed as "excused" still exists
as history; it is the `status` that moved.

---

## 6. The warning / risk engine (the reason attendance is taken)

Attendance is not taken for a number. It is taken to detect members drifting away. That
logic is a separate, fully shared subsystem consumed by Mezmur.

### 6.1 Feature gating

```php
AvailabilityWarningService::available($conn)
   = FeatureGate::isEnabled('attendance_v2')   // FEATURE_ATTENDANCE_V2
   && tableExists('attendance_warnings') && tableExists('attendance_warning_events')
```
Both the flag **and** both tables. Cached per-connection (`spl_object_id`), with
`resetCache()` as a test hook.

When unavailable, every write-path call returns
`['available'=>false,'risk'=>null,'actions'=>[]]` — **silently**. So with the flag off,
attendance works completely normally and simply never raises an alert. [DERIVED] There
is no UI banner telling an operator "alerting is off"; they must check the feature flag
or the warnings screen.

### 6.2 Eligibility — the rule that decides what counts

`AttendanceRiskService::eligibleRows($conn, $dept, $memberId, $from, $to)`:

```sql
SELECT COALESCE(x.attendance_date, s.session_date) AS d, x.status AS s, x.session_id AS ref
FROM mezmur_attendance x
JOIN members m ON m.id = x.member_id
LEFT JOIN mezmur_sessions s ON s.id = x.session_id           -- legacy rows only
LEFT JOIN mezmur_submissions ms
       ON ms.attendance_date = COALESCE(x.attendance_date, s.session_date)
      AND ms.section = <current section CASE>                 -- ← current, not point-in-time
WHERE x.member_id = ?
  AND COALESCE(x.attendance_date, s.session_date) BETWEEN ? AND ?
  AND x.status IN ('present','absent','late','excused')
  AND <packetFilter>
ORDER BY d ASC, x.id ASC
```

with

```php
$packetFilter = legacyRowsEligible()
    ? "(ms.id IS NULL OR ms.status IN ('submitted','approved'))"
    : "(ms.id IS NOT NULL AND ms.status IN ('submitted','approved'))";
```

**`LEGACY_ROWS_ELIGIBLE = true` is the load-bearing default.** Rows with **no packet at
all** count as eligible. The header explains why: years of web-saved sheets predate
packets, and the rest of the system already treats a packet-less section as "submitted"
via `resolvedStatus()`. Without it, rollout would zero out every historical figure.

The comment also documents a verification tool:
`tools/attendance_rollout_2026.php --verify` *"computes each candidate with and without
legacy rows to show which warnings depend on them"*, and
`$legacyRowsOverride` is declared **never settable from a request handler**.

Ineligible: `draft`, `incomplete`, `revision_needed`, `rejected`. So **returning a packet
retroactively un-counts its marks** — that is the mechanism by which a rejected sheet
"no longer counts", and it is why the review action triggers a warning recomputation.

### 6.3 The two rules

**Rule A — `consecutive`.** Count consecutive absent days from the latest eligible day
until the first attended day or the start of the active period. Days with no eligible
session are *skipped* (they neither break nor extend).

- Opens when `length ≥ policy.consecutive_threshold` (default **5**).
- Stage: `standard` → `prolonged` (≥8) → `critical` (≥10), escalating **in place**.
- `dedupe_key = 'c|mezmur|memberId|streak_start'` — one row per absence episode.
- **Dedupe on a corrected first day:** if the streak's first day is later corrected
  (so a new streak with the same overlap appears), the code reuses the open row
  (`if ($row === null && $open !== null && self::overlaps($open,$streak)) $row = $open`).
- **Invalidation:** if the streak drops below threshold and the open row is
  `below_threshold=1`, it writes an `invalidated` event with reason
  `streak_below_threshold`. Row not deleted.

**Rule B — `low_month`.** Per Ethiopian month. Only evaluated when
`sessions ≥ policy.min_sessions` (default **3**) — *"sessions = 0 ⇒ NULL, 'No data',
never at risk."*

- Opens when `rate < policy.low_rate_threshold` (default **75.00**).
- `dedupe_key = 'm|mezmur|memberId|ecYear-ecMonth'` — one row per member-month.
- Recovery writes `invalidated` with reason `month_recovered`.
- Ongoing below-threshold updates `sessions`/`rate` in place without re-notifying.

**Day outcome (rule 2 of the header):** a day is `absent` **only when every eligible row
that day is absent**; otherwise `attended`. Present, late, *and excused* all break a
streak.

**Rate formula (rule 4), and it is identical everywhere:**
```
present_eq = present + excused + 0.5 × late
absent_eq  = absent  + 0.5 × late
rate       = present_eq / sessions × 100        (NULL when sessions = 0)
bands: ≥90 excellent, ≥75 good, ≥50 fair, else low
```
`LATE_WEIGHT = 0.5`, and it is exported so the rollup SQL interpolates the same constant
(`AttendanceMonthRollupService` uses `AttendanceRiskService::LATE_WEIGHT`,
`BAND_EXCELLENT`, …). One formula, no drift — the `sql/074` header states this
explicitly.

### 6.4 Notification

`AttendanceWarningService::notify()` — bell only, one row per (warning, event). Targeted
roles per department:
```php
BELL_ROLES = ['edu' => 'edu_dept,hr_dept,info_dept',
              'mezmur' => 'mezmur_dept,hr_dept,info_dept'];
NOTIFICATION_TYPE = 'attendance_warning';
```
`notify` is suppressed when `source !== 'live'` — rollout backfills never spam the bells.

### 6.5 Who can see and close

```php
READ_ROLES  = ['super_admin','school_admin','hr_dept','info_dept','edu_dept','mezmur_dept']
CLOSE_ROLES = ['edu' => ['edu_dept','hr_dept','info_dept'],
               'mezmur' => ['mezmur_dept','hr_dept','info_dept']]
departmentsForRole: edu_dept→[edu]; mezmur_dept→[mezmur];
                    hr_dept/info_dept/school_admin/super_admin → [edu, mezmur]
```

Note **admins can read but not close** (they are absent from `CLOSE_ROLES`), and **takers
can do neither**. Admins *can* approve a packet (they are in `REVIEW_ROLES`) — the
deliberate split documented at `REOPEN_ROLES`.

### 6.6 The monthly rollup

`AttendanceMonthRollupService` (`sql/074`) is a derived cache of the *same* formula, per
member per Ethiopian month. Its lifecycle:

- Written after every official sheet write (`safeEvaluateMany` ends with
  `AttendanceMonthRollupService::safeRefreshForDate($conn, $dept, $ids, $date)`).
- **Reset-then-recompute inside one transaction:** it first zeroes and `band='no_data'`s
  every row for (dept, EC month) [optionally limited to `$memberIds`], *then* upserts from
  a set-based aggregate. The reset is what makes a reopened/rejected sheet correctly fall
  back to "no data" rather than retaining a stale rate.
- Staleness: `STALE_CURRENT_SECONDS = 600` (10 min) for the current month,
  `STALE_PAST_SECONDS = 86400` (1 day) for past months; `MAX_MONTHS_BACK = 36`.
- Lazily refreshed when the monthly report is opened (`ensureFresh`).
- `execute()` failure is **surfaced**, not swallowed — the code explicitly notes that
  mysqli reporting is off project-wide, so a missing column must not pass as "0 rows, ok".

The source SQL for Mezmur:
```sql
SELECT x.member_id, COUNT(*) sessions,
       SUM(x.status='present') present, SUM(x.status='absent') absent,
       SUM(x.status='late') late, SUM(x.status='excused') excused
FROM mezmur_attendance x
JOIN members m ON m.id = x.member_id
LEFT JOIN mezmur_sessions s ON s.id = x.session_id
LEFT JOIN mezmur_submissions ms ON ms.attendance_date = COALESCE(...) AND ms.section = <CASE>
WHERE COALESCE(...) BETWEEN ? AND ? AND x.status IN (...)
  AND <packetFilter> <periodExclusion> <idFilter>
GROUP BY x.member_id
```
Same eligibility, same packet filter, same section expression as the risk engine.

> **Consistency note [DERIVED]:** the rollup stores per-member figures, **not
> per-section**. Per-section history comes from `member_section_periods` at read time
> (`MemberSectionPeriodService::attendanceBySection`) or from `analyticsSections`'
> point-in-time CASE. So "per-section history" is a *derived view*, not a stored fact —
> which is consistent and cheap, but means changing a period row retroactively changes
> reported history.

---

## 7. Section changes — the other half of the workflow

Attendance and section management are one system: the roster decides the sheets, so
moving a member moves every future sheet they appear on. This is the most frequently
misunderstood part of the product, and the code is unusually explicit about why.

### 7.1 Two entry points, one implementation

| Path | Caller | Delegates to |
|---|---|---|
| Mezmur console `action=section_assign` / `section_unassign` | `admin/api_mezmur.php:1307/1311` | `MezmurSectionService::assignSection` / `unassignSection` |
| Shared roster `api_section_roster.php` (Mezmur, HR, Info) | `SectionRosterService::assign/unassign` | **the same two methods** |

`SectionRosterService` is a thin facade — it normalises `dept` and calls
`MezmurSectionService`. There is **one** move implementation. This is what makes the
"shared, not copied" requirement structurally true rather than conventionally true.

### 7.2 `MezmurSectionService::move()` — batch semantics

Contract: `MAX_BATCH = 500` per call, all-or-nothing.

Per member:
- Not active → `skipped / 'not active'`.
- `$expected` supplied and current ≠ expected → `skipped / 'moved by someone else'`
  (optimistic concurrency; one operator's batch cannot steal another's row).
- Unassign + already unassigned (both columns empty) → `skipped / 'already unassigned'`.
- Assign + already exactly there (both columns match) → `skipped / 'already in section'`.
- Otherwise → `moved`.

If nothing moves: `{ok: true, moved: 0, 'Nothing to change — every selected member is
already where you asked.'}` — a success, not an error.

Otherwise, inside **one transaction**:
1. A prepared `mezmur_attendance_audit` statement (action `section_assign` /
   `section_unassign`, details `member #id NAME [from → to] — reason`).
2. `MemberSectionChangeService::apply(...)` per member — which owns *all* consequences.
3. Any throw → `rollback()` and `'Could not move the members. Nothing was changed.'`

The comment explains the design intent:
> *"One call owns all four consequences of a section change: the columns, the history
> period, the student's code letter and the QR payload. Doing any of them here directly
> would re-create the drift this service exists to prevent."* [COMMENT]

### 7.3 `MemberSectionChangeService::apply()` — the four consequences

The docblock enumerates them, and the implementation matches:

| # | Consequence | Implementation |
|---|---|---|
| **1. STATE** | `members.current_section` + `age_group` | One `UPDATE`. **`NULL`, never `''`** — because `age_group` is an ENUM (`// NULL, never '' — age_group is an ENUM`). |
| **2. HISTORY** | close the open period, open a new one | `MemberSectionPeriodService::openPeriod(...)` |
| **3. IDENTITY** | **NOTHING** | `$result['code_after'] = $result['code_before']` — hard-wired |
| **4. ARTEFACTS** | **NONE** | no QR regeneration; comment explains why |

On identity, the reasoning is stated in full and is worth preserving verbatim because it
is the user's "never and ever" rule in code form:

> *"The member code is permanent. It is printed on an ID card next to a QR encoding it; a
> card lasts years, so re-lettering the code on a move would invalidate every card
> already in a member's pocket. `code_before === code_after` always; `code_changed` stays
> false so callers (and the audit note) record a section change only."*
>
> *"The QR payload embeds member_code, which did not change. Leaving the tile untouched is
> what keeps printed cards scannable."* [COMMENT]

`previewCodeImpact()` is retained — it *"cannot re-code anyone"* but still returns counts
so the UI can state that positively before a large batch:
`{would_recoded, already_correct, staff_skipped, unassigned_skipped, codes_unchanged,
qr_unchanged}`.

### 7.4 Period bookkeeping — the half-open rule

`MemberSectionPeriodService::openPeriod()`:
1. If `sectionName` is `''` or `'—'` → `closeOpenPeriod()` and **return** (no new row:
   "no section" is the *absence* of an open period).
2. `closeOpenPeriod($effectiveFrom)` — `DELETE` any open period starting on/after the
   date (zero-length/inverted), then `UPDATE … SET ended_at = ? WHERE ended_at IS NULL
   AND started_at < ?`.
3. `INSERT` a new open period.

The delete-then-update pair is what prevents both gaps and overlaps. A member moved
twice in one day therefore ends with **one** closed and **one** open row, not three.

Both methods return `false` (not throwing) when the table is absent — a deployment
without sql/108 keeps working on current state alone.

---

## 8. Offline-first — the mobile outbox

Mezmur takers work in a church hall with unreliable connectivity. The architecture
assumes it.

### 8.1 Local schema (SQLite, `LocalDb`)

```sql
-- migration 9  [CODE: local_db.dart]
CREATE TABLE pending_mezmur (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  date TEXT NOT NULL, program TEXT, member_id INTEGER NOT NULL,
  status TEXT NOT NULL, packet_kind TEXT NOT NULL DEFAULT 'draft',
  client_op_id TEXT, synced INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL, synced_at TEXT, sync_error TEXT
);
CREATE TABLE cached_mezmur_sheet (date TEXT PRIMARY KEY, response_json TEXT NOT NULL, updated_at TEXT);

-- migration 10 — "mezmur attendance becomes section-scoped (teacher clone)"
ALTER TABLE pending_mezmur ADD COLUMN section TEXT NOT NULL DEFAULT '';
ALTER TABLE pending_mezmur ADD COLUMN notes TEXT;
CREATE TABLE cached_mezmur_sheet_v2 (date, section, …);   -- cache key becomes (date, section)
```

Migration 10's comment names the exact pivot: *"pending_mezmur gains section + notes; the
sheet cache key becomes (date, section)."* The `try/catch(_) {}` around each `ALTER` makes
the migration idempotent against an already-upgraded device.

### 8.2 The write → queue → sync loop

```
tap a chip
   │
   ├─► local write (pending_mezmur row, packet_kind = draft|submitted)
   ├─► _dirty = true, _durableRevision tracked
   └─► debounce: if last push > 10s → SyncService.syncAll(force:false)
                 (background; the screen never blocks on it)
```

`_flushPendingEdits()` is called before switching section or date:
- If the sheet is **locked**, it cancels autosave and returns `true` immediately —
  *"A locked sheet … cannot be written any more, so there is nothing to flush"* — with a
  comment recording the bug this fixed: *"refusing to leave dead-ended the section
  selector, which is what stopped a teacher from taking the other sections of the same
  day."*
- Otherwise it loops `_autoSaveNow()` until `_durableRevision >= _editRevision`; a storage
  failure sets a blocking error: *"Phone storage refused the save. Your changes are still
  on screen; resolve this before switching."*

`SyncService` dispatches the queued operation by `LegacyOperationKind.mezmur`, building:

```dart
_api.saveMezmurSheet(date, records[{member_id, status, notes}],
     section: section,
     kind: operation.packetKind == submitted ? 'submitted' : 'draft',
     clientOpId: operation.clientOpId,
     attemptUid: attemptUid,
     attemptNumber: claim.attemptCount,
     executionSource: source.storageValue);
```

`pending_mezmur` is also counted in the global sync-status strip
(`PendingCounts.pendingMezmur`), so an unsynced sheet is visible outside the screen.

### 8.3 Idempotency, end to end

The chain is:

1. Device generates `client_op_id` once per logical operation and stores it on the queue
   row.
2. `POST /mezmur/sheet` body carries `client_op_id`.
3. Route calls `apiIdempotencyBegin((int)$auth['uid'], $input['client_op_id'])` **before**
   the rate limiter and before any write.
4. Middleware: a non-empty body key is promoted to `HTTP_IDEMPOTENCY_KEY`; an empty or
   invalid key is a 400; the key is scoped as `"<METHOD> <route>"` (≤255 chars) with a
   request hash, and `ApiSyncAttemptMonitorService::recordStart` tracks the attempt.
5. `MezmurSubmissionService::upsert` stores `client_op_id` (COALESCE — it never nulls a
   previously stored key).

So a retried upload returns the original result instead of double-submitting, and the
packet row carries the last key for forensics.

### 8.4 Conflict handling the taker actually sees

`GET /mezmur/sheet?section=…` returns `submission_status` and `locked`. On load, the
screen compares the **cached** packet state with the **server** state
(`mezmur_attendance.dart` ~L290–340) and, when a local queued submission would be
overwritten by a stale server answer, keeps the lock. That is the "phone knows better
than a lagging server" rule, and it is deliberate.

The server side of the same conflict is `409 ALREADY_SUBMITTED` and
`409 WORKFLOW_REJECTED`, both of which the client renders as a toast rather than a silent
failure.

---

## 9. Entry points and API surface

### 9.1 Three access paths, one service layer

```
WEB CONSOLE                        MOBILE APP                     LEGACY / ALIAS
admin/mezmur_dept.php              Mobile/wbws_flutter_app        backend/api/mezmur.php
  frontend/js/mezmur.js              api_service.dart                 └─ require admin/api_mezmur.php
        │                                  │
        ▼                                  ▼
admin/api_mezmur.php  ◄────────────────  api/v1/routes/mezmur.php
        │                                  │
        └──────────────┬───────────────────┘
                       ▼
        MezmurAttendanceService  ·  MezmurSubmissionService
```

`backend/api/mezmur.php` is a **delegating shim**: it adds a `?diag=1|2` diagnostic
(super_admin only, runs *before* the controller so it survives whatever kills the
controller) and otherwise ends with
`require_once __DIR__ . '/../../admin/api_mezmur.php';`. There is exactly one controller.

### 9.2 Web console actions (`admin/api_mezmur.php`)

| Action | Method | Service call |
|---|---|---|
| `days_list` | GET | `MezmurAttendanceService::listDays` |
| `day_create` | POST | `::ensureDay` |
| `sheet` (no section) | GET | `::fetchSheet` (legacy whole-day) |
| `sheet` + `section` | GET | `::fetchSectionSheet` |
| `save_sheet` + `section` | POST | `::saveSectionSheet` + `MezmurSubmissionService::upsert` |
| `save_sheet` (no section) | POST | `::saveSheet` (legacy) |
| `analytics_members` | GET | `::analyticsMembers` |
| `analytics_sections` | GET | `::analyticsSections` |
| `analytics_trends` | GET | `::analyticsTrends` |
| `takers_list` | GET | `::takersList` |
| `sections` | GET | `::sectionListWithCounts` |
| `submissions_list` | GET | `MezmurSubmissionService::listPackets` + `::packetStats` |
| `submission_detail` | GET | `::detail` (+ `rows()` + `forPacket()` events) |
| `submission_review` | POST | `::reviewPacket` |
| `section_roster` | GET | `MezmurSectionService::summary` + shared search engine |
| `section_assign` / `section_unassign` | POST | `MezmurSectionService::assignSection` / `unassignSection` |
| `recent_moves` | GET | `MezmurSectionService::recentMoves` |
| `schema` / `migrate` | GET / POST | `MezmurSchemaReconciler::report` / `apply` |

**Important limitation:** the web console is **read-only for marks**. The sheet view
prints *"Read-only — sheets are recorded and submitted from the mobile app."* The web
`save_sheet` action exists for parity/legacy, but the UI does not offer it. The
departments' workflow is: *takers record on the phone, the department reviews on the web.*

### 9.3 Mobile actions (`api/v1/routes/mezmur.php`), attendance subset

| Method+path | Service | Notes |
|---|---|---|
| `GET /mezmur/days` | `::listDays` | `isApiRateLimited('mezmur_api_read', 480)` |
| `POST /mezmur/days` | `::ensureDay` | mezmur staff/admins only; `isApiRateLimited('mezmur_day_create', 30)` |
| `GET /mezmur/sections` | `::sectionListWithCounts` | — |
| `GET /mezmur/sheet?date&section` | `::fetchSectionSheet` | strips `full_name_am` |
| `POST /mezmur/sheet` | `saveSectionSheet` + `upsert` | `apiIdempotencyBegin`; `isApiRateLimited('mezmur_sheet_save', 30)`; `takerMayWrite` pre-check |
| `GET /mezmur/submissions` | `::listPackets` | `isApiRateLimited('mezmur_submissions_list', 60)` |
| `GET /mezmur/submission?id=` | `::detail` | — |

Legacy fallbacks are kept and **documented as such** in code: no `section` on
`GET/POST /mezmur/sheet` routes to `fetchSheet` / `saveSheet` (whole-day, complete-roster).

### 9.4 The version handshake

```php
if (!defined('MEZMUR_API_VERSION')) define('MEZMUR_API_VERSION', 'phase7-art01');
```
Every `/mezmur/*` response carries this marker so a client built against a newer contract
can say *"server needs updating"* instead of failing obscurely. The web controller has the
equivalent server/code version marker *"present in EVERY mezmur response"* [COMMENT].
This exists because of a real class of production incident: code deployed ahead of SQL.

---

## 10. The web reviewer experience

`frontend/pages/mezmur_dept.php` + `frontend/js/mezmur.js` (3,733 lines).

Nav sections: **Overview · Hymn Library · Catalog · Submissions · Section Roster ·
Analytics · Attendance Takers** (desktop sidebar, plus a 7-button mobile bottom nav).

The `attendance` nav item opens **Submissions**, which contains:

- Section / from-date / to-date filters.
- **Four sub-tabs**: Drafts · Submitted · Approved · Insights.
- An **insight strip** (`packetStats`): counts per state + today's marks.
- A paged table (`SUB_SIZES = [25, 50, 100]`, remembered per user, with
  Previous/Next/Load-more and a "Showing x–y of N" range).
- **Excel export** and a **QR Roster** button (printable tiles the takers scan).
- A **read-only sheet view** (`mzViewSection` + View) that renders a packet's marks and
  its packet-status banner.

Review interactions:
- **Approve** can be done straight from the table (`quickDecision`), behind a MEDIUM
  danger-tier confirm.
- **Reject / Return** always open the review dialog (`openReview`), because a reason is
  mandatory.
- The approved tab's tooltip states the reopen rule: *"Approved packets — can be reopened
  or rejected with a reason."*

Three UI states carry real information:
- `submitted` → *"Submitted. Waiting for the Mezmur department to review. You can still
  save corrections until it is approved."* (accurate for admins; a taker sees the lock).
- `revision_needed` → shows the reviewer's name and note (`p.reviewer_name`).
- missing schema → the sql/024 instruction surfaced verbatim.

The **Section Roster** tab is the *shared* component (`admin/js/section_roster.js`,
`FKSSSectionRoster`), explicitly not a Mezmur-private engine — which is why a move made
there appears instantly in HR and Information.

> **Code-quality note [CODE]:** `frontend/js/mezmur.js:307` and the sheet-status banner
> both hardcode English strings that mention the Mezmur department by name. Fine, but it
> means the "teacher clone" copy was not fully re-voiced for every string.

---

## 11. Analytics — three questions, three methods

| Method | Question | Section axis | Packet-aware? |
|---|---|---|---|
| `analyticsMembers` | Per-member counts + rate in a window | **current** section | ❌ no packet filter |
| `analyticsSections` | Per-section rollup vs days held | **point-in-time** (`member_section_periods`) | ❌ no packet filter |
| `analyticsTrends` | Monthly days held + overall rate | none | ❌ no packet filter |

All three are window-bounded by `window()`:

```php
$min = date('Y-m-d', strtotime('-2 years'));   // hard 2-year cap
$f   = $validate($from, date('Y-m-d', strtotime('-90 days')));  // default 90 days back
$t   = $validate($to, today);
if ($f < $min) $f = $min;  if ($t > today) $t = today;
if ($f > $t) [$f,$t] = [$t,$f];
```

`daysHeld()` is the denominator — `COUNT(*) FROM mezmur_days` in the window (optionally
`AND program_type = ?`). So a section's rate is
`(present + late) / (daysHeld × members)`.

**Two consequences worth flagging:**

1. **Analytics ignore packet state.** A rejected packet's marks still count in
   `analyticsMembers`/`analyticsSections`/`analyticsTrends`, while the risk engine and the
   monthly rollup correctly exclude them. The two families of numbers can therefore
   disagree for the same section and month. This is consistent with the deliberate
   "analytics are raw, the monthly report is official" split, but it is *not* stated in
   the analytics methods' own docblocks.
2. **`daysHeld × members` overstates the denominator** for a member who joined mid-window
   — they are counted against every held day, including days before they existed. The
   risk engine does *not* have this flaw (it uses `DepartmentStatusService::activePeriods`
   and per-member eligible rows). [DERIVED]

`analyticsMembers` sorting is whitelisted (`SORTABLE` map → real column expressions), so
the `ORDER BY` can never be injected. `min_rate`/`min_attended` are applied via `HAVING`
on the computed aliases; paging is opt-in (`with_total=1`) so the mobile v1 response shape
is unchanged.

---

## 12. Dependency graph — and a defect it exposes

### 12.1 The full graph

```
                         ┌─────────────────────────┐
   admin/api_mezmur.php ─┤ requires (L103–122)     │
   api/v1/routes/mezmur.php                        │
                         │ MezmurAttendanceService │
                         │ MezmurSubmissionService │
                         │ AttendanceWarningService│
                         │ MezmurSchemaReconciler  │
                         │ SecurityRateLimiter     │
                         │ SecurityAuditService    │
                         │ MezmurHymnService       │
                         │ MezmurMediaService      │
                         │ MezmurArtService        │
                         │ MezmurSectionService    │
                         │ MemberSectionPeriodService
                         │ MemberSectionChangeService
                         │ MemberSearchService     │
                         └─────────────────────────┘

 MezmurAttendanceService  requires ── MemberCategory
                                   ├─ DepartmentStatusService
                                   └─ MemberSectionPeriodService
        references ──────────────── AttendanceWarningService  (class_exists-guarded)
        references ──────────────── MezmurSubmissionService    (NOT required — see 12.3)

 MezmurSubmissionService  requires ── ReviewTransitionPolicy
                                   ├─ SecurityAuditService
                                   ├─ MemberCategory
                                   └─ AttendanceSubmissionEventService
        lazy-requires ───────────── AttendanceWarningService  (inside recalculate…)
        lazy-requires ───────────── ethiopian_date.php        (inside notify…)

 AttendanceWarningService  ── FeatureGate, AttendancePolicyService,
                               AttendanceRiskService, AttendanceMonthRollupService,
                               DepartmentStatusService, SecurityAuditActor
 AttendanceRiskService     ── DepartmentStatusService, MemberCategory, ethiopian_date.php
 MemberSectionPeriodService── MemberCategory
 MemberSectionChangeService── MemberCategory, IdentityCodeService, PositionSyncService,
                               MemberSectionPeriodService
 MezmurSectionService      ── MemberCategory, MemberSectionChangeService
 DepartmentStatusService   ── FeatureGate (+ AssessmentFollowupService transitively)
```

**Because there is no autoloader**, every one of these edges must be a literal
`require_once`. `use` statements are aliases only and load nothing.

### 12.2 What is *not* in the graph — the education-only layer

These exist in the repository and are **never reached from Mezmur**:

- `AttendancePreparationService`, `AttendancePreparationGrant`,
  `AttendancePreparationReadBoundary`, `AttendancePreparationWorkflow` — grep for
  `mezmur` across all five returns **nothing**.
- `GradesPreparationService` / `GradesPreparationGrant`.
- `AttendanceOperationManifest` — used **only** by `tests/e2e/attendance_manifest.php`.
- `LessonAttendanceService`, `AttendanceRecordService` (education writers).
- `AttendanceSummaryService` — not referenced by the Mezmur path.

So the "strict preparation / write-context / grant" machinery is an **education-layer
hardening** with no Mezmur analogue. Mezmur's equivalent protections are the re-read
roster guard (§5 Step 4), the `upsert` lock guard (§5 Step 6e), and the race-safe review
UPDATE (§5 Step 7).

The `DepartmentStatusService` also exposes `preparationExclusions()` — a **strict** batch
compiler that *throws* `RuntimeException('Preparation eligibility is unavailable.')` and
probing-fails-closed, in contrast to `exclusionSql()`'s fail-open `''`. Mezmur uses only
`exclusionSql()`. So on a deployment missing `member_department_periods`, Mezmur silently
includes everyone; education's preparation path would refuse.

### 12.3 A real defect: `MezmurAttendanceService` uses `MezmurSubmissionService` without requiring it

I ran a static include-closure walk from `MezmurAttendanceService.php`:

```
required directly:  DepartmentStatusService.php
                    MemberCategory.php
                    MemberSectionPeriodService.php

transitive closure (6 files):
    AssessmentFollowupService.php
    DepartmentStatusService.php
    FeatureGate.php
    MemberCategory.php
    MemberSectionPeriodService.php
    SecurityAuditService.php

symbols used but NOT in the closure:
    MISSING: MezmurSubmissionService -> MezmurSubmissionService.php
```

`MezmurAttendanceService::fetchSectionSheet` calls, **unguarded by `class_exists`**:

- `MezmurSubmissionService::resolvedStatus(...)`
- `MezmurSubmissionService::isLockedForTaker(...)`
- `MezmurSubmissionService::STATUS_REVISION`
- `MezmurSubmissionService::review(...)`

and `MezmurAttendanceService`'s own header does not mention `MezmurSubmissionService`.

**Why it does not (currently) blow up, and why that is not a fix [DERIVED]:**

1. `api/v1/routes/mezmur.php` requires **both** classes at L38–39, so the mobile path is safe.
2. `admin/api_mezmur.php` requires both at L103–104, so the web path is safe.
3. The included smoke tests require both explicitly.

So *every current caller happens to load it first.* But this is exactly the class of fault
that produced the `39c7f1` production incident and that
`tests/security/test_class_dependency_closure.py` exists to prevent — and its finding
text says so: *"Every class reference therefore needs an explicit require_once somewhere in
the entry point's include closure, or the call is a runtime fatal that `php -l` cannot
detect."*

The exposed surfaces are a **new entry point** (a script, a new route, a
`MezmurAttendanceService::fetchSectionSheet` call from a background job) that requires
only the attendance service. That would produce a **fatal on the sheet-fetch path** — and
because `admin/api_mezmur.php` installs its own exception handler but the *mobile* `/mezmur/sheet`
route would surface it as a 500. The failure would occur on **read**, i.e. the very first
screen the taker opens.

**Contrast:** `MezmurSubmissionService` gets this right — it declares all four of its
dependencies at the top, and lazy-loads the two optional ones
(`AttendanceWarningService` inside `recalculateAttendanceWarnings`, with
`class_exists` + `require_once`).

**Recommended fix (not applied — this document is analysis only):** add
`require_once __DIR__ . '/MezmurSubmissionService.php';` to
`MezmurAttendanceService.php`'s header. The cycle is acceptable: `MezmurSubmissionService`
does **not** require `MezmurAttendanceService` (verified: its four requires are
`ReviewTransitionPolicy`, `SecurityAuditService`, `MemberCategory`,
`AttendanceSubmissionEventService`), so this is a one-way edge, not a cycle.

This is the single highest-value concrete change the archaeology produced.

---

## 13. Invariants, in one place

These are the rules the code actually enforces. Anything that violates them is a bug,
not a configuration.

| # | Invariant | Enforcement |
|---|---|---|
| I1 | One packet per **(date, section)** | `UNIQUE(attendance_date, section)` + canonicalised section in `upsert` |
| I2 | One mark per **member per date** | `UNIQUE(attendance_date, member_id)` (023); draft uses `ON DUPLICATE KEY UPDATE` |
| I3 | A **complete** submit must equal the live section roster | roster re-read in `saveSectionSheet`; `count()` + `array_diff()` both directions |
| I4 | Members not on the section roster are **always** rejected | `array_diff(submitted, roster) !== []` → DomainException (drafts included) |
| I5 | No future attendance | `$date > date('Y-m-d')` → DomainException |
| I6 | No invalid calendar date | regex + `checkdate()` |
| I7 | A **locked** packet cannot be written by a taker | `takerMayWrite` pre-check (409 `ALREADY_SUBMITTED`) **and** `upsert`'s `AND status IN (...)` guard **and** `isLockedForTaker` in the read |
| I8 | Only `submitted` packets may be decided | `ReviewTransitionPolicy::error` + `AND status='submitted'` in the UPDATE |
| I9 | Only an `approved` packet may be reopened | `AND status='approved'` in the UPDATE |
| I10 | Non-approve decisions need a reason ≥3 chars | `reviewPacket` stage 2 |
| I11 | Only `mezmur_dept` may reject/return/reopen | `REOPEN_ROLES` |
| I12 | Only admins may write through a lock | `WRITE_OVERRIDE_ROLES` / `force` |
| I13 | Two reviewers cannot both decide | `affected_rows < 1` → `code=conflict` |
| I14 | A section move never changes the member code or the QR | `MemberSectionChangeService` — `code_after = code_before` |
| I15 | A section move splits history at the effective date | `MemberSectionPeriodService::openPeriod` (half-open) |
| I16 | Only `submitted`/`approved` packets count toward risk | `ELIGIBLE_PACKET_STATUSES` + `packetFilter` |
| I17 | A legacy (packet-less) row counts as submitted | `LEGACY_ROWS_ELIGIBLE = true` |
| I18 | Sections are independent per date | one packet per (date, section); pinned by `mezmur_same_day_sections.php` |
| I19 | Audit is append-only, never deleting | `mezmur_attendance_audit`, `attendance_warning_events`, `attendance_submission_events` |
| I20 | Every write path is a prepared statement | all services; the only interpolation is validated ints + `MemberCategory::sqlSectionExpr` output |

---

## 14. Failure modes, and what actually happens

| Failure | Behaviour | Source |
|---|---|---|
| `mezmur_submissions` table missing | `upsert` returns the sql/024 hint; `packetStatus`/`resolvedStatus` degrade to `null`/"no packet"; sheets work as legacy | [CODE] |
| `member_section_periods` missing | `sectionOnDateSql` returns `''` → `analyticsSections` falls back to current section; `openPeriod` returns `false`; moves still work | [CODE] |
| `member_department_periods` missing | `exclusionSql` returns `''` → **everyone appears on every sheet** (fail-open) | [CODE] |
| `members.photo_url` missing | `photoSelectExpr` probes and substitutes `NULL AS photo_url` | [CODE] |
| Warning tables missing / `attendance_v2` off | alerting silently inert; attendance unaffected | [CODE] |
| Marks query throws in `fetchSectionSheet` | caught → unmarked sheet rendered | [CODE] |
| Audit insert throws | caught + `error_log`; the business write **still succeeds** | [CODE] |
| Rollup throws | caught, `$lastError` set, `error_log`; review/save still succeed | [CODE] |
| Review decided twice | second gets `409 conflict` and a "refresh" message | [CODE] |
| Save races a roster change | `DomainException` → 409 `WORKFLOW_REJECTED` with "Reload and try again" | [CODE] |
| Taker saves an already-submitted section | 409 `ALREADY_SUBMITTED` | [CODE] |
| Phone storage full during autosave | blocking on-screen error; section switch refused until resolved | [CODE] |
| Offline | queued in `pending_mezmur`; retried with the same `client_op_id` | [CODE] |

**The pattern is consistent and deliberate:** *business* failures are loud (DomainException
→ 409 with an actionable message); *auxiliary* failures (audit, warning, rollup,
notification) are logged and swallowed so a secondary system can never fail a primary
write.

> **The one place this pattern is dangerous [DERIVED]:** `fetchSectionSheet`'s mark-load
> `catch { $marks = []; }`. If the query fails for a *real* reason (e.g. an inconsistent
> copy of `mezmur_attendance`), the taker sees a perfectly plausible **blank** sheet. If
> they then save a draft, the upsert writes only what they tapped — existing marks are
> preserved by the merge, so no data is lost. But if they **submit**, `requireComplete`
> forces a full sheet, the delete-then-insert **replaces** the section's marks with what
> was on screen. A silently degraded read plus a complete submit can therefore wipe good
> marks. The window is narrow (the roster query and the marks query hit the same server in
> the same request), but the failure is silent instead of loud, which is the same shape of
> defect as the blank-roster bug fixed in #116.

---

## 15. Scale characteristics

| Concern | Mechanism | Ceiling |
|---|---|---|
| Roster per section | `ORDER BY section, student_name, father_name`; no pagination on the sheet | Full section in one response (production ህጻናት ≈ 464, so fine) |
| Batch insert | statement recycled every 500 rows | unlimited |
| Sheet payload | `count($records) > 500000` → "The sheet is too large." | 500k |
| Section move batch | `MAX_BATCH = 500` | 500 |
| Inbox page | `per_page` clamped to 100 | 100 |
| Analytics page | `clampPerPage` → min 25, max 100 | 100 |
| Section picker | `LIMIT 200` distinct sections | 200 |
| Review detail rows | `LIMIT 100000` | 100k |
| Analytics window | hard 2-year cap, default 90 days | 2 years |
| Rollup months | `MAX_MONTHS_BACK = 36` | 36 |

Aggregation is **server-side** in every analytics method — *"raw marks never leave
here"* (`MezmurAttendanceService` header). No client ever receives the mark table.

---

## 16. Observations and open questions

### 16.1 Concrete findings (ranked)

1. **`MezmurAttendanceService` does not require `MezmurSubmissionService`** while calling
   it unguarded on the sheet-read path. Every current caller loads both, so it is latent —
   but it is the exact fault class that produced the `39c7f1` incident and that
   `test_class_dependency_closure.py` guards. **Fix: one `require_once`.** (§12.3)
2. **Point-in-time section attribution is applied in exactly one of six readers**
   (`analyticsSections` only). Packet detail, packet-presence checks, per-member analytics
   and the risk engine all use *current* section. Historical aggregates are right;
   historical *drill-downs* can misfile a mark after a move. (§3.3)
3. **The section vocabulary exists in three hand-maintained copies** — `SECTION_ALIASES`,
   `sqlSectionExpr`'s `CASE`, and `sql/108`'s backfill `CASE`. Nothing enforces agreement.
   (§3.2)
4. **`force`/override is granted on the web route and absent on the mobile route** — an
   admin can override a locked packet from a browser but not from the phone. Undocumented
   asymmetry. (§5 Step 6c)
5. **`PacketLock.viewOnlyHint()` says "Only Education can change this"** and is shared
   with the Mezmur/teacher screens. Wrong department named for two of three callers. (§5
   Step 5)
6. **Analytics ignore packet state** while the risk engine and rollup honour it, so
   Analytics and the Monthly attendance report can legitimately disagree. (§11)
7. **The `fetchSectionSheet` mark-load swallow** can pair a blank screen with a
   complete-submit replace. (§14)
8. **Unassigned members accumulate no attendance and no warnings** — a silent blind spot
   for the exact pastoral problem the system exists to catch. (§4.4)

### 16.2 Explicit UNKNOWNs

These cannot be settled from the repository. I will not guess them.

- **Is `sql/108` applied in production?** The code degrades gracefully either way, so
  behaviour differs (history split vs. re-attributed) without any error. Only a schema
  probe on the live DB answers it. `?diag=2` and `action=schema` are the tools.
- **Is `FEATURE_ATTENDANCE_V2` on?** If off, all alerting is inert and every measurement
  above about warnings is a description of dormant code.
- **Actual row counts** in `mezmur_attendance` / `mezmur_submissions`, and whether
  pre-023 rows still carry a NULL `attendance_date`.
- **Whether `mezmur_attendance_audit` is being written in production** — every writer
  swallows exceptions, so the table could be silently empty and nothing would report it.
- **The real production PHP version** and therefore whether `query` failures throw or
  return `false` (the code handles both, but the failure text differs).
- **Whether any admin actually uses the mobile override path** — the code permits it
  nowhere, but `attendance_taker` (legacy) accounts are still accepted and their real
  privilege assignment is a data question.

### 16.3 What I did *not* analyse

- Hymn library, media, and art planes (`MezmurHymnService`, `MezmurMediaService`,
  `MezmurArtService`) — reachable from the same controller but unrelated to attendance.
- The Education-side packet workflow in depth (used only as the comparison model).
- `InfoAnalyticsService` / `attendance_rollup` (sql/027) — the Information department's
  cross-source read model. Its Mezmur source is fed by the same tables but it is a separate
  reporting plane; §2.1 names the table, nothing more.
- `IdentityCodeService` / `PositionSyncService` behaviour beyond their role in a section
  move.

---

## 17. FINAL STATUS

**Analysis scope:** complete for the Mezmur attendance workflow as requested — section
mechanics, lifecycle and process states, every step, the database, the files, the code
paths, and the dependency graph.

**Delivered:** this document. **No code was modified**; the working tree carries only this
new file.

**Verified (by static reading at `e2f373f8`):**
- ✅ Schema: `sql/022`, `023`, `024`, `027`, `041`, `072`, `073`, `074`, `108` — table
  shapes, keys, backfills, dedupe semantics.
- ✅ Code: `MezmurAttendanceService` (907 L), `MezmurSubmissionService` (1009 L),
  `AttendanceWarningService` (920 L), `AttendanceRiskService` (397 L),
  `AttendancePolicyService` (242 L), `AttendanceMonthRollupService` (664 L),
  `MezmurSectionService` (475 L), `MemberSectionChangeService` (208 L),
  `MemberSectionPeriodService` (325 L), `MemberCategory` (306 L),
  `DepartmentStatusService` (530 L), `ReviewTransitionPolicy` (167 L),
  `AttendanceSubmissionEventService` (191 L), `SectionRosterService` (533 L).
- ✅ Controllers: `admin/api_mezmur.php` (1563 L), `api/v1/routes/mezmur.php` (777 L).
- ✅ Clients: `frontend/js/mezmur.js` (3733 L), `mezmur_dept.php`,
  `mezmur_attendance.dart` (1269 L), `api_service.dart`, `sync_service.dart`,
  `local_db.dart`, `packet.dart`.
- ✅ Tests: `tests/smoke/mezmur_phase5_smoke.php`, `tests/smoke/mezmur_same_day_sections.php`.
- ✅ Dependency closure walked statically → **one defect found** (§12.3).

**NOT verified — no runtime was available:**
- ❌ No PHP executed, no MySQL touched, no endpoint called, no migration applied.
- ❌ No claim in this document about *current production behaviour* is empirically
  confirmed. Every behavioural statement is "the code does X", not "the system did X".

**Confidence:** high on code paths, schema intent, guards, and the role matrix (all read
directly). Medium on **deployed** state (which migrations/flags are live) — see §16.2.
Low/absent on row counts and production data distributions.

**Highest-value follow-up:** the §12.3 missing `require_once`, which is a one-line,
zero-risk change that closes the same latent-fatal class as the `39c7f1` incident. I have
not made it, because this task was analysis only and no change has been requested.

*Nothing in this document was written to flatter the system. §12.3 is a real defect in
code I was asked to describe, and §16.1 lists eight more. Where the code and the comments
disagree, I have said so.*

---

## 18. Migration to class-based attendance (sql/109) — rollout and rollback

This section describes the change that moved the axis from **section** to **class**,
added the **virtual Unassigned bucket**, and closed the **one-class-per-year** hole.
It is written for whoever deploys it, because the two halves ship at different speeds
and the difference is the whole risk.

### 18.1 What shipped, and what deliberately did not

| Layer | State | Notes |
|---|---|---|
| `sql/109_mezmur_class_attendance.sql` | **shipped** | duplicate repair + generated-column unique keys + `mezmur_submissions` class columns |
| `MezmurClassService` | **shipped** | owns every "who is on this sheet" answer |
| Packet + sheet services | **shipped** | `fetchClassSheet`, `saveClassSheet`, `upsertClassPacket`, class read helpers |
| `admin/api_mezmur.php` | **shipped** | `classes` / `class_sheet` / `class_save_sheet` |
| `api/v1/routes/mezmur.php` | **shipped** | `classes`, `class-sheet` GET/POST |
| Department console (`frontend/`) | **shipped** | class picker + separate legacy history view |
| **Mobile taker screen (`mezmur_attendance.dart`)** | **NOT shipped** | still section-keyed |

The mobile screen is the taker's surface, and it is the one piece that could not be
written honestly with the tooling available: there is no Dart toolchain in this
environment, so a rewritten screen cannot be compiled, let alone run, and an
uncompiled attendance screen is worse than an old one.

### 18.2 Why the old screen keeps working, and what it writes

The taker app still posts to `POST /mezmur/sheet`. That path is untouched, and it is
**safe to leave untouched** because `saveSectionSheet()` takes its roster from
`sectionRoster()`, which re-derives the section from the member's *current* section
values (`members.current_class_id` → `spiritual_education` → `age_group`), not from the
new class tables. Requirements the old path already met:

- It rejects any member who is not on the roster it just computed, so a stale sheet
  fails loudly instead of writing marks onto the wrong people.
- It refuses to record a future date.
- Its packet is marked legacy (`class_id IS NULL AND is_unassigned = 0`), so
  `class_key_lock` is generated NULL and it can never be read as, or block, a class
  packet.
- It writes the same `mezmur_attendance` rows the class path writes. **Marks are
  marks**: a mark the old section flow records is the mark a class sheet will read for
  that member on that date.

What the department LOSES until the mobile screen ships: the section flow still cannot
mark a member whose section values are empty — precisely the members the Unassigned
bucket exists for. Those members remain invisible to the taker app, exactly as before
this change. The console can *see* them; the app cannot yet mark them.

### 18.3 Deployment order (this order, not another one)

1. **Back up `class_enrollments` and `mezmur_attendance`.** Part 1 of sql/109 repairs
   duplicate enrolments by closing superseded rows. That is a data change.
2. **Apply `sql/109` BEFORE deploying the code.** The class reads filter on
   `class_key_lock = 1`; that column does not exist until the migration runs. The
   migration header says this too.
3. Run the five verification queries at the foot of sql/109. In particular confirm
   `uq_one_active_class_per_year` exists. If the duplicate repair could not finish,
   the ALTER is skipped by design and the guard variable reports it — the code still
   works, but the structural guarantee is absent and duplicates can reappear.
4. Deploy the code. A deployment that reaches step 4 with no current academic year
   (or more than one) will **refuse** the class endpoints with a remedy sentence
   rather than showing an empty school. That is intended.
5. Only then consider the mobile screen.

### 18.4 Rollback

- **Code**: revert the commit. The section endpoints, services and screens are all
  still present and unchanged; nothing in the class work removed them.
- **Schema**: safe to leave in place. sql/109 only *adds* columns and keys, and every
  added column is nullable or generated. The one thing not to do is drop
  `uq_one_active_class_per_year` to "get out of trouble" — that re-opens the
  one-member-two-classes bug this change exists to close.
- **Data**: the duplicate repair closed superseded enrolments as `transferred`. Undoing
  it means re-activating those rows, which will now fail while the unique key exists —
  by design. Restore from the step-1 backup if a repair kept the wrong row.

### 18.5 The three things future code must not do

1. **Do not answer "who is on which sheet" anywhere but `MezmurClassService`.** Two
   answers that disagree is how a member ends up marked on one sheet and absent from
   another.
2. **Do not create a `classes` row for Unassigned.** It would appear in Education's
   class pickers, timetable and gradebook, and the department's bucket would start
   leaking into the school's academic record.
3. **Do not add a second active enrolment to move a member.** Use promotion or
   transfer. The unique key will now refuse the insert, and that refusal is the point.

### 18.6 The mobile taker screen (done)

`Mobile/wbws_flutter_app/lib/screens/mezmur/mezmur_attendance.dart` is class-keyed:
`_classes` / `_selectedClassId` (an `int`, where **0 is the Unassigned bucket**), a
`DropdownButtonFormField<int>` picker, and `getMezmurClassSheet` / `saveMezmurClassSheet`
on the wire. `_classLabel` renders `Name · members`, and for the bucket it renders the
bucket rather than a dash. A deep link may name a class id or a legacy section name; the
latter resolves to that section's first class.

**The outbox key was not migrated, deliberately.** `pending_mezmur`'s business key is
`(date, section)` and it is the F8 data-loss surface: changing it would strand every
packet queued by an older app. Instead a class sheet rides the same column under an
opaque bucket, `class:<id>`:

| Concern | Legacy (section) | Class (sql/109) |
| --- | --- | --- |
| Outbox bucket | `A`, `B`, … (bare) | `class:12`, `class:0` |
| Sheet cache | `cached_mezmur_sheet` key `(date, 'A')` | key `(date, 'class:12')` |
| Picker cache | `cached_mezmur_sections` row **1** | row **2**, payload `{year, items}` |
| Drain target | `saveMezmurSheet(section:)` | `saveMezmurClassSheet(date, classId)` |

`sync_service.dart` parses the prefix in exactly one place (`_mezmurClassIdFromBucket`)
and routes on it, so a phone that updated mid-day drains **both** shapes. No migration,
no data loss, and `localDatabaseSchemaVersion` stays 43 — the `section` column is TEXT
and is used as an opaque key, which is why no schema change is needed.

Two cache-shape faults were found during this work and are fixed:

* `cached_mezmur_sections` was created with `CHECK (id = 1)`, so the class picker's row 2
  could never be inserted — and the cache path swallows the exception, so the symptom
  would have been "the class picker is empty when offline", exactly when a cached picker
  is the only one there is. Both definitions now allow `id IN (1, 2)`, and
  `_relaxMezmurPickerCheck` rebuilds the table once on open for devices that already
  carry the old shape (SQLite cannot drop a CHECK with ALTER).
* The `oldVersion < 10` branch SELECTed `section` from a v9 `cached_mezmur_sheet` that
  may not have the column, aborting the migration and stranding an unreadable cache. The
  shape is now probed first; an unknown shape is dropped, which is safe for a read cache.

**Rollback.** Revert the app; nothing server-side is orphaned. Packets already queued
under `class:<id>` stay readable by the current build but not by an older one, so a
rollback should be paired with letting the outbox drain (Sync Center shows the count).
Sheets already submitted remain valid class records — `saveSectionSheet` is untouched,
so older clients keep working against the same server.

**Known approximation, restated.** `class_enrollments` holds current state only, so the
history view maps *reading*, not marks: a past sheet opened in "Section history (legacy)"
shows the section it was taken under, and no mark is rewritten.
