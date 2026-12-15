<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * The curated catalogue of metrics and reports.
 *
 * @package    local_beacon
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_beacon\local;

/**
 * Every stat card, KPI gauge and report Beacon ships, each with one concrete,
 * validated query. Curated to the metrics Moodle admins actually ask for.
 */
class catalogue {
    /** Seconds before a mark that its Course total recalculation may be stamped. */
    private const CT_BEFORE = 2;

    /** Seconds after a mark within which its Course total recalculation is written. */
    private const CT_AFTER = 30;

    /** @var metric[]|null */
    private static ?array $metrics = null;
    /** @var report[]|null */
    private static ?array $reports = null;

    /**
     * The distinct live-enrolment subquery every rate is anchored on.
     *
     * Returns distinct (userid, courseid) pairs, applying all five conditions
     * that decide whether an enrolment is live. :now must be supplied.
     *
     * @param bool $trackingonly Restrict to completion-tracking courses.
     * @return string
     */
    public static function live_enrolments(bool $trackingonly = false): string {
        $extra = $trackingonly ? 'JOIN {course} c ON c.id = e.courseid AND c.enablecompletion = 1' : '';
        // DISTINCT, not GROUP BY: MariaDB (10.11 at least) drops rows when a
        // grouped derived table is filtered by a correlated EXISTS, which most
        // reports add for the gradebook-role check.
        return "SELECT DISTINCT ue.userid, e.courseid
                  FROM {user_enrolments} ue
                  JOIN {enrol} e ON e.id = ue.enrolid
                  $extra
                  JOIN {user} u ON u.id = ue.userid
                 WHERE ue.status = 0 AND e.status = 0
                   AND (ue.timeend = 0 OR ue.timeend > :now)
                   AND u.deleted = 0 AND u.suspended = 0";
    }

    /**
     * The page a YouTube video was watched on: the activity, linked, or the course page.
     *
     * @param int $courseid Course.
     * @param int $cmid Activity, or 0 for the course page.
     * @return array
     */
    private static function youtube_page_cell(int $courseid, int $cmid): array {
        if ($cmid > 0) {
            try {
                $cm = get_fast_modinfo($courseid)->cms[$cmid] ?? null;
            } catch (\moodle_exception $e) {
                $cm = null;
            }
            if ($cm) {
                return cell::text($cm->get_formatted_name(), $cm->url ? $cm->url->out(false) : null);
            }
        }
        return cell::text(
            get_string('ytcoursepage', 'local_beacon'),
            (new \moodle_url('/course/view.php', ['id' => $courseid]))->out(false)
        );
    }

    /**
     * A YouTube video: its title (or ID when no title was recorded), linked to YouTube.
     *
     * @param string $videoid YouTube video ID.
     * @param string $title Title.
     * @return array
     */
    private static function youtube_video_cell(string $videoid, string $title): array {
        $url = preg_match('/^[A-Za-z0-9_-]{11}$/', $videoid)
            ? (new \moodle_url('https://www.youtube.com/watch', ['v' => $videoid]))->out(false) : null;
        return cell::text($title !== '' ? self::plain($title) : $videoid, $url);
    }

    /**
     * A name or title as plain text: filters applied (multilang), but not HTML-escaped.
     *
     * Report cells are escaped once by the template, and CSV and PDF downloads escape
     * (or don't need to) themselves, so escaping here too shows "&amp;" for "&".
     *
     * @param string $text Raw name from the database.
     * @return string
     */
    public static function plain(string $text): string {
        return format_string($text, true, ['escape' => false]);
    }

    /** @var string[] BigBlueButton engagement counters (as BigBlueButton names them) => our names. */
    private const BBB_METRICS = [
        'talk_time' => 'talktime', 'talks' => 'talks', 'chats' => 'chats', 'raisehand' => 'raisehand',
        'poll_votes' => 'pollvotes', 'emojis' => 'emojis', 'webcam_time' => 'webcamtime',
        'screen_share_time' => 'screensharetime',
    ];

