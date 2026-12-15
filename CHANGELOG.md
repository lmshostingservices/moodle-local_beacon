# Changelog

All notable changes to the Beacon (local_beacon) plugin are documented here.

## [v2.21.0] - 2026-12-14
- **New: BBB class engagement report** (Engagement family). One row per person per
  BigBlueButton class: BigBlueButton activity, class start, role (moderator or viewer), joined, left,
  times joined, time in class, talk time, times talked, chat messages, hand raises, poll votes,
  reactions, webcam time and screen share time. Filters: category, course, group, trainer,
  cohort and date range. Teachers see only the classes in courses they teach; admins see
  everything.
  - Reads the engagement figures mod_bigbluebuttonbn already stores after each class. This needs
    **Register live sessions** on (Site administration > Plugins > Activity modules >
    BigBlueButton > Experimental features) and a BigBlueButton server that sends the figures.
    Classes held while it was off are not listed. A dash means the server did not send that
    figure (older servers send fewer).
  - Only the rows on the current page are decoded, so the report stays fast on large sites.
- The upgrade switches the report on for sites that saved their own "Choose what shows" list.
- New test `tests/bbb_engagement_test.php`.
- **Fixed:** course, activity, cohort and other names containing "&" showed as "&amp;" in report
  tables, the teacher scope banner, the filter lists and chart labels. Names now reach the page as
  plain text and are escaped once. New test `tests/plain_names_test.php`.

## [v2.20.2] - 2026-12-14
- **Security: CSV downloads and emailed CSV reports are now spreadsheet-safe.** A cell that
  starts with =, +, -, @, a tab or a carriage return (for example a course or learner name typed
  as a formula) gets a leading apostrophe, so Excel, LibreOffice and Google Sheets show it as text
  instead of running it. Plain numbers such as -5 are unchanged. This covers report downloads,
  chart data downloads and scheduled email deliveries.
- Nothing to do after upgrading.

## [v2.20.1] - 2026-12-11
- **Fixed: the new SCORM and YouTube reports were missing from the Reports list after
  upgrading to 2.20.0** on sites that had saved their own choice under "Choose what shows".
  The upgrade now ticks SCORM activity, SCORM attempt detail, SCORM question responses,
  YouTube engagement and YouTube videos on those sites (the YouTube reports still only
  appear when the YouTube Engagement Tracker is installed). Fresh installs and sites that
  never changed "Choose what shows" were not affected. Nothing to do: update the plugin.
- New test `tests/switch_on_reports_test.php`.

## [v2.20.0] - 2026-12-10
- **New: SCORM reports from the packages' own tracking data** (Assessment family). Teachers
  see only the courses they teach; admins see everything.
  - **SCORM activity**: one row per learner per SCORM — best status across attempts
    (passed, completed, failed, incomplete, not attempted; SCORM 1.2 and 2004), best and
    latest score, total time, attempts, first opened, last accessed. New **SCORM status**
    filter.
  - **SCORM attempt detail**: one row per attempt per SCO with every standard value the
    package recorded — completion and success status, score raw/min/max/scaled, total and
    session time, progress, bookmark, entry, exit, credit, mode, questions answered and
    correct, objectives, saved-progress size, comments, started and last updated.
  - **SCORM question responses**: one row per interaction — question ID and text, type,
    learner answer, correct answer, result, weighting, time taken, answered at.
  - New tests `tests/scorm_activity_test.php`.
- **New: YouTube engagement reports** (Engagement family), for sites running the
  YouTube Engagement Tracker (`local_youtube_tracker` 1.2.0 or later). They appear
  automatically when the tracker is installed and are hidden otherwise.
  - **YouTube engagement**: one row per learner per video per page — the page (activity
    or course page), the video (linked to YouTube), how much of it they actually played
    (skipping does not count), minutes, number of views, first and last watched.
    New **Watched** filter: 90% or more / half or more / under half.
  - **YouTube videos**: one row per video per course — viewers, how many watched 90% or
    more, average watched, total minutes, last watched.
  - Both have the usual course, category, group, teacher, cohort and date filters, and
    CSV/PDF export.
  - New tests `tests/youtube_engagement_test.php`.

## [v2.19.1] - 2026-12-09
- **Fix: Grade type None assignments stuck in the Marking Queue.** Assignments whose
  Grade type is None (`assign.grade = 0`), such as self-assessment checklists and other
  drop-box activities, can never be graded, but their submissions stayed in the queue
  forever. They are now left out everywhere the "awaiting marking" rule is used:
  - **Marking Queue** and **My marking queue** reports.
  - **Trainer badge counts and marking digest** (refresh task).
  - **Awaiting marking** and **Marking backlog (days)** stats.
  - **Feedback rate** KPI (None submissions no longer count against it).
  - **Marking backlog by age** and **Backlog by course** charts.
  - **Assignment status** report: a None assignment now shows 0 pending.
  - Point (positive) and Scale (negative) assignments are unchanged.
  - New regression test `tests/grade_type_none_test.php`.

## [v2.19.0] - 2026-12-03
- **New report: Digital badges (Credly)** (Compliance). One row per badge recorded by
  Credly Badges (local_credly): learner, email, course, badge, assessment, grade %,
  **Issue status** (Issued, Pending, Processing, Failed, Cancelled), **Date issued**,
  **Credly status** (Pending, Accepted, Rejected, Revoked), **Accepted** date and a
  **View badge** link to Credly.
  - Filters: category, course, group, trainer, cohort, Issue status, Credly status and
    date issued.
  - Shown only on sites with local_credly installed. Credly status and Accepted need
    local_credly 1.0.5 or later; on older versions they stay blank. Switched on for
    existing sites by the upgrade.
- **Fix: dates on the 1st-9th of each month.** Moodle's `userdate()` drops the day's
  leading zero unless told not to, so on those days Beacon produced `2026-12-3` and
  `2026123` instead of `2026-12-03` and `20261203`. Fixed in all 15 places:
  - The **trainer marking digest** was not sent on the 1st-9th (today's key looked
    smaller than last month's).
  - **KPI snapshots** taken on the 1st-9th were deleted by the 13-month clean-up and
    sorted out of order in sparklines and "vs last period" comparisons.
  - **Custom date ranges** were dropped on those days from saved views, scheduled
    deliveries, drill-through links and the date inputs.
  - The upgrade converts day keys already stored in the old form. Snapshots that the
    clean-up already deleted can't be recovered.
  - Download file names now always use YYYYMMDD.
  - New regression tests (`tests/daykeys_test.php`); `marking_activity_test` no longer
    fails on those days.
- Removed `classes/local/catalogue.php.orig`, a stray backup file shipped in v2.18.0.
- **Fix: wrong results on MariaDB/MySQL.** A MariaDB optimizer bug drops rows when an
  enrolment subquery uses GROUP BY with no aggregate and the report then checks the
  learner's gradebook role (most reports do). Unit results, Course total check,
  Recertification status and other enrolment-based reports could leave learners out,
  and the Unit result filter could return nobody. Those subqueries now use SELECT
  DISTINCT (same result on every database). PostgreSQL sites were not affected.
- **Moodle Plugin CI passes again** (it had failed since v2.17.1, so no CI release
  ZIP was built for those versions). Code style, PHPDoc parameter lists, two misplaced
  docblocks, eight JavaScript lint warnings, an unhandled clipboard promise in Report
  Studio, and the stylesheet's formatting (whitespace only: the rules are unchanged).
  No change to how Beacon looks or behaves.

## [v2.18.0] - 2026-11-30
- **New report: Recertification status** (Compliance). One row per learner in every
  course with a Course Recertification (local_recertify) schedule, colour-coded:
  - **Overdue** (red): progress was reset and the course has not been completed
    again since the reset ran.
  - **Due soon** (amber): the learner has been sent the plugin's advance warning
    and has not completed since. On a schedule counted from completion, a warning
    dated less than one interval after the learner's completion is ignored, because
    an earlier schedule type sent it and that date no longer applies.
  - **Current** (green): completed, or holding an imported completion, and not
    yet due.
  - **New** (grey): no completion on record. A new neutral badge style.
  - **Previous completion** is the course completion date local_recertify saved
    just before the reset. If it saved none, the backdated enrolment start date
    (start more than a day before the enrolment was created, which is how
    spreadsheet imports bring in a previous completion) is shown, marked
    "(imported)".
  - **Due date** is when the reset fell due for overdue learners. For everyone
    else it is the next reset, using local_recertify's own schedule arithmetic,
    so both plugins always agree.
    It supports local_recertify 1.5.0's new "From last completion" schedule type.
  - Also shows **Completed** (current completion) and **Reset on**.
  - Filters: category, course, group, trainer, cohort and **Status**. Only
    learners in the gradebook's graded roles are listed.
  - Shown only on sites with local_recertify installed. Switched on for existing
    sites by the upgrade.
- Tested on Moodle 4.5 with PostgreSQL 16 and MariaDB against seeded learners,
  after running local_recertify 1.4.1's real scheduled task (resets and
  warnings).

