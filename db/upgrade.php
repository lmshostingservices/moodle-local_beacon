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
 * Upgrade steps.
 *
 * @package    local_beacon
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade the plugin.
 *
 * @param int $oldversion The version we are upgrading from.
 * @return bool
 */
function xmldb_local_beacon_upgrade(int $oldversion): bool {
    global $DB, $CFG;
    $dbman = $DB->get_manager();

    // 1.0.0 is a complete rebuild. The 0.2.x generation shipped a recipe/report
    // builder with its own tables; this release replaces that model entirely.
    // Retire the obsolete tables and install the two this version needs.
    if ($oldversion < 2026073001) {
        $obsolete = [
            'local_beacon_report', 'local_beacon_view', 'local_beacon_element',
            'local_beacon_element_role', 'local_beacon_schedule', 'local_beacon_recipient',
            'local_beacon_stat_cache', 'local_beacon_run', 'local_beacon_threshold',
            'local_beacon_recipe',
        ];
        foreach ($obsolete as $tablename) {
            $table = new xmldb_table($tablename);
            if ($dbman->table_exists($table)) {
                $dbman->drop_table($table);
            }
        }

        // Create the current tables if a prior install did not have them.
        $xmlfile = $CFG->dirroot . '/local/beacon/db/install.xml';
        foreach (['local_beacon_request', 'local_beacon_snapshot'] as $tablename) {
            if (!$dbman->table_exists(new xmldb_table($tablename))) {
                $dbman->install_one_table_from_xmldb_file($xmlfile, $tablename);
            }
        }

        upgrade_plugin_savepoint(true, 2026073001, 'local', 'beacon');
    }

    // 1.1.0 — performance: precomputed metric cache so the library never
    // computes on page load.
    if ($oldversion < 2026073002) {
        if (!$dbman->table_exists(new xmldb_table('local_beacon_metric_cache'))) {
            $dbman->install_one_table_from_xmldb_file(
                $CFG->dirroot . '/local/beacon/db/install.xml',
                'local_beacon_metric_cache'
            );
        }
        upgrade_plugin_savepoint(true, 2026073002, 'local', 'beacon');
    }

    // 1.1.2 — all 26 reports (and every stat/KPI) are now on by default. Enable
    // the full set on existing sites so nothing curated at install stays hidden;
    // admins can still untick any of them under "Choose what shows".
    if ($oldversion < 2026073004) {
        $stats = [];
        $kpis = [];
        foreach (\local_beacon\local\catalogue::metrics() as $m) {
            if ($m->kind === 'kpi') {
                $kpis[] = $m->id;
            } else {
                $stats[] = $m->id;
            }
        }
        $reports = [];
        foreach (\local_beacon\local\catalogue::reports() as $r) {
            $reports[] = $r->id;
        }
        set_config('enabledstats', implode(',', $stats), 'local_beacon');
        set_config('enabledkpis', implode(',', $kpis), 'local_beacon');
        set_config('enabledreports', implode(',', $reports), 'local_beacon');

        upgrade_plugin_savepoint(true, 2026073004, 'local', 'beacon');
    }

    // 1.5.0 — Saved views and scheduled email delivery each get a table.
    if ($oldversion < 2026073008) {
        $xmlfile = $CFG->dirroot . '/local/beacon/db/install.xml';
        foreach (['local_beacon_savedview', 'local_beacon_delivery'] as $tablename) {
            if (!$dbman->table_exists(new xmldb_table($tablename))) {
                $dbman->install_one_table_from_xmldb_file($xmlfile, $tablename);
            }
        }
        upgrade_plugin_savepoint(true, 2026073008, 'local', 'beacon');
    }

    if ($oldversion < 2026073111) {
        // Version 1.6.2: Maintenance version bump. No DB schema changes.
        upgrade_plugin_savepoint(true, 2026073111, 'local', 'beacon');
    }

    if ($oldversion < 2026073112) {
        // Version 1.6.3: setup.php renamed to configure.php to bypass host firewall block.
        // No DB schema changes.
        upgrade_plugin_savepoint(true, 2026073112, 'local', 'beacon');
    }

    if ($oldversion < 2026073113) {
        // Version 1.6.4: Version bump to force Moodle upgrade detection after v1.6.3
        // savepoint was missed on sites where 2026073112 was already recorded.
        // No DB schema changes.
        upgrade_plugin_savepoint(true, 2026073113, 'local', 'beacon');
    }

    if ($oldversion < 2026073114) {
        // Version 1.6.5: Plugin-wide hover / selected-state contrast firewall.
        // No DB schema changes.
        upgrade_plugin_savepoint(true, 2026073114, 'local', 'beacon');
    }

    if ($oldversion < 2026091700) {
        // Version 1.8.0: new Funding participation evidence report, stat card and KPI.
        // Enable them on existing sites (fresh installs get them from each item's
        // defaulton flag). Only append when the set has already been configured.
        $additions = [
            'enabledreports' => ['funding_participation', 'course_access'],
            'enabledstats' => ['fp_active_learners'],
            'enabledkpis' => ['fp_participation_rate'],
        ];
        foreach ($additions as $key => $newids) {
            $cur = get_config('local_beacon', $key);
            if ($cur === false || $cur === '') {
                continue;
            }
            foreach ($newids as $newid) {
                if (strpos(',' . $cur . ',', ',' . $newid . ',') === false) {
                    $cur .= ',' . $newid;
                }
            }
            set_config($key, $cur, 'local_beacon');
        }
        upgrade_plugin_savepoint(true, 2026091700, 'local', 'beacon');
    }

    if ($oldversion < 2026092200) {
        // Version 1.8.2: trainer-scoped My marking queue report. Enable on existing sites.
        $cur = get_config('local_beacon', 'enabledreports');
        if ($cur !== false && $cur !== '' && strpos(',' . $cur . ',', ',my_marking_queue,') === false) {
            set_config('enabledreports', $cur . ',my_marking_queue', 'local_beacon');
        }
        upgrade_plugin_savepoint(true, 2026092200, 'local', 'beacon');
    }

    if ($oldversion < 2026092201) {
        // Version 1.8.3: per-trainer marking-queue count cache, feeding the
        // dashboard badge and the daily digest. Create the table if absent.
        if (!$dbman->table_exists(new xmldb_table('local_beacon_marking'))) {
            $dbman->install_one_table_from_xmldb_file(
                $CFG->dirroot . '/local/beacon/db/install.xml',
                'local_beacon_marking'
            );
        }
        // Turn the daily digest on by default on upgrading sites, unless the
        // admin has already made a choice.
        if (get_config('local_beacon', 'markingdigest') === false) {
            set_config('markingdigest', 1, 'local_beacon');
        }
        upgrade_plugin_savepoint(true, 2026092201, 'local', 'beacon');
    }

    if ($oldversion < 2026092202) {
        // Version 1.8.4: marking-queue stat card and KPI. Enable them on existing
        // sites (fresh installs get them from each item's defaulton flag). Only
        // append when the set has already been configured.
        $additions = [
            'enabledstats' => ['marking_backlog_days'],
            'enabledkpis' => ['marking_timeliness'],
        ];
        foreach ($additions as $key => $newids) {
            $cur = get_config('local_beacon', $key);
            if ($cur === false || $cur === '') {
                continue;
            }
            foreach ($newids as $newid) {
                if (strpos(',' . $cur . ',', ',' . $newid . ',') === false) {
                    $cur .= ',' . $newid;
                }
            }
            set_config($key, $cur, 'local_beacon');
        }
        upgrade_plugin_savepoint(true, 2026092202, 'local', 'beacon');
    }

    if ($oldversion < 2026092203) {
        // Version 1.8.5: the dashboard marking badge was removed (sites link from
        // their own quick-links dashboard instead). Clean up its orphaned setting.
        unset_config('showmarkingbadge', 'local_beacon');
        upgrade_plugin_savepoint(true, 2026092203, 'local', 'beacon');
    }

    if ($oldversion < 2026092207) {
        // Version 1.9.0: durable per-activity participation table, harvested from
        // the standard log so participation evidence survives log purging.
        if (!$dbman->table_exists(new xmldb_table('local_beacon_participation'))) {
            $dbman->install_one_table_from_xmldb_file(
                $CFG->dirroot . '/local/beacon/db/install.xml',
                'local_beacon_participation'
            );
        }
        // The student_activity report is a hidden drill-down (opened from the
        // Funding participation Activities count), so it is deliberately NOT added
        // to the enabled-reports list — it should not appear as a card.
        upgrade_plugin_savepoint(true, 2026092207, 'local', 'beacon');
    }

    if ($oldversion < 2026092215) {
        // Version 1.9.8: on sites that already have the durable participation
        // table but have never run the hourly harvest, the Activities counts and
        // the Student activity drill-down read as empty until that task first
        // fires (up to an hour away). Queue a one-off background backfill now so
        // the evidence appears at the very next cron pass instead.
        if ($dbman->table_exists(new xmldb_table('local_beacon_participation'))) {
            \core\task\manager::queue_adhoc_task(new \local_beacon\task\backfill_participation());
        }
        upgrade_plugin_savepoint(true, 2026092215, 'local', 'beacon');
    }

    if ($oldversion < 2026092216) {
        // Version 1.9.9: presentation-only fix so report table cells that carry a
        // deep link (the Activities drill-down, and the marking-queue links)
        // render as hyperlinks again. No schema change.
        upgrade_plugin_savepoint(true, 2026092216, 'local', 'beacon');
    }

    if ($oldversion < 2026092217) {
        // Version 1.10.0: the Teacher / Non-Editing Teacher filter is now offered
        // on every learner-in-course report (not just the marking queues), so an
        // admin can narrow any of them to the learners a chosen teacher is
        // responsible for. Query-level only; no schema change.
        upgrade_plugin_savepoint(true, 2026092217, 'local', 'beacon');
    }

    if ($oldversion < 2026092218) {
        // Version 1.11.0: teacher scoping now reads admin-configurable roles from
        // the site (custom roles supported), and a group-level teacher sees the
        // whole course when the course has no groups. The new local/beacon:viewall
        // capability is installed automatically by core on this version bump; no
        // schema change here.
        upgrade_plugin_savepoint(true, 2026092218, 'local', 'beacon');
    }

    if ($oldversion < 2026092219) {
        // Version 2.0.0: add the missing language string for the
        // local/beacon:viewall capability (required for the Moodle plugin
        // directory's automated validation). No schema change.
        upgrade_plugin_savepoint(true, 2026092219, 'local', 'beacon');
    }

    if ($oldversion < 2026092220) {
        // Version 2.1.0: non-admin teachers are now automatically row-scoped to
        // their own learners on every report (and export), with a visible scope
        // banner; site-wide reports are hidden from and blocked for them; the
        // Group filter pre-ticks their groups with select-all/clear-all; and the
        // per-learner drill-down names the student and course on screen and in the
        // CSV/PDF. Behaviour only; no schema change.
        upgrade_plugin_savepoint(true, 2026092220, 'local', 'beacon');
    }

    if ($oldversion < 2026092221) {
        // Version 2.2.0: maintenance build for the plugin-directory re-validation
        // (standardised a few Mustache sections to nested form). No schema change.
        upgrade_plugin_savepoint(true, 2026092221, 'local', 'beacon');
    }

    if ($oldversion < 2026092222) {
        // Version 2.3.0: permissions hardening across all reports — the marking
        // queues now use the configurable teacher roles (fixing custom-role sites);
        // the result-cache key varies by viewer scope (no cross-viewer bleed);
        // site-wide stat/KPI cards and non-scopeable reports are hidden from and
        // blocked for teachers on screen, by URL and in exports; and scheduled
        // email deliveries reproduce their owner's own scope. Behaviour only; no
        // schema change.
        upgrade_plugin_savepoint(true, 2026092222, 'local', 'beacon');
    }

    if ($oldversion < 2026102604) {
        // Version 2.8.4: switch on the Low-annotation PDF submissions report
        // (added in 2.8.0) on existing sites. Every site has a saved report
        // selection from install, so a new report stays hidden unless appended.
        $cur = get_config('local_beacon', 'enabledreports');
        if ($cur !== false && $cur !== '' && strpos(',' . $cur . ',', ',low_annotation,') === false) {
            set_config('enabledreports', $cur . ',low_annotation', 'local_beacon');
        }
        \cache::make('local_beacon', 'reports')->purge();
        upgrade_plugin_savepoint(true, 2026102604, 'local', 'beacon');
    }

    if ($oldversion < 2026111800) {
        // Version 2.15.0: switch on the new Student feedback report, and the Activity
        // completion — by activity report (added earlier but never appended), on existing
        // sites. Every site saves its report selection at install, so a report added later
        // stays hidden unless it is appended here.
        $cur = get_config('local_beacon', 'enabledreports');
        if ($cur !== false && $cur !== '') {
            foreach (['activity_completion_detail', 'student_feedback'] as $rid) {
                if (strpos(',' . $cur . ',', ',' . $rid . ',') === false) {
                    $cur .= ',' . $rid;
                }
            }
            set_config('enabledreports', $cur, 'local_beacon');
        }
        \cache::make('local_beacon', 'reports')->purge();
        upgrade_plugin_savepoint(true, 2026111800, 'local', 'beacon');
    }

    if ($oldversion < 2026112400) {
        // Version 2.16.0: switch on the new Marking activity and Marked assessments
        // reports on existing sites (every site saves its report selection at install,
        // so a report added later stays hidden unless it is appended here).
        $cur = get_config('local_beacon', 'enabledreports');
        if ($cur !== false && $cur !== '') {
            foreach (['marking_activity', 'marked_assessments'] as $rid) {
                if (strpos(',' . $cur . ',', ',' . $rid . ',') === false) {
                    $cur .= ',' . $rid;
                }
            }
            set_config('enabledreports', $cur, 'local_beacon');
        }
        \cache::make('local_beacon', 'reports')->purge();
        upgrade_plugin_savepoint(true, 2026112400, 'local', 'beacon');
    }

    if ($oldversion < 2026113000) {
        // Version 2.17.0: switch on the new Unit results report on existing sites
        // (every site saves its report selection at install, so a report added later
        // stays hidden unless it is appended here).
        $cur = get_config('local_beacon', 'enabledreports');
        if ($cur !== false && $cur !== '' && strpos(',' . $cur . ',', ',unit_results,') === false) {
            set_config('enabledreports', $cur . ',unit_results', 'local_beacon');
        }
        \cache::make('local_beacon', 'reports')->purge();
        upgrade_plugin_savepoint(true, 2026113000, 'local', 'beacon');
    }

    if ($oldversion < 2026113001) {
        // Version 2.17.1: switch on the new Course total check report on existing sites.
        $cur = get_config('local_beacon', 'enabledreports');
        if ($cur !== false && $cur !== '' && strpos(',' . $cur . ',', ',coursetotal_check,') === false) {
            set_config('enabledreports', $cur . ',coursetotal_check', 'local_beacon');
        }
        \cache::make('local_beacon', 'reports')->purge();
        upgrade_plugin_savepoint(true, 2026113001, 'local', 'beacon');
    }

    if ($oldversion < 2026113002) {
        // Version 2.18.0: switch on the new Recertification status report on existing
        // sites. It only shows on sites that have Course Recertification
        // (local_recertify) installed.
        $cur = get_config('local_beacon', 'enabledreports');
        if ($cur !== false && $cur !== '' && strpos(',' . $cur . ',', ',recert_status,') === false) {
            set_config('enabledreports', $cur . ',recert_status', 'local_beacon');
        }
        \cache::make('local_beacon', 'reports')->purge();
        upgrade_plugin_savepoint(true, 2026113002, 'local', 'beacon');
    }

    if ($oldversion < 2026120300) {
        // Version 2.19.0: switch on the new Digital badges (Credly) report on existing
        // sites. It only shows on sites that have Credly Badges (local_credly) installed.
        $cur = get_config('local_beacon', 'enabledreports');
        if ($cur !== false && $cur !== '' && strpos(',' . $cur . ',', ',credly_badges,') === false) {
            set_config('enabledreports', $cur . ',credly_badges', 'local_beacon');
        }
        \cache::make('local_beacon', 'reports')->purge();

        // Before 2.19.0, day keys written on the 1st-9th of a month lost the day's
        // leading zero (userdate() strips it by default), e.g. 3 Dec 2026 became
        // 2026123 instead of 20261203. Convert those 7-digit keys to YYYYMMDD. The
        // month is always two digits, so the last digit is the day.
        $fix = function (int $k): int {
            return intdiv($k, 10) * 100 + ($k % 10);
        };
        $rs = $DB->get_recordset_select(
            'local_beacon_snapshot',
            'daykey > 0 AND daykey < 10000000',
            null,
            '',
            'id, metric, contextid, daykey'
        );
        foreach ($rs as $r) {
            $new = $fix((int) $r->daykey);
            if (
                $DB->record_exists(
                    'local_beacon_snapshot',
                    ['metric' => $r->metric, 'contextid' => $r->contextid, 'daykey' => $new]
                )
            ) {
                $DB->delete_records('local_beacon_snapshot', ['id' => $r->id]);
            } else {
                $DB->set_field('local_beacon_snapshot', 'daykey', $new, ['id' => $r->id]);
            }
        }
        $rs->close();
        $rs = $DB->get_recordset_select(
            'local_beacon_marking',
            'lastnotified > 0 AND lastnotified < 10000000',
            null,
            '',
            'id, lastnotified'
        );
        foreach ($rs as $r) {
            $DB->set_field('local_beacon_marking', 'lastnotified', $fix((int) $r->lastnotified), ['id' => $r->id]);
        }
        $rs->close();
        upgrade_plugin_savepoint(true, 2026120300, 'local', 'beacon');
    }

    if ($oldversion < 2026121100) {
        // Version 2.20.1: switch on the SCORM and YouTube reports added in 2.20.0 on
        // sites that saved their own report list (2.20.0 left them unticked there).
        // The YouTube reports only show on sites with the YouTube Engagement Tracker.
        \local_beacon\local\config::switch_on_reports([
            'scorm_activity',
            'scorm_attempt_detail',
            'scorm_interactions',
            'youtube_engagement',
            'youtube_videos',
        ]);
        \cache::make('local_beacon', 'reports')->purge();
        upgrade_plugin_savepoint(true, 2026121100, 'local', 'beacon');
    }

    if ($oldversion < 2026121401) {
        // Version 2.21.0: switch on the new BBB class engagement report on sites
        // that saved their own report list.
        \local_beacon\local\config::switch_on_reports(['bbb_engagement']);
        \cache::make('local_beacon', 'reports')->purge();
        upgrade_plugin_savepoint(true, 2026121401, 'local', 'beacon');
    }

    return true;
}