    /**
     * Read one BigBlueButton "Summary" log row (one person in one class).
     *
     * mod_bigbluebuttonbn stores what the BigBlueButton server sent after the class
     * as JSON in bigbluebuttonbn_logs.meta: {"recordid": "<sha1>-<start ms>",
     * "data": {"moderator", "joins", "leaves", "duration", "engagement": {...}}}.
     * Older servers send fewer counters; anything missing is null, never guessed.
     *
     * @param string|null $meta The log row's meta JSON.
     * @return array{start:?int, moderator:bool, firstjoin:?int, lastleave:?int, joins:int, duration:?int}
     *               plus one key per BBB_METRICS value.
     */
    public static function bbb_summary(?string $meta): array {
        $decoded = json_decode((string) $meta, true);
        $decoded = is_array($decoded) ? $decoded : [];
        $data = is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
        $eng = is_array($data['engagement'] ?? null) ? $data['engagement'] : [];
        $times = function ($list): array {
            $out = [];
            foreach ((array) $list as $v) {
                // Only real ISO-8601 times: strtotime() also accepts words like "now".
                if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $v) && ($t = strtotime($v)) !== false) {
                    $out[] = $t;
                }
            }
            return $out;
        };
        $joins = $times($data['joins'] ?? []);
        $leaves = $times($data['leaves'] ?? []);
        // The class start is the millisecond time at the end of the recordid.
        $start = null;
        $recordid = is_string($decoded['recordid'] ?? null) ? $decoded['recordid'] : '';
        $pos = strrpos($recordid, '-');
        $ms = $pos === false ? '' : substr($recordid, $pos + 1);
        if (strlen($ms) >= 10 && ctype_digit($ms)) {
            $start = (int) substr($ms, 0, strlen($ms) - 3);
        }
        $out = [
            'start' => $start,
            'moderator' => !empty($data['moderator']),
            'firstjoin' => $joins ? min($joins) : null,
            'lastleave' => $leaves ? max($leaves) : null,
            'joins' => count($joins),
            'duration' => isset($data['duration']) && is_numeric($data['duration']) ? (int) $data['duration'] : null,
        ];
        foreach (self::BBB_METRICS as $src => $key) {
            $out[$key] = isset($eng[$src]) && is_numeric($eng[$src]) ? (int) $eng[$src] : null;
        }
        return $out;
    }

    /**
     * A length of time in seconds, or a dash when BigBlueButton did not send it.
     *
     * @param int|null $secs Seconds.
     * @return array
     */
    private static function bbb_secs_cell(?int $secs): array {
        if ($secs === null) {
            return cell::number(-1, '—');
        }
        return cell::number($secs, $secs > 0 ? format_time($secs) : '0');
    }

    /**
     * A date and time (class start) or a time of day (joined, left), sorted by the raw time.
     *
     * @param int|null $ts Unix time.
     * @param string $format langconfig format string key.
     * @param string|null $url Optional link.
     * @return array
     */
    private static function bbb_time_cell(?int $ts, string $format, ?string $url = null): array {
        $cell = cell::when($ts, $url);
        if (!empty($ts)) {
            $cell['v'] = userdate($ts, get_string($format, 'langconfig'));
        }
        return $cell;
    }

    /**
     * A BigBlueButton counter, or a dash when the server did not send it.
     *
     * @param int|null $n Count.
     * @return array
     */
    private static function bbb_count_cell(?int $n): array {
        return $n === null ? cell::number(-1, '—') : cell::number($n);
    }

    /**
     * How much of a video was watched, as a percentage coloured by band.
     *
     * @param int $pct 0-100.
     * @return array
     */
    private static function youtube_watched_cell(int $pct): array {
        $cell = cell::status($pct . '%', $pct >= 90 ? 'g' : ($pct >= 50 ? 'w' : 'b'));
        $cell['sort'] = (float) $pct;
        $cell['numeric'] = true;
        return $cell;
    }

    /**
     * Best and latest SCORM score, and total time, for each learner-SCORM row.
     *
     * Score: the raw score of each attempt (the highest across its SCOs); "best"
     * is the highest attempt, "latest" the highest-numbered attempt that has a
     * score. Time: the total time each SCO recorded, added up over all attempts.
     *
     * @param \moodle_database $DB Database.
     * @param \stdClass[] $recs Rows with userid and scormid.
     * @return array Keyed "userid-scormid" => ['best' => ?float, 'latest' => ?float, 'secs' => int].
     */
    private static function scorm_scores_and_time(\moodle_database $DB, array $recs): array {
        if (!$recs) {
            return [];
        }
        $users = array_unique(array_map(fn($r) => (int) $r->userid, $recs));
        $scorms = array_unique(array_map(fn($r) => (int) $r->scormid, $recs));
        [$uin, $up] = $DB->get_in_or_equal($users, SQL_PARAMS_NAMED, 'su');
        [$sin, $sp] = $DB->get_in_or_equal($scorms, SQL_PARAMS_NAMED, 'ss');
        [$ein, $ep] = $DB->get_in_or_equal(
            ['cmi.core.score.raw', 'cmi.score.raw', 'cmi.core.total_time', 'cmi.total_time'],
            SQL_PARAMS_NAMED,
            'se'
        );
        $rs = $DB->get_recordset_sql(
            "SELECT v.id, sa.userid, sa.scormid, sa.attempt, e.element, v.value
               FROM {scorm_attempt} sa
               JOIN {scorm_scoes_value} v ON v.attemptid = sa.id
               JOIN {scorm_element} e ON e.id = v.elementid
              WHERE sa.userid $uin AND sa.scormid $sin AND e.element $ein",
            $up + $sp + $ep
        );
        $scores = [];
        $out = [];
        foreach ($rs as $v) {
            $key = $v->userid . '-' . $v->scormid;
            $out[$key] = $out[$key] ?? ['best' => null, 'latest' => null, 'secs' => 0];
            if (str_ends_with($v->element, 'total_time')) {
                $out[$key]['secs'] += self::scorm_duration_seconds((string) $v->value);
            } else if (is_numeric(trim((string) $v->value))) {
                $a = (int) $v->attempt;
                $score = (float) $v->value;
                $scores[$key][$a] = max($scores[$key][$a] ?? $score, $score);
            }
        }
        $rs->close();
        foreach ($scores as $key => $byattempt) {
            ksort($byattempt);
            $out[$key]['best'] = max($byattempt);
            $out[$key]['latest'] = end($byattempt);
        }
        return $out;
    }

    /**
     * Seconds in a SCORM time value: 1.2 "HHHH:MM:SS.SS" or 2004 "P[nD]T[nH][nM][nS]".
     *
     * @param string $value Time value.
     * @return int
     */
    public static function scorm_duration_seconds(string $value): int {
        $value = trim($value);
        if (preg_match('/^(\d+):(\d{1,2}):(\d{1,2}(?:\.\d+)?)$/', $value, $m)) {
            return (int) round($m[1] * 3600 + $m[2] * 60 + $m[3]);
        }
        if (
            preg_match('/^P(?:(\d+)Y)?(?:(\d+)M)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d+)?)S)?)?$/', $value, $m)
                && $value !== 'P' && $value !== 'PT'
        ) {
            $n = fn($i) => isset($m[$i]) && $m[$i] !== '' ? (float) $m[$i] : 0;
            return (int) round($n(1) * 31536000 + $n(2) * 2592000 + $n(3) * 86400 + $n(4) * 3600 + $n(5) * 60 + $n(6));
        }
        return 0;
    }

    /**
     * SCORM status as a coloured pill, from its rank (see the scorm_activity report).
     *
     * @param int $rank 0-5.
     * @return array
     */
    private static function scorm_status_cell(int $rank): array {
        $map = [5 => ['passed', 'g'], 4 => ['completed', 'g'], 3 => ['failed', 'b'], 2 => ['incomplete', 'w'],
            1 => ['incomplete', 'w'], 0 => ['notattempted', 'n']];
        [$token, $badge] = $map[$rank] ?? $map[0];
        $cell = cell::status(get_string('band_scormstatus_' . $token, 'local_beacon'), $badge);
        $cell['sort'] = (float) $rank;
        return $cell;
    }

    /**
     * A SCORM score, or a dash when there is none.
     *
     * @param float|null $score Raw score.
     * @return array
     */
    private static function scorm_score_cell(?float $score): array {
        return $score === null ? cell::number(-1, '—') : cell::number($score, format_float($score, 2, true, true));
    }

    /**
     * Raw SCORM values for some attempts, as [attemptid][scoid][element] => value.
     *
     * @param int[] $attemptids Attempts.
     * @param string|null $pattern Only elements matching this LIKE pattern.
     * @return array
     */
    private static function scorm_values(array $attemptids, ?string $pattern = null): array {
        global $DB;
        $attemptids = array_values(array_unique($attemptids));
        if (!$attemptids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($attemptids, SQL_PARAMS_NAMED, 'sv');
        $where = "v.attemptid $in";
        if ($pattern !== null) {
            $where .= ' AND ' . $DB->sql_like('e.element', ':svpattern');
            $params['svpattern'] = $pattern;
        }
        $out = [];
        $rs = $DB->get_recordset_sql("SELECT v.id, v.attemptid, v.scoid, e.element, v.value
                                        FROM {scorm_scoes_value} v
                                        JOIN {scorm_element} e ON e.id = v.elementid
                                       WHERE $where", $params);
        foreach ($rs as $v) {
            $out[$v->attemptid][$v->scoid][$v->element] = (string) $v->value;
        }
        $rs->close();
        return $out;
    }

    /**
     * The first non-empty value among some SCORM elements (2004 name first, then 1.2).
     *
     * @param array $values Element => value.
     * @param string[] $names Element names to try.
     * @return string
     */
    private static function scorm_first(array $values, array $names): string {
        foreach ($names as $name) {
            if (isset($values[$name]) && trim($values[$name]) !== '') {
                return trim($values[$name]);
            }
        }
        return '';
    }

    /**
     * Interactions, correct interactions and objectives recorded in one attempt/SCO.
     *
     * @param array $values Element => value.
     * @return int[] [interactions, correct, objectives]
     */
    private static function scorm_counts(array $values): array {
        $int = [];
        $correct = 0;
        $obj = [];
        foreach ($values as $el => $val) {
            if (preg_match('/^cmi\.interactions\.(\d+)\.id$/', $el, $m)) {
                $int[$m[1]] = true;
            } else if (preg_match('/^cmi\.interactions\.\d+\.result$/', $el) && strtolower(trim($val)) === 'correct') {
                $correct++;
            } else if (preg_match('/^cmi\.objectives\.(\d+)\.id$/', $el, $m)) {
                $obj[$m[1]] = true;
            }
        }
        return [count($int), $correct, count($obj)];
    }

    /**
     * A number from a SCORM value, or null when it isn't one.
     *
     * @param string $value Value.
     * @return float|null
     */
    private static function scorm_num(string $value): ?float {
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * A SCORM vocabulary word (passed, completed, correct…) as a coloured pill.
     *
     * @param string $word Value as recorded.
     * @return array
     */
    private static function scorm_word_cell(string $word): array {
        $w = strtolower(trim($word));
        if ($w === '') {
            return cell::text('—');
        }
        $badge = in_array($w, ['passed', 'completed', 'correct'], true) ? 'g'
            : (in_array($w, ['failed', 'incorrect', 'wrong'], true) ? 'b'
            : (in_array($w, ['incomplete', 'browsed', 'unanticipated', 'neutral'], true) ? 'w' : 'n'));
        return cell::status($w, $badge);
    }

    /**
     * Full name for a result row with every Moodle name field present, so
     * fullname() never emits "missing name fields" developer debugging.
     *
     * @param object $r Row containing at least firstname and lastname.
     * @return string
     */
    private static function fullname_of($r): string {
        $user = (object) [
            'firstname' => $r->firstname ?? '',
            'lastname' => $r->lastname ?? '',
            'firstnamephonetic' => $r->firstnamephonetic ?? '',
            'lastnamephonetic' => $r->lastnamephonetic ?? '',
            'middlename' => $r->middlename ?? '',
            'alternatename' => $r->alternatename ?? '',
        ];
        return fullname($user);
    }

    /**
     * Role ids whose holders appear in the gradebook (site setting "Graded
     * roles", normally Student), so teachers enrolled in a unit are not listed
     * as learners with nothing graded.
     *
     * @return int[]
     */
    private static function gradebook_roleids(): array {
        global $CFG;
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) ($CFG->gradebookroles ?? '')))));
        if (!$ids) {
            $ids = array_map('intval', array_keys(get_archetype_roles('student')));
        }
        return $ids;
    }

    /**
     * The assessment tasks of every unit, as a derived table aliased "ti": each
     * graded activity and gradebook item with a grade or scale, except
     * attendance, activities being deleted and items weighted 0 (Natural).
     *
     * @return string
     */
    private static function unit_task_items_sql(): string {
        return "(SELECT gi.id, gi.courseid, gi.itemname, gi.itemtype, gi.itemmodule, gi.iteminstance,
                        gi.gradetype, gi.scaleid, gi.grademin, gi.grademax, gi.gradepass, gi.sortorder
                   FROM {grade_items} gi
              LEFT JOIN {modules} md ON md.name = gi.itemmodule
              LEFT JOIN {course_modules} tcm ON tcm.course = gi.courseid AND tcm.module = md.id
                        AND tcm.instance = gi.iteminstance
                  WHERE gi.itemtype IN ('mod', 'manual') AND gi.gradetype IN (1, 2)
                    AND (gi.itemmodule IS NULL OR gi.itemmodule <> 'attendance')
                    AND (gi.itemtype = 'manual' OR (tcm.id IS NOT NULL AND tcm.deletioninprogress = 0))
                    AND NOT (gi.weightoverride = 1 AND gi.aggregationcoef2 = 0)) ti";
    }

    /**
     * Per learner per unit: how many assessment tasks there are, how many are
     * competent, how many NYC, and when a task was last graded. Columns: userid,
     * courseid, tasks, ctasks, nyctasks, lastgraded. Only learners in the
     * gradebook's graded roles are included.
     *
     * @param bool $liveonly True: current enrolments only (needs the :now param).
     *                       False: every enrolment, including ended or suspended.
     * @return string SQL for a derived table.
     */
    public static function unit_result_aggregate_sql(bool $liveonly): string {
        $ti = self::unit_task_items_sql();
        $pass = self::unit_task_pass_sql('ti', 'gg');
        $live = $liveonly ? self::live_enrolments()
            : "SELECT DISTINCT ue.userid, e.courseid
                 FROM {user_enrolments} ue
                 JOIN {enrol} e ON e.id = ue.enrolid
                 JOIN {user} u ON u.id = ue.userid AND u.deleted = 0";
        $gbroles = self::gradebook_roleids();
        $rolesql = $gbroles ? implode(',', $gbroles) : '0';
        return "SELECT enr.userid, enr.courseid,
                       SUM(CASE WHEN gg.excluded > 0 THEN 0 ELSE 1 END) AS tasks,
                       SUM(CASE WHEN gg.finalgrade IS NULL OR gg.excluded > 0 THEN 0
                                ELSE $pass END) AS ctasks,
                       SUM(CASE WHEN gg.finalgrade IS NULL OR gg.excluded > 0 THEN 0
                                ELSE 1 - $pass END) AS nyctasks,
                       MAX(CASE WHEN gg.finalgrade IS NOT NULL AND (gg.excluded IS NULL OR gg.excluded = 0)
                                THEN COALESCE(gg.timemodified, 0) ELSE 0 END) AS lastgraded
                  FROM ($live) enr
                  JOIN $ti ON ti.courseid = enr.courseid
             LEFT JOIN {grade_grades} gg ON gg.itemid = ti.id AND gg.userid = enr.userid
                 WHERE enr.courseid <> 1
                   AND EXISTS (SELECT 1 FROM {role_assignments} ra
                                 JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = 50
                                WHERE ra.userid = enr.userid AND ctx.instanceid = enr.courseid
                                  AND ra.roleid IN ($rolesql))
              GROUP BY enr.userid, enr.courseid";
    }

    /**
     * Which positions of a scale count as competent. Words such as "Not yet
     * competent", "NYC", "Unsatisfactory" or "Fail" never pass; words such as
     * "Competent", "C", "Satisfactory" or "Pass" do. A scale with no word Beacon
     * recognises passes on its top value only.
     *
     * @param string[] $words Scale items in order.
     * @return int[] Passing 1-based positions.
     */
    public static function scale_passing_positions(array $words): array {
        $neg = '/\b(not\s*yet|nyc|nys|not\s+competent|not\s+satisfactory|unsatisfactory|fail(ed)?|incomplete'
            . '|resubmit|not\s+achieved|not\s+passed|no)\b/i';
        $pos = '/\b(competent|satisfactory|pass(ed)?|achieved|complete(d)?|yes)\b/i';
        $out = [];
        $known = false;
        foreach (array_values($words) as $i => $w) {
            $w = trim($w);
            if (preg_match($neg, $w) || in_array(strtoupper($w), ['NS', 'U', 'N'], true)) {
                $known = true;
                continue;
            }
            if (preg_match($pos, $w) || in_array(strtoupper($w), ['C', 'S', 'P', 'Y'], true)) {
                $known = true;
                $out[] = $i + 1;
            }
        }
        if (!$out && !$known && $words) {
            $out[] = count($words);
        } else if (!$out && $words) {
            // Only negative words recognised: the top value that is not negative passes.
            for ($i = count($words); $i >= 1; $i--) {
                if (!preg_match($neg, trim($words[$i - 1]))) {
                    $out[] = $i;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Passing positions for every scale on the site, keyed by scale id.
     *
     * @return array<int,int[]>
     */
    private static function scale_pass_map(): array {
        global $DB;
        $map = [];
        foreach ($DB->get_records('scale', null, '', 'id, scale') as $sc) {
            $map[(int) $sc->id] = self::scale_passing_positions(explode(',', $sc->scale));
        }
        return $map;
    }

    /**
     * SQL giving 1 when a graded task counts as competent, else 0. The task's
     * Grade to pass is used when set; otherwise a scale passes on its competent
     * word (see scale_passing_positions) and a points grade must be full marks.
     *
     * @param string $ti Task item alias.
     * @param string $gg Grade alias.
     * @return string
     */
    private static function unit_task_pass_sql(string $ti, string $gg): string {
        $keys = [];
        foreach (self::scale_pass_map() as $sid => $positions) {
            foreach ($positions as $p) {
                $keys[] = (int) $sid * 1000 + (int) $p;
            }
        }
        $scalecond = $keys ? "($ti.scaleid * 1000 + ROUND($gg.finalgrade, 0)) IN (" . implode(',', $keys) . ")" : '1 = 0';
        return "(CASE WHEN $ti.gradepass > 0 THEN
                          CASE WHEN $gg.finalgrade >= $ti.gradepass - 0.00001 THEN 1 ELSE 0 END
                      WHEN $ti.gradetype = 2 THEN CASE WHEN $scalecond THEN 1 ELSE 0 END
                      ELSE CASE WHEN $gg.finalgrade >= $ti.grademax - 0.00001 THEN 1 ELSE 0 END END)";
    }

    /**
     * For each learner/unit row, the tasks that are not yet competent, e.g.
     * "Task 3 (NYC); Task 4 (not graded – marked, not released)". Same rules as
     * unit_task_pass_sql, applied in PHP to the rows on the page only.
     *
     * @param \moodle_database $DB Database.
     * @param array $recs Rows keyed by "userid-courseid" with userid and courseid.
     * @return array<string,string>
     */
    private static function unit_outstanding(\moodle_database $DB, array $recs): array {
        if (!$recs) {
            return [];
        }
        $courses = [];
        $users = [];
        foreach ($recs as $r) {
            $courses[(int) $r->courseid] = true;
            $users[(int) $r->userid] = true;
        }
        [$cin, $cp] = $DB->get_in_or_equal(array_keys($courses), SQL_PARAMS_NAMED, 'uoc');
        $items = $DB->get_records_sql("SELECT ti.* FROM " . self::unit_task_items_sql()
            . " WHERE ti.courseid $cin ORDER BY ti.sortorder", $cp);
        if (!$items) {
            return [];
        }
        [$iin, $ip] = $DB->get_in_or_equal(array_keys($items), SQL_PARAMS_NAMED, 'uoi');
        [$uin, $up] = $DB->get_in_or_equal(array_keys($users), SQL_PARAMS_NAMED, 'uou');
        $grades = [];
        $rs = $DB->get_recordset_sql("SELECT id, itemid, userid, finalgrade, excluded FROM {grade_grades}
                                       WHERE itemid $iin AND userid $uin", $ip + $up);
        foreach ($rs as $g) {
            $grades[(int) $g->itemid . '-' . (int) $g->userid] = $g;
        }
        $rs->close();

        // Assignments marked but held back by the marking workflow: the learner
        // and the gradebook see no grade until the result is released.
        $held = [];
        $assignids = [];
        foreach ($items as $it) {
            if ($it->itemmodule === 'assign') {
                $assignids[(int) $it->iteminstance] = true;
            }
        }
        if ($assignids) {
            [$ain, $ap] = $DB->get_in_or_equal(array_keys($assignids), SQL_PARAMS_NAMED, 'uoa');
            [$uin2, $up2] = $DB->get_in_or_equal(array_keys($users), SQL_PARAMS_NAMED, 'uov');
            $rs = $DB->get_recordset_sql(
                "SELECT uf.id, uf.assignment, uf.userid
                                            FROM {assign_user_flags} uf
                                            JOIN {assign} a ON a.id = uf.assignment AND a.markingworkflow = 1
                                           WHERE uf.assignment $ain AND uf.userid $uin2
                                             AND uf.workflowstate IS NOT NULL AND uf.workflowstate <> ''
                                             AND uf.workflowstate <> 'released'
                                             AND EXISTS (SELECT 1 FROM {assign_grades} ag
                                                          WHERE ag.assignment = uf.assignment
                                                            AND ag.userid = uf.userid AND ag.grade >= 0)",
                $ap + $up2
            );
            foreach ($rs as $h) {
                $held[(int) $h->assignment . '-' . (int) $h->userid] = true;
            }
            $rs->close();
        }

        $scales = [];
        foreach ($DB->get_records('scale', null, '', 'id, scale') as $sc) {
            $scales[(int) $sc->id] = array_map('trim', explode(',', $sc->scale));
        }
        $passmap = self::scale_pass_map();
        $notgraded = get_string('task_notgraded', 'local_beacon');
        $notreleased = get_string('task_notreleased', 'local_beacon');

        $out = [];
        foreach ($recs as $key => $r) {
            $parts = [];
            foreach ($items as $it) {
                if ((int) $it->courseid !== (int) $r->courseid) {
                    continue;
                }
                $g = $grades[(int) $it->id . '-' . (int) $r->userid] ?? null;
                if ($g && (int) $g->excluded > 0) {
                    continue;
                }
                $name = ($it->itemname !== null && $it->itemname !== '') ? self::plain($it->itemname)
                    : get_string('col_gradeitem', 'local_beacon');
                if (!$g || $g->finalgrade === null) {
                    $why = ($it->itemmodule === 'assign' && isset($held[(int) $it->iteminstance . '-' . (int) $r->userid]))
                        ? $notreleased : $notgraded;
                    $parts[] = "$name ($why)";
                    continue;
                }
                $fg = (float) $g->finalgrade;
                if ((float) $it->gradepass > 0) {
                    $ok = $fg >= (float) $it->gradepass - 0.00001;
                } else if ((int) $it->gradetype === 2) {
                    $ok = in_array((int) round($fg), $passmap[(int) $it->scaleid] ?? [], true);
                } else {
                    $ok = $fg >= (float) $it->grademax - 0.00001;
                }
                if ($ok) {
                    continue;
                }
                if ((int) $it->gradetype === 2) {
                    $idx = (int) round($fg);
                    $shown = $scales[(int) $it->scaleid][$idx - 1] ?? ('#' . $idx);
                } else {
                    $range = (float) $it->grademax - (float) $it->grademin;
                    $shown = $range > 0 ? round(100 * ($fg - (float) $it->grademin) / $range) . '%'
                        : rtrim(rtrim(number_format($fg, 2, '.', ''), '0'), '.');
                }
                $parts[] = "$name ($shown)";
            }
            $out[$key] = $parts ? implode('; ', $parts) : '—';
        }
        return $out;
    }


    /**
     * One of the low-annotation report's minimums (admin setting), clamped to
     * 0..20. 0 switches that check off. Unset settings fall back to the
     * defaults: at least 1 annotation, comments not checked.
     *
     * @param string $name Config key: lowannot_minannotations or lowannot_mincomments.
     * @return int
     */
    public static function annotation_minimum(string $name): int {
        $raw = get_config('local_beacon', $name);
        if ($raw === false || $raw === null || $raw === '') {
            $raw = ($name === 'lowannot_minannotations') ? 1 : 0;
        }
        return max(0, min(20, (int) $raw));
    }

    /**
     * The marking queue, shared by the admin and per-trainer reports. Combines
     * assignment submissions awaiting grading with quiz attempts that have a
     * question needing manual grading (e.g. essay questions). Each row:
     * learner · email · course · assessment · submitted · waiting.
     *
     * @param \moodle_database $DB Database.
     * @param filterset $q Active filter set (carries viewer scoping).
     * @param int $limit Row cap.
     * @return array{0:array,1:int} [rows, total]
     */
    private static function marking_queue_rows(\moodle_database $DB, filterset $q, int $limit): array {
        // Subquery listing the responsible teacher(s) for a learner in a course,
        // using the site's configured teacher roles: a course-level teacher covers
        // the whole course; a group-level (non-editing) teacher covers learners in
        // a group they share (or the whole course when it has no groups). Returns
        // the teachers' names, comma-separated, or NULL when none.
        $courseroles = roles::course_roleids();
        $grouproles = roles::group_roleids();
        $teachersub = function (string $coursecol, string $studentcol, string $pfx)
 use ($DB, $courseroles, $grouproles) {
            $clauses = [];
            $params = [];
            if ($courseroles) {
                [$cin, $cp] = $DB->get_in_or_equal($courseroles, SQL_PARAMS_NAMED, $pfx . 'cr');
                $clauses[] = "EXISTS (SELECT 1 FROM {role_assignments} tra
                           JOIN {context} tctx ON tctx.id = tra.contextid
                                AND tctx.contextlevel = " . CONTEXT_COURSE . " AND tctx.instanceid = $coursecol
                          WHERE tra.userid = tu.id AND tra.roleid $cin)";
                $params += $cp;
            }
            if ($grouproles) {
                [$gin, $gp] = $DB->get_in_or_equal($grouproles, SQL_PARAMS_NAMED, $pfx . 'gr');
                $clauses[] = "EXISTS (SELECT 1 FROM {role_assignments} tra
                           JOIN {context} tctx ON tctx.id = tra.contextid
                                AND tctx.contextlevel = " . CONTEXT_COURSE . " AND tctx.instanceid = $coursecol
                          WHERE tra.userid = tu.id AND tra.roleid $gin
                            AND (EXISTS (SELECT 1 FROM {groups_members} tgm
                                           JOIN {groups} tg ON tg.id = tgm.groupid AND tg.courseid = $coursecol
                                           JOIN {groups_members} tgs ON tgs.groupid = tg.id
                                                AND tgs.userid = $studentcol
                                          WHERE tgm.userid = tu.id)
                                 OR NOT EXISTS (SELECT 1 FROM {groups} tg2 WHERE tg2.courseid = $coursecol)))";
                $params += $gp;
            }
            if (!$clauses) {
                return ['NULL', []];
            }
            $cond = '(' . implode(' OR ', $clauses) . ')';
            $sql = "(SELECT " . $DB->sql_group_concat($DB->sql_fullname('tu.firstname', 'tu.lastname'), ', ') . "
                       FROM {user} tu WHERE tu.deleted = 0 AND $cond)";
            return [$sql, $params];
        };

        // Assignments submitted but not yet graded. Grade type None (assign.grade = 0)
        // can never be graded, so those assignments never enter the queue.
        [$afw, $afp] = $q->where(['cohort' => 'u.id', 'course' => 'a.course', 'category' => 'a.course',
            'group' => 's.userid', 'studentemail' => 'u.email',
            'trainer' => ['user' => 's.userid', 'course' => 'a.course'],
            'daterange' => ['col' => 's.timemodified', 'label' => 'col_submitted']]);
        [$atsub, $atp] = $teachersub('a.course', 's.userid', 'ta');
        $abody = "FROM {assign_submission} s
                   JOIN {assign} a ON a.id = s.assignment
                   JOIN {course} c ON c.id = a.course AND c.id <> 1
                   JOIN {user} u ON u.id = s.userid AND u.deleted = 0
              LEFT JOIN {assign_grades} g ON g.assignment = s.assignment
                        AND g.userid = s.userid AND g.attemptnumber = s.attemptnumber
              LEFT JOIN {modules} md ON md.name = 'assign'
              LEFT JOIN {course_modules} cm ON cm.instance = a.id
                        AND cm.module = md.id AND cm.course = a.course
                  WHERE s.latest = 1 AND s.status = 'submitted'
                    AND a.grade <> 0
                    AND (g.id IS NULL OR g.grade IS NULL OR g.grade < 0) $afw";
        $asql = "SELECT s.id, s.userid, a.course AS courseid, cm.id AS cmid,
                        u.firstname, u.lastname, u.email, c.fullname AS course,
                        a.name AS assessment, s.timemodified AS submitted, 'assign' AS atype,
                        $atsub AS teachers
                 $abody ORDER BY s.timemodified ASC";
        $arecs = $DB->get_records_sql($asql, $afp + $atp, 0, $limit);
        $acount = $DB->count_records_sql("SELECT COUNT(*) $abody", $afp);

        // Quiz attempts with a question currently needing manual grading. A quiz
        // table may be absent on minimal sites, so guard before touching it.
        $qrecs = [];
        $qcount = 0;
        if ($DB->get_manager()->table_exists('quiz_attempts')) {
            [$qfw, $qfp] = $q->where(['cohort' => 'u.id', 'course' => 'qz.course', 'category' => 'qz.course',
                'group' => 'qa.userid', 'studentemail' => 'u.email',
                'trainer' => ['user' => 'qa.userid', 'course' => 'qz.course'],
                'daterange' => ['col' => 'qa.timefinish', 'label' => 'col_submitted']]);
            [$qtsub, $qtp] = $teachersub('qz.course', 'qa.userid', 'tq');
            $qbody = "FROM {quiz_attempts} qa
                       JOIN {quiz} qz ON qz.id = qa.quiz
                       JOIN {course} c ON c.id = qz.course AND c.id <> 1
                       JOIN {user} u ON u.id = qa.userid AND u.deleted = 0
                  LEFT JOIN {modules} mdq ON mdq.name = 'quiz'
                  LEFT JOIN {course_modules} cmq ON cmq.instance = qz.id
                            AND cmq.module = mdq.id AND cmq.course = qz.course
                      WHERE qa.state = 'finished' AND qa.preview = 0
                        AND EXISTS (SELECT 1 FROM {question_attempts} qna
                                     JOIN {question_attempt_steps} qas ON qas.questionattemptid = qna.id
                                    WHERE qna.questionusageid = qa.uniqueid
                                      AND qas.state = 'needsgrading'
                                      AND qas.sequencenumber = (SELECT MAX(qas2.sequencenumber)
                                                                  FROM {question_attempt_steps} qas2
                                                                 WHERE qas2.questionattemptid = qna.id))
                        $qfw";
            $qsql = "SELECT qa.id, qa.userid, qz.course AS courseid, cmq.id AS cmid,
                            u.firstname, u.lastname, u.email, c.fullname AS course,
                            qz.name AS assessment, qa.timefinish AS submitted, 'quiz' AS atype,
                            $qtsub AS teachers
                     $qbody ORDER BY qa.timefinish ASC";
            $qrecs = $DB->get_records_sql($qsql, $qfp + $qtp, 0, $limit);
            $qcount = $DB->count_records_sql("SELECT COUNT(*) $qbody", $qfp);
        }

        // Merge, oldest first, cap to the row limit.
        $all = array_merge(array_values($arecs), array_values($qrecs));
        usort($all, function ($x, $y) {
            return ((int) $x->submitted) <=> ((int) $y->submitted);
        });
        $all = array_slice($all, 0, $limit);

        $rows = [];
        $now = time();
        foreach ($all as $r) {
            $userid = (int) $r->userid;
            $courseid = (int) $r->courseid;
            $cmid = (int) ($r->cmid ?? 0);
            $profile = ($userid && $courseid)
                ? (new \moodle_url('/user/view.php', ['id' => $userid, 'course' => $courseid]))->out(false) : null;
            $courseurl = $courseid ? (new \moodle_url('/course/view.php', ['id' => $courseid]))->out(false) : null;
            if ($r->atype === 'quiz') {
                $alink = $cmid ? (new \moodle_url('/mod/quiz/view.php', ['id' => $cmid]))->out(false) : null;
                $glink = $cmid
                    ? (new \moodle_url('/mod/quiz/report.php', ['id' => $cmid, 'mode' => 'grading']))->out(false)
                    : null;
            } else {
                $alink = $cmid ? (new \moodle_url('/mod/assign/view.php', ['id' => $cmid]))->out(false) : null;
                $glink = ($cmid && $userid)
                    ? (new \moodle_url(
                        '/mod/assign/view.php',
                        ['id' => $cmid, 'action' => 'grader', 'userid' => $userid]
                    ))->out(false) : null;
            }
            $wait = $r->submitted ? floor(($now - $r->submitted) / DAYSECS) . ' ' .
                    get_string('days', 'local_beacon') : '—';
            $teachers = ($r->teachers !== null && $r->teachers !== '') ? self::plain($r->teachers) : '—';
            $rows[] = [cell::text(self::fullname_of($r), $profile), cell::text($r->email),
                       cell::text($r->course, $courseurl), cell::text($teachers),
                       cell::text(self::plain($r->assessment), $alink),
                       cell::when((int) $r->submitted, $glink), cell::status($wait, 'w')];
        }
        return [$rows, $acount + $qcount];
    }

    /**
     * Whether the current viewer may see one learner's activity in a course:
     * a site admin may see anyone; an editing teacher on the course may see any
     * of its learners; a non-editing teacher may see only learners in a group
     * they share on that course.
     *
     * @param \moodle_database $DB Database.
     * @param int $viewerid Current user id.
     * @param int $studentid Learner being viewed.
     * @param int $courseid Course.
     * @return bool
     */
    private static function may_view_student(\moodle_database $DB, int $viewerid, int $studentid, int $courseid): bool {
        if (has_capability('local/beacon:viewall', \context_system::instance())) {
            return true;
        }
        // A holder of a course-level teacher role on this course sees any of its
        // learners. Roles are admin-configurable so custom roles ("Trainer" …)
        // work, not just the built-in archetypes.
        $courseroles = \local_beacon\local\roles::course_roleids();
        if ($courseroles) {
            [$in, $p] = $DB->get_in_or_equal($courseroles, SQL_PARAMS_NAMED, 'mvsc');
            $ected = $DB->record_exists_sql(
                "SELECT 1 FROM {role_assignments} ra
                   JOIN {context} ctx ON ctx.id = ra.contextid
                        AND ctx.contextlevel = 50 AND ctx.instanceid = :cid
                  WHERE ra.userid = :uid AND ra.roleid $in",
                ['cid' => $courseid, 'uid' => $viewerid] + $p
            );
            if ($ected) {
                return true;
            }
        }
        // A holder of a group-level teacher role on this course sees learners in a
        // group they share. But a course may have no groups at all — then there is
        // no boundary to enforce, so they see the whole course (Moodle's own
        // no-groups behaviour).
        $grouproles = \local_beacon\local\roles::group_roleids();
        if (!$grouproles) {
            return false;
        }
        [$gin, $gp] = $DB->get_in_or_equal($grouproles, SQL_PARAMS_NAMED, 'mvsg');
        $holdsgrouprole = $DB->record_exists_sql(
            "SELECT 1 FROM {role_assignments} ra
               JOIN {context} ctx ON ctx.id = ra.contextid
                    AND ctx.contextlevel = 50 AND ctx.instanceid = :cid
              WHERE ra.userid = :uid AND ra.roleid $gin",
            ['cid' => $courseid, 'uid' => $viewerid] + $gp
        );
        if (!$holdsgrouprole) {
            return false;
        }
        // No groups on the course → whole course is visible.
        if (!$DB->record_exists('groups', ['courseid' => $courseid])) {
            return true;
        }
        // Otherwise the learner must be in a group the viewer also belongs to.
        return $DB->record_exists_sql(
            "SELECT 1 FROM {groups_members} gmt
               JOIN {groups} grp ON grp.id = gmt.groupid AND grp.courseid = :cid
               JOIN {groups_members} gls ON gls.groupid = grp.id AND gls.userid = :sid
              WHERE gmt.userid = :uid",
            ['cid' => $courseid, 'uid' => $viewerid, 'sid' => $studentid]
        );
    }

    /**
     * A UNION of marking events — one row each time a trainer marked an assessment
     * for a learner — as a sub-select with the columns:
     *   rid (unique key), kind ('assign' | 'quiz' | 'manual'), markerid, userid,
     *   courseid, instanceid, cmid, refid, attempt, name, grade, gmin, gmax, scaleid, ts.
     *
     * Only deliberate marking counts, never automatic recalculation:
     *  - assign  — an assignment grade saved by someone other than the learner
     *              (`assign_grades.grader`), one per learner per attempt;
     *  - quiz    — questions graded by hand in a quiz attempt (manual-grading
     *              steps with a mark), one per marker per attempt; auto-marked
     *              questions, quiz edits and regrades are not marking;
     *  - manual  — a grade entered in the gradebook for a manual grade item
     *              (e.g. an observation checklist), one per learner per item.
     * Course and category totals are never included.
     *
     * @param \moodle_database $DB Database.
     * @param int|null $from Earliest time marked (inclusive), or null.
     * @param int|null $to Latest time marked (inclusive), or null.
     * @return array{0:string,1:array} [sub-select SQL, params]
     */
    public static function marking_events(\moodle_database $DB, ?int $from, ?int $to): array {
        $params = [];
        $bound = function (string $col) use ($from, $to, &$params): string {
            $sql = '';
            if ($from !== null) {
                $p = 'mkf' . count($params);
                $sql .= " AND $col >= :$p";
                $params[$p] = $from;
            }
            if ($to !== null) {
                $p = 'mkt' . count($params);
                $sql .= " AND $col <= :$p";
                $params[$p] = $to;
            }
            return $sql;
        };
        $str = fn($s) => $DB->sql_cast_to_char($s);
        $parts = [];
        $man = $DB->get_manager();

        if ($man->table_exists('assign_grades')) {
            $w = $bound('ag.timemodified');
            $parts[] = "SELECT " . $DB->sql_concat("'a'", $str('ag.id')) . " AS rid, 'assign' AS kind,
                               ag.grader AS markerid, ag.userid, a.course AS courseid, a.id AS instanceid,
                               COALESCE(cm.id, 0) AS cmid, ag.id AS refid, ag.attemptnumber + 1 AS attempt,
                               a.name, ag.grade, 0 AS gmin,
                               CASE WHEN a.grade > 0 THEN a.grade ELSE 0 END AS gmax,
                               CASE WHEN a.grade < 0 THEN -a.grade ELSE 0 END AS scaleid,
                               ag.timemodified AS ts
                          FROM {assign_grades} ag
                          JOIN {assign} a ON a.id = ag.assignment
                     LEFT JOIN {modules} mda ON mda.name = 'assign'
                     LEFT JOIN {course_modules} cm ON cm.instance = a.id AND cm.module = mda.id
                         WHERE ag.grader > 0 AND ag.grader <> ag.userid
                           AND ag.grade IS NOT NULL AND ag.grade >= 0 $w";
        }

        if ($man->table_exists('quiz_attempts') && $man->table_exists('question_attempt_steps')) {
            $w = $bound('qas.timecreated');
            $parts[] = "SELECT " . $DB->sql_concat("'q'", $str('quiza.id'), "'-'", $str('qas.userid')) . " AS rid,
                               'quiz' AS kind, qas.userid AS markerid, quiza.userid, qz.course AS courseid,
                               qz.id AS instanceid, COALESCE(MAX(cm.id), 0) AS cmid, quiza.id AS refid,
                               quiza.attempt, qz.name,
                               MAX(quiza.sumgrades * qz.grade / " . "NULLIF(qz.sumgrades, 0)) AS grade, 0 AS gmin,
                               MAX(qz.grade) AS gmax, 0 AS scaleid, MAX(qas.timecreated) AS ts
                          FROM {question_attempt_steps} qas
                          JOIN {question_attempts} qa ON qa.id = qas.questionattemptid
                          JOIN {quiz_attempts} quiza ON quiza.uniqueid = qa.questionusageid AND quiza.preview = 0
                          JOIN {quiz} qz ON qz.id = quiza.quiz
                     LEFT JOIN {modules} mdq ON mdq.name = 'quiz'
                     LEFT JOIN {course_modules} cm ON cm.instance = qz.id AND cm.module = mdq.id
                         WHERE qas.state IN ('mangrright', 'mangrpartial', 'mangrwrong')
                           AND qas.userid > 0 AND qas.userid <> quiza.userid $w
                      GROUP BY quiza.id, qas.userid, quiza.userid, qz.course, qz.id, quiza.attempt, qz.name";
        }

        $w = $bound('gg.timemodified');
        $parts[] = "SELECT " . $DB->sql_concat("'g'", $str('gg.id')) . " AS rid, 'manual' AS kind,
                           gg.usermodified AS markerid, gg.userid, gi.courseid, gi.id AS instanceid,
                           0 AS cmid, gg.id AS refid, 1 AS attempt, gi.itemname AS name,
                           gg.finalgrade AS grade, gi.grademin AS gmin, gi.grademax AS gmax,
                           CASE WHEN gi.gradetype = 2 THEN gi.scaleid ELSE 0 END AS scaleid,
                           gg.timemodified AS ts
                      FROM {grade_grades} gg
                      JOIN {grade_items} gi ON gi.id = gg.itemid AND gi.itemtype = 'manual'
                           AND gi.gradetype IN (1, 2)
                     WHERE gg.finalgrade IS NOT NULL AND gg.usermodified > 0
                       AND gg.usermodified <> gg.userid AND gg.timemodified IS NOT NULL $w";

        return ['(' . implode(' UNION ALL ', $parts) . ')', $params];
    }

    /**
     * The marking events (see marking_events()) with a `reached100` flag: 1 when the
     * learner's Course total went from below 100% to 100% as a direct result of that
     * marking, else 0.
     *
     * Moodle recalculates a learner's Course total in the same request that saves
     * the mark, and records who was logged in on the history row (`loggeduser`).
     * So a marking event is matched to the Course total history row written by the
     * same trainer, for the same learner and course, within seconds of the mark.
     * Needs grade history (on by default); without it the flag is always 0.
     *
     * @param \moodle_database $DB Database.
     * @param int|null $from Earliest time marked, or null.
     * @param int|null $to Latest time marked, or null.
     * @return array{0:string,1:array} [sub-select SQL, params]
     */
    public static function marking_events_with_coursetotal(\moodle_database $DB, ?int $from, ?int $to): array {
        [$union, $params] = self::marking_events($DB, $from, $to);
        $lo = self::CT_BEFORE;
        $hi = self::CT_AFTER;
        $sql = "(SELECT mk0.*,
                        CASE WHEN EXISTS (
                            SELECT 1
                              FROM {grade_grades_history} cth
                              JOIN {grade_items} cti ON cti.id = cth.itemid AND cti.itemtype = 'course'
                             WHERE cth.userid = mk0.userid AND cti.courseid = mk0.courseid
                               AND cth.loggeduser = mk0.markerid
                               AND cth.timemodified >= mk0.ts - $lo AND cth.timemodified <= mk0.ts + $hi
                               AND cth.finalgrade IS NOT NULL AND cth.rawgrademax > cth.rawgrademin
                               AND cth.finalgrade >= cth.rawgrademax - 0.00001
                               AND NOT EXISTS (
                                   SELECT 1
                                     FROM {grade_grades_history} ctp
                                    WHERE ctp.id = (SELECT MAX(ctp2.id)
                                                      FROM {grade_grades_history} ctp2
                                                     WHERE ctp2.itemid = cth.itemid AND ctp2.userid = cth.userid
                                                       AND ctp2.id < cth.id)
                                      AND ctp.finalgrade IS NOT NULL AND ctp.rawgrademax > ctp.rawgrademin
                                      AND ctp.finalgrade >= ctp.rawgrademax - 0.00001)
                        ) THEN 1 ELSE 0 END AS reached100
                   FROM $union mk0)";
        return [$sql, $params];
    }

    /**
     * The learner's Course total just before and just after each marking event, as
     * "94% → 100%", keyed by the event's rid. Batched: two queries for the page.
     *
     * @param \moodle_database $DB Database.
     * @param array $recs Marking rows (rid, userid, courseid, markerid, ts).
     * @return array<string,string>
     */
    private static function coursetotal_moves(\moodle_database $DB, array $recs): array {
        if (!$recs) {
            return [];
        }
        $courses = [];
        $users = [];
        $mints = PHP_INT_MAX;
        $maxts = 0;
        foreach ($recs as $r) {
            $courses[(int) $r->courseid] = true;
            $users[(int) $r->userid] = true;
            $mints = min($mints, (int) $r->ts);
            $maxts = max($maxts, (int) $r->ts);
        }
        [$cin, $cp] = $DB->get_in_or_equal(array_keys($courses), SQL_PARAMS_NAMED, 'ctc');
        $items = $DB->get_records_select_menu(
            'grade_items',
            "itemtype = 'course' AND courseid $cin",
            $cp,
            '',
            'id, courseid'
        );
        if (!$items) {
            return [];
        }
        $itemof = array_flip(array_map('intval', $items));
        [$iin, $ip] = $DB->get_in_or_equal(array_keys($items), SQL_PARAMS_NAMED, 'cti');
        [$uin, $upar] = $DB->get_in_or_equal(array_keys($users), SQL_PARAMS_NAMED, 'ctu');
        $lo = $mints - self::CT_BEFORE;
        $fields = 'id, itemid, userid, loggeduser, finalgrade, rawgrademin, rawgrademax, timemodified';
        // Rows inside the overall window, plus each learner's last row before it.
        $win = $DB->get_records_select(
            'grade_grades_history',
            "itemid $iin AND userid $uin AND timemodified >= :lo AND timemodified <= :hi",
            $ip + $upar + ['lo' => $lo, 'hi' => $maxts + self::CT_AFTER],
            'id',
            $fields
        );
        $pre = $DB->get_records_sql(
            "SELECT $fields FROM {grade_grades_history} WHERE id IN (
                SELECT MAX(id) FROM {grade_grades_history}
                 WHERE itemid $iin AND userid $uin AND timemodified < :lo GROUP BY itemid, userid)",
            $ip + $upar + ['lo' => $lo]
        );
        $seq = [];
        foreach ($pre + $win as $h) {
            $seq[(int) $h->itemid . '-' . (int) $h->userid][(int) $h->id] = $h;
        }
        foreach ($seq as &$list) {
            ksort($list);
            $list = array_values($list);
        }
        unset($list);
        $pct = function ($h): string {
            $range = (float) $h->rawgrademax - (float) $h->rawgrademin;
            if ($h->finalgrade === null || $range <= 0) {
                return '—';
            }
            return round(100 * ((float) $h->finalgrade - (float) $h->rawgrademin) / $range) . '%';
        };
        $out = [];
        foreach ($recs as $r) {
            $item = $itemof[(int) $r->courseid] ?? 0;
            $list = $seq[$item . '-' . (int) $r->userid] ?? [];
            $first = null;
            $last = null;
            foreach ($list as $i => $h) {
                if (
                    (int) $h->loggeduser === (int) $r->markerid
                        && (int) $h->timemodified >= (int) $r->ts - self::CT_BEFORE
                        && (int) $h->timemodified <= (int) $r->ts + self::CT_AFTER
                ) {
                    $first = $first ?? $i;
                    $last = $i;
                }
            }
            if ($last === null) {
                continue;
            }
            $before = $first > 0 ? $pct($list[$first - 1]) : '—';
            $out[$r->rid] = $before . ' → ' . $pct($list[$last]);
        }
        return $out;
    }

    /**
     * The date window for the marking reports: the chosen date range, or the last
     * 30 days when none is chosen.
     *
     * @param filterset $q Active filters.
     * @return array{0:?int,1:?int}
     */
    private static function marking_window(filterset $q): array {
        $dr = $q->daterange();
        if ($dr === null) {
            return [time() - 30 * DAYSECS, null];
        }
        return [$dr['from'], $dr['to']];
    }

    /**
     * A UNION of durable, non-purgeable activity records as (userid, courseid, ts).
     *
     * Unlike the standard log (retained only for loglifetime), completion,
     * submission, attempt and post records persist for the life of the course, so
     * a report built on them works as long-term funding-participation evidence.
     * Only sources whose tables exist on this site are included.
     *
     * @param \moodle_database $DB Database.
     * @return string A SQL sub-select producing columns userid, courseid, ts.
     */
    public static function activity_union(\moodle_database $DB): string {
        $man = $DB->get_manager();
        $parts = [];
        // Activity completions — core, always present.
        $parts[] = "SELECT cmc.userid, cm.course AS courseid, cmc.timemodified AS ts
                      FROM {course_modules_completion} cmc
                      JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
                     WHERE cmc.completionstate >= 1 AND cmc.timemodified > 0";
        if ($man->table_exists('assign_submission')) {
            $parts[] = "SELECT s.userid, a.course AS courseid, s.timemodified AS ts
                          FROM {assign_submission} s
                          JOIN {assign} a ON a.id = s.assignment
                         WHERE s.status = 'submitted' AND s.timemodified > 0";
        }
        if ($man->table_exists('quiz_attempts')) {
            $parts[] = "SELECT qa.userid, q.course AS courseid, qa.timefinish AS ts
                          FROM {quiz_attempts} qa
                          JOIN {quiz} q ON q.id = qa.quiz
                         WHERE qa.timefinish > 0";
        }
        if ($man->table_exists('forum_posts')) {
            $parts[] = "SELECT fp.userid, fd.course AS courseid, fp.created AS ts
                          FROM {forum_posts} fp
                          JOIN {forum_discussions} fd ON fd.id = fp.discussion
                         WHERE fp.created > 0";
        }
        return implode("\n                UNION ALL\n                ", $parts);
    }

    /**
     * All metrics, keyed by id.
     *
     * @return metric[]
     */
    public static function metrics(): array {
        if (self::$metrics !== null) {
            return self::$metrics;
        }
        $now = fn() => time();
        $defs = [];

        // Stats metrics.

        $defs[] = [
            'id' => 'total_learners', 'kind' => 'stat', 'family' => 'people',
            'icon' => 'users', 'format' => 'number', 'better' => 'higher',
            'compute' => function ($DB) {
                return [$DB->count_records_select('user', 'deleted = 0 AND suspended = 0 AND id > 2'), null];
            },
        ];

        $defs[] = [
            'id' => 'live_enrolments', 'kind' => 'stat', 'family' => 'people',
            'icon' => 'login', 'format' => 'number', 'better' => 'higher',
            'compute' => function ($DB) use ($now) {
                $sql = "SELECT COUNT(*) FROM (" . self::live_enrolments() . ") d";
                return [$DB->count_records_sql($sql, ['now' => $now()]), null];
            },
        ];

        $defs[] = [
            'id' => 'active_learners', 'kind' => 'stat', 'family' => 'engagement',
            'icon' => 'pulse', 'format' => 'number', 'better' => 'higher',
            'compute' => function ($DB) {
                $cut = time() - 30 * DAYSECS;
                $count = $DB->count_records_select(
                    'user',
                    'deleted = 0 AND suspended = 0 AND id > 2 AND lastaccess > :cut',
                    ['cut' => $cut]
                );
                return [$count, null];
            },
        ];

        $defs[] = [
            'id' => 'new_enrolments', 'kind' => 'stat', 'family' => 'progress',
            'icon' => 'plus', 'format' => 'number', 'better' => 'higher',
            'compute' => function ($DB) {
                $cut = time() - 30 * DAYSECS;
                $sql = "SELECT COUNT(*)
                          FROM {user_enrolments} ue
                          JOIN {enrol} e ON e.id = ue.enrolid
                          JOIN {user} u ON u.id = ue.userid
                         WHERE u.deleted = 0 AND ue.timecreated > :cut";
                return [$DB->count_records_sql($sql, ['cut' => $cut]), null];
            },
        ];

        $defs[] = [
            'id' => 'completions', 'kind' => 'stat', 'family' => 'progress',
            'icon' => 'flag', 'format' => 'number', 'better' => 'higher',
            'compute' => function ($DB) {
                $cut = time() - 30 * DAYSECS;
                $sql = "SELECT COUNT(*)
                          FROM {course_completions} cc
                          JOIN {course} c ON c.id = cc.course AND c.enablecompletion = 1
                          JOIN {user} u ON u.id = cc.userid AND u.deleted = 0
                         WHERE cc.timecompleted IS NOT NULL AND cc.timecompleted > :cut";
                return [$DB->count_records_sql($sql, ['cut' => $cut]), null];
            },
        ];

        $defs[] = [
            'id' => 'in_progress', 'kind' => 'stat', 'family' => 'progress',
            'icon' => 'play', 'format' => 'number', 'better' => 'higher',
            'compute' => function ($DB) use ($now) {
                $sql = "SELECT COUNT(*) FROM (" . self::live_enrolments(true) . ") enr
                        LEFT JOIN (SELECT DISTINCT userid, course AS courseid
                                     FROM {course_completions}
                                    WHERE timecompleted IS NOT NULL) done
                               ON done.userid = enr.userid AND done.courseid = enr.courseid
                        WHERE done.userid IS NULL";
                return [$DB->count_records_sql($sql, ['now' => $now()]), null];
            },
        ];

        $defs[] = [
            'id' => 'awaiting_marking', 'kind' => 'stat', 'family' => 'assessment',
            'icon' => 'pen', 'format' => 'number', 'better' => 'lower', 'requirestable' => 'assign_submission',
            'compute' => function ($DB) {
                $sql = "SELECT COUNT(*)
                          FROM {assign_submission} s
                          JOIN {assign} a ON a.id = s.assignment
                     LEFT JOIN {assign_grades} g ON g.assignment = s.assignment
                               AND g.userid = s.userid AND g.attemptnumber = s.attemptnumber
                         WHERE s.latest = 1 AND s.status = 'submitted'
                           AND a.grade <> 0
                           AND (g.id IS NULL OR g.grade IS NULL OR g.grade < 0)";
                return [$DB->count_records_sql($sql), null];
            },
        ];

        $defs[] = [
            'id' => 'average_grade', 'kind' => 'stat', 'family' => 'assessment',
            'icon' => 'star', 'format' => 'percent1', 'better' => 'higher',
            'compute' => function ($DB) {
                $sql = "SELECT AVG(100.0 * gg.finalgrade / NULLIF(gg.rawgrademax,0))
                          FROM {grade_grades} gg
                          JOIN {grade_items} gi ON gi.id = gg.itemid AND gi.itemtype = 'course'
                          JOIN {user} u ON u.id = gg.userid AND u.deleted = 0
                         WHERE gg.finalgrade IS NOT NULL AND gg.hidden = 0 AND gg.excluded = 0";
                $v = $DB->get_field_sql($sql);
                return [$v === null || $v === false ? null : $v, null];
            },
        ];

        $defs[] = [
            'id' => 'dormant_learners', 'kind' => 'stat', 'family' => 'engagement',
            'icon' => 'moon', 'format' => 'number', 'better' => 'lower',
            'compute' => function ($DB) {
                $cut = time() - 90 * DAYSECS;
                $count = $DB->count_records_select(
                    'user',
                    'deleted = 0 AND suspended = 0 AND id > 2 AND lastaccess > 0 AND lastaccess < :cut',
                    ['cut' => $cut]
                );
                return [$count, null];
            },
        ];

        $defs[] = [
            'id' => 'expiring_soon', 'kind' => 'stat', 'family' => 'compliance',
            'icon' => 'cert', 'format' => 'number', 'better' => 'lower',
            'requirestable' => 'tool_certificate_issues',
            'compute' => function ($DB) {
                $now = time();
                $soon = $now + 30 * DAYSECS;
                $sql = "SELECT COUNT(*)
                          FROM {tool_certificate_issues} ci
                          JOIN {user} u ON u.id = ci.userid AND u.deleted = 0
                         WHERE ci.expires > :now AND ci.expires <= :soon";
                return [$DB->count_records_sql($sql, ['now' => $now, 'soon' => $soon]), null];
            },
        ];

        // KPI gauges.

        $defs[] = [
            'id' => 'course_completion_rate', 'kind' => 'kpi', 'family' => 'progress',
            'icon' => 'gauge', 'format' => 'percent', 'better' => 'higher',
            'target' => 80, 'amber' => 60, 'green' => 78,
            'compute' => function ($DB) use ($now) {
                $sql = "SELECT
                          SUM(CASE WHEN done.userid IS NOT NULL THEN 1 ELSE 0 END) AS num,
                          COUNT(*) AS den
                        FROM (" . self::live_enrolments(true) . ") enr
                        LEFT JOIN (SELECT DISTINCT userid, course AS courseid
                                     FROM {course_completions}
                                    WHERE timecompleted IS NOT NULL) done
                               ON done.userid = enr.userid AND done.courseid = enr.courseid";
                $r = $DB->get_record_sql($sql, ['now' => $now()]);
                $den = (int) ($r->den ?? 0);
                return [$den ? 100.0 * (int)$r->num / $den : null, $den];
            },
        ];

        $defs[] = [
            'id' => 'activity_completion_rate', 'kind' => 'kpi', 'family' => 'progress',
            'icon' => 'gauge', 'format' => 'percent', 'better' => 'higher',
            'target' => 75, 'amber' => 55, 'green' => 75,
            'compute' => function ($DB) use ($now) {
                $sql = "SELECT
                          SUM(CASE WHEN act.userid IS NOT NULL THEN 1 ELSE 0 END) AS num,
                          COUNT(*) AS den
                        FROM (" . self::live_enrolments() . ") enr
                        LEFT JOIN (
                            SELECT DISTINCT cmc.userid, cm.course AS courseid
                              FROM {course_modules_completion} cmc
                              JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid AND cm.deletioninprogress = 0
                             WHERE cmc.completionstate IN (1,2,3)
                        ) act ON act.userid = enr.userid AND act.courseid = enr.courseid";
                $r = $DB->get_record_sql($sql, ['now' => $now()]);
                $den = (int) ($r->den ?? 0);
                return [$den ? 100.0 * (int)$r->num / $den : null, $den];
            },
        ];

        $defs[] = [
            'id' => 'monthly_active_rate', 'kind' => 'kpi', 'family' => 'engagement',
            'icon' => 'gauge', 'format' => 'percent', 'better' => 'higher',
            'target' => 60, 'amber' => 45, 'green' => 60,
            'compute' => function ($DB) {
                $cut = time() - 30 * DAYSECS;
                $den = $DB->count_records_select('user', 'deleted = 0 AND suspended = 0 AND id > 2');
                $num = $DB->count_records_select(
                    'user',
                    'deleted = 0 AND suspended = 0 AND id > 2 AND lastaccess > :cut',
                    ['cut' => $cut]
                );
                return [$den ? 100.0 * $num / $den : null, $den];
            },
        ];

        $defs[] = [
            'id' => 'pass_rate', 'kind' => 'kpi', 'family' => 'assessment',
            'icon' => 'gauge', 'format' => 'percent', 'better' => 'higher',
            'target' => 75, 'amber' => 60, 'green' => 75,
            'compute' => function ($DB) {
                $sql = "SELECT
                          SUM(CASE WHEN gg.finalgrade >= gi.gradepass AND gi.gradepass > 0 THEN 1 ELSE 0 END) AS num,
                          SUM(CASE WHEN gi.gradepass > 0 THEN 1 ELSE 0 END) AS den
                        FROM {grade_grades} gg
                        JOIN {grade_items} gi ON gi.id = gg.itemid AND gi.itemtype = 'course'
                        JOIN {user} u ON u.id = gg.userid AND u.deleted = 0
                       WHERE gg.finalgrade IS NOT NULL AND gg.hidden = 0 AND gg.excluded = 0";
                $r = $DB->get_record_sql($sql);
                $den = (int) ($r->den ?? 0);
                return [$den ? 100.0 * (int)$r->num / $den : null, $den];
            },
        ];

        $defs[] = [
            'id' => 'feedback_rate', 'kind' => 'kpi', 'family' => 'assessment',
            'icon' => 'gauge', 'format' => 'percent', 'better' => 'higher',
            'target' => 90, 'amber' => 75, 'green' => 90, 'requirestable' => 'assign_submission',
            'compute' => function ($DB) {
                $sql = "SELECT
                          SUM(CASE WHEN g.grade IS NOT NULL AND g.grade >= 0 THEN 1 ELSE 0 END) AS num,
                          COUNT(*) AS den
                        FROM {assign_submission} s
                        JOIN {assign} a ON a.id = s.assignment
                   LEFT JOIN {assign_grades} g ON g.assignment = s.assignment
                             AND g.userid = s.userid AND g.attemptnumber = s.attemptnumber
                       WHERE s.latest = 1 AND s.status = 'submitted'
                         AND a.grade <> 0";
                $r = $DB->get_record_sql($sql);
                $den = (int) ($r->den ?? 0);
                return [$den ? 100.0 * (int)$r->num / $den : null, $den];
            },
        ];

        $defs[] = [
            'id' => 'marking_backlog_days', 'kind' => 'stat', 'family' => 'assessment',
            'icon' => 'clock', 'format' => 'number', 'better' => 'lower',
            'requirestable' => 'assign_submission',
            'compute' => function ($DB) {
                // How long the oldest still-unmarked submission has been waiting.
                $sql = "SELECT MIN(s.timemodified) AS oldest
                          FROM {assign_submission} s
                          JOIN {assign} a ON a.id = s.assignment
                     LEFT JOIN {assign_grades} g ON g.assignment = s.assignment
                               AND g.userid = s.userid AND g.attemptnumber = s.attemptnumber
                         WHERE s.latest = 1 AND s.status = 'submitted'
                           AND a.grade <> 0
                           AND (g.id IS NULL OR g.grade IS NULL OR g.grade < 0)";
                $oldest = $DB->get_field_sql($sql);
                if ($oldest === null || $oldest === false || (int) $oldest === 0) {
                    return [0, null];
                }
                return [(int) floor((time() - (int) $oldest) / DAYSECS), null];
            },
        ];

        $defs[] = [
            'id' => 'marking_timeliness', 'kind' => 'kpi', 'family' => 'assessment',
            'icon' => 'gauge', 'format' => 'percent', 'better' => 'higher',
            'target' => 80, 'amber' => 60, 'green' => 80, 'requirestable' => 'assign_submission',
            'compute' => function ($DB) {
                // Share of graded submissions that were marked within seven days
                // of being submitted — the marking-queue service level.
                $window = 7 * DAYSECS;
                $sql = "SELECT
                          SUM(CASE WHEN g.timemodified > 0
                                    AND g.timemodified - s.timemodified <= :win THEN 1 ELSE 0 END) AS num,
                          COUNT(*) AS den
                        FROM {assign_submission} s
                        JOIN {assign_grades} g ON g.assignment = s.assignment
                             AND g.userid = s.userid AND g.attemptnumber = s.attemptnumber
                       WHERE s.latest = 1 AND s.status = 'submitted'
                         AND g.grade IS NOT NULL AND g.grade >= 0";
                $r = $DB->get_record_sql($sql, ['win' => $window]);
                $den = (int) ($r->den ?? 0);
                return [$den ? 100.0 * (int) $r->num / $den : null, $den];
            },
        ];

        $defs[] = [
            'id' => 'certification_currency', 'kind' => 'kpi', 'family' => 'compliance',
            'icon' => 'gauge', 'format' => 'percent', 'better' => 'higher',
            'target' => 95, 'amber' => 85, 'green' => 95, 'requirestable' => 'tool_certificate_issues',
            'compute' => function ($DB) {
                $now = time();
                $sql = "SELECT
                          SUM(CASE WHEN ci.expires = 0 OR ci.expires > :now THEN 1 ELSE 0 END) AS num,
                          COUNT(*) AS den
                        FROM {tool_certificate_issues} ci
                        JOIN {user} u ON u.id = ci.userid AND u.deleted = 0";
                $r = $DB->get_record_sql($sql, ['now' => $now]);
                $den = (int) ($r->den ?? 0);
                return [$den ? 100.0 * (int)$r->num / $den : null, $den];
            },
        ];

        $defs[] = [
            'id' => 'fp_active_learners', 'kind' => 'stat', 'family' => 'compliance',
            'icon' => 'pulse', 'format' => 'number', 'better' => 'higher',
            'compute' => function ($DB) {
                $cut = time() - 30 * DAYSECS;
                $union = self::activity_union($DB);
                $sql = "SELECT COUNT(DISTINCT act.userid)
                          FROM ($union) act
                         WHERE act.ts > :cut AND act.courseid > 1 AND act.userid > 0
                           AND EXISTS (SELECT 1 FROM {user_enrolments} ue
                                         JOIN {enrol} e ON e.id = ue.enrolid
                                         JOIN {user} u ON u.id = ue.userid AND u.deleted = 0 AND u.suspended = 0
                                        WHERE ue.userid = act.userid AND e.courseid = act.courseid
                                          AND ue.status = 0 AND e.status = 0)";
                return [$DB->count_records_sql($sql, ['cut' => $cut]), null];
            },
        ];

        $defs[] = [
            'id' => 'fp_participation_rate', 'kind' => 'kpi', 'family' => 'compliance',
            'icon' => 'gauge', 'format' => 'percent', 'better' => 'higher',
            'target' => 80, 'amber' => 55, 'green' => 75,
            'compute' => function ($DB) use ($now) {
                $cut = time() - 30 * DAYSECS;
                $union = self::activity_union($DB);
                $sql = "SELECT
                          SUM(CASE WHEN a.userid IS NOT NULL THEN 1 ELSE 0 END) AS num,
                          COUNT(*) AS den
                        FROM (" . self::live_enrolments() . ") enr
                        LEFT JOIN (SELECT DISTINCT act.userid, act.courseid
                                     FROM ($union) act
                                    WHERE act.ts > :cut) a
                               ON a.userid = enr.userid AND a.courseid = enr.courseid";
                $r = $DB->get_record_sql($sql, ['now' => $now(), 'cut' => $cut]);
                $den = (int) ($r->den ?? 0);
                return [$den ? 100.0 * (int) $r->num / $den : null, $den];
            },
        ];

        self::$metrics = [];
        foreach ($defs as $d) {
            self::$metrics[$d['id']] = new metric($d);
        }
        foreach (self::collected()->get_metrics() as $id => $d) {
            if (!isset(self::$metrics[$id])) {
                self::$metrics[$id] = new metric($d);
            }
        }
        return self::$metrics;
    }

    /**
     * All reports, keyed by id.
     *
     * @return report[]
     */
    public static function reports(): array {
        if (self::$reports !== null) {
            return self::$reports;
        }
        $defs = [];

        $defs[] = [
            'id' => 'learner_roster', 'family' => 'people', 'icon' => 'users', 'grain' => 'learner',
            'filters' => ['daterange', 'cohort', 'role', 'auth'], 'datelabel' => 'col_lastaccess',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['dept', 'col_department', 'text'], ['last', 'col_lastaccess', 'text']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'role' => 'u.id', 'auth' => 'u.auth',
                    'daterange' => ['col' => 'u.lastaccess', 'label' => 'col_lastaccess']]);
                $where = "u.deleted = 0 AND u.suspended = 0 AND u.id > 2 $fw";
                $sql = "SELECT u.id, u.firstname, u.lastname, u.email, u.department, u.lastaccess
                          FROM {user} u
                         WHERE $where
                      ORDER BY u.lastaccess DESC";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $u) {
                    $rows[] = [
                        cell::text(self::fullname_of($u)),
                        cell::text($u->email),
                        cell::text($u->department ?: '—'),
                        cell::when($u->lastaccess),
                    ];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) FROM {user} u WHERE $where", $fp)];
            },
        ];

        $defs[] = [
            'id' => 'enrolment_details', 'family' => 'people', 'icon' => 'login', 'grain' => 'enrolment',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'enrolmethod', 'daterange'],
            'datelabel' => 'col_joined',
            'columns' => [['learner', 'col_learner', 'text'], ['course', 'col_course', 'text'],
                          ['method', 'col_method', 'text'], ['joined', 'col_joined', 'text']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'group' => 'u.id', 'studentemail' => 'u.email',
                    'course' => 'e.courseid',
                    'category' => 'e.courseid', 'enrolmethod' => 'e.enrol',
                    'trainer' => ['user' => 'u.id', 'course' => 'e.courseid'],
                    'daterange' => ['col' => 'ue.timecreated', 'label' => 'col_joined']]);
                $params = ['now' => time()] + $fp;
                $body = "FROM {user_enrolments} ue
                          JOIN {enrol} e ON e.id = ue.enrolid
                          JOIN {course} c ON c.id = e.courseid
                          JOIN {user} u ON u.id = ue.userid
                         WHERE ue.status = 0 AND e.status = 0
                           AND (ue.timeend = 0 OR ue.timeend > :now)
                           AND u.deleted = 0 AND u.suspended = 0 $fw";
                $sql = "SELECT ue.id, u.firstname, u.lastname, c.fullname AS course,
                               e.enrol AS method, ue.timecreated $body ORDER BY ue.timecreated DESC";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text($r->course),
                               cell::text(ucfirst($r->method)), cell::when($r->timecreated)];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $params)];
            },
        ];

        $defs[] = [
            'id' => 'course_completion', 'family' => 'progress', 'icon' => 'flag', 'grain' => 'enrolment',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'daterange'],
            'datelabel' => 'col_completed',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'], ['course', 'col_course', 'text'],
                          ['status', 'col_status', 'status'], ['completed', 'col_completed', 'text']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'enr.userid', 'group' => 'enr.userid',
                    'course' => 'enr.courseid', 'category' => 'enr.courseid',
                    'trainer' => ['user' => 'enr.userid', 'course' => 'enr.courseid'],
                    'daterange' => ['col' => 'cc.timecompleted', 'label' => 'col_completed']]);
                $params = ['now' => time()] + $fp;
                $body = "FROM (" . self::live_enrolments(true) . ") enr
                          JOIN {user} u ON u.id = enr.userid
                          JOIN {course} c ON c.id = enr.courseid
                     LEFT JOIN {course_completions} cc ON cc.userid = enr.userid AND cc.course = enr.courseid
                         WHERE 1 = 1 $fw";
                $sql = "SELECT " . $DB->sql_concat('enr.userid', "'-'", 'enr.courseid') . " AS bcrowid,
                               enr.userid, enr.courseid, u.firstname, u.lastname, u.email, c.fullname AS course,
                               cc.timecompleted $body ORDER BY cc.timecompleted DESC, c.fullname";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $done = !empty($r->timecompleted);
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text($r->email), cell::text($r->course),
                               $done ? cell::status(get_string('status_complete', 'local_beacon'), 'g')
                                     : cell::status(get_string('status_inprogress', 'local_beacon'), 'w'),
                               cell::when($r->timecompleted)];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $params)];
            },
        ];

        $defs[] = [
            'id' => 'activity_completion', 'family' => 'progress', 'icon' => 'check', 'grain' => 'enrolment',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort'],
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'], ['course', 'col_course', 'text'],
                          ['done', 'col_done', 'number'], ['total', 'col_oftotal', 'number']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'enr.userid', 'group' => 'enr.userid',
                    'course' => 'enr.courseid', 'category' => 'enr.courseid',
                    'trainer' => ['user' => 'enr.userid', 'course' => 'enr.courseid']]);
                $params = ['now' => time()] + $fp;
                $body = "FROM (" . self::live_enrolments() . ") enr
                          JOIN {user} u ON u.id = enr.userid
                          JOIN {course} c ON c.id = enr.courseid
                     LEFT JOIN (SELECT cmc.userid, cm.course AS courseid, COUNT(*) AS cnt
                                  FROM {course_modules_completion} cmc
                                  JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid AND cm.deletioninprogress = 0
                                 WHERE cmc.completionstate IN (1,2,3)
                              GROUP BY cmc.userid, cm.course) d ON d.userid = enr.userid AND d.courseid = enr.courseid
                     LEFT JOIN (SELECT course, COUNT(*) AS cnt FROM {course_modules}
                                 WHERE completion > 0 AND deletioninprogress = 0
                              GROUP BY course) t ON t.course = enr.courseid
                         WHERE 1 = 1 $fw";
                $sql = "SELECT " . $DB->sql_concat('enr.userid', "'-'", 'enr.courseid') . " AS bcrowid,
                               enr.userid, enr.courseid, u.firstname, u.lastname, u.email, c.fullname AS course,
                               COALESCE(d.cnt, 0) AS done, COALESCE(t.cnt, 0) AS total $body ORDER BY c.fullname";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text($r->email), cell::text($r->course),
                               cell::text((string)(int)$r->done), cell::text((string)(int)$r->total)];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $params)];
            },
        ];

        $defs[] = [
            'id' => 'activity_completion_detail', 'family' => 'progress', 'icon' => 'check', 'grain' => 'activity',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort'],
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['course', 'col_course', 'text'], ['activity', 'col_activity', 'text'],
                          ['type', 'col_activitytype', 'text'], ['status', 'col_status', 'status'],
                          ['completedon', 'col_completedon', 'date']],
            'run' => function ($DB, $q, $limit) {
                // One row per learner per completion-tracked, visible activity — so
                // trainers can see each quiz / book / assignment and whether the
                // learner has completed it, not just a Done/Total tally.
                [$fw, $fp] = $q->where(['cohort' => 'enr.userid', 'group' => 'enr.userid',
                    'course' => 'enr.courseid', 'category' => 'enr.courseid',
                    'trainer' => ['user' => 'enr.userid', 'course' => 'enr.courseid']]);
                $params = ['now' => time()] + $fp;
                $body = "FROM (" . self::live_enrolments() . ") enr
                          JOIN {user} u ON u.id = enr.userid
                          JOIN {course} c ON c.id = enr.courseid
                          JOIN {course_modules} cm ON cm.course = enr.courseid
                               AND cm.completion > 0 AND cm.deletioninprogress = 0 AND cm.visible = 1
                          JOIN {modules} m ON m.id = cm.module
                     LEFT JOIN {course_modules_completion} cmc
                               ON cmc.coursemoduleid = cm.id AND cmc.userid = enr.userid
                         WHERE 1 = 1 $fw";
                $sql = "SELECT " . $DB->sql_concat('enr.userid', "'-'", 'cm.id') . " AS bcrowid,
                               enr.userid, enr.courseid, u.firstname, u.lastname, u.email, c.fullname AS course,
                               cm.id AS cmid, m.name AS modname, COALESCE(cmc.completionstate, 0) AS cstate,
                               cmc.timemodified AS completedon
                        $body ORDER BY c.fullname, u.lastname, u.firstname, cm.id";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);
                $rows = [];
                $modinfo = [];
                foreach ($recs as $r) {
                    $cid = (int) $r->courseid;
                    // Resolve the real activity name + type via Moodle's module info
                    // (cached per course), which works for every activity type.
                    $name = $r->modname . ' #' . (int) $r->cmid;
                    $type = $r->modname;
                    try {
                        if (!isset($modinfo[$cid])) {
                            $modinfo[$cid] = get_fast_modinfo($cid);
                        }
                        $cm = $modinfo[$cid]->get_cm((int) $r->cmid);
                        $name = $cm->get_formatted_name();
                        $sm = get_string_manager();
                        $type = $sm->string_exists('pluginname', 'mod_' . $r->modname)
                            ? get_string('pluginname', 'mod_' . $r->modname) : $r->modname;
                    } catch (\Throwable $e) {
                        $name = self::plain($name);
                    }
                    $done = in_array((int) $r->cstate, [1, 2, 3], true);
                    $status = $done ? cell::status(get_string('completed_yes', 'local_beacon'), 'g')
                                    : cell::status(get_string('completed_no', 'local_beacon'), '');
                    $completed = ($done && (int) $r->completedon > 0) ? cell::when((int) $r->completedon) : cell::when(0);
                    $profile = (new \moodle_url('/user/view.php', ['id' => (int) $r->userid, 'course' => $cid]))->out(false);
                    $courseurl = (new \moodle_url('/course/view.php', ['id' => $cid]))->out(false);
                    $rows[] = [cell::text(self::fullname_of($r), $profile), cell::text($r->email),
                               cell::text($r->course, $courseurl), cell::text($name), cell::text($type),
                               $status, $completed];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $params)];
            },
        ];

        $defs[] = [
            // Student feedback: AI Knowledge Check survey results by course / workshop. Its own
            // page (feedback.php) shows charts, comments and a one-column-per-question table;
            // this definition gives the card, the enable switch and a flat one-row-per-answer
            // export for the standard download path.
            'id' => 'student_feedback', 'family' => 'assessment', 'icon' => 'star', 'grain' => 'answer',
            'requirestable' => 'aiknowledgecheck_attempts',
            'requirestables' => feedback::TABLES,
            'filters' => ['course', 'cohort'], 'schedulable' => false,
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['course', 'col_course', 'text'], ['workshop', 'fb_col_workshop', 'text'],
                          ['wdate', 'fb_col_workshopdate', 'date'], ['question', 'fb_col_question', 'text'],
                          ['answer', 'fb_col_answer', 'text']],
            'run' => function ($DB, $q, $limit) {
                $courses = $q->selected('course');
                $rows = [];
                $total = 0;
                $sysctx = \context_system::instance();
                foreach (feedback::surveys($courses ?: null) as $survey) {
                    $coursename = format_string($survey->coursename, true, ['context' => $sysctx, 'escape' => false]);
                    $questions = feedback::questions((int) $survey->id);
                    $res = feedback::responses($survey, $questions, $q);
                    foreach ($res['rows'] as $r) {
                        foreach ($questions as $qq) {
                            $v = $r['answers'][$qq['id']] ?? null;
                            $text = $qq['kind'] === 'freetext' ? (string) $v : ($v === null ? '' : $qq['options'][$v]);
                            if ($text === '') {
                                continue;
                            }
                            $total++;
                            if ($limit && count($rows) >= $limit) {
                                continue;
                            }
                            $w = $r['workshop'];
                            $rows[] = [cell::text($r['fullname']), cell::text($r['email']),
                                       cell::text($coursename),
                                       cell::text($w ? trim($w['code'] . ' ' . $w['name']) : ''),
                                       cell::when($w ? $w['date'] : 0), cell::text($qq['text']), cell::text($text)];
                        }
                    }
                }
                return [$rows, $total];
            },
        ];

        $defs[] = [
            'id' => 'not_started', 'family' => 'engagement', 'icon' => 'moon', 'grain' => 'enrolment',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'daterange'],
            'datelabel' => 'col_enrolled',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['course', 'col_course', 'text'],
                          ['enrolled', 'col_enrolled', 'text'], ['status', 'col_status', 'status']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'group' => 'u.id', 'studentemail' => 'u.email',
                    'course' => 'e.courseid',
                    'category' => 'e.courseid',
                    'trainer' => ['user' => 'u.id', 'course' => 'e.courseid'],
                    'daterange' => ['col' => 'ue.timecreated', 'label' => 'col_enrolled']]);
                // Only learners who hold a STUDENT role in the course (so trainers /
                // managers enrolled in the course are not counted), and only courses
                // that have actually commenced (start date reached).
                $body = "FROM {user_enrolments} ue
                          JOIN {enrol} e ON e.id = ue.enrolid
                          JOIN {course} c ON c.id = e.courseid
                          JOIN {user} u ON u.id = ue.userid AND u.deleted = 0 AND u.suspended = 0
                     LEFT JOIN {user_lastaccess} la ON la.userid = ue.userid AND la.courseid = e.courseid
                         WHERE ue.status = 0 AND e.status = 0 AND la.id IS NULL
                           AND c.startdate > 0 AND c.startdate <= :cnow
                           AND EXISTS (SELECT 1 FROM {role_assignments} ra
                                        JOIN {context} ctx ON ctx.id = ra.contextid
                                             AND ctx.contextlevel = " . CONTEXT_COURSE . "
                                             AND ctx.instanceid = e.courseid
                                        JOIN {role} r ON r.id = ra.roleid AND r.archetype = 'student'
                                       WHERE ra.userid = ue.userid)
                           $fw";
                $params = ['cnow' => time()] + $fp;
                $sql = "SELECT ue.id, u.firstname, u.lastname, u.email,
                               c.fullname AS course, ue.timecreated
                        $body ORDER BY ue.timecreated DESC";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text($r->email),
                               cell::text($r->course), cell::when($r->timecreated),
                               cell::status(get_string('status_neveropened', 'local_beacon'), 'b')];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $params)];
            },
        ];

        $defs[] = [
            'id' => 'login_activity', 'family' => 'engagement', 'icon' => 'clock', 'grain' => 'learner',
            'filters' => ['daterange', 'cohort', 'role', 'idle'], 'datelabel' => 'col_lastaccess',
            'columns' => [['learner', 'col_learner', 'text'], ['first', 'col_firstseen', 'text'],
                          ['last', 'col_lastaccess', 'text'], ['idle', 'col_idle', 'text']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'role' => 'u.id', 'idle' => 'u.lastaccess',
                    'daterange' => ['col' => 'u.lastaccess', 'label' => 'col_lastaccess']]);
                $where = "u.deleted = 0 AND u.suspended = 0 AND u.id > 2 $fw";
                $sql = "SELECT u.id, u.firstname, u.lastname, u.firstaccess, u.lastaccess
                          FROM {user} u
                         WHERE $where
                      ORDER BY u.lastaccess DESC";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                $now = time();
                foreach ($recs as $u) {
                    $idle = $u->lastaccess ? floor(($now - $u->lastaccess) / DAYSECS) . ' ' .
                            get_string('days', 'local_beacon') : '—';
                    $rows[] = [cell::text(self::fullname_of($u)), cell::when($u->firstaccess),
                               cell::when($u->lastaccess), cell::text($idle)];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) FROM {user} u WHERE $where", $fp)];
            },
        ];

        $defs[] = [
            'id' => 'grade_summary', 'family' => 'assessment', 'icon' => 'doc', 'grain' => 'enrolment',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['course', 'col_course', 'text'], ['grade', 'col_grade', 'text']],
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'gradeband'],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'group' => 'u.id', 'studentemail' => 'u.email',
                    'course' => 'gi.courseid', 'category' => 'gi.courseid',
                    'trainer' => ['user' => 'u.id', 'course' => 'gi.courseid'],
                    'gradeband' => '(100.0 * gg.finalgrade / NULLIF(gg.rawgrademax,0))']);
                $body = "FROM {grade_grades} gg
                          JOIN {grade_items} gi ON gi.id = gg.itemid AND gi.itemtype = 'course'
                          JOIN {course} c ON c.id = gi.courseid
                          JOIN {user} u ON u.id = gg.userid AND u.deleted = 0
                         WHERE gg.finalgrade IS NOT NULL AND gg.hidden = 0 AND gg.excluded = 0 $fw";
                $sql = "SELECT gg.id, u.firstname, u.lastname, u.email, c.fullname AS course,
                               (100.0 * gg.finalgrade / NULLIF(gg.rawgrademax,0)) AS pct $body ORDER BY pct DESC";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $pct = $r->pct === null ? '—' : round($r->pct, 1) . '%';
                    $badge = $r->pct === null ? null : ($r->pct >= 50 ? 'g' : 'b');
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text($r->email),
                               cell::text($r->course),
                               $badge ? cell::status($pct, $badge) : cell::text($pct)];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $fp)];
            },
        ];

        $defs[] = [
            'id' => 'grade_changes', 'family' => 'assessment', 'icon' => 'pen', 'grain' => 'change',
            'requirestable' => 'grade_grades_history',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'daterange'],
            'datelabel' => 'col_changed',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['course', 'col_course', 'text'],
                          ['item', 'col_assessment', 'text'], ['prev', 'col_prevresult', 'text'],
                          ['new', 'col_newresult', 'text'], ['changed', 'col_changed', 'date']],
            'run' => function ($DB, $q, $limit) {
                global $CFG;
                require_once($CFG->libdir . '/gradelib.php');
                // Each row is a grade change: the current history entry (gh) compared
                // against the immediately preceding history entry for the same item +
                // learner (ph, found by MAX(id) < gh.id — portable, no window funcs).
                // "blank → C" is a first entry (ph is NULL) or a prior NULL grade.
                [$fw, $fp] = $q->where(['cohort' => 'gh.userid', 'group' => 'gh.userid', 'studentemail' => 'u.email',
                    'course' => 'gi.courseid', 'category' => 'gi.courseid',
                    'trainer' => ['user' => 'gh.userid', 'course' => 'gi.courseid'],
                    'daterange' => ['col' => 'gh.timemodified', 'label' => 'col_changed']]);
                $params = $fp;
                // Default to the last 7 days (a weekly report) when no range is chosen.
                $window = '';
                if ($q->daterange() === null) {
                    $window = ' AND gh.timemodified >= :gcfrom';
                    $params['gcfrom'] = time() - 7 * DAYSECS;
                }
                // Recalculations Moodle makes on its own for an activity or gradebook
                // item (source 'system': e.g. rescaling every grade when a quiz's
                // maximum grade is edited) are not new results. They are written
                // mid-edit with a grade already on the new scale but the old maximum,
                // which showed as figures such as 202%, so they are left out.
                // Attendance grade items are not assessments — exclude them.
                $body = "FROM {grade_grades_history} gh
                          JOIN {grade_items} gi ON gi.id = gh.itemid AND gi.gradetype IN (1, 2)
                               AND (gi.itemmodule IS NULL OR gi.itemmodule <> 'attendance')
                          JOIN {course} c ON c.id = gi.courseid AND c.id <> 1
                          JOIN {user} u ON u.id = gh.userid AND u.deleted = 0
                     LEFT JOIN {grade_grades_history} ph ON ph.id = (
                                 SELECT MAX(ph2.id) FROM {grade_grades_history} ph2
                                  WHERE ph2.itemid = gh.itemid AND ph2.userid = gh.userid
                                    AND ph2.id < gh.id)
                         WHERE gh.action <> 3 $window
                           AND NOT (COALESCE(gh.source, '') = 'system'
                                    AND gi.itemtype NOT IN ('course', 'category'))
                           AND (
                                 (ph.id IS NULL AND gh.finalgrade IS NOT NULL)
                              OR (ph.finalgrade IS NULL AND gh.finalgrade IS NOT NULL)
                              OR (ph.finalgrade IS NOT NULL AND gh.finalgrade IS NULL)
                              OR (ph.finalgrade <> gh.finalgrade)
                               ) $fw";
                $sql = "SELECT gh.id, gh.userid, gi.courseid, gi.itemname, gi.itemtype,
                               gi.gradetype, gi.scaleid, gi.grademax, gi.grademin, gi.calculation,
                               u.firstname, u.lastname, u.email, c.fullname AS course,
                               ph.finalgrade AS prevgrade, ph.rawgrademax AS prevrawmax, ph.rawgrademin AS prevrawmin,
                               gh.finalgrade AS newgrade, gh.rawgrademax AS newrawmax, gh.rawgrademin AS newrawmin,
                               gh.timemodified AS changed
                        $body ORDER BY gh.timemodified DESC, c.fullname";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);

                // Load the scales referenced by these rows, to show words (e.g. C / NYC).
                $scaleids = [];
                foreach ($recs as $r) {
                    if ((int) $r->gradetype === 2 && !empty($r->scaleid)) {
                        $scaleids[(int) $r->scaleid] = true;
                    }
                }
                $scales = [];
                if ($scaleids) {
                    foreach ($DB->get_records_list('scale', 'id', array_keys($scaleids)) as $sc) {
                        $scales[(int) $sc->id] = array_map('trim', explode(',', $sc->scale));
                    }
                }
                // Which min/max each course uses, exactly as Moodle's gradebook does
                // (grade_grade::get_grade_min_and_max): course and category totals
                // (unless calculated) — and every item when the course setting
                // "Min and max grades used in calculation" is "from the grade" — are
                // measured against the learner's own raw min/max recorded on that
                // grade, not the item's. With Natural aggregation a course total's
                // item maximum can differ from a learner's real maximum, which is
                // what produced impossible figures such as 213%.
                $minmaxfromgrade = [];
                foreach ($recs as $r) {
                    $cid = (int) $r->courseid;
                    if (!isset($minmaxfromgrade[$cid])) {
                        $minmaxfromgrade[$cid] = (int) grade_get_setting(
                            $cid,
                            'minmaxtouse',
                            get_config('core', 'grade_minmaxtouse')
                        ) === 2; // GRADE_MIN_MAX_FROM_GRADE_GRADE.
                    }
                }
                // Scale grades (e.g. C / NYC) show the word; numeric grades show a
                // percentage, computed the way the gradebook does:
                // (grade - min) / (max - min).
                $fmt = function ($fg, $r, $rawmin, $rawmax) use ($scales, $minmaxfromgrade) {
                    if ($fg === null) {
                        return '—';
                    }
                    $fg = (float) $fg;
                    if ((int) $r->gradetype === 2 && !empty($r->scaleid) && isset($scales[(int) $r->scaleid])) {
                        $items = $scales[(int) $r->scaleid];
                        $idx = (int) round($fg);
                        if ($idx < 1) {
                            return '—';
                        }
                        return $items[$idx - 1] ?? ('#' . $idx);
                    }
                    // A history row is a snapshot: its grade was measured against the
                    // maximum in force at that moment. Every non-calculated row is
                    // therefore shown against the raw min/max recorded on the history
                    // row itself, not the item's current maximum. Otherwise a quiz
                    // whose maximum grade was changed later (or mid-edit) shows
                    // impossible figures such as 202%.
                    $aggregate = in_array($r->itemtype, ['course', 'category'], true)
                        && ($r->calculation === null || $r->calculation === '');
                    $snapshot = $r->calculation === null || $r->calculation === '';
                    $usegrade = ($aggregate || $snapshot || !empty($minmaxfromgrade[(int) $r->courseid]))
                        && $rawmax !== null && (float) $rawmax - (float) $rawmin > 0;
                    $min = $usegrade ? (float) $rawmin : (float) $r->grademin;
                    $max = $usegrade ? (float) $rawmax : (float) $r->grademax;
                    // A grade above its recorded maximum means that maximum is stale
                    // (e.g. an override written after the item's maximum changed):
                    // measure it against the item's current range instead.
                    if (!$aggregate && $usegrade && $fg > $max && (float) $r->grademax - (float) $r->grademin > 0) {
                        $min = (float) $r->grademin;
                        $max = (float) $r->grademax;
                    }
                    if ($max - $min > 0) {
                        return round(100 * ($fg - $min) / ($max - $min)) . '%';
                    }
                    $s = rtrim(rtrim(number_format($fg, 2, '.', ''), '0'), '.');
                    return $s === '' || $s === '-' ? '0' : $s;
                };

                $rows = [];
                foreach ($recs as $r) {
                    $profile = (new \moodle_url(
                        '/user/view.php',
                        ['id' => (int) $r->userid, 'course' => (int) $r->courseid]
                    ))->out(false);
                    $courseurl = (new \moodle_url('/course/view.php', ['id' => (int) $r->courseid]))->out(false);
                    if ($r->itemtype === 'course') {
                        // A Course total row is a snapshot of the total at that moment,
                        // counting only the tasks graded by then — not a unit outcome.
                        $item = get_string('coursetotal_atthetime', 'local_beacon');
                    } else if ($r->itemname !== null && $r->itemname !== '') {
                        $item = self::plain($r->itemname);
                    } else {
                        $item = get_string('col_gradeitem', 'local_beacon');
                    }
                    $rows[] = [cell::text(self::fullname_of($r), $profile), cell::text($r->email),
                               cell::text($r->course, $courseurl),
                               cell::text($item), cell::text($fmt($r->prevgrade, $r, $r->prevrawmin, $r->prevrawmax)),
                               cell::status($fmt($r->newgrade, $r, $r->newrawmin, $r->newrawmax), 'g'),
                               cell::when((int) $r->changed)];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $params)];
            },
        ];

        $defs[] = [
            'id' => 'unit_results', 'family' => 'assessment', 'icon' => 'check', 'grain' => 'enrolment',
            'requirestable' => 'grade_grades',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'unitresult', 'coursetotal', 'daterange'],
            'datelabel' => 'col_lastresult',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['course', 'col_course', 'text'], ['result', 'col_unitresult', 'status'],
                          ['ctasks', 'col_tasksc', 'number'], ['nyctasks', 'col_tasksnyc', 'number'],
                          ['blanktasks', 'col_tasksnotgraded', 'number'], ['outstanding', 'col_outstanding', 'text'],
                          ['coursetotal', 'col_coursetotalnow', 'text'], ['last', 'col_lastresult', 'date']],
            'run' => function ($DB, $q, $limit) {
                // One row per learner per unit (course). Every assessment task in the
                // unit is checked on its own: the unit is Competent only when every
                // task is graded C (or passed). Unlike the Course total, a task with
                // no grade yet is never treated as done.
                $agg = self::unit_result_aggregate_sql(true);
                $status = "CASE WHEN ur.ctasks = ur.tasks THEN 'competent'
                                WHEN ur.nyctasks > 0 THEN 'nyc' ELSE 'incomplete' END";
                $ct100 = "CASE WHEN cgg.finalgrade IS NOT NULL AND cgg.rawgrademax > cgg.rawgrademin
                                    AND cgg.finalgrade >= cgg.rawgrademax - 0.00001 THEN 1 ELSE 0 END";
                [$fw, $fp] = $q->where(['cohort' => 'ur.userid', 'group' => 'ur.userid', 'studentemail' => 'u.email',
                    'course' => 'ur.courseid', 'category' => 'ur.courseid',
                    'trainer' => ['user' => 'ur.userid', 'course' => 'ur.courseid'],
                    'unitresult' => $status, 'coursetotal' => $ct100,
                    'daterange' => ['col' => 'ur.lastgraded', 'label' => 'col_lastresult']]);
                $params = ['now' => time()] + $fp;
                $body = "FROM ($agg) ur
                          JOIN {user} u ON u.id = ur.userid
                          JOIN {course} c ON c.id = ur.courseid
                     LEFT JOIN {grade_items} cgi ON cgi.courseid = ur.courseid AND cgi.itemtype = 'course'
                     LEFT JOIN {grade_grades} cgg ON cgg.itemid = cgi.id AND cgg.userid = ur.userid
                         WHERE ur.tasks > 0 $fw";
                $sql = "SELECT " . $DB->sql_concat('ur.userid', "'-'", 'ur.courseid') . " AS bcrowid,
                               ur.userid, ur.courseid, ur.tasks, ur.ctasks, ur.nyctasks, ur.lastgraded,
                               u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic,
                               u.middlename, u.alternatename, u.email, c.fullname AS course,
                               cgg.finalgrade AS ctgrade, cgg.rawgrademin AS ctmin, cgg.rawgrademax AS ctmax
                        $body
                      ORDER BY ur.lastgraded DESC, c.fullname, u.lastname, u.firstname";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);
                $outstanding = self::unit_outstanding($DB, $recs);

                $labels = ['competent' => [get_string('unitresult_competent', 'local_beacon'), 'g'],
                           'nyc' => [get_string('unitresult_nyc', 'local_beacon'), 'b'],
                           'incomplete' => [get_string('unitresult_incomplete', 'local_beacon'), 'w']];
                $rows = [];
                foreach ($recs as $r) {
                    $tasks = (int) $r->tasks;
                    $c = (int) $r->ctasks;
                    $nyc = (int) $r->nyctasks;
                    $key = $c === $tasks ? 'competent' : ($nyc > 0 ? 'nyc' : 'incomplete');
                    $ct = '—';
                    if ($r->ctgrade !== null && (float) $r->ctmax - (float) $r->ctmin > 0) {
                        $ct = round(100 * ((float) $r->ctgrade - (float) $r->ctmin)
                            / ((float) $r->ctmax - (float) $r->ctmin)) . '%';
                    }
                    $profile = (new \moodle_url(
                        '/user/view.php',
                        ['id' => (int) $r->userid, 'course' => (int) $r->courseid]
                    ))->out(false);
                    $userreport = (new \moodle_url(
                        '/grade/report/user/index.php',
                        ['id' => (int) $r->courseid, 'userid' => (int) $r->userid]
                    ))->out(false);
                    $rows[] = [cell::text(self::fullname_of($r), $profile), cell::text($r->email),
                               cell::text($r->course),
                               cell::status($labels[$key][0], $labels[$key][1]),
                               cell::number($c, get_string(
                                   'tasksof',
                                   'local_beacon',
                                   (object) ['n' => $c, 'total' => $tasks]
                               )),
                               cell::number($nyc), cell::number($tasks - $c - $nyc),
                               cell::text($outstanding[$r->bcrowid] ?? '—', $userreport),
                               cell::text($ct), cell::when((int) $r->lastgraded ?: null)];
                }
                return [$rows, (int) $DB->count_records_sql("SELECT COUNT(*) $body", $params)];
            },
        ];

        $defs[] = [
            'id' => 'coursetotal_check', 'family' => 'assessment', 'icon' => 'check', 'grain' => 'enrolment',
            'requirestable' => 'grade_grades_history',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'unitresult', 'daterange'],
            'datelabel' => 'col_shown100',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['idnumber', 'col_studentid', 'text'], ['course', 'col_course', 'text'],
                          ['shown100', 'col_shown100', 'date'], ['result', 'col_unitresult', 'status'],
                          ['outstanding', 'col_outstanding', 'text'], ['coursetotal', 'col_coursetotalnow', 'text']],
            'run' => function ($DB, $q, $limit) {
                // Learners whose Course total showed 100% in Grade changes (a Course
                // total history row at 100%) but whose unit is not Competent now:
                // the results to re-check in a student management system. Every
                // enrolment counts, including ended or suspended ones.
                [$dw, $dp] = $q->where(['daterange' => ['col' => 'gh.timemodified', 'label' => 'col_shown100']]);
                $ch = "SELECT gh.userid, gi.courseid, MAX(gh.timemodified) AS shown100
                         FROM {grade_grades_history} gh
                         JOIN {grade_items} gi ON gi.id = gh.itemid AND gi.itemtype = 'course'
                        WHERE gh.action <> 3 AND gh.finalgrade IS NOT NULL
                          AND gh.rawgrademax > gh.rawgrademin
                          AND (gh.finalgrade - gh.rawgrademin) >= 0.995 * (gh.rawgrademax - gh.rawgrademin) $dw
                     GROUP BY gh.userid, gi.courseid";
                $agg = self::unit_result_aggregate_sql(false);
                $status = "CASE WHEN ur.ctasks = ur.tasks THEN 'competent'
                                WHEN ur.nyctasks > 0 THEN 'nyc' ELSE 'incomplete' END";
                [$fw, $fp] = $q->where(['cohort' => 'ur.userid', 'group' => 'ur.userid', 'studentemail' => 'u.email',
                    'course' => 'ur.courseid', 'category' => 'ur.courseid',
                    'trainer' => ['user' => 'ur.userid', 'course' => 'ur.courseid'],
                    'unitresult' => $status]);
                $params = $dp + $fp;
                $body = "FROM ($agg) ur
                          JOIN ($ch) ch ON ch.userid = ur.userid AND ch.courseid = ur.courseid
                          JOIN {user} u ON u.id = ur.userid
                          JOIN {course} c ON c.id = ur.courseid
                     LEFT JOIN {grade_items} cgi ON cgi.courseid = ur.courseid AND cgi.itemtype = 'course'
                     LEFT JOIN {grade_grades} cgg ON cgg.itemid = cgi.id AND cgg.userid = ur.userid
                         WHERE ur.tasks > 0 AND ur.ctasks < ur.tasks $fw";
                $sql = "SELECT " . $DB->sql_concat('ur.userid', "'-'", 'ur.courseid') . " AS bcrowid,
                               ur.userid, ur.courseid, ur.tasks, ur.ctasks, ur.nyctasks, ch.shown100,
                               u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic,
                               u.middlename, u.alternatename, u.email, u.idnumber, c.fullname AS course,
                               cgg.finalgrade AS ctgrade, cgg.rawgrademin AS ctmin, cgg.rawgrademax AS ctmax
                        $body
                      ORDER BY ch.shown100 DESC, c.fullname, u.lastname, u.firstname";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);
                $outstanding = self::unit_outstanding($DB, $recs);
                $rows = [];
                foreach ($recs as $r) {
                    $nyc = (int) $r->nyctasks > 0;
                    $ct = '—';
                    if ($r->ctgrade !== null && (float) $r->ctmax - (float) $r->ctmin > 0) {
                        $ct = round(100 * ((float) $r->ctgrade - (float) $r->ctmin)
                            / ((float) $r->ctmax - (float) $r->ctmin)) . '%';
                    }
                    $profile = (new \moodle_url(
                        '/user/view.php',
                        ['id' => (int) $r->userid, 'course' => (int) $r->courseid]
                    ))->out(false);
                    $userreport = (new \moodle_url(
                        '/grade/report/user/index.php',
                        ['id' => (int) $r->courseid, 'userid' => (int) $r->userid]
                    ))->out(false);
                    $rows[] = [cell::text(self::fullname_of($r), $profile), cell::text($r->email),
                               cell::text((string) $r->idnumber), cell::text($r->course),
                               cell::when((int) $r->shown100),
                               $nyc ? cell::status(get_string('unitresult_nyc', 'local_beacon'), 'b')
                                    : cell::status(get_string('unitresult_incomplete', 'local_beacon'), 'w'),
                               cell::text($outstanding[$r->bcrowid] ?? '—', $userreport), cell::text($ct)];
                }
                return [$rows, (int) $DB->count_records_sql("SELECT COUNT(*) $body", $params)];
            },
        ];

        $defs[] = [
            'id' => 'marking_activity', 'family' => 'assessment', 'icon' => 'pen', 'grain' => 'trainer',
            'requirestable' => 'assign_grades',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'coursetotal', 'daterange'],
            'datelabel' => 'col_lastmarked',
            'columns' => [['trainer', 'col_marker', 'text'], ['assign', 'col_assignsmarked', 'number'],
                          ['quiz', 'col_quizzesmarked', 'number'], ['manual', 'col_gradebookmarked', 'number'],
                          ['total', 'col_totalmarked', 'number'], ['learners', 'col_learnersmarked', 'number'],
                          ['ct100', 'col_ct100', 'number'], ['last', 'col_lastmarked', 'date']],
            'run' => function ($DB, $q, $limit) {
                [$from, $to] = self::marking_window($q);
                [$union, $up] = self::marking_events_with_coursetotal($DB, $from, $to);
                // The Trainer filter means "marked by"; a teacher's automatic scope
                // still limits rows to the learners they teach.
                [$fw, $fp] = $q->where(['cohort' => 'mk.userid', 'group' => 'mk.userid', 'studentemail' => 'u.email',
                    'course' => 'mk.courseid', 'category' => 'mk.courseid',
                    'coursetotal' => 'mk.reached100',
                    'trainer' => ['marker' => 'mk.markerid', 'user' => 'mk.userid', 'course' => 'mk.courseid']]);
                $body = "FROM $union mk
                          JOIN {user} u ON u.id = mk.userid AND u.deleted = 0
                          JOIN {user} m ON m.id = mk.markerid
                          JOIN {course} c ON c.id = mk.courseid AND c.id <> 1
                         WHERE 1 = 1 $fw";
                $params = $up + $fp;
                $sql = "SELECT mk.markerid AS id, m.firstname, m.lastname, m.firstnamephonetic,
                               m.lastnamephonetic, m.middlename, m.alternatename,
                               SUM(CASE WHEN mk.kind = 'assign' THEN 1 ELSE 0 END) AS nassign,
                               SUM(CASE WHEN mk.kind = 'quiz' THEN 1 ELSE 0 END) AS nquiz,
                               SUM(CASE WHEN mk.kind = 'manual' THEN 1 ELSE 0 END) AS nmanual,
                               COUNT(*) AS ntotal, COUNT(DISTINCT mk.userid) AS nlearners,
                               COUNT(DISTINCT CASE WHEN mk.reached100 = 1
                                     THEN " . $DB->sql_concat(
                    $DB->sql_cast_to_char('mk.userid'),
                    "'-'",
                    $DB->sql_cast_to_char('mk.courseid')
                ) . " END) AS nct100,
                               MAX(mk.ts) AS lastmarked
                        $body
                      GROUP BY mk.markerid, m.firstname, m.lastname, m.firstnamephonetic,
                               m.lastnamephonetic, m.middlename, m.alternatename
                      ORDER BY ntotal DESC, m.lastname, m.firstname";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);

                // Each count drills into Marked assessments for that trainer, carrying
                // the current filters. With no date range chosen, the 30-day default
                // window is passed on explicitly so both reports show the same rows.
                $carry = $q->url_params();
                unset($carry['f_preset'], $carry['f_from'], $carry['f_to']);
                foreach (array_keys($carry) as $k) {
                    if (strpos($k, 'f_trainer[') === 0) {
                        unset($carry[$k]);
                    }
                }
                $dr = $q->daterange();
                if ($dr !== null && $dr['preset'] !== '') {
                    $carry['f_preset'] = $dr['preset'];
                } else {
                    if ($from !== null) {
                        $carry['f_from'] = userdate($from, '%Y-%m-%d', 99, false);
                    }
                    if ($to !== null) {
                        $carry['f_to'] = userdate($to, '%Y-%m-%d', 99, false);
                    }
                }
                $rows = [];
                foreach ($recs as $r) {
                    $url = (new \moodle_url('/local/beacon/view.php', ['type' => 'report', 'id' => 'marked_assessments']
                        + $carry + ['f_trainer[0]' => (int) $r->id]))->out(false);
                    $ct = $carry;
                    foreach (array_keys($ct) as $k) {
                        if (strpos($k, 'f_coursetotal[') === 0) {
                            unset($ct[$k]);
                        }
                    }
                    $cturl = (new \moodle_url('/local/beacon/view.php', ['type' => 'report', 'id' => 'marked_assessments']
                        + $ct + ['f_trainer[0]' => (int) $r->id, 'f_coursetotal[0]' => 'reached']))->out(false);
                    $rows[] = [cell::text(self::fullname_of($r)), cell::number((int) $r->nassign),
                               cell::number((int) $r->nquiz), cell::number((int) $r->nmanual),
                               cell::number((int) $r->ntotal, null, $url), cell::number((int) $r->nlearners),
                               cell::number((int) $r->nct100, null, (int) $r->nct100 > 0 ? $cturl : null),
                               cell::when((int) $r->lastmarked)];
                }
                return [$rows, (int) $DB->count_records_sql("SELECT COUNT(DISTINCT mk.markerid) $body", $params)];
            },
        ];

        $defs[] = [
            'id' => 'marked_assessments', 'family' => 'assessment', 'icon' => 'pen', 'grain' => 'marked',
            'requirestable' => 'assign_grades',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'coursetotal', 'daterange'],
            'datelabel' => 'col_datemarked',
            'columns' => [['trainer', 'col_marker', 'text'], ['learner', 'col_learner', 'text'],
                          ['email', 'col_email', 'text'], ['course', 'col_course', 'text'],
                          ['item', 'col_markeditem', 'text'], ['type', 'col_marktype', 'text'],
                          ['attempt', 'col_attempt', 'number'], ['result', 'col_result', 'text'],
                          ['coursetotal', 'col_coursetotalmove', 'text'], ['marked', 'col_datemarked', 'date']],
            'run' => function ($DB, $q, $limit) {
                [$from, $to] = self::marking_window($q);
                [$union, $up] = self::marking_events_with_coursetotal($DB, $from, $to);
                [$fw, $fp] = $q->where(['cohort' => 'mk.userid', 'group' => 'mk.userid', 'studentemail' => 'u.email',
                    'course' => 'mk.courseid', 'category' => 'mk.courseid',
                    'coursetotal' => 'mk.reached100',
                    'trainer' => ['marker' => 'mk.markerid', 'user' => 'mk.userid', 'course' => 'mk.courseid']]);
                $body = "FROM $union mk
                          JOIN {user} u ON u.id = mk.userid AND u.deleted = 0
                          JOIN {user} m ON m.id = mk.markerid
                          JOIN {course} c ON c.id = mk.courseid AND c.id <> 1
                         WHERE 1 = 1 $fw";
                $params = $up + $fp;
                $sql = "SELECT mk.rid, mk.kind, mk.markerid, mk.userid, mk.courseid, mk.cmid, mk.refid,
                               mk.attempt, mk.name, mk.grade, mk.gmin, mk.gmax, mk.scaleid, mk.ts, mk.reached100,
                               u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic,
                               u.middlename, u.alternatename, u.email, c.fullname AS course,
                               m.firstname AS mfirstname, m.lastname AS mlastname,
                               m.firstnamephonetic AS mfirstnamephonetic, m.lastnamephonetic AS mlastnamephonetic,
                               m.middlename AS mmiddlename, m.alternatename AS malternatename
                        $body
                      ORDER BY mk.ts DESC, c.fullname, u.lastname";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);

                // Scales used by these rows, so C / NYC show as words.
                $scaleids = [];
                foreach ($recs as $r) {
                    if ((int) $r->scaleid > 0) {
                        $scaleids[(int) $r->scaleid] = true;
                    }
                }
                $scales = [];
                if ($scaleids) {
                    foreach ($DB->get_records_list('scale', 'id', array_keys($scaleids)) as $sc) {
                        $scales[(int) $sc->id] = array_map('trim', explode(',', $sc->scale));
                    }
                }
                $result = function ($r) use ($scales): string {
                    if ($r->grade === null) {
                        return '—';
                    }
                    $g = (float) $r->grade;
                    if ((int) $r->scaleid > 0) {
                        $items = $scales[(int) $r->scaleid] ?? [];
                        $idx = (int) round($g);
                        return $idx < 1 ? '—' : ($items[$idx - 1] ?? ('#' . $idx));
                    }
                    $min = (float) $r->gmin;
                    $max = (float) $r->gmax;
                    if ($max - $min > 0) {
                        return round(100 * ($g - $min) / ($max - $min)) . '%';
                    }
                    return rtrim(rtrim(number_format($g, 2, '.', ''), '0'), '.');
                };
                $moves = self::coursetotal_moves($DB, $recs);
                $types = ['assign' => get_string('marktype_assign', 'local_beacon'),
                          'quiz' => get_string('marktype_quiz', 'local_beacon'),
                          'manual' => get_string('marktype_manual', 'local_beacon')];

                $rows = [];
                foreach ($recs as $r) {
                    $marker = (object) ['firstname' => $r->mfirstname, 'lastname' => $r->mlastname,
                        'firstnamephonetic' => $r->mfirstnamephonetic, 'lastnamephonetic' => $r->mlastnamephonetic,
                        'middlename' => $r->mmiddlename, 'alternatename' => $r->malternatename];
                    $profile = (new \moodle_url(
                        '/user/view.php',
                        ['id' => (int) $r->userid, 'course' => (int) $r->courseid]
                    ))->out(false);
                    $courseurl = (new \moodle_url('/course/view.php', ['id' => (int) $r->courseid]))->out(false);
                    // The assessment links to where the marking can be checked.
                    if ($r->kind === 'assign' && (int) $r->cmid > 0) {
                        $itemurl = (new \moodle_url(
                            '/mod/assign/view.php',
                            ['id' => (int) $r->cmid, 'action' => 'grader', 'userid' => (int) $r->userid]
                        ))->out(false);
                    } else if ($r->kind === 'quiz') {
                        $itemurl = (new \moodle_url('/mod/quiz/review.php', ['attempt' => (int) $r->refid]))->out(false);
                    } else {
                        $itemurl = (new \moodle_url(
                            '/grade/report/singleview/index.php',
                            ['id' => (int) $r->courseid, 'item' => 'user', 'itemid' => (int) $r->userid]
                        ))->out(false);
                    }
                    $name = ($r->name !== null && $r->name !== '') ? self::plain($r->name)
                        : get_string('col_gradeitem', 'local_beacon');
                    $rows[] = [cell::text(self::fullname_of($marker)), cell::text(self::fullname_of($r), $profile),
                               cell::text($r->email), cell::text($r->course, $courseurl),
                               cell::text($name, $itemurl), cell::text($types[$r->kind] ?? $r->kind),
                               cell::number((int) $r->attempt), cell::text($result($r)),
                               cell::text($moves[$r->rid] ?? '—'), cell::when((int) $r->ts)];
                }
                return [$rows, (int) $DB->count_records_sql("SELECT COUNT(*) $body", $params)];
            },
        ];

        $defs[] = [
            'id' => 'quiz_performance', 'family' => 'assessment', 'icon' => 'star', 'grain' => 'learner',
            'requirestable' => 'quiz_attempts',
            'filters' => ['category', 'course', 'trainer', 'cohort'],
            'columns' => [['learner', 'col_learner', 'text'], ['attempts', 'col_attempts', 'number'],
                          ['best', 'col_best', 'text'], ['avg', 'col_avg', 'text']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'course' => 'qz.course', 'category' => 'qz.course',
                    'trainer' => ['user' => 'u.id', 'course' => 'qz.course']]);
                $body = "FROM {quiz_attempts} qa
                          JOIN {quiz} qz ON qz.id = qa.quiz
                          JOIN {user} u ON u.id = qa.userid AND u.deleted = 0
                         WHERE qa.state = 'finished' AND qa.preview = 0 $fw";
                $sql = "SELECT u.id, u.firstname, u.lastname,
                               COUNT(qa.id) AS attempts,
                               MAX(100.0 * qa.sumgrades / NULLIF(qz.sumgrades,0)) AS best,
                               AVG(100.0 * qa.sumgrades / NULLIF(qz.sumgrades,0)) AS av
                        $body
                      GROUP BY u.id, u.firstname, u.lastname
                      ORDER BY av DESC";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text((string)(int)$r->attempts),
                               cell::text($r->best === null ? '—' : round($r->best) . '%'),
                               cell::text($r->av === null ? '—' : round($r->av) . '%')];
                }
                // Total distinct learners with attempts (matching the active filters).
                $total = $DB->count_records_sql("SELECT COUNT(DISTINCT qa.userid) $body", $fp);
                return [$rows, $total];
            },
        ];

        $defs[] = [
            'id' => 'marking_queue', 'family' => 'assessment', 'icon' => 'pen', 'grain' => 'submission',
            'requirestable' => 'assign_submission',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'daterange'],
            'datelabel' => 'col_submitted',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'], ['course', 'col_course', 'text'],
                          ['teacher', 'col_teacher', 'text'], ['assessment', 'col_assessment', 'text'],
                          ['submitted', 'col_submitted', 'text'], ['waiting', 'col_waiting', 'text']],
            'run' => function ($DB, $q, $limit) {
                // Ungraded assignment submissions + quiz attempts needing manual
                // grading. Viewer scoping (a teacher sees only what they may mark)
                // and an admin's selected trainer flow through the shared helper's
                // 'trainer' binding, so the correct viewer is used even under cron.
                return self::marking_queue_rows($DB, $q, $limit);
            },
        ];

        $defs[] = [
            'id' => 'low_annotation', 'family' => 'assessment', 'icon' => 'pen', 'grain' => 'submission',
            'requirestable' => 'assignfeedback_editpdf_annot',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'daterange'],
            'datelabel' => 'col_gradedon',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['course', 'col_course', 'text'], ['assignment', 'col_assignment', 'text'],
                          ['submitted', 'col_submitted', 'text'], ['grade', 'col_grade', 'text'],
                          ['grader', 'col_grader', 'text'], ['gradedon', 'col_gradedon', 'text'],
                          ['annotations', 'col_annotations', 'number'], ['comments', 'col_pdfcomments', 'number'],
                          ['feedback', 'col_writtenfeedback', 'text'], ['flag', 'col_flaggedfor', 'status'],
                          ['viewpdf', 'col_viewpdf', 'text']],
            'run' => function ($DB, $q, $limit) {
                // Graded PDF submissions on which the marker left fewer annotations
                // (lines, pen, highlights, shapes, stamps) and/or fewer PDF comment
                // boxes than the admin-set minimums. In a language course, a
                // submission graded with no corrections at all is worth a second
                // look (e.g. possible machine translation). Only released markup
                // (draft = 0) counts — what the learner actually sees.
                $minannots = self::annotation_minimum('lowannot_minannotations');
                $mincmnts = self::annotation_minimum('lowannot_mincomments');

                // Unified Grader (local_unifiedgrader) keeps its own annotations: one
                // row per page holding Fabric.js JSON, each object tagged with an
                // "annotationType" (comment, pen, highlight, texthighlight,
                // strikethrough, stamp, shape). When it grades assignments on this
                // site, its markup is counted alongside Moodle's Annotate PDF, and
                // assignments qualify even without Annotate PDF switched on. Objects
                // are counted by occurrences of the tag in the JSON — portable SQL.
                $ugon = $DB->get_manager()->table_exists('local_unifiedgrader_annot')
                    && get_config('local_unifiedgrader', 'enable_assign');
                $annexpr = 'COALESCE(an.cnt, 0)';
                $cmtexpr = 'COALESCE(cmt.cnt, 0)';
                $ugjoin = '';
                if ($ugon) {
                    $tagall = '\'"annotationType":\'';
                    $tagcmt = '\'"annotationType":"comment"\'';
                    $occ = function (string $tag, int $len) use ($DB) {
                        return '(' . $DB->sql_length('ua.annotationdata') . ' - '
                            . $DB->sql_length("REPLACE(ua.annotationdata, $tag, '')") . ") / $len";
                    };
                    $ugjoin = "LEFT JOIN (SELECT sf.itemid AS subid, SUM(" . $occ($tagall, 17) . ") AS objs,
                                                 SUM(" . $occ($tagcmt, 26) . ") AS cmnts
                                            FROM {local_unifiedgrader_annot} ua
                                            JOIN {files} sf ON sf.id = ua.fileid AND sf.component = 'assignsubmission_file'
                                                 AND sf.filearea = 'submission_files'
                                        GROUP BY sf.itemid) ug ON ug.subid = s.id";
                    $annexpr = 'COALESCE(an.cnt, 0) + COALESCE(ug.objs, 0) - COALESCE(ug.cmnts, 0)';
                    $cmtexpr = 'COALESCE(cmt.cnt, 0) + COALESCE(ug.cmnts, 0)';
                }

                $below = [];
                $tparams = [];
                if ($minannots > 0) {
                    $below[] = "$annexpr < :lamina";
                    $tparams['lamina'] = $minannots;
                }
                if ($mincmnts > 0) {
                    $below[] = "$cmtexpr < :laminc";
                    $tparams['laminc'] = $mincmnts;
                }
                if (!$below) {
                    // Both checks switched off: nothing can be flagged.
                    return [[], 0];
                }
                $belowsql = '(' . implode(' OR ', $below) . ')';

                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'course' => 'a.course', 'category' => 'a.course',
                    'group' => 's.userid', 'studentemail' => 'u.email',
                    'trainer' => ['user' => 's.userid', 'course' => 'a.course'],
                    'daterange' => ['col' => 'g.timemodified', 'label' => 'col_gradedon']]);
                $params = [
                    'lactx' => CONTEXT_MODULE, 'lacomp' => 'assignsubmission_file',
                    'laarea' => 'submission_files', 'lamime' => 'application/pdf', 'ladot' => '.',
                ] + $tparams + $fp;
                // Only assignments where markup is possible: Annotate PDF switched on,
                // or every assignment when Unified Grader grades assignments.
                $editpdfjoin = '';
                if (!$ugon) {
                    $editpdfjoin = "JOIN {assign_plugin_config} apc ON apc.assignment = a.id AND apc.plugin = :laplug
                               AND apc.subtype = :latype AND apc.name = :laname AND apc.value = :laval";
                    $params += ['laplug' => 'editpdf', 'latype' => 'assignfeedback', 'laname' => 'enabled', 'laval' => '1'];
                }
                $hasfb = $DB->sql_isnotempty('assignfeedback_comments', 'fc.commenttext', true, true);
                $body = "FROM {assign_submission} s
                          JOIN {assign} a ON a.id = s.assignment
                          JOIN {course} c ON c.id = a.course AND c.id <> 1
                          JOIN {user} u ON u.id = s.userid AND u.deleted = 0
                          JOIN {modules} md ON md.name = 'assign'
                          JOIN {course_modules} cm ON cm.instance = a.id AND cm.module = md.id
                               AND cm.course = a.course AND cm.deletioninprogress = 0
                          JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :lactx
                          $editpdfjoin
                          JOIN (SELECT DISTINCT f.contextid, f.itemid
                                  FROM {files} f
                                 WHERE f.component = :lacomp AND f.filearea = :laarea
                                   AND f.mimetype = :lamime AND f.filename <> :ladot) pf
                            ON pf.contextid = ctx.id AND pf.itemid = s.id
                          JOIN {assign_grades} g ON g.assignment = s.assignment AND g.userid = s.userid
                               AND g.attemptnumber = s.attemptnumber
                     LEFT JOIN (SELECT gradeid, COUNT(*) AS cnt FROM {assignfeedback_editpdf_annot}
                                 WHERE draft = 0 GROUP BY gradeid) an ON an.gradeid = g.id
                     LEFT JOIN (SELECT gradeid, COUNT(*) AS cnt FROM {assignfeedback_editpdf_cmnt}
                                 WHERE draft = 0 GROUP BY gradeid) cmt ON cmt.gradeid = g.id
                     $ugjoin
                         WHERE s.latest = 1 AND s.status = 'submitted' AND s.userid > 0
                           AND g.grade IS NOT NULL AND g.grade >= 0
                           AND $belowsql $fw";
                $sql = "SELECT s.id, s.userid, a.course AS courseid, cm.id AS cmid, g.id AS gradeid, ctx.id AS ctxid,
                               u.firstname, u.lastname, u.email, c.fullname AS course, a.name AS assignment,
                               s.timemodified AS submitted, g.grade, a.grade AS maxgrade, g.grader,
                               g.timemodified AS gradedon,
                               $annexpr AS annotations, $cmtexpr AS comments,
                               (SELECT COUNT(*) FROM {assignfeedback_comments} fc
                                 WHERE fc.grade = g.id AND $hasfb) AS hasfeedback
                        $body
                      ORDER BY $annexpr + $cmtexpr ASC, g.timemodified DESC";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);

                // Grader names and scale items, fetched once for the page of rows.
                $graderids = array_unique(array_filter(array_map(fn($r) => (int) $r->grader, $recs), fn($v) => $v > 0));
                $graders = $graderids
                    ? $DB->get_records_list(
                        'user',
                        'id',
                        $graderids,
                        '',
                        'id, firstname, lastname, firstnamephonetic, lastnamephonetic, middlename, alternatename'
                    )
                    : [];
                $scaleids = array_unique(array_filter(array_map(fn($r) => -(int) $r->maxgrade, $recs), fn($v) => $v > 0));
                $scales = $scaleids ? $DB->get_records_list('scale', 'id', $scaleids, '', 'id, scale') : [];

                // Files to open, fetched once for the page of rows: the annotated
                // PDF Moodle flattens on save (assignfeedback_editpdf / download,
                // keyed by grade id — only exists when there is some markup), and
                // the learner's submitted PDF(s) as the fallback.
                $annotated = [];
                $submitted = [];
                $ugannotated = [];
                if ($recs) {
                    [$gin, $gp] = $DB->get_in_or_equal(
                        array_map(fn($r) => (int) $r->gradeid, $recs),
                        SQL_PARAMS_NAMED,
                        'lagr'
                    );
                    $files = $DB->get_records_sql("SELECT id, contextid, itemid, filepath, filename
                                                     FROM {files}
                                                    WHERE component = 'assignfeedback_editpdf' AND filearea = 'download'
                                                      AND filename <> '.' AND itemid $gin
                                                 ORDER BY id DESC", $gp);
                    foreach ($files as $f) {
                        $annotated[(int) $f->itemid] = $annotated[(int) $f->itemid] ?? $f;
                    }
                    [$sin, $sp] = $DB->get_in_or_equal(array_keys($recs), SQL_PARAMS_NAMED, 'lasb');
                    $files = $DB->get_records_sql("SELECT id, contextid, itemid, filepath, filename
                                                     FROM {files}
                                                    WHERE component = 'assignsubmission_file'
                                                      AND filearea = 'submission_files'
                                                      AND mimetype = 'application/pdf' AND filename <> '.'
                                                      AND itemid $sin
                                                 ORDER BY itemid, filepath, filename", $sp);
                    foreach ($files as $f) {
                        $submitted[(int) $f->itemid][] = $f;
                    }
                    // Unified Grader's flattened annotated PDF: itemid = the submitted
                    // file's id, path /<student id>/ (its own pluginfile handler).
                    $subfileids = [];
                    foreach ($submitted as $subid => $list) {
                        foreach ($list as $f) {
                            $subfileids[(int) $f->id] = (int) $subid;
                        }
                    }
                    if ($ugon && $subfileids) {
                        [$uin, $up] = $DB->get_in_or_equal(array_keys($subfileids), SQL_PARAMS_NAMED, 'laug');
                        $files = $DB->get_records_sql("SELECT id, contextid, itemid, filepath, filename
                                                         FROM {files}
                                                        WHERE component = 'local_unifiedgrader' AND filearea = 'annotatedpdf'
                                                          AND filename <> '.' AND itemid $uin
                                                     ORDER BY id DESC", $up);
                        foreach ($files as $f) {
                            $subid = $subfileids[(int) $f->itemid];
                            $ugannotated[$subid] = $ugannotated[$subid] ?? $f;
                        }
                    }
                }

                $rows = [];
                foreach ($recs as $r) {
                    $userid = (int) $r->userid;
                    $courseid = (int) $r->courseid;
                    $cmid = (int) $r->cmid;

                    if (isset($ugannotated[(int) $r->id])) {
                        $f = $ugannotated[(int) $r->id];
                        $pdfurl = \moodle_url::make_pluginfile_url(
                            $f->contextid,
                            'local_unifiedgrader',
                            'annotatedpdf',
                            $f->itemid,
                            $f->filepath,
                            $f->filename,
                            false
                        )->out(false);
                        $pdfcell = cell::text(get_string('lowannot_link_annotated', 'local_beacon'), $pdfurl);
                    } else if (isset($annotated[(int) $r->gradeid])) {
                        $f = $annotated[(int) $r->gradeid];
                        $pdfurl = \moodle_url::make_pluginfile_url(
                            $f->contextid,
                            'assignfeedback_editpdf',
                            'download',
                            $f->itemid,
                            $f->filepath,
                            $f->filename,
                            true
                        )->out(false);
                        $pdfcell = cell::text(get_string('lowannot_link_annotated', 'local_beacon'), $pdfurl);
                    } else if (!empty($submitted[(int) $r->id])) {
                        $list = $submitted[(int) $r->id];
                        $f = $list[0];
                        $pdfurl = \moodle_url::make_pluginfile_url(
                            $f->contextid,
                            'assignsubmission_file',
                            'submission_files',
                            $f->itemid,
                            $f->filepath,
                            $f->filename,
                            false
                        )->out(false);
                        $label = count($list) > 1
                            ? get_string('lowannot_link_submitted_n', 'local_beacon', count($list))
                            : get_string('lowannot_link_submitted', 'local_beacon');
                        $pdfcell = cell::text($label, $pdfurl);
                    } else {
                        $pdfcell = cell::text('—');
                    }

                    $profile = (new \moodle_url('/user/view.php', ['id' => $userid, 'course' => $courseid]))->out(false);
                    $courseurl = (new \moodle_url('/course/view.php', ['id' => $courseid]))->out(false);
                    $alink = (new \moodle_url('/mod/assign/view.php', ['id' => $cmid]))->out(false);
                    $glink = (new \moodle_url(
                        '/mod/assign/view.php',
                        ['id' => $cmid, 'action' => 'grader', 'userid' => $userid]
                    ))->out(false);

                    $max = (float) $r->maxgrade;
                    $grade = (float) $r->grade;
                    if ($max > 0) {
                        $pct = round($grade * 100 / $max);
                        $gradecell = cell::number($pct, $pct . '%');
                    } else {
                        $items = isset($scales[-(int) $max]) ? explode(',', $scales[-(int) $max]->scale) : [];
                        $word = trim($items[(int) $grade - 1] ?? '');
                        $gradecell = cell::text($word !== '' ? $word : '—');
                    }

                    $gr = $graders[(int) $r->grader] ?? null;
                    $gradername = $gr ? self::fullname_of($gr) : '—';

                    $reasons = [];
                    if ($minannots > 0 && (int) $r->annotations < $minannots) {
                        $reasons[] = get_string('lowannot_reason_annots', 'local_beacon');
                    }
                    if ($mincmnts > 0 && (int) $r->comments < $mincmnts) {
                        $reasons[] = get_string('lowannot_reason_comments', 'local_beacon');
                    }
                    $nomarks = ((int) $r->annotations + (int) $r->comments) === 0;

                    $rows[] = [cell::text(self::fullname_of($r), $profile), cell::text($r->email),
                               cell::text($r->course, $courseurl), cell::text(self::plain($r->assignment), $alink),
                               cell::when((int) $r->submitted), $gradecell, cell::text($gradername),
                               cell::when((int) $r->gradedon, $glink),
                               cell::number((int) $r->annotations), cell::number((int) $r->comments),
                               cell::text(get_string(((int) $r->hasfeedback > 0) ? 'yes' : 'no')),
                               cell::status(implode(', ', $reasons), $nomarks ? 'b' : 'w'), $pdfcell];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $params)];
            },
        ];

        $defs[] = [
            'id' => 'recert_status', 'family' => 'compliance', 'icon' => 'cert', 'grain' => 'enrolment',
            'requirestables' => ['local_recertify_log', 'local_recertify_schedule'],
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'recertstatus'],
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['course', 'col_course', 'text'], ['status', 'col_recertstatus', 'status'],
                          ['prev', 'col_prevcompletion', 'date'], ['due', 'col_duedate', 'date'],
                          ['completed', 'col_completednow', 'date'], ['reset', 'col_resetdate', 'date']],
            'run' => function ($DB, $q, $limit) {
                // One row per learner per course that has a Course Recertification
                // (local_recertify) schedule. The reset clears the learner's course
                // completion, so the plugin's own log is what remembers the previous
                // completion and when the reset happened.
                $now = time();
                $live = self::live_enrolments();
                $gbroles = self::gradebook_roleids();
                $rolesql = $gbroles ? implode(',', $gbroles) : '0';
                // Enrolment start, as the recertification task reads it (start date, or
                // the date the enrolment was created). An enrolment whose start date is
                // more than a day before it was created was backdated on purpose — the
                // way a previous completion is brought in from a spreadsheet.
                $es = "SELECT ue.userid, e.courseid,
                              MIN(CASE WHEN ue.timestart > 0 THEN ue.timestart ELSE ue.timecreated END) AS tstart,
                              MIN(CASE WHEN ue.timestart > 0 AND ue.timestart < ue.timecreated - " . DAYSECS . "
                                       THEN ue.timestart ELSE NULL END) AS importdate
                         FROM {user_enrolments} ue
                         JOIN {enrol} e ON e.id = ue.enrolid
                        WHERE ue.status = 0 AND e.status = 0
                     GROUP BY ue.userid, e.courseid";
                // The latest reset per learner and course, and when it actually ran.
                $last = "SELECT userid, courseid, MAX(resettime) AS resettime
                           FROM {local_recertify_log} WHERE action = 'reset'
                       GROUP BY userid, courseid";
                $rr = "SELECT l.userid, l.courseid, l.resettime, MAX(l.timecreated) AS resetat
                         FROM {local_recertify_log} l
                         JOIN ($last) lr ON lr.userid = l.userid AND lr.courseid = l.courseid
                                        AND lr.resettime = l.resettime
                        WHERE l.action = 'reset'
                     GROUP BY l.userid, l.courseid, l.resettime";
                // The most recent course completion the plugin captured before a reset.
                $pv = "SELECT userid, courseid, MAX(completiontime) AS prevdone
                         FROM {local_recertify_log}
                        WHERE action = 'reset' AND completiontime > 0
                     GROUP BY userid, courseid";
                // An advance warning for a reset that is still to come.
                $wn = "SELECT userid, courseid, MIN(resettime) AS warnfor, MAX(timecreated) AS warnedat
                         FROM {local_recertify_log}
                        WHERE action = 'warned' AND resettime > :wnow
                     GROUP BY userid, courseid";
                $cdone = 'COALESCE(cc.timecompleted, 0)';
                // Overdue: reset, and not completed since the reset ran.
                // Due soon: warned of an upcoming reset, and not completed since the warning.
                // On a schedule counted from completion, a warning for a date less than one
                // interval after the learner's completion cannot be for the current cycle:
                // it was sent under an earlier schedule type (e.g. relative to enrolment),
                // so it no longer applies. 28 days per month keeps the test on the safe side.
                // Current: completed (or holds an imported completion) and not yet due.
                $status = "CASE WHEN rr.resetat IS NOT NULL AND $cdone < rr.resetat THEN 'overdue'
                                WHEN wn.warnfor IS NOT NULL AND $cdone <= wn.warnedat
                                     AND (s.scheduletype NOT IN ('completion', 'lastcompletion') OR $cdone = 0
                                          OR wn.warnfor >= $cdone + s.intervalmonths * " . (28 * DAYSECS) . ")
                                THEN 'duesoon'
                                WHEN $cdone > 0 OR (rr.resetat IS NULL AND es.importdate IS NOT NULL) THEN 'current'
                                ELSE 'new' END";
                [$fw, $fp] = $q->where(['cohort' => 'enr.userid', 'group' => 'enr.userid', 'studentemail' => 'u.email',
                    'course' => 'enr.courseid', 'category' => 'enr.courseid',
                    'trainer' => ['user' => 'enr.userid', 'course' => 'enr.courseid'],
                    'recertstatus' => $status]);
                $params = ['now' => $now, 'wnow' => $now] + $fp;
                $body = "FROM ($live) enr
                          JOIN {local_recertify_schedule} s ON s.courseid = enr.courseid
                          JOIN {user} u ON u.id = enr.userid
                          JOIN {course} c ON c.id = enr.courseid
                          JOIN ($es) es ON es.userid = enr.userid AND es.courseid = enr.courseid
                     LEFT JOIN {course_completions} cc ON cc.userid = enr.userid AND cc.course = enr.courseid
                     LEFT JOIN ($rr) rr ON rr.userid = enr.userid AND rr.courseid = enr.courseid
                     LEFT JOIN ($pv) pv ON pv.userid = enr.userid AND pv.courseid = enr.courseid
                     LEFT JOIN ($wn) wn ON wn.userid = enr.userid AND wn.courseid = enr.courseid
                         WHERE enr.courseid <> 1
                           AND EXISTS (SELECT 1 FROM {role_assignments} ra
                                         JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = 50
                                        WHERE ra.userid = enr.userid AND ctx.instanceid = enr.courseid
                                          AND ra.roleid IN ($rolesql)) $fw";
                $sql = "SELECT " . $DB->sql_concat('enr.userid', "'-'", 'enr.courseid') . " AS bcrowid,
                               enr.userid, enr.courseid, u.firstname, u.lastname, u.firstnamephonetic,
                               u.lastnamephonetic, u.middlename, u.alternatename, u.email, c.fullname AS course,
                               s.enabled, s.scheduletype, s.intervalmonths, s.fixeddate,
                               es.tstart, es.importdate, cc.timecompleted, rr.resettime, rr.resetat,
                               pv.prevdone, wn.warnfor, $status AS rstatus
                        $body
                      ORDER BY CASE WHEN $status = 'overdue' THEN 1 WHEN $status = 'duesoon' THEN 2
                                    WHEN $status = 'new' THEN 3 ELSE 4 END,
                               rr.resettime, c.fullname, u.lastname, u.firstname";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);

                // The recertification plugin's own date arithmetic gives the next due
                // date for learners who are not yet overdue, so the two always agree.
                global $CFG;
                $nextfn = null;
                if (file_exists($CFG->dirroot . '/local/recertify/lib.php')) {
                    require_once($CFG->dirroot . '/local/recertify/lib.php');
                    if (function_exists('local_recertify_next_reset_time')) {
                        $nextfn = 'local_recertify_next_reset_time';
                    }
                }
                $labels = ['overdue' => ['g' => 'b', 's' => 'recert_overdue'],
                           'duesoon' => ['g' => 'w', 's' => 'recert_duesoon'],
                           'current' => ['g' => 'g', 's' => 'recert_current'],
                           'new' => ['g' => 'n', 's' => 'recert_new']];
                $rows = [];
                foreach ($recs as $r) {
                    $key = isset($labels[$r->rstatus]) ? $r->rstatus : 'new';
                    $done = (int) ($r->timecompleted ?? 0);

                    // Previous completion: the date the plugin captured before the reset;
                    // failing that, a backdated (imported) enrolment start date.
                    $prev = cell::when(null);
                    if ((int) $r->prevdone > 0) {
                        $prev = cell::when((int) $r->prevdone);
                    } else if ((int) $r->importdate > 0) {
                        $prev = cell::when((int) $r->importdate);
                        $prev['v'] = get_string('recert_imported', 'local_beacon', $prev['v']);
                    }

                    // Due date: when the reset fell due for an overdue learner; otherwise
                    // the next reset the schedule will make.
                    $due = 0;
                    if ($key === 'overdue') {
                        $due = (int) $r->resettime;
                    } else if (!empty($r->enabled) && $nextfn) {
                        $sched = (object) ['scheduletype' => $r->scheduletype,
                            'intervalmonths' => (int) $r->intervalmonths, 'fixeddate' => $r->fixeddate];
                        // The fifth argument (the last reset) is used by local_recertify
                        // 1.5.0's "last completion" schedule type and ignored before that.
                        $due = (int) $nextfn($sched, (int) $r->tstart, $now, $done, (int) $r->resettime);
                    }
                    if (!$due && (int) $r->warnfor > 0) {
                        $due = (int) $r->warnfor;
                    }

                    $profile = (new \moodle_url(
                        '/user/view.php',
                        ['id' => (int) $r->userid, 'course' => (int) $r->courseid]
                    ))->out(false);
                    $rows[] = [cell::text(self::fullname_of($r), $profile), cell::text($r->email),
                               cell::text($r->course),
                               cell::status(get_string($labels[$key]['s'], 'local_beacon'), $labels[$key]['g']),
                               $prev, cell::when($due ?: null), cell::when($done ?: null),
                               cell::when($r->resetat !== null ? (int) $r->resetat : null)];
                }
                return [$rows, (int) $DB->count_records_sql("SELECT COUNT(*) $body", $params)];
            },
        ];

        $defs[] = [
            'id' => 'credly_badges', 'family' => 'compliance', 'icon' => 'star', 'grain' => 'badge',
            'requirestable' => 'local_credly_issues',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'credlyissue', 'credlystate', 'daterange'],
            'datelabel' => 'col_dateissued',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['course', 'col_course', 'text'], ['badge', 'col_credlybadge', 'text'],
                          ['assessment', 'col_credlyassessment', 'text'], ['grade', 'col_credlygrade', 'number'],
                          ['status', 'col_credlyissue', 'status'], ['issued', 'col_dateissued', 'date'],
                          ['state', 'col_credlystate', 'status'], ['accepted', 'col_credlyaccepted', 'date'],
                          ['link', 'col_badgelink', 'text']],
            'run' => function ($DB, $q, $limit) {
                // One row per Credly badge issue recorded by Credly Badges (local_credly):
                // one per learner per badge template. The Credly acceptance state and
                // date were added in local_credly 1.0.5; on older versions those
                // columns show blank and the Credly status filter matches nothing.
                $dbman = $DB->get_manager();
                $table = new \xmldb_table('local_credly_issues');
                $hasstate = $dbman->field_exists($table, new \xmldb_field('credlystate'))
                    && $dbman->field_exists($table, new \xmldb_field('timeaccepted'));
                $statecol = $hasstate ? "COALESCE(ci.credlystate, '')" : "''";
                $acceptcol = $hasstate ? 'ci.timeaccepted' : 'NULL';
                [$fw, $fp] = $q->where(['cohort' => 'ci.userid', 'group' => 'ci.userid', 'studentemail' => 'u.email',
                    'course' => 'ci.courseid', 'category' => 'ci.courseid',
                    'trainer' => ['user' => 'ci.userid', 'course' => 'ci.courseid'],
                    'credlyissue' => 'ci.status', 'credlystate' => $statecol,
                    'daterange' => ['col' => 'ci.timeissued', 'label' => 'col_dateissued']]);
                $body = "FROM {local_credly_issues} ci
                          JOIN {user} u ON u.id = ci.userid AND u.deleted = 0
                          JOIN {course} c ON c.id = ci.courseid
                         WHERE 1 = 1 $fw";
                $sql = "SELECT ci.id, ci.userid, ci.courseid, u.firstname, u.lastname, u.firstnamephonetic,
                               u.lastnamephonetic, u.middlename, u.alternatename, u.email, c.fullname AS course,
                               ci.templatename, ci.itemname, ci.gradepercent, ci.status, ci.timeissued,
                               ci.badgeurl, $statecol AS cstate, $acceptcol AS taccepted
                        $body
                      ORDER BY COALESCE(ci.timeissued, ci.timecreated) DESC, u.lastname, u.firstname, ci.id";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);

                $issue = ['issued' => 'g', 'pending' => 'w', 'processing' => 'w', 'failed' => 'b', 'cancelled' => 'n'];
                $state = ['accepted' => 'g', 'pending' => 'w', 'rejected' => 'b', 'revoked' => 'b'];
                $rows = [];
                foreach ($recs as $r) {
                    $pp = ['id' => (int) $r->userid, 'course' => (int) $r->courseid];
                    $profile = (new \moodle_url('/user/view.php', $pp))->out(false);
                    $st = (string) $r->status;
                    $statuscell = isset($issue[$st])
                        ? cell::status(get_string('band_credlyissue_' . $st, 'local_beacon'), $issue[$st])
                        : cell::text($st);
                    $cs = (string) $r->cstate;
                    $statecell = isset($state[$cs])
                        ? cell::status(get_string('band_credlystate_' . $cs, 'local_beacon'), $state[$cs])
                        : cell::text('—');
                    if ($r->gradepercent === null || $r->gradepercent === '') {
                        $grade = cell::text('—');
                    } else {
                        $pct = (float) $r->gradepercent;
                        $grade = cell::number($pct, format_float($pct, 1, true, true) . '%');
                    }
                    $url = clean_param((string) $r->badgeurl, PARAM_URL);
                    $link = ($url !== '' && preg_match('~^https?://~i', $url))
                        ? cell::text(get_string('credly_viewbadge', 'local_beacon'), $url)
                        : cell::text('—');
                    $rows[] = [cell::text(self::fullname_of($r), $profile), cell::text($r->email),
                               cell::text(self::plain($r->course)),
                               cell::text(self::plain((string) ($r->templatename ?: '—'))),
                               cell::text(self::plain((string) ($r->itemname ?: '—'))),
                               $grade, $statuscell,
                               cell::when($r->timeissued !== null ? (int) $r->timeissued : null),
                               $statecell,
                               cell::when($r->taccepted !== null ? (int) $r->taccepted : null),
                               $link];
                }
                return [$rows, (int) $DB->count_records_sql("SELECT COUNT(*) $body", $fp)];
            },
        ];

        $defs[] = [
            'id' => 'youtube_engagement', 'family' => 'engagement', 'icon' => 'play', 'grain' => 'videoview',
            'requirestable' => 'local_youtube_tracker_views',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'ytwatched', 'daterange'],
            'datelabel' => 'col_ytlastwatched',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['course', 'col_course', 'text'], ['activity', 'col_ytpage', 'text'],
                          ['video', 'col_ytvideo', 'text'], ['watched', 'col_ytwatched', 'number'],
                          ['minutes', 'col_ytminutes', 'number'], ['sessions', 'col_ytsessions', 'number'],
                          ['first', 'col_ytfirstwatched', 'date'], ['last', 'col_ytlastwatched', 'date']],
            'run' => function ($DB, $q, $limit) {
                // One row per learner, per page, per YouTube video, recorded by the
                // YouTube Engagement Tracker (local_youtube_tracker 1.2.0+). "Watched"
                // is how much of the video has actually been played at least once;
                // skipped parts do not count.
                [$fw, $fp] = $q->where(['cohort' => 'v.userid', 'group' => 'v.userid', 'studentemail' => 'u.email',
                    'course' => 'v.courseid', 'category' => 'v.courseid',
                    'trainer' => ['user' => 'v.userid', 'course' => 'v.courseid'],
                    'ytwatched' => 'v.percentwatched',
                    'daterange' => ['col' => 'v.timemodified', 'label' => 'col_ytlastwatched']]);
                $body = "FROM {local_youtube_tracker_views} v
                          JOIN {user} u ON u.id = v.userid AND u.deleted = 0
                          JOIN {course} c ON c.id = v.courseid
                         WHERE v.courseid > 0 $fw";
                $sql = "SELECT v.id, v.userid, v.courseid, v.cmid, u.firstname, u.lastname, u.firstnamephonetic,
                               u.lastnamephonetic, u.middlename, u.alternatename, u.email, c.fullname AS course,
                               v.videoid, v.title, v.percentwatched, v.watchedseconds, v.sessions,
                               v.timecreated, v.timemodified
                        $body
                      ORDER BY v.timemodified DESC, u.lastname, u.firstname, v.id";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $profile = (new \moodle_url('/user/view.php', ['id' => (int) $r->userid, 'course' => (int) $r->courseid]))
                        ->out(false);
                    $mins = $r->watchedseconds / 60;
                    $rows[] = [cell::text(self::fullname_of($r), $profile), cell::text($r->email),
                               cell::text(self::plain($r->course)),
                               self::youtube_page_cell((int) $r->courseid, (int) $r->cmid),
                               self::youtube_video_cell((string) $r->videoid, (string) $r->title),
                               self::youtube_watched_cell((int) $r->percentwatched),
                               cell::number(round($mins, 1), format_float($mins, 1, true, true)),
                               cell::number((int) $r->sessions),
                               cell::when((int) $r->timecreated), cell::when((int) $r->timemodified)];
                }
                return [$rows, (int) $DB->count_records_sql("SELECT COUNT(*) $body", $fp)];
            },
        ];

        $defs[] = [
            'id' => 'youtube_videos', 'family' => 'engagement', 'icon' => 'play', 'grain' => 'videocourse',
            'requirestable' => 'local_youtube_tracker_views',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'daterange'],
            'datelabel' => 'col_ytlastwatched',
            'columns' => [['video', 'col_ytvideo', 'text'], ['course', 'col_course', 'text'],
                          ['viewers', 'col_ytviewers', 'number'], ['complete', 'col_ytcomplete', 'number'],
                          ['avg', 'col_ytavgwatched', 'number'], ['minutes', 'col_ytminutes', 'number'],
                          ['last', 'col_ytlastwatched', 'date']],
            'run' => function ($DB, $q, $limit) {
                // One row per YouTube video per course: how many learners watched it,
                // how many watched at least 90% of it, and the average watched. A
                // learner who watched the same video on two pages of a course counts
                // once, with their best "watched" figure and their total minutes.
                [$fw, $fp] = $q->where(['cohort' => 'v.userid', 'group' => 'v.userid', 'studentemail' => 'u.email',
                    'course' => 'v.courseid', 'category' => 'v.courseid',
                    'trainer' => ['user' => 'v.userid', 'course' => 'v.courseid'],
                    'daterange' => ['col' => 'v.timemodified', 'label' => 'col_ytlastwatched']]);
                $perlearner = "SELECT v.videoid, v.courseid, v.userid, MAX(v.percentwatched) AS pct,
                                      SUM(v.watchedseconds) AS secs, MAX(v.timemodified) AS lastseen,
                                      MAX(COALESCE(v.title, '')) AS title
                                 FROM {local_youtube_tracker_views} v
                                 JOIN {user} u ON u.id = v.userid AND u.deleted = 0
                                WHERE v.courseid > 0 $fw
                             GROUP BY v.videoid, v.courseid, v.userid";
                $body = "FROM ($perlearner) l
                         JOIN {course} c ON c.id = l.courseid";
                $sql = "SELECT " . $DB->sql_concat('l.videoid', "'-'", 'l.courseid') . " AS id,
                               l.videoid, l.courseid, c.fullname AS course, MAX(l.title) AS title,
                               COUNT(1) AS viewers, SUM(CASE WHEN l.pct >= 90 THEN 1 ELSE 0 END) AS complete,
                               AVG(l.pct) AS avgpct, SUM(l.secs) AS secs, MAX(l.lastseen) AS lastseen
                        $body
                      GROUP BY l.videoid, l.courseid, c.fullname
                      ORDER BY COUNT(1) DESC, c.fullname, l.videoid";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $mins = $r->secs / 60;
                    $rows[] = [self::youtube_video_cell((string) $r->videoid, (string) $r->title),
                               cell::text(self::plain($r->course)),
                               cell::number((int) $r->viewers), cell::number((int) $r->complete),
                               self::youtube_watched_cell((int) round((float) $r->avgpct)),
                               cell::number(round($mins, 1), format_float($mins, 1, true, true)),
                               cell::when((int) $r->lastseen)];
                }
                $total = (int) $DB->count_records_sql(
                    "SELECT COUNT(1) FROM (SELECT l.videoid, l.courseid $body GROUP BY l.videoid, l.courseid) t",
                    $fp
                );
                return [$rows, $total];
            },
        ];

        $defs[] = [
            'id' => 'bbb_engagement', 'family' => 'engagement', 'icon' => 'play', 'grain' => 'bbbattendee',
            'requirestable' => 'bigbluebuttonbn_logs',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'daterange'],
            'datelabel' => 'col_bbbclass',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['course', 'col_course', 'text'], ['activity', 'col_bbbactivity', 'text'],
                          ['class', 'col_bbbclass', 'date'], ['role', 'col_bbbrole', 'text'],
                          ['joined', 'col_bbbjoined', 'date'], ['left', 'col_bbbleft', 'date'],
                          ['joins', 'col_bbbjoins', 'number'], ['duration', 'col_bbbduration', 'number'],
                          ['talktime', 'col_bbbtalktime', 'number'], ['talks', 'col_bbbtalks', 'number'],
                          ['chats', 'col_bbbchats', 'number'], ['raisehand', 'col_bbbraisehand', 'number'],
                          ['pollvotes', 'col_bbbpollvotes', 'number'], ['emojis', 'col_bbbemojis', 'number'],
                          ['webcam', 'col_bbbwebcam', 'number'], ['screenshare', 'col_bbbscreenshare', 'number']],
            'run' => function ($DB, $q, $limit) {
                // One row per person per BigBlueButton class, from the "Summary" rows
                // mod_bigbluebuttonbn writes when the BigBlueButton server sends a
                // class's engagement (needs "Register live sessions" on in the
                // BigBlueButton settings, and a server that supports it). Guests
                // without a Moodle account are never stored by Moodle.
                //
                // The figures are JSON in the meta column, so they are read in PHP for
                // the rows on this page only; filtering, counting and paging stay in SQL.
                [$fw, $fp] = $q->where(['cohort' => 'l.userid', 'group' => 'l.userid', 'studentemail' => 'u.email',
                    'course' => 'l.courseid', 'category' => 'l.courseid',
                    'trainer' => ['user' => 'l.userid', 'course' => 'l.courseid'],
                    'daterange' => ['col' => 'l.timecreated', 'label' => 'col_bbbclass']]);
                $body = "FROM {bigbluebuttonbn_logs} l
                         JOIN {user} u ON u.id = l.userid AND u.deleted = 0
                         JOIN {course} c ON c.id = l.courseid
                         JOIN {bigbluebuttonbn} b ON b.id = l.bigbluebuttonbnid
                        WHERE l.log = :bbbsummary $fw";
                $fp['bbbsummary'] = 'Summary';
                $sql = "SELECT l.id, l.userid, l.courseid, l.bigbluebuttonbnid, l.meta, l.timecreated,
                               u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename,
                               u.alternatename, u.email, c.fullname AS course, b.name AS activity
                        $body
                      ORDER BY l.timecreated DESC, u.lastname, u.firstname, l.id";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                // Activity links: one query for the BigBlueButton activities on this page.
                $cmids = [];
                $instances = array_unique(array_map(fn($r) => (int) $r->bigbluebuttonbnid, $recs));
                if ($instances) {
                    [$in, $ip] = $DB->get_in_or_equal($instances, SQL_PARAMS_NAMED, 'bbbi');
                    $cmids = $DB->get_records_sql_menu(
                        "SELECT cm.instance, MIN(cm.id)
                           FROM {course_modules} cm
                           JOIN {modules} md ON md.id = cm.module AND md.name = :bbbmodname
                          WHERE cm.deletioninprogress = 0 AND cm.instance $in
                       GROUP BY cm.instance",
                        $ip + ['bbbmodname' => 'bigbluebuttonbn']
                    );
                }
                $rows = [];
                foreach ($recs as $r) {
                    $s = self::bbb_summary($r->meta);
                    $profile = (new \moodle_url('/user/view.php', ['id' => (int) $r->userid, 'course' => (int) $r->courseid]))
                        ->out(false);
                    $cmid = (int) ($cmids[(int) $r->bigbluebuttonbnid] ?? 0);
                    $activityurl = $cmid ? (new \moodle_url('/mod/bigbluebuttonbn/view.php', ['id' => $cmid]))->out(false)
                        : null;
                    $start = $s['start'] ?? $s['firstjoin'] ?? (int) $r->timecreated;
                    $role = get_string($s['moderator'] ? 'bbbmoderator' : 'bbbviewer', 'local_beacon');
                    $rows[] = [cell::text(self::fullname_of($r), $profile), cell::text($r->email),
                               // Not escaped here: the table template escapes, and downloads want plain text.
                               cell::text(self::plain($r->course)),
                               cell::text(self::plain($r->activity), $activityurl),
                               self::bbb_time_cell($start, 'strftimedatetimeshort'),
                               cell::text($role),
                               self::bbb_time_cell($s['firstjoin'], 'strftimetime'),
                               self::bbb_time_cell($s['lastleave'], 'strftimetime'),
                               cell::number($s['joins']),
                               self::bbb_secs_cell($s['duration']),
                               self::bbb_secs_cell($s['talktime']),
                               self::bbb_count_cell($s['talks']),
                               self::bbb_count_cell($s['chats']),
                               self::bbb_count_cell($s['raisehand']),
                               self::bbb_count_cell($s['pollvotes']),
                               self::bbb_count_cell($s['emojis']),
                               self::bbb_secs_cell($s['webcamtime']),
                               self::bbb_secs_cell($s['screensharetime'])];
                }
                return [$rows, (int) $DB->count_records_sql("SELECT COUNT(1) $body", $fp)];
            },
        ];

        $defs[] = [
            'id' => 'certification_status', 'family' => 'compliance', 'icon' => 'cert', 'grain' => 'certificate',
            'requirestable' => 'tool_certificate_issues',
            'filters' => ['daterange', 'cohort', 'certstatus'], 'datelabel' => 'col_issued',
            'columns' => [['learner', 'col_learner', 'text'], ['cert', 'col_certificate', 'text'],
                          ['issued', 'col_issued', 'text'], ['expires', 'col_expires', 'text'],
                          ['status', 'col_status', 'status']],
            'run' => function ($DB, $q, $limit) {
                $now = time();
                $soon = $now + 30 * DAYSECS;
                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'certstatus' => 'ci.expires',
                    'daterange' => ['col' => 'ci.timecreated', 'label' => 'col_issued']]);
                // Template name lives in tool_certificate_templates; left join defensively.
                $body = "FROM {tool_certificate_issues} ci
                          JOIN {user} u ON u.id = ci.userid AND u.deleted = 0
                     LEFT JOIN {tool_certificate_templates} t ON t.id = ci.templateid
                         WHERE 1 = 1 $fw";
                $sql = "SELECT ci.id, u.firstname, u.lastname, ci.timecreated, ci.expires,
                               t.name AS template $body ORDER BY ci.expires ASC";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    if (!$r->expires) {
                        $status = cell::status(get_string('cert_current', 'local_beacon'), 'g');
                    } else if ($r->expires <= $now) {
                        $status = cell::status(get_string('cert_lapsed', 'local_beacon'), 'b');
                    } else if ($r->expires <= $soon) {
                        $status = cell::status(get_string('cert_expiring', 'local_beacon'), 'w');
                    } else {
                        $status = cell::status(get_string('cert_current', 'local_beacon'), 'g');
                    }
                    $expiry = $r->expires
                        ? userdate($r->expires, get_string('strftimedate', 'langconfig'))
                        : get_string('cert_noexpiry', 'local_beacon');
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text($r->template ?: '—'),
                               cell::when($r->timecreated), cell::text($expiry), $status];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $fp)];
            },
        ];

        $defs[] = [
            'id' => 'forum_engagement', 'family' => 'engagement', 'icon' => 'pulse', 'grain' => 'learner',
            'requirestable' => 'forum_posts',
            'filters' => ['daterange', 'cohort'], 'datelabel' => 'col_lastpost',
            'columns' => [['learner', 'col_learner', 'text'], ['posts', 'col_posts', 'number'],
                          ['last', 'col_lastpost', 'text']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id',
                    'daterange' => ['col' => 'fp.created', 'label' => 'col_lastpost']]);
                $body = "FROM {forum_posts} fp
                          JOIN {user} u ON u.id = fp.userid AND u.deleted = 0
                         WHERE 1 = 1 $fw";
                $sql = "SELECT u.id, u.firstname, u.lastname, COUNT(fp.id) AS posts, MAX(fp.created) AS lastpost
                        $body
                      GROUP BY u.id, u.firstname, u.lastname
                      ORDER BY posts DESC";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text((string)(int)$r->posts),
                               cell::when($r->lastpost)];
                }
                $total = $DB->count_records_sql("SELECT COUNT(DISTINCT fp.userid) $body", $fp);
                return [$rows, $total];
            },
        ];

        $defs[] = [
            'id' => 'course_health', 'family' => 'operations', 'icon' => 'grid', 'grain' => 'course',
            'filters' => ['category', 'daterange'], 'datelabel' => 'col_updated',
            'columns' => [['course', 'col_course', 'text'], ['enrolled', 'col_enrolled', 'number'],
                          ['tracks', 'col_tracks', 'status'], ['updated', 'col_updated', 'text']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['category' => 'c.id',
                    'daterange' => ['col' => 'c.timemodified', 'label' => 'col_updated']]);
                $body = "FROM {course} c
                     LEFT JOIN (SELECT e.courseid, COUNT(DISTINCT ue.userid) AS cnt
                                  FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid
                                 WHERE ue.status = 0 GROUP BY e.courseid) en ON en.courseid = c.id
                         WHERE c.id > 1 $fw";
                $sql = "SELECT c.id, c.fullname, c.enablecompletion, c.timemodified,
                               COALESCE(en.cnt, 0) AS enrolled $body ORDER BY enrolled DESC";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $c) {
                    $rows[] = [cell::text(self::plain($c->fullname)), cell::text((string)(int)$c->enrolled),
                               $c->enablecompletion
                                   ? cell::status(get_string('yes'), 'g')
                                   : cell::status(get_string('no'), 'w'),
                               cell::when($c->timemodified)];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) FROM {course} c WHERE c.id > 1 $fw", $fp)];
            },
        ];

        // Learner / people.

        $defs[] = [
            'id' => 'learner_progress', 'family' => 'progress', 'icon' => 'check', 'grain' => 'learner',
            'filters' => ['cohort', 'role'],
            'columns' => [['learner', 'col_learner', 'text'], ['enrolled', 'col_enrolledn', 'number'],
                          ['completed', 'col_completedn', 'number'], ['grade', 'col_avggrade', 'text']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'role' => 'u.id']);
                $sql = "SELECT u.id, u.firstname, u.lastname,
                               COALESCE(en.cnt, 0) AS enrolled,
                               COALESCE(cc.cnt, 0) AS completed,
                               gr.avgpct AS avgpct
                          FROM {user} u
                     LEFT JOIN (SELECT ue.userid, COUNT(DISTINCT e.courseid) AS cnt
                                  FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid
                                 WHERE ue.status = 0 AND e.status = 0
                              GROUP BY ue.userid) en ON en.userid = u.id
                     LEFT JOIN (SELECT userid, COUNT(*) AS cnt FROM {course_completions}
                                 WHERE timecompleted IS NOT NULL GROUP BY userid) cc ON cc.userid = u.id
                     LEFT JOIN (SELECT gg.userid, AVG(100.0 * gg.finalgrade / NULLIF(gg.rawgrademax,0)) AS avgpct
                                  FROM {grade_grades} gg
                                  JOIN {grade_items} gi ON gi.id = gg.itemid AND gi.itemtype = 'course'
                                 WHERE gg.finalgrade IS NOT NULL AND gg.hidden = 0
                              GROUP BY gg.userid) gr ON gr.userid = u.id
                         WHERE u.deleted = 0 AND u.suspended = 0 AND u.id > 2 $fw
                      ORDER BY completed DESC, u.lastname";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::fullname_of($r)), cell::number((int)$r->enrolled),
                               cell::number((int)$r->completed),
                               $r->avgpct === null
                                   ? cell::text('—')
                                   : cell::number(round($r->avgpct, 1), round($r->avgpct, 1) . '%')];
                }
                $count = $DB->count_records_sql(
                    "SELECT COUNT(*) FROM {user} u WHERE u.deleted = 0 AND u.suspended = 0 AND u.id > 2 $fw",
                    $fp
                );
                return [$rows, $count];
            },
        ];

        $defs[] = [
            'id' => 'inactive_learners', 'family' => 'engagement', 'icon' => 'moon', 'grain' => 'learner',
            'filters' => ['cohort', 'idle'],
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['last', 'col_lastaccess', 'date'], ['idle', 'col_idle', 'number']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'idle' => 'u.lastaccess']);
                // Baseline "inactive" threshold is 14 days, so the 14+ day idle
                // filter is meaningful; the idle filter narrows further (30/60/90).
                $params = ['cut' => time() - 14 * DAYSECS] + $fp;
                $where = "u.deleted = 0 AND u.suspended = 0 AND u.id > 2
                           AND u.lastaccess > 0 AND u.lastaccess < :cut $fw";
                $sql = "SELECT u.id, u.firstname, u.lastname, u.email, u.lastaccess
                          FROM {user} u
                         WHERE $where
                      ORDER BY u.lastaccess ASC";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);
                $rows = [];
                $now = time();
                foreach ($recs as $u) {
                    $days = (int) floor(($now - $u->lastaccess) / DAYSECS);
                    $rows[] = [cell::text(self::fullname_of($u)), cell::text($u->email), cell::when($u->lastaccess),
                               cell::number($days, $days . ' ' . get_string('days', 'local_beacon'))];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) FROM {user} u WHERE $where", $params)];
            },
        ];

        $defs[] = [
            'id' => 'absence_alert', 'family' => 'engagement', 'icon' => 'moon', 'grain' => 'enrolment',
            'requirestable' => 'attendance_log',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'daterange'],
            'datelabel' => 'col_session',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['class', 'col_class', 'text'], ['held', 'col_sessionsheld', 'number'],
                          ['attendance', 'col_attendancepct', 'number'],
                          ['absentsince', 'col_absentsince', 'number'],
                          ['dayssince', 'col_dayssince', 'number'],
                          ['lastattended', 'col_lastattended', 'date']],
            'run' => function ($DB, $q, $limit) {
                // Who is disengaging right now: learners with 6+ sessions marked
                // Absent SINCE they last attended (6 = two weeks at 3 sessions/week),
                // in an ongoing class they are still actively enrolled in.
                //
                // Attendance definitions (mod_attendance), matched by the standard
                // status acronym or a description word so custom status sets still
                // work. All LIKE patterns are fixed literals (not user input):
                // Attended = Present OR Late (P / L)
                // Absent   = A
                // Excused / Authorised is counted as NEITHER — it is removed from
                // the sessions the percentage is calculated over.
                [$fw, $fp] = $q->where(['cohort' => 'l.studentid', 'group' => 'l.studentid', 'studentemail' => 'u.email',
                    'course' => 'a.course', 'category' => 'a.course',
                    'trainer' => ['user' => 'l.studentid', 'course' => 'a.course'],
                    'daterange' => ['col' => 's.sessdate', 'label' => 'col_session']]);
                $attended = "(UPPER(st.acronym) IN ('P', 'L') "
                    . "OR LOWER(st.description) LIKE '%present%' OR LOWER(st.description) LIKE '%late%')";
                $absent = "(UPPER(st.acronym) = 'A' OR LOWER(st.description) LIKE '%absent%')";
                // Each learner's genuine last attended date (Present/Late, all time),
                // used to decide which absences are "since last attended".
                $lastattsub = "LEFT JOIN (
                                   SELECT l2.studentid AS sid, a2.course AS cid, MAX(s2.sessdate) AS lastatt
                                     FROM {attendance_log} l2
                                     JOIN {attendance_sessions} s2 ON s2.id = l2.sessionid
                                     JOIN {attendance} a2 ON a2.id = s2.attendanceid
                                     JOIN {attendance_statuses} st2 ON st2.id = l2.statusid AND st2.deleted = 0
                                    WHERE (UPPER(st2.acronym) IN ('P', 'L')
                                           OR LOWER(st2.description) LIKE '%present%'
                                           OR LOWER(st2.description) LIKE '%late%')
                                 GROUP BY l2.studentid, a2.course
                               ) la ON la.sid = l.studentid AND la.cid = a.course";
                $sincexpr = "SUM(CASE WHEN $absent AND (la.lastatt IS NULL OR s.sessdate > la.lastatt) "
                    . "THEN 1 ELSE 0 END)";
                $now = time();
                $body = "FROM {attendance_log} l
                          JOIN {attendance_sessions} s ON s.id = l.sessionid
                          JOIN {attendance} a ON a.id = s.attendanceid
                          JOIN {course} c ON c.id = a.course AND c.id <> 1
                          JOIN {attendance_statuses} st ON st.id = l.statusid AND st.deleted = 0
                          JOIN {user} u ON u.id = l.studentid AND u.deleted = 0
                          $lastattsub
                         WHERE 1 = 1 $fw
                           AND (c.enddate = 0 OR c.enddate > :bcnowend)
                           AND EXISTS (SELECT 1 FROM {user_enrolments} ue
                                         JOIN {enrol} e ON e.id = ue.enrolid AND e.courseid = a.course
                                        WHERE ue.userid = l.studentid AND ue.status = 0 AND e.status = 0
                                          AND (ue.timeend = 0 OR ue.timeend > :bcnowenr))";
                $params = $fp + ['bcnowend' => $now, 'bcnowenr' => $now];
                $sql = "SELECT MIN(l.id) AS id,
                               l.studentid AS userid, a.course AS courseid, c.fullname AS classname,
                               u.firstname, u.lastname, u.email,
                               SUM(CASE WHEN $attended THEN 1 ELSE 0 END) AS attended,
                               SUM(CASE WHEN $absent THEN 1 ELSE 0 END) AS absent,
                               $sincexpr AS absentsince,
                               la.lastatt AS lastattended
                        $body
                     GROUP BY l.studentid, a.course, c.fullname, u.firstname, u.lastname, u.email, la.lastatt
                       HAVING $sincexpr >= 6
                     ORDER BY absentsince DESC, absent DESC, u.lastname, u.firstname";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $profile = (new \moodle_url(
                        '/user/view.php',
                        ['id' => (int) $r->userid, 'course' => (int) $r->courseid]
                    ))->out(false);
                    $courseurl = (new \moodle_url('/course/view.php', ['id' => (int) $r->courseid]))->out(false);
                    $attendedn = (int) $r->attended;
                    $absentn = (int) $r->absent;
                    $held = $attendedn + $absentn;            // Excused excluded from the denominator.
                    $pct = $held > 0 ? (int) round(100 * $attendedn / $held) : 0;
                    $last = (int) $r->lastattended;
                    if ($last > 0) {
                        $days = (int) floor(($now - $last) / DAYSECS);
                        $dayscell = cell::number($days);
                        $lastcell = cell::when($last);
                    } else {
                        // Never attended: sort to the top (most disengaged) and label it.
                        $dayscell = cell::number(PHP_INT_MAX, get_string('never', 'local_beacon'));
                        $lastcell = cell::text(get_string('neverattended', 'local_beacon'));
                    }
                    $rows[] = [cell::text(self::fullname_of($r), $profile),
                               cell::text($r->email), cell::text($r->classname, $courseurl),
                               cell::number($held), cell::number($pct, $pct . '%'),
                               cell::number((int) $r->absentsince), $dayscell, $lastcell];
                }
                $countsql = "SELECT COUNT(*) FROM (SELECT l.studentid $body
                             GROUP BY l.studentid, a.course, la.lastatt HAVING $sincexpr >= 6) bc";
                return [$rows, $DB->count_records_sql($countsql, $params)];
            },
        ];

        $defs[] = [
            'id' => 'never_logged_in', 'family' => 'people', 'icon' => 'users', 'grain' => 'learner',
            'defaulton' => true,
            'filters' => ['daterange', 'cohort', 'auth'], 'datelabel' => 'col_created',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['created', 'col_created', 'date'], ['auth', 'col_auth', 'text']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'auth' => 'u.auth',
                    'daterange' => ['col' => 'u.timecreated', 'label' => 'col_created']]);
                $where = "u.deleted = 0 AND u.suspended = 0 AND u.id > 2 AND u.lastaccess = 0 $fw";
                $sql = "SELECT u.id, u.firstname, u.lastname, u.email, u.timecreated, u.auth
                          FROM {user} u
                         WHERE $where
                      ORDER BY u.timecreated DESC";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $u) {
                    $rows[] = [cell::text(self::fullname_of($u)), cell::text($u->email), cell::when($u->timecreated),
                               cell::text($u->auth)];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) FROM {user} u WHERE $where", $fp)];
            },
        ];

        $defs[] = [
            'id' => 'new_users', 'family' => 'people', 'icon' => 'plus', 'grain' => 'learner',
            'defaulton' => true,
            'filters' => ['cohort', 'auth'],
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['created', 'col_created', 'date'], ['auth', 'col_auth', 'text']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'auth' => 'u.auth']);
                $params = ['cut' => time() - 30 * DAYSECS] + $fp;
                $where = "u.deleted = 0 AND u.id > 2 AND u.timecreated > :cut $fw";
                $sql = "SELECT u.id, u.firstname, u.lastname, u.email, u.timecreated, u.auth
                          FROM {user} u
                         WHERE $where
                      ORDER BY u.timecreated DESC";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);
                $rows = [];
                foreach ($recs as $u) {
                    $rows[] = [cell::text(self::fullname_of($u)), cell::text($u->email), cell::when($u->timecreated),
                               cell::text($u->auth)];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) FROM {user} u WHERE $where", $params)];
            },
        ];

        $defs[] = [
            'id' => 'cohort_membership', 'family' => 'people', 'icon' => 'users', 'grain' => 'cohort',
            'defaulton' => true, 'requirestable' => 'cohort_members',
            'filters' => ['daterange', 'cohortid'], 'datelabel' => 'col_added',
            'columns' => [['learner', 'col_learner', 'text'], ['cohort', 'col_cohort', 'text'],
                          ['added', 'col_added', 'date']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohortid' => 'cm.cohortid',
                    'daterange' => ['col' => 'cm.timeadded', 'label' => 'col_added']]);
                $body = "FROM {cohort_members} cm
                          JOIN {cohort} co ON co.id = cm.cohortid
                          JOIN {user} u ON u.id = cm.userid AND u.deleted = 0
                         WHERE 1 = 1 $fw";
                $sql = "SELECT cm.id, u.firstname, u.lastname, co.name AS cohort, cm.timeadded
                        $body ORDER BY co.name, u.lastname";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text(self::plain($r->cohort)), cell::when($r->timeadded)];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $fp)];
            },
        ];

        $defs[] = [
            'id' => 'role_assignments', 'family' => 'operations', 'icon' => 'shield', 'grain' => 'role',
            'defaulton' => true, 'requirestable' => 'role_assignments',
            'filters' => ['roleid', 'contextlevel'],
            'columns' => [['learner', 'col_learner', 'text'], ['role', 'col_role', 'text'],
                          ['scope', 'col_scope', 'text']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['roleid' => 'ra.roleid', 'contextlevel' => 'ctx.contextlevel']);
                $body = "FROM {role_assignments} ra
                          JOIN {role} r ON r.id = ra.roleid
                          JOIN {context} ctx ON ctx.id = ra.contextid
                          JOIN {user} u ON u.id = ra.userid AND u.deleted = 0
                         WHERE r.shortname IN ('editingteacher','teacher','manager','coursecreator') $fw";
                $sql = "SELECT ra.id, u.firstname, u.lastname, r.shortname AS role, ctx.contextlevel
                        $body ORDER BY r.shortname, u.lastname";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $levels = [10 => 'System', 40 => 'Category', 50 => 'Course', 70 => 'Activity', 30 => 'User'];
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text(ucfirst($r->role)),
                               cell::text($levels[(int)$r->contextlevel] ?? (string)$r->contextlevel)];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $fp)];
            },
        ];

        // Progress.

        $defs[] = [
            'id' => 'course_progress', 'family' => 'progress', 'icon' => 'play', 'grain' => 'enrolment',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'progressband'],
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'], ['course', 'col_course', 'text'],
                          ['progress', 'col_progress', 'number']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'enr.userid', 'group' => 'enr.userid',
                    'course' => 'enr.courseid', 'category' => 'enr.courseid',
                    'trainer' => ['user' => 'enr.userid', 'course' => 'enr.courseid'],
                    'progressband' => 'CASE WHEN COALESCE(t.cnt,0) > 0 THEN 100.0 * COALESCE(d.cnt,0) / t.cnt ELSE 0 END']);
                $params = ['now' => time()] + $fp;
                $body = "FROM (" . self::live_enrolments() . ") enr
                          JOIN {user} u ON u.id = enr.userid
                          JOIN {course} c ON c.id = enr.courseid
                     LEFT JOIN (SELECT cmc.userid, cm.course AS courseid, COUNT(*) AS cnt
                                  FROM {course_modules_completion} cmc
                                  JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid AND cm.deletioninprogress = 0
                                 WHERE cmc.completionstate IN (1,2,3)
                              GROUP BY cmc.userid, cm.course) d ON d.userid = enr.userid AND d.courseid = enr.courseid
                     LEFT JOIN (SELECT course, COUNT(*) AS cnt FROM {course_modules}
                                 WHERE completion > 0 AND deletioninprogress = 0
                              GROUP BY course) t ON t.course = enr.courseid
                         WHERE 1 = 1 $fw";
                $sql = "SELECT " . $DB->sql_concat('enr.userid', "'-'", 'enr.courseid') . " AS bcrowid,
                               enr.userid, enr.courseid, u.firstname, u.lastname, u.email, c.fullname AS course,
                               COALESCE(d.cnt, 0) AS done, COALESCE(t.cnt, 0) AS total $body ORDER BY c.fullname";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $total = (int) $r->total;
                    $pct = $total ? round(100 * (int)$r->done / $total) : 0;
                    $badge = $pct >= 100 ? 'g' : ($pct > 0 ? 'w' : 'b');
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text($r->email), cell::text($r->course),
                               cell::number($pct, $pct . '%')];
                    $rows[count($rows) - 1][3]['badge'] = $badge;
                    $rows[count($rows) - 1][3]['isstatus'] = true;
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $params)];
            },
        ];

        $defs[] = [
            'id' => 'competency_progress', 'family' => 'progress', 'icon' => 'check', 'grain' => 'competency',
            'defaulton' => true, 'requirestable' => 'competency_usercomp',
            'filters' => ['cohort', 'proficiency'],
            'columns' => [['learner', 'col_learner', 'text'], ['competency', 'col_competency', 'text'],
                          ['status', 'col_status', 'status']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'proficiency' => 'uc.proficiency']);
                $body = "FROM {competency_usercomp} uc
                          JOIN {competency} comp ON comp.id = uc.competencyid
                          JOIN {user} u ON u.id = uc.userid AND u.deleted = 0
                         WHERE 1 = 1 $fw";
                $sql = "SELECT uc.id, u.firstname, u.lastname, comp.shortname AS competency, uc.proficiency
                        $body ORDER BY u.lastname, comp.shortname";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text(self::plain($r->competency)),
                               $r->proficiency
                                   ? cell::status(get_string('comp_proficient', 'local_beacon'), 'g')
                                   : cell::status(get_string('comp_notyet', 'local_beacon'), 'w')];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $fp)];
            },
        ];

        // Assessment.

        $defs[] = [
            'id' => 'quiz_grades', 'family' => 'assessment', 'icon' => 'star', 'grain' => 'quiz',
            'requirestable' => 'quiz_attempts',
            'filters' => ['category', 'course'],
            'columns' => [['quiz', 'col_quiz', 'text'], ['course', 'col_course', 'text'],
                          ['attempts', 'col_attempts', 'number'], ['learners', 'col_learners', 'number'],
                          ['avg', 'col_avg', 'text']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['course' => 'qz.course', 'category' => 'qz.course']);
                $body = "FROM {quiz} qz
                          JOIN {course} c ON c.id = qz.course
                          JOIN {quiz_attempts} qa ON qa.quiz = qz.id AND qa.state = 'finished' AND qa.preview = 0
                         WHERE 1 = 1 $fw";
                $sql = "SELECT qz.id, qz.name AS quiz, c.fullname AS course,
                               COUNT(qa.id) AS attempts, COUNT(DISTINCT qa.userid) AS learners,
                               AVG(100.0 * qa.sumgrades / NULLIF(qz.sumgrades,0)) AS avgpct
                        $body
                      GROUP BY qz.id, qz.name, c.fullname
                      ORDER BY attempts DESC";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::plain($r->quiz)), cell::text($r->course),
                               cell::number((int)$r->attempts), cell::number((int)$r->learners),
                               $r->avgpct === null ? cell::text('—') : cell::number(round($r->avgpct), round($r->avgpct) . '%')];
                }
                $total = $DB->count_records_sql("SELECT COUNT(DISTINCT qz.id) $body", $fp);
                return [$rows, $total];
            },
        ];

        $defs[] = [
            'id' => 'assignment_status', 'family' => 'assessment', 'icon' => 'pen', 'grain' => 'assignment',
            'requirestable' => 'assign',
            'filters' => ['category', 'course', 'group', 'trainer'],
            'columns' => [['assignment', 'col_assignment', 'text'], ['course', 'col_course', 'text'],
                          ['submitted', 'col_submitted_n', 'number'], ['graded', 'col_graded', 'number'],
                          ['pending', 'col_pending', 'number']],
            'run' => function ($DB, $q, $limit) {
                // Assignment-level filters decide which assignments appear.
                [$ofw, $ofp] = $q->where(['course' => 'a.course', 'category' => 'a.course']);
                // Group / trainer are STUDENT-level: they decide whose submissions
                // are counted, so they go inside each count subquery on the
                // submission's userid (and, for a teacher viewer, the automatic
                // viewer scope flows through the same trainer binding). where() is
                // called once per subquery so their bound params don't collide.
                $smap = ['group' => 's.userid', 'trainer' => ['user' => 's.userid', 'course' => 'a.course']];
                [$sw1, $sp1] = $q->where($smap);
                [$sw2, $sp2] = $q->where($smap);
                $params = $ofp + $sp1 + $sp2;
                $sql = "SELECT a.id, a.name AS assignment, c.fullname AS course, a.grade AS gradetype,
                          (SELECT COUNT(*) FROM {assign_submission} s
                            WHERE s.assignment = a.id AND s.latest = 1 AND s.status = 'submitted' $sw1) AS submitted,
                          (SELECT COUNT(*) FROM {assign_submission} s
                             JOIN {assign_grades} g ON g.assignment = s.assignment AND g.userid = s.userid
                                  AND g.attemptnumber = s.attemptnumber
                            WHERE s.assignment = a.id AND s.latest = 1 AND s.status = 'submitted'
                              AND g.grade IS NOT NULL AND g.grade >= 0 $sw2) AS graded
                          FROM {assign} a
                          JOIN {course} c ON c.id = a.course
                         WHERE 1 = 1 $ofw
                      ORDER BY submitted DESC";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    // Grade type None (assign.grade = 0) can never be graded, so nothing is pending.
                    $pending = (int)$r->gradetype === 0 ? 0 : (int)$r->submitted - (int)$r->graded;
                    $rows[] = [cell::text(self::plain($r->assignment)), cell::text($r->course),
                               cell::number((int)$r->submitted), cell::number((int)$r->graded),
                               $pending > 0 ? array_merge(cell::number($pending), ['badge' => 'w', 'isstatus' => true])
                                            : cell::number($pending)];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) FROM {assign} a WHERE 1 = 1 $ofw", $ofp)];
            },
        ];

        $defs[] = [
            'id' => 'scorm_attempts', 'family' => 'assessment', 'icon' => 'play', 'grain' => 'learner',
            'defaulton' => true, 'requirestable' => 'scorm_attempt',
            'filters' => ['category', 'course', 'trainer', 'cohort'],
            'columns' => [['learner', 'col_learner', 'text'], ['course', 'col_course', 'text'],
                          ['scorm', 'col_scorm', 'text'], ['attempts', 'col_attempts', 'number']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'course' => 's.course', 'category' => 's.course',
                    'trainer' => ['user' => 'u.id', 'course' => 's.course']]);
                // Moodle 4.3+ SCORM tracking schema: one {scorm_attempt} row per attempt.
                // Only the columns proven to exist on the target schema are used
                // (userid, scormid) — attempt count is COUNT(*) of the rows.
                $sql = "SELECT MIN(sa.id) AS id, u.firstname, u.lastname, c.fullname AS course, s.name AS scorm,
                               COUNT(*) AS attempts
                          FROM {scorm_attempt} sa
                          JOIN {scorm} s ON s.id = sa.scormid
                          JOIN {course} c ON c.id = s.course
                          JOIN {user} u ON u.id = sa.userid AND u.deleted = 0
                         WHERE 1 = 1 $fw
                      GROUP BY u.id, u.firstname, u.lastname, c.fullname, s.name
                      ORDER BY attempts DESC";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text($r->course), cell::text(self::plain($r->scorm)),
                               cell::number((int)$r->attempts)];
                }
                return [$rows, count($rows)];
            },
        ];

        $defs[] = [
            'id' => 'scorm_activity', 'family' => 'assessment', 'icon' => 'play', 'grain' => 'scormlearner',
            'requirestable' => 'scorm_attempt',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'scormstatus', 'daterange'],
            'datelabel' => 'col_scormlast',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['course', 'col_course', 'text'], ['scorm', 'col_scorm', 'text'],
                          ['status', 'col_scormstatus', 'text'], ['best', 'col_scormbest', 'number'],
                          ['latest', 'col_scormlatest', 'number'], ['time', 'col_scormtime', 'number'],
                          ['attempts', 'col_attempts', 'number'], ['first', 'col_scormfirst', 'date'],
                          ['last', 'col_scormlast', 'date']],
            'run' => function ($DB, $q, $limit) {
                // One row per learner per SCORM activity, from Moodle's raw SCORM
                // tracking data (4.3+ schema: scorm_attempt, scorm_scoes_value,
                // scorm_element). Works for SCORM 1.2 and 2004 packages.
                //
                // Status per attempt: a success status (passed/failed) beats a
                // completion status, so a 2004 attempt that is "completed" but
                // "failed" counts as failed. Across attempts the best one wins:
                // passed > completed > failed > incomplete > not attempted.
                [$fw, $fp] = $q->where(['cohort' => 'l.userid', 'group' => 'l.userid', 'studentemail' => 'u.email',
                    'course' => 's.course', 'category' => 's.course',
                    'trainer' => ['user' => 'l.userid', 'course' => 's.course'],
                    'scormstatus' => 'l.statusrank',
                    'daterange' => ['col' => 'l.lastseen', 'label' => 'col_scormlast']]);
                $val = $DB->sql_compare_text('v.value', 20);
                $statusels = "'cmi.core.lesson_status', 'cmi.completion_status', 'cmi.success_status'";
                $perattempt = "SELECT sa.id, sa.userid, sa.scormid,
                                      MAX(CASE WHEN e.element IN ($statusels) THEN
                                              CASE $val WHEN 'passed' THEN 50 WHEN 'failed' THEN 40
                                                        WHEN 'completed' THEN 30 WHEN 'incomplete' THEN 20
                                                        WHEN 'browsed' THEN 10 ELSE 0 END
                                          ELSE 0 END) AS r,
                                      MIN(v.timemodified) AS firstseen, MAX(v.timemodified) AS lastseen
                                 FROM {scorm_attempt} sa
                            LEFT JOIN {scorm_scoes_value} v ON v.attemptid = sa.id
                            LEFT JOIN {scorm_element} e ON e.id = v.elementid
                             GROUP BY sa.id, sa.userid, sa.scormid";
                $perlearner = "SELECT a.userid, a.scormid, COUNT(1) AS attempts,
                                      MAX(CASE a.r WHEN 50 THEN 5 WHEN 30 THEN 4 WHEN 40 THEN 3 WHEN 20 THEN 2
                                                   WHEN 10 THEN 1 ELSE 0 END) AS statusrank,
                                      COALESCE(MIN(a.firstseen), 0) AS firstseen, COALESCE(MAX(a.lastseen), 0) AS lastseen
                                 FROM ($perattempt) a
                             GROUP BY a.userid, a.scormid";
                $scormmodule = (int) $DB->get_field('modules', 'id', ['name' => 'scorm']);
                $body = "FROM ($perlearner) l
                         JOIN {scorm} s ON s.id = l.scormid
                         JOIN {course} c ON c.id = s.course
                         JOIN {user} u ON u.id = l.userid AND u.deleted = 0
                         JOIN {course_modules} cm ON cm.instance = s.id AND cm.module = :scormmod
                              AND cm.deletioninprogress = 0
                        WHERE 1 = 1 $fw";
                $fp['scormmod'] = $scormmodule;
                $sql = "SELECT " . $DB->sql_concat('l.userid', "'-'", 'l.scormid') . " AS id,
                               l.userid, l.scormid, l.attempts, l.statusrank, l.firstseen, l.lastseen,
                               u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename,
                               u.alternatename, u.email, c.id AS courseid, c.fullname AS course, s.name AS scorm,
                               cm.id AS cmid
                        $body
                      ORDER BY l.lastseen DESC, u.lastname, u.firstname, s.name";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $detail = self::scorm_scores_and_time($DB, $recs);
                $rows = [];
                foreach ($recs as $r) {
                    $d = $detail[$r->userid . '-' . $r->scormid] ?? ['best' => null, 'latest' => null, 'secs' => 0];
                    $profile = (new \moodle_url('/user/view.php', ['id' => (int) $r->userid, 'course' => (int) $r->courseid]))
                        ->out(false);
                    $report = (new \moodle_url('/mod/scorm/report.php', ['id' => (int) $r->cmid]))->out(false);
                    $rows[] = [cell::text(self::fullname_of($r), $profile), cell::text($r->email),
                               cell::text(self::plain($r->course)),
                               cell::text(self::plain($r->scorm), $report),
                               self::scorm_status_cell((int) $r->statusrank),
                               self::scorm_score_cell($d['best']), self::scorm_score_cell($d['latest']),
                               cell::number($d['secs'], $d['secs'] > 0 ? format_time($d['secs']) : '—'),
                               cell::number((int) $r->attempts),
                               cell::when((int) $r->firstseen), cell::when((int) $r->lastseen)];
                }
                return [$rows, (int) $DB->count_records_sql("SELECT COUNT(1) $body", $fp)];
            },
        ];

        $defs[] = [
            'id' => 'scorm_attempt_detail', 'family' => 'assessment', 'icon' => 'play', 'grain' => 'scormattempt',
            'requirestable' => 'scorm_attempt',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'daterange'],
            'datelabel' => 'col_scormupdated',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['course', 'col_course', 'text'], ['scorm', 'col_scorm', 'text'],
                          ['sco', 'col_scormsco', 'text'], ['attempt', 'col_scormattempt', 'number'],
                          ['completion', 'col_scormcompletion', 'text'], ['success', 'col_scormsuccess', 'text'],
                          ['raw', 'col_scormraw', 'number'], ['min', 'col_scormmin', 'number'],
                          ['max', 'col_scormmax', 'number'], ['scaled', 'col_scormscaled', 'number'],
                          ['total', 'col_scormtime', 'number'], ['session', 'col_scormsession', 'number'],
                          ['progress', 'col_scormprogress', 'number'], ['location', 'col_scormlocation', 'text'],
                          ['entry', 'col_scormentry', 'text'], ['exit', 'col_scormexit', 'text'],
                          ['credit', 'col_scormcredit', 'text'], ['mode', 'col_scormmode', 'text'],
                          ['interactions', 'col_scorminteractions', 'number'],
                          ['correct', 'col_scormcorrect', 'number'], ['objectives', 'col_scormobjectives', 'number'],
                          ['suspend', 'col_scormsuspend', 'number'], ['comments', 'col_scormcomments', 'text'],
                          ['started', 'col_scormstarted', 'date'], ['updated', 'col_scormupdated', 'date']],
            'run' => function ($DB, $q, $limit) {
                // One row per learner, per SCORM, per attempt, per SCO (lesson inside
                // the package), with every standard SCORM 1.2 / 2004 data model value
                // the package recorded.
                [$fw, $fp] = $q->where(['cohort' => 'sa.userid', 'group' => 'sa.userid', 'studentemail' => 'u.email',
                    'course' => 's.course', 'category' => 's.course',
                    'trainer' => ['user' => 'sa.userid', 'course' => 's.course'],
                    'daterange' => ['col' => 'k.lastseen', 'label' => 'col_scormupdated']]);
                $body = "FROM (SELECT v.attemptid, v.scoid, MAX(v.timemodified) AS lastseen
                                 FROM {scorm_scoes_value} v
                             GROUP BY v.attemptid, v.scoid) k
                         JOIN {scorm_attempt} sa ON sa.id = k.attemptid
                         JOIN {scorm} s ON s.id = sa.scormid
                         JOIN {scorm_scoes} sc ON sc.id = k.scoid
                         JOIN {course} c ON c.id = s.course
                         JOIN {user} u ON u.id = sa.userid AND u.deleted = 0
                         JOIN {course_modules} cm ON cm.instance = s.id AND cm.module = :scormmod
                              AND cm.deletioninprogress = 0
                        WHERE 1 = 1 $fw";
                $fp['scormmod'] = (int) $DB->get_field('modules', 'id', ['name' => 'scorm']);
                $sql = "SELECT " . $DB->sql_concat('k.attemptid', "'-'", 'k.scoid') . " AS id,
                               k.attemptid, k.scoid, k.lastseen, sa.userid, sa.attempt, u.firstname, u.lastname,
                               u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename, u.email,
                               c.id AS courseid, c.fullname AS course, s.name AS scorm, sc.title AS sco, cm.id AS cmid
                        $body
                      ORDER BY k.lastseen DESC, u.lastname, u.firstname, s.name, sa.attempt";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $vals = self::scorm_values(array_map(fn($r) => (int) $r->attemptid, $recs));
                $rows = [];
                foreach ($recs as $r) {
                    $v = $vals[$r->attemptid][$r->scoid] ?? [];
                    $pick = fn(string ...$names) => self::scorm_first($v, $names);
                    $completion = $pick('cmi.completion_status', 'cmi.core.lesson_status');
                    $success = $pick('cmi.success_status');
                    if ($success === '' && in_array($completion, ['passed', 'failed'], true)) {
                        $success = $completion;
                    }
                    $total = self::scorm_duration_seconds($pick('cmi.total_time', 'cmi.core.total_time'));
                    $session = self::scorm_duration_seconds($pick('cmi.session_time', 'cmi.core.session_time'));
                    [$nint, $ncorrect, $nobj] = self::scorm_counts($v);
                    $started = (int) $pick('x.start.time');
                    $comments = $pick('cmi.comments');
                    foreach ($v as $el => $text) {
                        if (preg_match('/^cmi\.comments_from_learner\.\d+\.comment$/', $el)) {
                            $comments .= ($comments === '' ? '' : ' | ') . $text;
                        }
                    }
                    $suspend = \core_text::strlen($pick('cmi.suspend_data', 'cmi.core.suspend_data'));
                    $profile = (new \moodle_url('/user/view.php', ['id' => (int) $r->userid, 'course' => (int) $r->courseid]))
                        ->out(false);
                    $report = (new \moodle_url('/mod/scorm/report.php', ['id' => (int) $r->cmid]))->out(false);
                    $rows[] = [cell::text(self::fullname_of($r), $profile), cell::text($r->email),
                        cell::text(self::plain($r->course)), cell::text(self::plain($r->scorm), $report),
                        cell::text(self::plain($r->sco)), cell::number((int) $r->attempt),
                        self::scorm_word_cell($completion), self::scorm_word_cell($success),
                        self::scorm_score_cell(self::scorm_num($pick('cmi.score.raw', 'cmi.core.score.raw'))),
                        self::scorm_score_cell(self::scorm_num($pick('cmi.score.min', 'cmi.core.score.min'))),
                        self::scorm_score_cell(self::scorm_num($pick('cmi.score.max', 'cmi.core.score.max'))),
                        self::scorm_score_cell(self::scorm_num($pick('cmi.score.scaled'))),
                        cell::number($total, $total > 0 ? format_time($total) : '—'),
                        cell::number($session, $session > 0 ? format_time($session) : '—'),
                        self::scorm_score_cell(self::scorm_num($pick('cmi.progress_measure'))),
                        cell::text(shorten_text($pick('cmi.location', 'cmi.core.lesson_location'), 60)),
                        cell::text($pick('cmi.entry', 'cmi.core.entry')), cell::text($pick('cmi.exit', 'cmi.core.exit')),
                        cell::text($pick('cmi.credit', 'cmi.core.credit')), cell::text($pick('cmi.mode', 'cmi.core.lesson_mode')),
                        cell::number($nint), cell::number($ncorrect), cell::number($nobj), cell::number($suspend),
                        cell::text(shorten_text($comments, 200)),
                        $started > 0 ? cell::when($started) : cell::when(0), cell::when((int) $r->lastseen)];
                }
                return [$rows, (int) $DB->count_records_sql("SELECT COUNT(1) $body", $fp)];
            },
        ];

        $defs[] = [
            'id' => 'scorm_interactions', 'family' => 'assessment', 'icon' => 'play', 'grain' => 'scorminteraction',
            'requirestable' => 'scorm_attempt',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'daterange'],
            'datelabel' => 'col_scormupdated',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'],
                          ['course', 'col_course', 'text'], ['scorm', 'col_scorm', 'text'],
                          ['sco', 'col_scormsco', 'text'], ['attempt', 'col_scormattempt', 'number'],
                          ['qid', 'col_scormqid', 'text'], ['description', 'col_scormqdesc', 'text'],
                          ['type', 'col_scormqtype', 'text'], ['response', 'col_scormqresponse', 'text'],
                          ['correctresp', 'col_scormqcorrect', 'text'], ['result', 'col_scormqresult', 'text'],
                          ['weighting', 'col_scormqweighting', 'number'], ['latency', 'col_scormqlatency', 'number'],
                          ['when', 'col_scormqwhen', 'text'], ['updated', 'col_scormupdated', 'date']],
            'run' => function ($DB, $q, $limit) {
                // One row per question response (cmi.interactions.n) the package
                // recorded, per attempt and SCO.
                [$fw, $fp] = $q->where(['cohort' => 'sa.userid', 'group' => 'sa.userid', 'studentemail' => 'u.email',
                    'course' => 's.course', 'category' => 's.course',
                    'trainer' => ['user' => 'sa.userid', 'course' => 's.course'],
                    'daterange' => ['col' => 'v.timemodified', 'label' => 'col_scormupdated']]);
                $like = $DB->sql_like('e.element', ':idpattern');
                $body = "FROM {scorm_scoes_value} v
                         JOIN {scorm_element} e ON e.id = v.elementid
                         JOIN {scorm_attempt} sa ON sa.id = v.attemptid
                         JOIN {scorm} s ON s.id = sa.scormid
                         JOIN {scorm_scoes} sc ON sc.id = v.scoid
                         JOIN {course} c ON c.id = s.course
                         JOIN {user} u ON u.id = sa.userid AND u.deleted = 0
                         JOIN {course_modules} cm ON cm.instance = s.id AND cm.module = :scormmod
                              AND cm.deletioninprogress = 0
                        WHERE $like $fw";
                $fp['scormmod'] = (int) $DB->get_field('modules', 'id', ['name' => 'scorm']);
                $fp['idpattern'] = 'cmi.interactions.%.id';
                $sql = "SELECT v.id, v.attemptid, v.scoid, e.element, v.timemodified, sa.userid, sa.attempt,
                               u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename,
                               u.alternatename, u.email, c.id AS courseid, c.fullname AS course, s.name AS scorm,
                               sc.title AS sco, cm.id AS cmid
                        $body
                      ORDER BY v.timemodified DESC, u.lastname, u.firstname, s.name, sa.attempt, v.id";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $vals = self::scorm_values(array_map(fn($r) => (int) $r->attemptid, $recs), 'cmi.interactions.%');
                $rows = [];
                foreach ($recs as $r) {
                    if (!preg_match('/^cmi\.interactions\.(\d+)\.id$/', $r->element, $m)) {
                        continue;
                    }
                    $n = 'cmi.interactions.' . $m[1] . '.';
                    $v = $vals[$r->attemptid][$r->scoid] ?? [];
                    $pick = fn(string ...$names) => self::scorm_first($v, array_map(fn($x) => $n . $x, $names));
                    $latency = self::scorm_duration_seconds($pick('latency'));
                    $profile = (new \moodle_url('/user/view.php', ['id' => (int) $r->userid, 'course' => (int) $r->courseid]))
                        ->out(false);
                    $report = (new \moodle_url('/mod/scorm/report.php', ['id' => (int) $r->cmid]))->out(false);
                    $result = $pick('result');
                    $rows[] = [cell::text(self::fullname_of($r), $profile), cell::text($r->email),
                        cell::text(self::plain($r->course)), cell::text(self::plain($r->scorm), $report),
                        cell::text(self::plain($r->sco)), cell::number((int) $r->attempt),
                        cell::text($pick('id')), cell::text(shorten_text($pick('description'), 200)),
                        cell::text($pick('type')),
                        cell::text(shorten_text($pick('learner_response', 'student_response'), 200)),
                        cell::text(shorten_text($pick('correct_responses.0.pattern'), 200)),
                        $result === '' ? cell::text('') : self::scorm_word_cell($result),
                        self::scorm_score_cell(self::scorm_num($pick('weighting'))),
                        cell::number($latency, $latency > 0 ? format_time($latency) : '—'),
                        cell::text($pick('timestamp', 'time')), cell::when((int) $r->timemodified)];
                }
                return [$rows, (int) $DB->count_records_sql("SELECT COUNT(1) $body", $fp)];
            },
        ];

        // Operations.

        $defs[] = [
            'id' => 'course_summary', 'family' => 'operations', 'icon' => 'grid', 'grain' => 'course',
            'filters' => ['category'],
            'columns' => [['course', 'col_course', 'text'], ['enrolled', 'col_enrolledn', 'number'],
                          ['completed', 'col_completedn', 'number'], ['grade', 'col_avggrade', 'text']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['category' => 'c.id']);
                $sql = "SELECT c.id, c.fullname,
                               COALESCE(en.cnt, 0) AS enrolled,
                               COALESCE(cc.cnt, 0) AS completed,
                               gr.avgpct AS avgpct
                          FROM {course} c
                     LEFT JOIN (SELECT e.courseid, COUNT(DISTINCT ue.userid) AS cnt
                                  FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid
                                 WHERE ue.status = 0 GROUP BY e.courseid) en ON en.courseid = c.id
                     LEFT JOIN (SELECT course, COUNT(*) AS cnt FROM {course_completions}
                                 WHERE timecompleted IS NOT NULL GROUP BY course) cc ON cc.course = c.id
                     LEFT JOIN (SELECT gi.courseid, AVG(100.0 * gg.finalgrade / NULLIF(gg.rawgrademax,0)) AS avgpct
                                  FROM {grade_grades} gg
                                  JOIN {grade_items} gi ON gi.id = gg.itemid AND gi.itemtype = 'course'
                                 WHERE gg.finalgrade IS NOT NULL AND gg.hidden = 0
                              GROUP BY gi.courseid) gr ON gr.courseid = c.id
                         WHERE c.id > 1 $fw
                      ORDER BY enrolled DESC";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $c) {
                    $rows[] = [cell::text(self::plain($c->fullname)), cell::number((int)$c->enrolled),
                               cell::number((int)$c->completed),
                               $c->avgpct === null
                                   ? cell::text('—')
                                   : cell::number(round($c->avgpct, 1), round($c->avgpct, 1) . '%')];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) FROM {course} c WHERE c.id > 1 $fw", $fp)];
            },
        ];

        // Compliance / engagement extras.

        $defs[] = [
            'id' => 'badges_awarded', 'family' => 'engagement', 'icon' => 'star', 'grain' => 'badge',
            'defaulton' => true, 'requirestable' => 'badge_issued',
            'filters' => ['daterange', 'cohort'], 'datelabel' => 'col_issued',
            'columns' => [['learner', 'col_learner', 'text'], ['badge', 'col_badge', 'text'],
                          ['issued', 'col_issued', 'date']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id',
                    'daterange' => ['col' => 'bi.dateissued', 'label' => 'col_issued']]);
                $body = "FROM {badge_issued} bi
                          JOIN {badge} b ON b.id = bi.badgeid
                          JOIN {user} u ON u.id = bi.userid AND u.deleted = 0
                         WHERE 1 = 1 $fw";
                $sql = "SELECT bi.id, u.firstname, u.lastname, b.name AS badge, bi.dateissued
                        $body ORDER BY bi.dateissued DESC";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text(self::plain($r->badge)), cell::when($r->dateissued)];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $fp)];
            },
        ];

        $defs[] = [
            'id' => 'policy_acceptance', 'family' => 'compliance', 'icon' => 'shield', 'grain' => 'policy',
            'defaulton' => true, 'requirestable' => 'tool_policy_acceptances',
            'filters' => ['daterange', 'cohort', 'policystatus'], 'datelabel' => 'col_agreed',
            'columns' => [['learner', 'col_learner', 'text'], ['policy', 'col_policy', 'text'],
                          ['status', 'col_status', 'status'], ['when', 'col_agreed', 'date']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'u.id', 'policystatus' => 'pa.status',
                    'daterange' => ['col' => 'pa.timemodified', 'label' => 'col_agreed']]);
                $body = "FROM {tool_policy_acceptances} pa
                          JOIN {user} u ON u.id = pa.userid AND u.deleted = 0
                     LEFT JOIN {tool_policy_versions} pv ON pv.id = pa.policyversionid
                         WHERE 1 = 1 $fw";
                $sql = "SELECT pa.id, u.firstname, u.lastname, pv.name AS policy, pa.status, pa.timemodified
                        $body ORDER BY pa.timemodified DESC";
                $recs = $DB->get_records_sql($sql, $fp, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text($r->policy ? self::plain($r->policy) : '—'),
                               (int)$r->status === 1
                                   ? cell::status(get_string('policy_accepted', 'local_beacon'), 'g')
                                   : cell::status(get_string('policy_declined', 'local_beacon'), 'b'),
                               cell::when($r->timemodified)];
                }
                return [$rows, $DB->count_records_sql("SELECT COUNT(*) $body", $fp)];
            },
        ];

        $defs[] = [
            'id' => 'funding_participation', 'family' => 'compliance', 'icon' => 'pulse', 'grain' => 'enrolment',
            'defaulton' => true,
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'daterange'], 'datelabel' => 'col_lastact',
            'columns' => [['learner', 'col_learner', 'text'], ['course', 'col_course', 'text'],
                          ['firstact', 'col_firstact', 'text'], ['lastact', 'col_lastact', 'text'],
                          ['activedays', 'col_activedays', 'number'], ['activities', 'col_activities', 'number'],
                          ['views', 'col_courseviews', 'number']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'act.userid', 'group' => 'act.userid',
                    'course' => 'act.courseid', 'category' => 'act.courseid',
                    'trainer' => ['user' => 'act.userid', 'course' => 'act.courseid'],
                    'daterange' => ['col' => 'act.ts', 'label' => 'col_lastact']]);
                $union = self::activity_union($DB);
                $rk = $DB->sql_concat('act.userid', "'-'", 'act.courseid');
                $joins = "FROM ($union) act
                          JOIN {user} u ON u.id = act.userid AND u.deleted = 0
                          JOIN {course} c ON c.id = act.courseid";
                $countbody = "$joins WHERE act.courseid > 1 AND act.userid > 0 $fw";
                $haslog = $DB->get_manager()->table_exists('logstore_standard_log');
                $vsel = '0';
                $vjoin = '';
                $params = $fp;
                if ($haslog) {
                    $vsel = 'MAX(COALESCE(v.vc, 0))';
                    $vjoin = "LEFT JOIN (SELECT l.userid, l.courseid, COUNT(*) AS vc
                                           FROM {logstore_standard_log} l
                                          WHERE l.eventname = :cvevent AND l.timecreated > :logcut
                                          GROUP BY l.userid, l.courseid) v
                                     ON v.userid = act.userid AND v.courseid = act.courseid";
                    $params = ['cvevent' => '\\core\\event\\course_viewed',
                               'logcut' => time() - 365 * DAYSECS] + $fp;
                }
                // Activities count = distinct activities in the durable
                // participation table, so it matches the Student activity
                // drill-down exactly. Falls back to the raw record count when the
                // participation table is not present.
                $haspart = $DB->get_manager()->table_exists('local_beacon_participation');
                $actsel = 'COUNT(*)';
                $pjoin = '';
                if ($haspart) {
                    $actsel = 'MAX(COALESCE(pp.pc, 0))';
                    $pjoin = "LEFT JOIN (SELECT userid, courseid, COUNT(*) AS pc
                                           FROM {local_beacon_participation}
                                       GROUP BY userid, courseid) pp
                                     ON pp.userid = act.userid AND pp.courseid = act.courseid";
                }
                $body = "$joins $vjoin $pjoin WHERE act.courseid > 1 AND act.userid > 0 $fw";
                $days = "COUNT(DISTINCT FLOOR(act.ts / 86400.0))";
                $sql = "SELECT $rk AS bcrowid, act.userid, act.courseid, u.firstname, u.lastname, c.fullname AS course,
                               MIN(act.ts) AS firstact, MAX(act.ts) AS lastact,
                               $days AS activedays, $actsel AS activities, $vsel AS views $body
                          GROUP BY act.userid, act.courseid, u.firstname, u.lastname, c.fullname
                          ORDER BY activedays DESC, lastact DESC";
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    // The activities count drills into the durable Student activity
                    // report for this learner in this course.
                    $saurl = (new \moodle_url(
                        '/local/beacon/view.php',
                        ['type' => 'report', 'id' => 'student_activity', 'userid' => (int) $r->userid,
                            'courseid' => (int) $r->courseid]
                    ))->out(false);
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text($r->course),
                               cell::when((int) $r->firstact), cell::when((int) $r->lastact),
                               cell::number((int) $r->activedays),
                               cell::number((int) $r->activities, null, $saurl),
                               cell::number((int) $r->views)];
                }
                $total = $DB->count_records_sql("SELECT COUNT(DISTINCT $rk) $countbody", $fp);
                return [$rows, $total];
            },
        ];

        $defs[] = [
            'id' => 'student_activity', 'family' => 'compliance', 'icon' => 'pulse', 'grain' => 'activity',
            'defaulton' => false, 'schedulable' => false, 'requestscoped' => true,
            'requirestable' => 'local_beacon_participation',
            'columns' => [['activity', 'col_activity', 'text'], ['type', 'col_acttype', 'text'],
                          ['firstpart', 'col_firstpart', 'date'], ['lastpart', 'col_lastpart', 'date'],
                          ['engagements', 'col_engagements', 'number']],
            'run' => function ($DB, $q, $limit) {
                global $USER;
                $userid = optional_param('userid', 0, PARAM_INT);
                $courseid = optional_param('courseid', 0, PARAM_INT);
                if ($userid <= 0 || $courseid <= 1) {
                    return [[], 0];
                }
                // Scope: only view a learner you are entitled to see.
                if (!self::may_view_student($DB, (int) $USER->id, $userid, $courseid)) {
                    return [[], 0];
                }
                $rows = \local_beacon\local\participation_harvester::for_user_course($userid, $courseid);
                if (!$rows) {
                    return [[], 0];
                }
                try {
                    $modinfo = get_fast_modinfo($courseid);
                    $cms = $modinfo->get_cms();
                } catch (\moodle_exception $e) {
                    return [[], 0];
                }
                $out = [];
                foreach ($rows as $cmid => $r) {
                    $cm = $cms[$cmid] ?? null;
                    if ($cm === null) {
                        continue;
                    }
                    $url = $cm->url ? $cm->url->out(false) : null;
                    $out[] = [
                        'sortlast' => (int) $r->lastdate,
                        'cells' => [
                            cell::text($cm->get_formatted_name(), $url),
                            cell::text(get_string('pluginname', 'mod_' . $cm->modname)),
                            cell::when((int) $r->firstdate),
                            cell::when((int) $r->lastdate),
                            cell::number((int) $r->engagements),
                        ],
                    ];
                }
                // Most-recently-active first.
                usort($out, fn($a, $b) => $b['sortlast'] <=> $a['sortlast']);
                $total = count($out);
                $out = array_slice($out, 0, $limit);
                return [array_map(fn($r) => $r['cells'], $out), $total];
            },
        ];

        $defs[] = [
            'id' => 'course_access', 'family' => 'engagement', 'icon' => 'clock', 'grain' => 'enrolment',
            'defaulton' => true, 'requirestable' => 'logstore_standard_log',
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'daterange'], 'datelabel' => 'col_lastaccess',
            'columns' => [['learner', 'col_learner', 'text'], ['course', 'col_course', 'text'],
                          ['firstseen', 'col_firstseen', 'text'], ['lastseen', 'col_lastaccess', 'text'],
                          ['activedays', 'col_activedays', 'number'], ['views', 'col_courseviews', 'number'],
                          ['events', 'col_events', 'number']],
            'run' => function ($DB, $q, $limit) {
                [$fw, $fp] = $q->where(['cohort' => 'l.userid', 'group' => 'l.userid',
                    'course' => 'l.courseid', 'category' => 'l.courseid',
                    'trainer' => ['user' => 'l.userid', 'course' => 'l.courseid'],
                    'daterange' => ['col' => 'l.timecreated', 'label' => 'col_lastaccess']]);
                $rk = $DB->sql_concat('l.userid', "'-'", 'l.courseid');
                $body = "FROM {logstore_standard_log} l
                          JOIN {user} u ON u.id = l.userid AND u.deleted = 0
                          JOIN {course} c ON c.id = l.courseid
                         WHERE l.courseid > 1 AND l.userid > 0
                           AND EXISTS (SELECT 1 FROM {user_enrolments} ue
                                         JOIN {enrol} e ON e.id = ue.enrolid
                                        WHERE ue.userid = l.userid AND e.courseid = l.courseid
                                          AND ue.status = 0 AND e.status = 0) $fw";
                $views = "SUM(CASE WHEN l.eventname = :cvevent THEN 1 ELSE 0 END)";
                $sql = "SELECT $rk AS bcrowid, l.userid, l.courseid, u.firstname, u.lastname, c.fullname AS course,
                               MIN(l.timecreated) AS firstseen, MAX(l.timecreated) AS lastseen,
                               COUNT(DISTINCT FLOOR(l.timecreated / 86400.0)) AS activedays,
                               $views AS views, COUNT(*) AS events $body
                          GROUP BY l.userid, l.courseid, u.firstname, u.lastname, c.fullname
                          ORDER BY activedays DESC, lastseen DESC";
                $params = ['cvevent' => '\\core\\event\\course_viewed'] + $fp;
                $recs = $DB->get_records_sql($sql, $params, 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::fullname_of($r)), cell::text($r->course),
                               cell::when((int) $r->firstseen), cell::when((int) $r->lastseen),
                               cell::number((int) $r->activedays), cell::number((int) $r->views),
                               cell::number((int) $r->events)];
                }
                $total = $DB->count_records_sql("SELECT COUNT(DISTINCT $rk) $body", $fp);
                return [$rows, $total];
            },
        ];

        $defs[] = [
            'id' => 'my_marking_queue', 'family' => 'assessment', 'icon' => 'pen', 'grain' => 'submission',
            'defaulton' => true, 'requirestable' => 'assign_submission', 'schedulable' => false,
            'scopedfilters' => true,
            'filters' => ['category', 'course', 'group', 'trainer', 'cohort', 'daterange'],
            'datelabel' => 'col_submitted',
            'columns' => [['learner', 'col_learner', 'text'], ['email', 'col_email', 'text'], ['course', 'col_course', 'text'],
                          ['teacher', 'col_teacher', 'text'], ['assessment', 'col_assessment', 'text'],
                          ['submitted', 'col_submitted', 'text'], ['waiting', 'col_waiting', 'text']],
            'run' => function ($DB, $q, $limit) {
                // Same marking queue as the admin report (ungraded assignments +
                // quiz attempts needing manual grading), scoped to this trainer via
                // the shared helper's viewer-aware 'trainer' binding.
                return self::marking_queue_rows($DB, $q, $limit);
            },
        ];

        self::$reports = [];
        foreach ($defs as $d) {
            self::$reports[$d['id']] = new report($d);
        }
        foreach (self::collected()->get_reports() as $id => $d) {
            if (!isset(self::$reports[$id])) {
                self::$reports[$id] = new report($d);
            }
        }
        return self::$reports;
    }

    /** @var \local_beacon\hook\collect_catalogue|null items other plugins add, collected once per request */
    private static $collected = null;

    /**
     * Ask other plugins for their metrics and reports (the collect_catalogue hook).
     *
     * @return \local_beacon\hook\collect_catalogue
     */
    private static function collected(): \local_beacon\hook\collect_catalogue {
        if (self::$collected === null) {
            self::$collected = new \local_beacon\hook\collect_catalogue();
            try {
                \core\di::get(\core\hook\manager::class)->dispatch(self::$collected);
            } catch (\Throwable $e) {
                debugging('Beacon: collect_catalogue failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        return self::$collected;
    }

    /**
     * One metric by id, or null.
     *
     * @param string $id Metric id.
     * @return metric|null
     */
    public static function metric(string $id): ?metric {
        return self::metrics()[$id] ?? null;
    }

    /**
     * One report by id, or null.
     *
     * @param string $id Report id.
     * @return report|null
     */
    public static function report(string $id): ?report {
        return self::reports()[$id] ?? null;
    }

    /** @var report[]|null Personal (learner self-view) reports. */
    private static ?array $personal = null;

    /**
     * The learner self-view reports. Every query is hard-bound to the CURRENT
     * user ($USER->id) inside the closure, so a learner can only ever see their
     * own data — there is no user parameter a learner could tamper with.
     *
     * @return report[]
     */
    public static function personal_reports(): array {
        if (self::$personal !== null) {
            return self::$personal;
        }
        $defs = [];

        $defs[] = [
            'id' => 'my_courses', 'family' => 'progress', 'icon' => 'play', 'grain' => 'course',
            'columns' => [['course', 'col_course', 'text'], ['progress', 'col_progress', 'number'],
                          ['status', 'col_status', 'status'], ['last', 'col_lastaccess', 'text']],
            'run' => function ($DB, $q, $limit) {
                global $USER;
                $now = time();
                $sql = "SELECT c.id, c.fullname AS course,
                               COALESCE(d.cnt,0) AS done, COALESCE(t.cnt,0) AS total,
                               cc.timecompleted, la.timeaccess
                          FROM {user_enrolments} ue
                          JOIN {enrol} e ON e.id = ue.enrolid
                          JOIN {course} c ON c.id = e.courseid
                     LEFT JOIN {course_completions} cc ON cc.userid = ue.userid AND cc.course = c.id
                     LEFT JOIN {user_lastaccess} la ON la.userid = ue.userid AND la.courseid = c.id
                     LEFT JOIN (SELECT cmc.userid, cm.course AS courseid, COUNT(*) AS cnt
                                  FROM {course_modules_completion} cmc
                                  JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid AND cm.deletioninprogress = 0
                                 WHERE cmc.completionstate IN (1,2,3)
                              GROUP BY cmc.userid, cm.course) d ON d.userid = ue.userid AND d.courseid = c.id
                     LEFT JOIN (SELECT course, COUNT(*) AS cnt FROM {course_modules}
                                 WHERE completion > 0 AND deletioninprogress = 0 GROUP BY course) t ON t.course = c.id
                         WHERE ue.userid = :me AND ue.status = 0 AND e.status = 0
                           AND (ue.timeend = 0 OR ue.timeend > :now)
                      ORDER BY c.fullname";
                $recs = $DB->get_records_sql($sql, ['me' => $USER->id, 'now' => $now], 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $total = (int) $r->total;
                    $pct = $total ? (int) round(100 * (int)$r->done / $total) : 0;
                    if (!empty($r->timecompleted)) {
                        $st = cell::status(get_string('status_complete', 'local_beacon'), 'g');
                    } else if ($pct > 0) {
                        $st = cell::status(get_string('status_inprogress', 'local_beacon'), 'w');
                    } else {
                        $st = cell::status(get_string('status_neveropened', 'local_beacon'), 'b');
                    }
                    $prog = cell::number($pct, $pct . '%');
                    $prog['badge'] = $pct >= 100 ? 'g' : ($pct > 0 ? 'w' : 'b');
                    $prog['isstatus'] = true;
                    $rows[] = [cell::text(self::plain($r->course)), $prog, $st, cell::when($r->timeaccess)];
                }
                return [$rows, count($rows)];
            },
        ];

        $defs[] = [
            'id' => 'my_completions', 'family' => 'progress', 'icon' => 'flag', 'grain' => 'course',
            'columns' => [['course', 'col_course', 'text'], ['completed', 'col_completed', 'date']],
            'run' => function ($DB, $q, $limit) {
                global $USER;
                $sql = "SELECT cc.id, c.fullname AS course, cc.timecompleted
                          FROM {course_completions} cc
                          JOIN {course} c ON c.id = cc.course
                         WHERE cc.userid = :me AND cc.timecompleted IS NOT NULL
                      ORDER BY cc.timecompleted DESC";
                $recs = $DB->get_records_sql($sql, ['me' => $USER->id], 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::plain($r->course)), cell::when($r->timecompleted)];
                }
                return [$rows, count($rows)];
            },
        ];

        $defs[] = [
            'id' => 'my_grades', 'family' => 'assessment', 'icon' => 'doc', 'grain' => 'course',
            'columns' => [['course', 'col_course', 'text'], ['grade', 'col_grade', 'text']],
            'run' => function ($DB, $q, $limit) {
                global $USER;
                $sql = "SELECT gg.id, c.fullname AS course,
                               (100.0 * gg.finalgrade / NULLIF(gg.rawgrademax,0)) AS pct
                          FROM {grade_grades} gg
                          JOIN {grade_items} gi ON gi.id = gg.itemid AND gi.itemtype = 'course'
                          JOIN {course} c ON c.id = gi.courseid
                         WHERE gg.userid = :me AND gg.finalgrade IS NOT NULL AND gg.hidden = 0
                      ORDER BY c.fullname";
                $recs = $DB->get_records_sql($sql, ['me' => $USER->id], 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $pct = $r->pct === null ? '—' : round($r->pct, 1) . '%';
                    $badge = $r->pct === null ? null : ($r->pct >= 50 ? 'g' : 'b');
                    $rows[] = [cell::text(self::plain($r->course)),
                               $badge ? cell::status($pct, $badge) : cell::text($pct)];
                }
                return [$rows, count($rows)];
            },
        ];

        $defs[] = [
            'id' => 'my_certificates', 'family' => 'compliance', 'icon' => 'cert', 'grain' => 'certificate',
            'requirestable' => 'tool_certificate_issues',
            'columns' => [['cert', 'col_certificate', 'text'], ['issued', 'col_issued', 'date'],
                          ['expires', 'col_expires', 'text'], ['status', 'col_status', 'status']],
            'run' => function ($DB, $q, $limit) {
                global $USER;
                $now = time();
                $soon = $now + 30 * DAYSECS;
                $sql = "SELECT ci.id, t.name AS template, ci.timecreated, ci.expires
                          FROM {tool_certificate_issues} ci
                     LEFT JOIN {tool_certificate_templates} t ON t.id = ci.templateid
                         WHERE ci.userid = :me
                      ORDER BY ci.timecreated DESC";
                $recs = $DB->get_records_sql($sql, ['me' => $USER->id], 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    if (!$r->expires) {
                        $st = cell::status(get_string('cert_current', 'local_beacon'), 'g');
                    } else if ($r->expires <= $now) {
                        $st = cell::status(get_string('cert_lapsed', 'local_beacon'), 'b');
                    } else if ($r->expires <= $soon) {
                        $st = cell::status(get_string('cert_expiring', 'local_beacon'), 'w');
                    } else {
                        $st = cell::status(get_string('cert_current', 'local_beacon'), 'g');
                    }
                    $expiry = $r->expires
                        ? userdate($r->expires, get_string('strftimedate', 'langconfig'))
                        : get_string('cert_noexpiry', 'local_beacon');
                    $rows[] = [cell::text($r->template ?: '—'), cell::when($r->timecreated),
                               cell::text($expiry), $st];
                }
                return [$rows, count($rows)];
            },
        ];

        $defs[] = [
            'id' => 'my_badges', 'family' => 'engagement', 'icon' => 'star', 'grain' => 'badge',
            'requirestable' => 'badge_issued',
            'columns' => [['badge', 'col_badge', 'text'], ['issued', 'col_issued', 'date']],
            'run' => function ($DB, $q, $limit) {
                global $USER;
                $sql = "SELECT bi.id, b.name AS badge, bi.dateissued
                          FROM {badge_issued} bi
                          JOIN {badge} b ON b.id = bi.badgeid
                         WHERE bi.userid = :me
                      ORDER BY bi.dateissued DESC";
                $recs = $DB->get_records_sql($sql, ['me' => $USER->id], 0, $limit);
                $rows = [];
                foreach ($recs as $r) {
                    $rows[] = [cell::text(self::plain($r->badge)), cell::when($r->dateissued)];
                }
                return [$rows, count($rows)];
            },
        ];

        self::$personal = [];
        foreach ($defs as $d) {
            $d['filters'] = [];
            $d['personal'] = true;
            self::$personal[$d['id']] = new report($d);
        }
        return self::$personal;
    }

    /**
     * One personal report by id, or null.
     *
     * @param string $id Report id.
     * @return report|null
     */
    public static function personal_report(string $id): ?report {
        return self::personal_reports()[$id] ?? null;
    }

    /**
     * Headline tiles for the current learner's self-view (their own figures).
     *
     * @return array<int,array{label:string,value:string}>
     */
    public static function personal_stats(): array {
        global $DB, $USER;
        $now = time();
        $me = ['me' => $USER->id];

        $enrolled = (int) $DB->count_records_sql(
            "SELECT COUNT(DISTINCT e.courseid) FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE ue.userid = :me AND ue.status = 0 AND e.status = 0
                AND (ue.timeend = 0 OR ue.timeend > :now)",
            $me + ['now' => $now]
        );
        $completed = (int) $DB->count_records_select(
            'course_completions',
            'userid = :me AND timecompleted IS NOT NULL',
            $me
        );
        $inprogress = max(0, $enrolled - $completed);
        $avg = $DB->get_field_sql(
            "SELECT AVG(100.0 * gg.finalgrade / NULLIF(gg.rawgrademax,0))
               FROM {grade_grades} gg
               JOIN {grade_items} gi ON gi.id = gg.itemid AND gi.itemtype = 'course'
              WHERE gg.userid = :me AND gg.finalgrade IS NOT NULL AND gg.hidden = 0",
            $me
        );

        return [
            ['label' => get_string('my_enrolled', 'local_beacon'), 'value' => number_format($enrolled)],
            ['label' => get_string('my_completed', 'local_beacon'), 'value' => number_format($completed)],
            ['label' => get_string('my_inprogress', 'local_beacon'), 'value' => number_format($inprogress)],
            ['label' => get_string('my_avggrade', 'local_beacon'),
             'value' => ($avg === null || $avg === false) ? '—' : round($avg) . '%'],
        ];
    }
}