## [v2.17.1] - 2026-11-30
- **New report: Course total check.** Lists learners whose Course total showed
  100% in Grade changes but whose unit is not Competent now (NYC or Incomplete),
  with student ID, the date it showed 100%, the tasks not yet C and the current
  Course total. Use it to find student management system results that were set to
  Competent from a Course total and need correcting. Includes ended enrolments.
  Filter by date to the period Grade changes was used, and download as Excel.
- **Grade changes:** Course total rows are now labelled *Course total (at that
  time)*, and the description says plainly that a Course total row is a snapshot
  that only counts the tasks graded by then, not a unit outcome.
- The upgrade switches the new report on for existing sites.

## [v2.17.0] - 2026-11-30
- **New report: Unit results.** One row per learner per unit, showing whether
  every assessment task is competent:
  - **Unit result:** *Competent* only when every task is graded C (or meets its
    Grade to pass). *NYC* when any task is NYC. *Incomplete* when nothing is NYC
    but a task has no grade yet.
  - **Tasks C** (e.g. 2 of 4), **NYC** and **Not graded** counts.
  - **Tasks not yet C** names each outstanding task with its result, e.g.
    "Assessment Task 3 (not graded); Assessment Task 4 (marked, not released)".
    "Marked, not released" picks up assignments graded but held by the marking
    workflow, which the gradebook does not yet count. Click it to open the
    learner's gradebook.
  - **Course total** as the gradebook shows it now, side by side.
  - Filters: category, course, group, trainer, cohort, **Unit result**, **Course
    total** (Reached 100% / Did not reach 100%) and last result date. Combine
    *Course total: Reached 100%* with *Unit result: NYC + Incomplete* to find
    learners whose Course total says 100% but who are not competent.
  - Why: with Natural aggregation and "Exclude empty grades" (Moodle's default),
    the Course total only counts tasks that have a grade. A learner with 2 of 4
    tasks graded C shows 100%. The Course total is not a safe signal for
    competency.
  - Tasks are every graded activity and gradebook item, except attendance and
    items weighted 0. Scale words are read so that *Not Yet Competent*, *NYC*,
    *Unsatisfactory* or *Fail* never count as competent, whatever order the scale
    is in. Only learners in the gradebook's graded roles are listed.
- Grade changes and Marked assessments descriptions now point to Unit results for
  deciding unit outcomes.
- The upgrade switches the new report on for existing sites.

## [v2.16.1] - 2026-11-24
- **Course total on the marking reports.** Moodle recalculates a learner's Course
  total the moment a task is marked. Beacon now ties that change to the marking:
  - **Marked assessments** has a new **Course total** column showing the learner's
    Course total just before and just after each task was marked (e.g. 94% → 100%).
  - **Marking activity** has a new **Course total 100%** column: how many learners'
    Course total reached 100% as a direct result of each trainer's marking in the
    period. Click it to list those tasks.
  - New **Course total** filter on both reports: *Reached 100%* or *Did not reach
    100%*, so result updates can be driven from marking that completed a unit.
  - Matching uses the grade history row written for the same learner, course and
    trainer within seconds of the mark. It needs grade history, which is on by
    default.

## [v2.16.0] - 2026-11-24
- **New report: Marking activity.** One row per trainer showing how many assessment
  tasks they marked in the period: assignments graded, quiz attempts with questions
  marked by hand (e.g. essays), gradebook items entered, the total, how many
  learners and when they last marked. Each learner's task counts once per attempt,
  so a resubmission marked again counts again. Automatic recalculations, course
  totals, auto-marked quiz questions and quiz edits or regrades are not counted.
  Defaults to the last 30 days. Filter by category, course, group, cohort, date
  range and Trainer (here Trainer means "marked by"). Teachers see only marking for
  the learners they teach.
- **New report: Marked assessments.** Every task behind those counts: trainer,
  learner, email, course, assessment, type, attempt, result (scale word such as
  C / NYC, or a percentage) and date marked. Each assessment links to its grading
  or review page. Click a trainer's total in Marking activity to open this list,
  carrying the same filters.
- **Fixed: Grade changes showed impossible results such as 202%** after a quiz was
  edited. When an activity's settings change (e.g. a quiz's maximum grade),
  Moodle recalculates every learner's grade and writes extra history rows partway
  through. Those automatic recalculations are no longer listed for activity and
  gradebook items. Each remaining result is shown against the maximum grade in
  force when it changed. Course and category totals are unchanged.
- The upgrade switches both new reports on for existing sites.

## [v2.15.0] - 2026-11-18
- **New: Student feedback report.** Survey results from AI Knowledge Check (survey
  mode), matched to the workshop each learner was booked into (Workshops plugin,
  local_workshops). Filter by Moodle course, linked workshop, workshop date range,
  customer and cohort. The page shows:
  - headline tiles: responses, response rate (against learners marked Attended),
    positive answers and knowledge change
  - a before-and-after chart for the two knowledge self-ratings, with how many
    participants rated themselves higher
  - a stacked bar for every rating question, coloured green to red with neutral
    answers in grey
  - every comment for each free-text question
  - a participant table with one column per question.
  Download as Excel or CSV in the same layout as the previous LMS export, or print or
  save as PDF (the participant table prints on landscape pages). A **Hide participant
  names** option replaces names with Participant 1, 2, … on screen and in every
  download. Teachers see only the learners they teach. The latest finished attempt per
  learner is reported. Cancelled bookings are ignored, and older bookings without a
  Moodle account are matched by email. The report only appears when both plugins are
  installed.
- **Fixed: Activity completion — by activity was hidden on existing sites.** Sites save
  their report selection when Beacon is installed, so this report never appeared unless
  an admin ticked it. The upgrade now switches it on, along with Student feedback.
- Reports can now require more than one optional plugin (`requirestables`).

## [v2.14.6] - 2026-11-05
- **Fixed: Report Studio charts ran past the right edge of their panel** on some
  screen widths, cutting off the last bar or label. Charts now always fit the canvas.

## [v2.14.5] - 2026-11-05
- **Report Studio correctness rebuild.** Tested against seeded Moodle 4.5, 5.2 and
  5.3 sites: 54-request main set and 21-request held-out set all match independently
  computed answers, and per-course learners, teachers and completion rates match
  Moodle's own enrolment, role and completion APIs.
- **Roles.** "Learners/students" now means people with a Student-type role in the
  course; "teachers/trainers/assessors/staff" means Beacon's configured teacher
  roles; "users/accounts" means every active account. Previously every request
  counted everyone, so "total teachers" returned the number of enrolments.
- **Enrolments.** Counted once per person per course (a second enrolment method no
  longer double-counts); suspended, expired and not-yet-started enrolments are
  excluded.
- **Completion rate** is per enrolment, not per distinct person across all courses.
- **Breakdowns only when asked.** "Course completion rate" is one figure; only
  "by / per / each …" or "monthly / over time" produces a breakdown.
- **Quiz scores and pass rates** use each learner's final quiz grade and the quiz's
  own pass mark (50% when none is set), instead of averaging every attempt against a
  fixed 50%. Quiz attempts exclude previews and unfinished attempts.
- **Activity completions** exclude failed completions and activities being deleted.
- **"Not logged in for N days"** now includes people who never logged in; "dormant"
  means logged in before but not in N days.
- **Fixed SQL errors** on "Learners by activity" and similar (duplicate parameter).
- Percentages show one decimal place. New wording understood: "completion by
  course", "enrolments in the last N days", "haven't logged in in N days", "the e
  course". Requests about assignments, groups, cohorts, categories, gradebook or
  managers now carry a clear "can't build that yet" caveat.

## [v2.14.4] - 2026-11-05
- **Fixed: Report Studio filtering every report to the wrong course.** Course names
  in a request now only match whole words, so a short name like "CE" no longer
  matches the letters inside "since" or "attendance", and one-letter short names
  (e.g. a course called "e", which previously matched almost every request) are
  ignored. Words Beacon uses to describe
  reports (course, completion, learners, enrolments, quiz, month and the rest of its
  vocabulary) no longer count as a course name, so a course called e.g. "Test Course
  for Learners" can't capture "completion rate by course". Naming a course on
  purpose still works ("completion in CE", "learners in Coxswain").

## [v2.14.3] - 2026-11-05
- **Report Studio redesigned as a workspace.** A compose panel on the left (larger
  prompt box, Enter to build), a "How Beacon read it" recipe that shows each building
  block (data, measure, grouped by, filters, one row per), and examples as one-click
  rows. On the right, a canvas with a Chart / Table switch, row count, Download CSV,
  a single-figure view for totals, an empty-state guide, and the SQL in a code panel
  with a Copy button. Works in light and dark mode; the dark-mode toggle on this page
  now works.

## [v2.14.2] - 2026-11-05
- **Report Studio menu item.** "Report Studio" is now a tab in Beacon's page tab bar
  (Overview · Stat cards · KPI gauges · Reports · Charts · Report Studio) on every
  Beacon page, the Report Studio page now shows the same tab bar, and the Beacon
  dropdown in the main navigation highlights it while you're on it. Course-scoped
  teachers keep their course context when switching to Studio.

## [v2.14.1] - 2026-11-04
- **Report Studio — hardened after a 200+ query QA pass** (0 SQL errors across 131
  adversarial queries). Stronger course-name matching (distinctive words like
  "Coxswain" or "Shipboard Safety" now resolve a course on their own); learner-grained
  queries scope correctly to a named course; **out-of-scope requests now return an
  honest caveat** ("Beacon can't build a report on that yet") instead of a confident
  wrong number — covering demographics, badges, certificates, revenue, forum, page
  views, attendance, duration, surveys, per-learner lists, grade distributions, marking
  workload, multi-course membership and ranked/side-by-side comparisons; added phrasings
  (bare "dormant"/"inactive", "never started", "hasn't logged in"); fixed a group-by
  mis-fire ("rank courses by completion" now groups by course).

## [v2.14.0] - 2026-11-04
- **New feature: Report Studio.** Describe a report in plain English and Beacon builds
  it — mapping the words onto a curated catalogue of safe building blocks, showing
  "here's what I read that as", running **read-only, teacher-scoped, hand-written SQL**,
  and **auto-choosing the chart** (bar / line / doughnut / headline). **No AI, no AI
  credits, no ChatGPT**; "Show the SQL" reveals the exact query. Covers enrolments,
  learners, quiz attempts and activity completions, with filters (course, completion
  status, not started, inactivity windows, enrolled-since, active/dormant/never) and
  group-bys (course, status, month, activity type, quiz).
- **Verified on Moodle 5.3** (installed and upgraded on PostgreSQL). `supported` raised
  to 5.3.

## [v2.13.0] - 2026-10-30
- **New report: Activity completion — by activity.** The per-learner companion to
  Activity completion. One row per learner per completion-tracked activity,
  listing each activity (quizzes, books, assignments …) with its **type**,
  whether the learner has **completed** it, and **when**. Activity names and
  types are resolved through Moodle's module info, so every activity type is
  supported. Only tracked, visible activities are listed.
- **Verified on Moodle 5.2** (installed and run on MariaDB): plugin installs and
  upgrades cleanly, and reports execute end to end. `supported` raised to 5.2.
  (Activity completion totals confirmed to match Moodle's own activity completion
  report exactly.)

## [v2.12.0] - 2026-10-28
- **Student absence alert rebuilt around disengagement.** The report now flags
  actively-enrolled learners in an ongoing class who have **6 or more sessions
  marked Absent since they last attended** (6 = two weeks at three sessions a
  week) — rather than simply 2+ absences ever. New columns: Sessions held,
  Attendance %, Absent since last attended, Days since last attended, and Last
  attended (Student ID removed; Email kept).
  - **Attended now counts Present *and* Late** everywhere (last attended,
    attendance %, absent-since).
  - **Excused / Authorised is removed from the total** — it counts as neither
    attended nor absent, so it neither helps nor hurts the percentage and never
    counts toward the 6.
  - Only **active enrolments** in **ongoing classes** (course not past its end
    date) are included; learners who have never attended are shown and labelled
    "Never attended", sorted to the top. Sort: most absences-since-last-attended
    first, then most total absences.
- **New "Moodle Workplace" report family/tag.** A dedicated colour-coded family
  (like Assessment, Compliance, …) ready for the forthcoming multi-tenant suite.

## [v2.11.1] - 2026-10-27
- Version bump for release. No code changes from 2.11.0.

## [v2.11.0] - 2026-10-27
Brings two parallel 2.10.x lines back together into one release.
- **Other plugins can now add their own stat cards, KPIs and reports.** New hook
  `\local_beacon\hook\collect_catalogue`: a listener calls `add_metric()` and
  `add_report()` with the same definitions Beacon uses for its own catalogue, plus
  the plugin's `component` for its strings. Ids must start with the plugin name
  (for example `fastgrade_turnaround`). Added items appear in the library, the
  Choose what shows page, KPI settings, exports, scheduled deliveries and the
  finder like any other. Fast Grade (local_fastgrade) uses this to add marking
  turnaround, backlog and feedback reports.
- **Fix:** the participation backfill no longer fails on PostgreSQL. It was testing
  text columns (such as BigBlueButton's `meetingid`) as course-module instance ids,
  which PostgreSQL rejects as a type error. Only integer columns are tested now.
- Includes everything from 2.10.0–2.10.2 below (Charts page, finder, Unified
  Grader support, charts on the Choose what shows page).
- Note: a separate build was also labelled 2.10.0 (27 Oct, the hook and
  backfill fix above). Its changes are all included here; 2.11.0 supersedes it.

## [v2.10.2] - 2026-10-26
- **Charts are now chosen on the Choose what shows page**, in a new Charts tab
  alongside Stat cards, KPI gauges and Reports — same check-list, select all /
  clear all and live counts. The separate "Charts shown" option in Beacon
  settings has been removed. The Charts page's "Choose what shows" button opens
  straight on the Charts tab. Charts for activities not installed on the site
  show as unavailable. Existing choices are kept.

## [v2.10.1] - 2026-10-26
- **Low-annotation PDF submissions now supports Unified Grader
  (local_unifiedgrader).** When Unified Grader is installed and grading
  assignments, its annotations are counted alongside Moodle's Annotate PDF:
  comments count as PDF comments; pen, highlight, text highlight,
  strikethrough, stamp and shape marks count as annotations. Assignments
  qualify even without Annotate PDF switched on, and **View PDF** opens Unified
  Grader's annotated PDF when it exists. Counting is done in portable SQL
  (verified on PostgreSQL and MariaDB, including non-Latin comment text).
- Compatibility check: Unified Grader saves grades through Moodle's assignment
  and quiz grading (assign_grades, gradebook, question engine), so every other
  Beacon report, stat, KPI and chart that reads grades or marking status works
  with it unchanged.

## [v2.10.0] - 2026-10-26
- **New Charts page** (also in the Beacon menu and page tabs) with 21 charts in
  five sections — Growth, Engagement, Progress, Assessment, Compliance:
  new enrolments, new user accounts, largest courses, enrolment methods; active
  learners, daily activity (90 days), busiest days of the week, busiest times of
  day, time since learners last visited; course completions, where learners are
  up to, completion rate by course; submitted vs graded, marking turnaround,
  marking backlog by age and by course, course grade distribution, average quiz
  score by course, quiz attempts; certificates issued, badges awarded.
  - Trend charts overlay the **previous period**, and every chart has a
    headline figure with the % change vs the previous period (coloured by
    whether the change is good — e.g. lower turnaround is green).
  - Filters: period (3/6/12/24 months), category, course and cohort. Built on
    Beacon's report filter engine, so teachers automatically see only their own
    learners and the student-email prefix applies.
  - Each chart: **Download CSV**, **Open report** (the related report, carrying
    the same filters), and Moodle's accessible "Show chart data" table.
  - Uses Moodle's built-in chart library (theme-aware, no third-party code).
    Months follow the viewer's timezone; activity patterns use permanent
    records (completions, submissions, attempts, posts), not the purgeable log.
  - Admins choose which charts appear (Beacon settings → Charts shown).
- **Finder on every library page and on Charts.** A search box (press "/" to
  jump to it) and type chips with live counts filter the cards instantly; cards
  are grouped under their type heading (People, Progress, Assessment,
  Engagement, Compliance, Operations) instead of one long list. The last search
  is remembered per page for the browser session.

## [v2.9.0] - 2026-10-26
- **Stat cards, KPI gauges and Reports now each have their own page.** The
  library keeps an **Overview** page (everything, as before) plus separate pages
  for Stat cards, KPI gauges and Reports, each with its own URL
  (`index.php?view=stats|kpis|reports`) and a tab strip to move between them.
  Only the selected section is computed, so the single-section pages load faster.
- **Beacon is now a dropdown in the top navigation**, listing Overview, Stat
  cards, KPI gauges and Reports. Teachers see only Overview and Reports (stat
  cards and KPI gauges are site-wide figures, shown only to site-wide viewers).
  Learners keep their single My reports link. The current page is highlighted.

## [v2.8.4] - 2026-10-26
- **Fixed: the Low-annotation PDF submissions report did not appear after
  upgrading.** Existing sites keep a saved report selection, so the new report
  was installed but switched off. The upgrade now adds it to the enabled reports
  automatically (as earlier releases did for their new reports).

## [v2.8.3] - 2026-10-26
- **Fixed: "Main navigation" placement showed no Beacon link on Moodle 4.x / 5.x.**
  Boost-based themes build the top navigation bar from Moodle's primary
  navigation, which ignores links added the older way. Beacon now registers the
  core `primary_extend` hook (db/hooks.php), so the Beacon link (staff) or
  My reports link (learners) appears in the top bar and is highlighted while
  you are inside Beacon. Themes that still use the classic navigation tree are
  unchanged.

## [v2.8.2] - 2026-10-26
- **Fixed: Grade changes showed course totals over 100% (e.g. 213%).** Percentages
  were worked out against the course total's item maximum. Moodle's gradebook
  measures course and category totals against each learner's *own* maximum
  (stored on the grade), which with Natural aggregation can differ greatly from
  the item maximum. The report now uses exactly the gradebook's rule — the
  learner's raw min/max as recorded at the time of each change for course and
  category totals (and for every item when the course's "Min and max grades used
  in calculation" setting is "from the grade"), and (grade − min) / (max − min) —
  so its figures match what the gradebook shows. Previous and New result are each
  measured against the maximum that applied at the time.

## [v2.8.1] - 2026-10-26
- **Low-annotation PDF submissions: added a View PDF column.** Opens the marked-up
  PDF the learner sees (Moodle's flattened Annotate PDF output) when the marker
  added any annotations or comments; when there is no markup, it opens the
  learner's submitted PDF instead, so the work itself can be checked in one click.
  Links use Moodle's own file permissions, so only staff who can view the
  submission can open them.

## [v2.8.0] - 2026-10-26
- **New report: Low-annotation PDF submissions** (Assessment family). Lists graded
  PDF assignment submissions where the marker left fewer annotations (lines, pen
  marks, highlights, shapes, stamps) and/or fewer PDF comment boxes than the
  minimums set by the admin — useful in language courses, where work graded with
  no corrections may be worth a second look (e.g. possible machine translation).
  Flags work for review; it does not establish misconduct.
  - Two new settings under Beacon settings: **Minimum annotations** (default: at
    least 1) and **Minimum PDF comments** (default: don't check). A submission is
    listed when it falls below either; 0 switches a check off. Changing either
    clears the report cache so it takes effect immediately.
  - Counts only released markup (not unsaved drafts), on the learner's latest
    attempt, on assignments with Annotate PDF switched on, and only once graded.
  - Columns: learner, email, course, assignment, submitted, grade (% or scale
    word), grader, graded on (links to the grader), annotations, PDF comments,
    written feedback, and a *Flagged for* status (red = no markup at all).
  - Filters: category, course, group, teacher, cohort, graded date range. Teachers
    are automatically scoped to their own learners, as on every report.

## [v2.7.0] - 2026-10-21
- **Marking digest email now lists each trainer's own queue.** The daily
  per-trainer digest previously sent only a count; it now includes a table of
  that trainer's outstanding items, produced by running *My marking queue* under
  the trainer's own viewer scope — so each trainer sees only their own learners'
  work, never anyone else's. (Addresses a scheduled, admin-owned delivery that
  had been emailing every course's marking queue to everyone.)
- **Marking queue: added a Teacher / Non-editing teacher column.** Each row now
  shows the trainer(s) responsible for that student — the course-level teacher
  always, plus any group-level teacher who shares a group with the student.
- **New site setting: Student email prefix.** When set (e.g. `aiop`), the learner
  reports count only accounts whose email begins with that prefix, filtering out
  staff/test logins. Blank leaves all accounts included. Applied to the marking
  queue and the enrolment, not-started, grade-summary, grade-changes and
  absence-alert reports.
- **Teacher filter no longer pre-ticks every group.** When a teacher opens a
  report their view is already limited to their own learners by viewer scope, so
  the redundant pre-selection of all of their groups (which cluttered the filter
  bar) has been removed.

## [v2.6.3] - 2026-10-14
- **Not started:** removed the Student ID column (added in v2.6.0 in error).
  The Email column and the Group filter remain.

## [v2.6.2] - 2026-10-14
- **Grade summary:** removed the Student ID column (added in v2.6.0 in error).
  The Email column and the Group filter remain.

## [v2.6.1] - 2026-10-14
- **Not started:** removed the Group *column* added in v2.6.0 — only the Group
  *filter* was requested. The Student ID and Email columns, the student-only and
  commenced-course fixes, and the Group filter all remain.

## [v2.6.0] - 2026-10-14
- **Not started report fixed and expanded.** It now counts only genuine
  **students** (users with a student role in the course), so trainers/managers
  enrolled in a course no longer appear; and it counts only courses that have
  **already commenced** (start date reached). Added a **Group** filter and
  **Student ID**, **Email** and **Group** columns. It remains course-level
  (based on course access), which is the intended behaviour.
- **Grade changes:** attendance grade items are no longer shown as assessments;
  numeric grades now display as a **percentage** of the item maximum (scale
  grades such as C / NYC still show the word); added a **Student email** column.
- **Grade summary:** added **Student ID** and **Email** columns and a **Group**
  filter.

## [v2.5.5] - 2026-10-13
- **Student absence alert: "Weeks missed" renamed to "Sessions missed".** The
  column counts attendance sessions marked Absent, and attendance sessions are
  not necessarily weekly, so the label now reflects what the figure actually is
  (and matches the report's description).

## [v2.5.4] - 2026-10-13
- **Fixed: Student absence alert reported "That report did not finish".** The
  query used a concatenated expression as the first column of a grouped query,
  which MySQL 8 rejects under ONLY_FULL_GROUP_BY (error 1055). It now uses a plain
  aggregate key, and the Absent/Present match uses inline literals instead of a
  bound LIKE, removing cross-database collation quirks. No data or schema changes.

## [v2.5.3] - 2026-10-13
- **Fixed: teachers were being shown the learner view instead of the reports
  library.** `local/beacon:view` is a system-level capability, but a teacher's
  role is assigned in their course(s), so at the site level they were treated as
  a learner and sent to "My reports". Beacon now recognises a user who teaches in
  any course as staff at the site level and opens the (viewer-scoped) reports
  library for them — their data is still hard-limited to their own learners.
  Applies to the navigation link and to the library, report, export, saved-view
  and scheduled-delivery pages. Managers and learners are unaffected.

## [v2.5.2] - 2026-10-13
- **Assignment status: added Group and Trainer filters.** You can now filter the
  report by group and/or trainer, and the Submitted / Graded / Pending counts
  update to reflect only that group's (or trainer's) students — so you can see
  how much is pending grading per group or per trainer at a glance. The filters
  scope the counted submissions (not just which assignments are listed), and a
  non-admin teacher's view is automatically limited to their own learners.

## [v2.5.1] - 2026-10-13
- **Marking queue now includes quizzes.** The *Marking queue* and *My marking
  queue* previously listed only ungraded assignment submissions. They now also
  list **quiz attempts that need manual grading** (e.g. essay/manually-graded
  questions), detected via the question engine (an attempt whose current question
  state is "needs grading"). Quiz rows deep-link to the quiz manual-grading
  report. The "Assignment" column is now labelled "Assessment", since it covers
  both assignments and quizzes.
- Note: the separate daily *marking digest* email still counts assignments only;
  extending it to quizzes can follow if wanted.

## [v2.5.0] - 2026-10-13
- **New report: Student absence alert.** Flags students marked Absent in 2 or
  more attendance sessions in a course, using the Attendance activity module
  (`mod_attendance`). Shows the student's name, student ID (idnumber), email,
  class (course), total sessions missed and the date they last attended, sorted
  from most to fewest absences. Absent/Present are matched by the standard status
  acronym (A/P) or description, so custom status sets still work. Reads from
  `attendance_log`; the report is hidden on sites without the Attendance module.

## [v2.4.0] - 2026-10-13
- **New report: Grade changes.** Highlights unit-level result changes for
  learners — for example a re-attempt moving from NYC to C, or a first result
  moving from blank to C. Each row shows the student, course (unit), assessment,
  previous result, new result and the date of change. Scale grades (e.g. C/NYC)
  are shown as words. The report defaults to the last 7 days and can be scheduled
  for a weekly email, making it easy to keep an external SMS (e.g. Wisenet) up to
  date. Reads from Moodle's grade history (`grade_grades_history`); the report is
  hidden if grade history is disabled on the site.

## [v2.3.6] - 2026-10-09
- **Marking queue: added a Course column.** The staff *Marking queue* now shows
  the course (unit) each submission belongs to, immediately after the email —
  matching the per-trainer *My marking queue*. The course name deep-links to the
  course and is included in the CSV/PDF exports.

## [v2.3.5] - 2026-10-09
- **Email column added to the Marking queue reports.** Both the staff *Marking
  queue* and the per-trainer *My marking queue* now show each learner's email
  address immediately after their name, so submissions from students who share a
  name can be told apart. Included in the on-screen table and the CSV/PDF exports.
- No database or schema changes; no capability changes.

## [v2.3.4] - 2026-10-09
- **Inactive learners report: added a "14+ days" idle filter.** The *Idle for*
  filter now offers 14+, 30+, 60+ and 90+ days. The report's baseline threshold
  was lowered from 30 to 14 days so the new filter returns learners idle for two
  weeks or more; the filter narrows further to 30/60/90 as before.
- No database or schema changes; no capability changes.

## [v2.3.3] - 2026-10-07
- **Email column added to the Course progress report.** Each learner's email
  address now appears immediately after their name, so you can filter the report
  (e.g. by progress band to those who haven't completed) and contact them
  directly. The column is included in the on-screen table and the CSV/PDF exports.
- No database or schema changes; no capability changes.

## [v2.3.2] - 2026-10-01
- **Fixed:** saving a report view while a multi-select filter (course, group,
  cohort, category, trainer, role, etc.) was active raised
  *"Coding error detected... Url parameters values can not be arrays!"* when the
  saved-views list was rebuilt. The stored filter parameters decode to a nested
  array, which `moodle_url` rejects; the apply link now re-flattens them through
  `filterset` to valid bracket-keyed scalar parameters. Existing saved views are
  unaffected and work immediately after upgrade.
- No database or schema changes; no capability changes.

## [v2.3.1] - 2026-10-01
- **Email column added to the completion reports.** Both the **Course
  completion** and **Activity completion** reports now show each learner's
  email address in a column immediately after the learner name. The column is
  included in the on-screen table and in the CSV and PDF exports.
- No database or schema changes; no capability changes.

## [v2.3.0] - 2026-09-22
- **Permissions hardened consistently across every report** (extending the
  Funding-participation model site-wide):
  - **Marking queues (and the daily digest) now use the configurable teacher
    roles.** *My marking queue* and the digest still had a hardcoded
    `editingteacher`/`teacher` check, so on a custom-role site a trainer saw an
    empty queue and got no digest; all marking paths now use the same
    configurable-role, group-aware, no-groups-fallback rule as everything else, and
    the marking scope moved into the shared filter engine so it also applies
    correctly to a scheduled marking-queue email (which runs under cron).
  - **Fixed a cross-viewer result-cache bleed.** The short result cache keyed on
    the filters but not on the viewer scope, so within the cache window one
    viewer's rows (or an admin's unscoped rows) could be served to another. The
    cache key now varies by viewer scope.
  - **Site-wide stat cards and KPI gauges are admin/manager only.** A scoped teacher
    no longer sees site-wide totals next to their own-learner reports (and can't
    reach a stat/KPI page by URL).
  - **Site-wide reports are blocked for teachers everywhere** — on screen, by direct
    URL, in CSV/PDF export, and when scheduling an email delivery.
  - **Scheduled email deliveries reproduce their owner's own scope**, so a teacher's
    scheduled report can only ever contain their own learners (deliveries run under
    cron, so the owner's rights are checked explicitly).
- No schema change.

## [v2.2.0] - 2026-09-22
- Maintenance build for the Moodle plugin directory's automated re-validation.
  Standardised a few Mustache template sections to nested form (the page renders
  identically). No functional, capability, string or schema change from 2.1.0 —
  every `php -l`, capability/language-string and scheduled-task check verified
  clean.

## [v2.1.0] - 2026-09-22
- **Teachers are now automatically scoped to their own learners on every report —
  closing a leak.** Previously a teacher who could open the site dashboard saw
  every course on Funding participation (and other reports) until they manually
  picked a filter. Now a non-admin viewer is hard-limited, in the SQL, to the
  learners they teach on every report and every export, before touching a filter.
  A visible banner names exactly which course(s) they're seeing, so the scope is
  auditable. Site-wide reports (people directories, role and policy lists) that
  can't be scoped to a teacher are hidden from them and blocked by URL.
- **Group filter: your groups are pre-ticked, with Select all / Clear all.** On a
  fresh open the teacher's own groups are all selected; quick buttons let them tick
  all or clear all and drill to one group. "Clear all" is respected and not
  re-defaulted.
- **Student activity drill-down now names the student and course** — shown as pill
  boxes on the page, and included at the top of both the CSV and PDF export, so an
  exported file stands on its own.
- Managers keep full site-wide access via the new `local/beacon:viewall`
  capability; only holders of that capability are unscoped.

## [v2.0.0] - 2026-09-22
- **Fix: add the missing language string for the `local/beacon:viewall`
  capability.** Every Moodle capability must have a matching language string; the
  one added in 1.11.0 did not, which failed the Moodle plugin directory's automated
  validation (`validate` / `phplint` reported as failed). Added
  `$string['beacon:viewall']`. No functional or schema change — this is the same
  1.11.0 feature set, now passing the marketplace checks.

## [v1.11.0] - 2026-09-22
- **Teacher scoping now works with custom roles.** Previously Beacon only
  recognised Moodle's built-in Teacher / Non-editing teacher archetypes, so a
  site with a custom role (e.g. "Trainer") saw empty reports — including a blank
  Student-activity drill-down. A new **Teacher roles** section on the Beacon
  settings page lets an admin choose, from the site's real roles, which count as
  **course-level** teachers (see every learner in their course) and which are
  **group-level** teachers (see only their group members). Reads the live role
  list, so custom roles appear.
- **Group-level teachers no longer see nothing on group-less courses.** If a
  course has no groups there is no boundary to apply, so a group-level teacher now
  sees the whole course (matching Moodle's own no-groups behaviour) instead of an
  empty report. All teacher-scoping paths — the Student-activity drill-down, the
  Teacher filter, the marking queues and the scoped filter option lists — use the
  configurable roles and this fallback. Validated on a second SQL engine.
- **New capability `local/beacon:viewall`** (granted to Manager by default)
  distinguishes "sees all learners site-wide" from a teacher who is scoped to
  their own learners.
- **Student activity page now has two back-links:** "Back to reports" (the
  library) and "Back to Funding participation" (the report it was opened from).

## [v1.10.0] - 2026-09-22
- **Teacher / Non-Editing Teacher filter is now on every learner-in-course
  report.** Previously it appeared only on the two Marking queue reports; it is now
  available (admin only) on Funding participation, Course access, Course
  completion, Activity completion, Course progress, Enrolment details, Not started,
  Grade summary, Quiz performance and SCORM attempts. Pick a teacher and the report
  narrows to the learners that teacher is responsible for — every learner in a
  course where they are an editing teacher, or the learners sharing their groups in
  a course where they are a non-editing teacher. Reports that have no learner-in-a-
  course dimension (e.g. Course health, Quiz grades, Assignment status, site-wide
  people lists) deliberately do not offer it. Query-level only; no schema change.
  Logic validated against seeded data on a second SQL engine.

## [v1.9.9] - 2026-09-22
- **Fixed: deep-link cells now render as links again.** Report-table cells that
  carry a link target — the **Activities** count on Funding participation (which
  opens the Student-activity drill-down) and every deep link on the Marking queue
  reports (learner, course, assignment, submission-date-to-grading-screen) — were
  being stripped of their URL when the table was built, so they showed as plain
  text and could not be clicked. The URL is now carried through to the template,
  so these cells are clickable hyperlinks. Presentation-only; no schema change.

## [v1.9.8] - 2026-09-22
- **Participation table now backfills itself right after upgrade/install.** The
  durable participation table starts empty and used to stay empty — every
  Activities count showing 0 and the Student-activity drill-down showing nothing
  — until the hourly harvest task first ran (up to an hour later). A one-off
  background harvest is now queued the moment the table exists, so the evidence
  appears at the next cron pass with no admin action. It re-queues itself while a
  large historic backlog remains, and never double-counts (per-source high-water
  marks). Admins can still force it immediately via **Site administration →
  Server → Tasks → Scheduled tasks → Harvest activity participation → Run now**.
- **Number and date columns are now centre-aligned** across every report table
  (text columns stay left-aligned). Headers follow their column's data, so header
  and cell alignment always match — even where a date column was declared with the
  generic text type.
- **The "Trainer" filter is now labelled "Teacher / Non-Editing Teacher"** so it
  is recognisable on the Marking queue and My marking queue reports (it remains a
  site-admin-only picker of the teachers/non-editing teachers involved).

## [v1.9.7] - 2026-09-22
- Coding-style only (no behaviour change): reformatted a few multi-line function
  calls so the first argument starts on its own line, and capitalised one comment
  block, to satisfy the Moodle CodeSniffer (phpcs) checks.

## [v1.9.6] - 2026-09-22
- **Legacy H5P ("Interactive content", mod_hvp) now covered.** Its durable xAPI
  event store (`hvp_events`) is harvested for participation dates, so historic
  engagement with old H5P activities appears alongside everything else. (New H5P
  via mod_h5pactivity was already covered.) Validated against PostgreSQL.

## [v1.9.5] - 2026-09-22
- **More robust auto-discovery of custom activity tables.** The attempt harvester
  now finds a module's instance column by testing which column actually resolves
  to a course module, instead of guessing from the name — so activities whose
  attempt table uses a non-standard key (e.g. `scenarioid`, `workbookid`) are now
  picked up correctly. It also harvests tables that store the course-module id
  directly (a `cmid` column). Both join modes validated against PostgreSQL, and a
  column that does not resolve is never used, so wrong data can't be produced.

## [v1.9.4] - 2026-09-22
- **Deep history for activities that don't track completion, too.** The harvester
  now also reads each activity module's own durable attempt/submission table
  (assignment submissions, quiz attempts, lesson timers, H5P attempts, and more).
  Core modules are covered by a curated map; any other installed activity —
  including third-party/custom ones — is discovered automatically at runtime (its
  per-user attempt table, timestamp and instance column), so the plugin needs no
  knowledge of a site's custom activities. Each source has its own high-water
  mark, so records are counted exactly once. Instance→module mapping validated
  against PostgreSQL (a wrong guess yields no rows, never wrong rows).
- **Funding "Activities" count now matches the drill-down.** The Activities figure
  on the Funding participation report is now the count of distinct activities in
  the durable participation table, so it lines up exactly with the number of rows
  in the Student activity report you reach by clicking it. Falls back safely to
  the raw record count if the participation table is absent.

## [v1.9.3] - 2026-09-22
- **Historic participation now shows, not just from install onward.** The
  participation harvester now also reads `course_modules_completion`, which Moodle
  never purges — so an activity a learner completed years ago still appears as
  participation evidence, with its real completion date. This works for every
  completion-tracked activity type (core and contrib), keyed directly by the
  course module, and merges with the log-harvested data (extending the
  first-participation date backwards where an older completion exists). Join and
  backward-date-extension validated against PostgreSQL. On upgrade, run the
  harvest task once (or wait for the hourly schedule) to pull in the back history.

## [v1.9.2] - 2026-09-22
- **Fix (scope safety):** the Student activity drill-down report is now never
  served from the shared short-lived result cache. Because it is keyed by request
  parameters (the learner and course) and scoped to the viewer rather than by the
  filter set, a cached result could otherwise have been shown to a different
  viewer within the cache window. Request-scoped reports now always run fresh, so
  the per-viewer scope check always applies.
- **Fix:** the PDF export of the Student activity report now carries the learner
  and course selectors, so the exported PDF matches the on-screen table instead of
  coming back empty.

## [v1.9.1] - 2026-09-22
- **Consistent filter order across every report.** Wherever a report offers the
  Category, Course and Group filters, they now appear in that order (Category →
  Course → Group), with the date range last — matching the dependent-dropdown
  chain so the filters read top-to-bottom the way you drill. No behaviour change
  beyond ordering; the dynamic dependency and full-set search already applied to
  every report.

## [v1.9.0] - 2026-09-22
- **Durable activity-participation evidence.** A new hourly harvester copies each
  student's activity participation out of the standard log into a permanent Beacon
  table (`local_beacon_participation`) *before* Moodle purges the log — so the
  evidence survives well beyond the log-retention window. It is universal: because
  it reads the log at module context, it captures participation in **every**
  activity type, core and contrib alike (quizzes, assignments, H5P, SCORM, and any
  custom activity), with no per-plugin configuration. On a fresh install it
  backfills from whatever logs still exist, then keeps pace hourly from a
  high-water mark (no double-counting). Aggregation and incremental-merge SQL
  validated against PostgreSQL.
- **New "Student activity" drill-down report.** Clicking the Activities count on
  the Funding participation report opens a per-learner, per-course table of every
  activity they participated in — activity (deep-linked into Moodle), type, first
  participated, last participated and interaction count — sortable, searchable and
  CSV/PDF-exportable like every other report. Scope-enforced: a teacher can only
  open it for learners they teach; the report is hidden from the library and
  reachable only via the drill-down link.

## [v1.8.8] - 2026-09-22
- **Plain-English hover text on every report column header.** Hovering any column
  header (or its small "?" marker) now shows a one-line description of exactly what
  that column is counting or measuring — e.g. "Course views (12 mo)" explains that
  older views aren't counted because Moodle only keeps detailed logs for a limited
  time. Every column across every report has one.

## [v1.8.7] - 2026-09-22
- **Dynamic dependent filters on every report.** The Course filter now narrows to
  the categories you've picked, and the Group filter narrows to the courses you've
  picked (Category → Course → Group). Choosing a parent hides — and unticks —
  options that no longer apply. Pure enhancement: with no JavaScript every option
  still shows and the server still constrains the results.
- **In-table search now covers the whole result set.** The "Search this report"
  box previously only searched the first 200 rows, so a learner further down the
  list wouldn't appear until you filtered first. The table now loads the full
  working set (the same cap the CSV/PDF export uses), so typing a learner, course
  or assignment name finds them directly — no need to filter first.
- **Marking queue filters expanded.** Both the "My marking queue" and site-wide
  "Marking queue" reports gain Category, Course, Group, Cohort and (admins only) a
  **Trainer** filter, ordered Category → Course → Group. The Trainer filter narrows
  to the submissions a chosen trainer is responsible for (editing teacher → whole
  course; non-editing teacher → learners in their groups); its scope SQL is
  validated against PostgreSQL.
- **Filter options are scoped to the viewer on the marking queue.** A non-editing
  teacher sees only the categories, courses and groups they teach in the filter
  dropdowns (and no Trainer filter) — matching the rows they can already see. Site
  admins see everything.

## [v1.8.6] - 2026-09-22
- **KPI cut-offs are now editable by a site admin.** A new **Beacon KPI targets**
  settings page (Site administration → Plugins → Local plugins) lists every KPI
  gauge with three editable fields — target, on-target cut-off (green) and
  near-target cut-off (amber) — each pre-filled with the shipped default. The
  gauge reads the admin's value if set and falls back to the default otherwise.
  Because only the colour banding depends on the cut-offs (never the stored
  numbers), changes take effect immediately with no cache rebuild. Override
  resolution unit-tested (unset/empty/non-numeric fall back to default; zero is a
  valid override; stat cards without a target are never affected).

## [v1.8.5] - 2026-09-22
- **Marking queue rows now deep-link into Moodle.** On both the "My marking queue"
  and site-wide "Marking queue" reports, the learner name opens their profile, the
  course name opens the course, the assignment opens its page, and the submission
  date opens the grading screen for that learner — so a trainer can click a date
  and go straight to marking that submission. Previously clicking a value only
  applied a table column filter. Column header filtering is unchanged. Link joins
  validated against PostgreSQL (correct module id, no row multiplication).
- **Removed the dashboard marking badge and its show/hide setting.** Sites link to
  the marking queue from their own quick-links dashboard instead. The daily marking
  digest email (and its on/off setting) is unchanged.

## [v1.8.4] - 2026-09-22
- New **Longest marking wait** stat card (Assessment): how many days the oldest
  still-unmarked submission has been waiting — an early warning that marking is
  falling behind. Lower is better; reads 0 when nothing is waiting.
- New **Marked within 7 days** KPI gauge (Assessment): the share of graded
  submissions that were marked within a week of being submitted — a turnaround
  service level, distinct from the existing "Feedback rate" (which measures whether
  work is eventually graded, not how quickly). Both link through to the marking
  queue report and are enabled on existing sites by the upgrade step. Stat and KPI
  SQL validated against PostgreSQL.

## [v1.8.3] - 2026-09-22
- **Marking-queue dashboard badge**: when enabled, each trainer's Beacon navigation
  link shows a count of submitted assessments still waiting for them to mark (e.g.
  "Beacon (7)"). The count is read from an hourly precomputed cache
  (`local_beacon_marking`) — one indexed row per user — so it adds no cost to page
  loads, unlike the core Grade Me block. New admin setting **Show marking-queue
  badge** turns it on or off (on by default).
- **Daily marking digest email**: an optional per-trainer daily email with the
  waiting count and a link straight to their My marking queue report. Contains only
  the count and a link — never learner data — so no per-row capability check is
  needed. New admin setting **Send daily marking digest email** (on by default).
- Both are driven by a scheduled task that recomputes each trainer's count with
  that trainer's own scope (editing teachers → whole course; non-editing teachers →
  their groups), so a cached figure can only ever reflect what that trainer may
  mark. Scope and count SQL validated against PostgreSQL.

## [v1.8.2] - 2026-09-22
- New **My marking queue** report: submitted assessments still awaiting marking, scoped to
  the viewer — administrators see all, editing teachers see their whole course, and
  non-editing teachers see only learners in the groups they belong to. Independent of due
  dates, so it works for rolling intakes (where the core Grade Me block does not). Scope
  SQL validated against PostgreSQL. Optimised: it filters to the small unmarked set first,
  then applies scope.

## [v1.8.1] - 2026-09-17
- New participation feature (this is the released form of the work drafted as the
  unreleased 1.8.0): **Funding participation evidence** report (durable — completion,
  submission, quiz-attempt and forum records, works beyond log retention), **Course
  access (recent)** report (standard log), plus **Participating learners** stat card and
  **Participation rate** KPI gauge. Report/stat/KPI SQL validated against PostgreSQL.
- Documentation aligned: README version and report count (28) updated to match the
  release.

## [v1.8.0] - 2026-09-17
- New **Funding participation evidence** report (Compliance): one row per enrolled learner
  per course showing first/last activity, distinct active days and activities engaged —
  built from durable completion, submission, quiz-attempt and forum records, so it works
  for the full life of a course, beyond the site log-retention window. Where the standard
  log is still present it also shows recent course views. Full feature parity (filters,
  saved views, scheduled email, CSV/PDF, search/sort).
- New **Course access (recent)** report (Engagement): recent access from the standard log
  (first/last access, active days, course views, total events) — captures passive viewing
  the durable report does not; requires the standard log store.
- New **Participating learners** stat card and **Participation rate** KPI gauge, both drawn
  from the same durable activity records (log-independent). All new items are enabled on
  existing sites by the upgrade step. Report/stat/KPI SQL validated against PostgreSQL.

## [v1.7.9] - 2026-08-11
- Release version bump to resolve an immutable v1.7.8 Git tag conflict. Plugin code is
  identical to 1.7.8: the fullname() name-fields fix (no per-row debugging) and the
  portable unique row key on the enrolment reports (no dropped rows).

## [v1.7.8] - 2026-08-11
- Fixed developer debugging warnings ("missing name fields") that appeared once per
  row on every report: all fullname() calls now receive a user object carrying every
  Moodle name field (firstname, lastname, firstnamephonetic, lastnamephonetic,
  middlename, alternatename).
- Fixed silent under-reporting in the per-enrolment reports (course completion,
  activity completion, course progress): each row now uses a database-portable unique
  key, so learners enrolled in more than one course are no longer collapsed into a
  single row by get_records_sql().

## [v1.7.7] - 2026-08-11
- Adopted the canonical 10-digit YYYYMMDDXX version format and renumbered the
  db/upgrade.php savepoints to match, so the plugin version is always greater than or
  equal to the highest upgrade savepoint (resolves the Marketplace savepoints check).

## [v1.7.4] - 2026-08-11
- Security: replaced all PARAM_RAW/PARAM_RAW_TRIMMED request parameters with strict
  types (PARAM_TEXT for dates and validated email/recipient fields).
- Language file: reverted long strings to single-line assignments (no concatenation).
- Internationalisation: moved user-facing JavaScript text into language strings loaded
  via core/str.
- Added the required cachedef_reports language string for the db/caches.php definition.

## [v1.7.3] - 2026-07-31
- Wrapped all PHP lines to 180 characters or fewer for a clean Moodle CodeSniffer run.
- Removed a stray, non-standard build-metadata file from the package.
- Brought the changelog up to date through the 1.3-1.7 series.

## [v1.7.0] - 2026-07-31
- Full role-aware access: administrators and managers see the site-wide dashboard;
  teachers opening Beacon inside a course see only that course's data (hard-locked -
  they cannot reach another course); learners get a personal "My reports" view bound
  to their own account and can never see anyone else's data.
- Per-user cache isolation for personal reports (no cross-user data bleed).
- Saved views, and scheduled email delivery of reports using the site's existing
  Moodle SMTP configuration.
- "Request a report" restricted to site administrators.
- Reports link placement is configurable: main navigation, site home, dashboard or
  my courses.
- Full Moodle Privacy (GDPR) provider; PHPUnit tests; moodle-plugin-ci workflow;
  thirdpartylibs.xml; retired the obsolete setup.php (now configure.php).

## [v1.3.0] - 2026-07-31
- Every report gained a server-side filter engine (entity, date and band filters)
  with active-filter chips and per-facet counts; totals always match the active
  filters via a shared query body.
- Added dark mode, per-column show/hide controls, in-cell distribution bars,
  drill-to-filter on click, and bulk export/email of selected rows.

## [v1.2.0] - 2026-07-30
- Rebuilt the stat/KPI detail pages: a plain-English verdict, four stat tiles
  (current/target/gap/trend), and a "Where it stands" value-on-scale bar.
- Each stat/KPI links straight to the report that lists the learners behind the number.

## [v1.1.2] - 2026-07-30
- Fixed the "Choose what shows" setup page erroring (missing adminlib include).
- Interactive-controls theme firewall: buttons, sort/filter controls, the filter
  dropdown and chips keep Beacon's own colours, backgrounds and hover/focus states.
- Filter dropdown anchored inside Beacon with a solid background and styled controls.
- Fixed the chip remove alignment and added the missing "Status" string.
- All reports, stat cards and KPI gauges are enabled by default; existing installs are
  switched to the full set on upgrade.

## [v1.1.1] - 2026-07-30
- Beacon paints its own soft-grey canvas so the white cards lift off it whatever the
  Moodle theme's content background is. Display-only change.

## [v1.1.0] - 2026-07-30
- Stat cards and KPI gauges are served from a precomputed cache table
  (local_beacon_metric_cache), refreshed hourly by the scheduled task.
- The five heaviest reports were rewritten from per-row correlated subqueries to
  single pre-aggregated joins.
- Report results are cached briefly (MUC, 120s) so re-opening, paging or exporting the
  same view does not re-run the query.

## [v1.0.0] - 2026-07-30
- 26 ready-made reports across People, Progress, Assessment, Engagement, Compliance and
  Operations, each backed by one concrete, validated SQL query and gated to the
  subsystems the site actually has.
- 10 stat cards and 6 KPI gauges, auto-displayed in a premium library.
- Interactive report tables: instant search, type-aware column sorting, faceted
  per-column filters, active-filter chips, CSV export and a branded PDF download.
- Set-up checklist, request-a-report form.
- SCORM report uses the Moodle 4.3+ tracking schema (scorm_attempt).

## [v0.4.0] - 2026-07-29
- Expanded the report catalogue to 26 ready-made reports covering the reports Moodle
  admins most commonly request.

## [v0.3.0] - 2026-07-29
- Complete rebuild. Curated catalogue of stat cards, KPI gauges and ready-made reports,
  each backed by one concrete, validated SQL query.
- Removed the old recipe/report-builder engine and its broken query planner.
