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
 * YouTube engagement and YouTube videos reports.
 *
 * @package    local_beacon
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_beacon;

use local_beacon\local\catalogue;
use local_beacon\local\filterset;

/**
 * YouTube report tests. When the YouTube Engagement Tracker is not installed
 * (as on CI), its views table is created as a temporary table for the test.
 *
 * @covers \local_beacon\local\catalogue
 * @covers \local_beacon\local\filterset
 */
final class youtube_engagement_test extends \advanced_testcase {
    /** @var bool Whether this test created the table. */
    private $temp = false;

    /** @var \stdClass[] Courses keyed a, b. */
    private $c = [];

    /**
     * Make sure the tracker's table exists.
     */
    protected function setUp(): void {
        parent::setUp();
        global $DB;
        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('local_youtube_tracker_views')) {
            $t = new \xmldb_table('local_youtube_tracker_views');
            $t->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            foreach (
                ['userid', 'contextid', 'courseid', 'cmid', 'duration', 'watchedseconds', 'percentwatched',
                    'maxposition', 'sessions', 'timecreated', 'timemodified'] as $f
            ) {
                $t->add_field($f, XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            }
            $t->add_field('videoid', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL);
            $t->add_field('title', XMLDB_TYPE_CHAR, '255');
            $t->add_field('coverage', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL);
            $t->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $dbman->create_temp_table($t);
            $this->temp = true;
        }
    }

    /**
     * Drop the temporary table.
     */
    protected function tearDown(): void {
        global $DB;
        if ($this->temp) {
            $DB->get_manager()->drop_table(new \xmldb_table('local_youtube_tracker_views'));
        }
        parent::tearDown();
    }

    /**
     * Insert one view row.
     *
     * @param \stdClass $user Learner.
     * @param \stdClass $course Course.
     * @param string $videoid Video.
     * @param array $f Fields.
     */
    private function view(\stdClass $user, \stdClass $course, string $videoid, array $f): void {
        global $DB;
        $DB->insert_record('local_youtube_tracker_views', (object) ($f + [
            'userid' => $user->id, 'contextid' => \context_course::instance($course->id)->id,
            'courseid' => $course->id, 'cmid' => 0, 'videoid' => $videoid, 'title' => '', 'duration' => 300,
            'watchedseconds' => 60, 'coverage' => str_repeat('0', 100), 'percentwatched' => 20, 'maxposition' => 20,
            'sessions' => 1,
            'timecreated' => time() - 3600, 'timemodified' => time() - 60,
        ]));
    }

    /**
     * Two courses, four learners (one deleted), two videos; Ann watches video A on
     * two pages of course a.
     */
    private function seed(): void {
        $gen = $this->getDataGenerator();
        $this->setAdminUser();
        $this->c['a'] = $gen->create_course(['fullname' => 'Research methods']);
        $this->c['b'] = $gen->create_course(['fullname' => 'Ethics']);
        $page = $gen->create_module('page', ['course' => $this->c['a']->id, 'name' => 'Week 1 lecture']);
        $u = [];
        foreach (['ann', 'bob', 'cat', 'eve'] as $k) {
            $u[$k] = $gen->create_user(['firstname' => ucfirst($k), 'lastname' => 'Learner', 'email' => "$k@example.com"]);
        }
        $this->view($u['ann'], $this->c['a'], 'aaaaaaaaaaa', ['title' => 'Planning your thesis', 'percentwatched' => 95,
            'watchedseconds' => 300, 'sessions' => 2, 'cmid' => $page->cmid,
            'contextid' => \context_module::instance($page->cmid)->id]);
        $this->view($u['ann'], $this->c['a'], 'aaaaaaaaaaa', ['percentwatched' => 40, 'watchedseconds' => 120]);
        $this->view($u['bob'], $this->c['a'], 'aaaaaaaaaaa', ['percentwatched' => 60, 'watchedseconds' => 180]);
        $this->view($u['cat'], $this->c['b'], 'bbbbbbbbbbb', ['percentwatched' => 10, 'watchedseconds' => 30,
            'timemodified' => make_timestamp(2025, 6, 1)]);
        $this->view($u['eve'], $this->c['b'], 'bbbbbbbbbbb', ['percentwatched' => 100]);
        delete_user($u['eve']);
    }

    /**
     * Run a report.
     *
     * @param string $id Report id.
     * @param array $params Filter params.
     * @return array Rows.
     */
    private function run_report(string $id, array $params = []): array {
        $res = catalogue::report($id)->run(filterset::from_params(\context_system::instance(), $params), 100);
        $this->assertFalse($res['error']);
        return $res['rows'];
    }

    /**
     * One row per learner per page per video, with page, video, watched and minutes.
     */
    public function test_engagement_rows(): void {
        $this->resetAfterTest();
        $this->seed();
        $rows = $this->run_report('youtube_engagement');
        $this->assertCount(4, $rows); // Eve is deleted.

        $byname = [];
        foreach ($rows as $r) {
            $byname[$r[0]['v'] . ' / ' . $r[3]['v']] = $r;
        }
        $lecture = $byname['Ann Learner / Week 1 lecture'];
        $this->assertSame('Research methods', $lecture[2]['v']);
        $this->assertSame('Planning your thesis', $lecture[4]['v']);
        $this->assertSame('https://www.youtube.com/watch?v=aaaaaaaaaaa', $lecture[4]['url']);
        $this->assertSame(['95%', 'g'], [$lecture[5]['v'], $lecture[5]['badge']]);
        $this->assertSame('5', $lecture[6]['v']);
        $this->assertSame('2', $lecture[7]['v']);

        $coursepage = $byname['Ann Learner / Course page'];
        $this->assertSame('aaaaaaaaaaa', $coursepage[4]['v']); // No title recorded: the ID shows.
        $this->assertSame(['40%', 'b'], [$coursepage[5]['v'], $coursepage[5]['badge']]);
        $this->assertSame(['60%', 'w'], [$byname['Bob Learner / Course page'][5]['v'],
            $byname['Bob Learner / Course page'][5]['badge']]);
    }

    /**
     * Watched, course and date filters.
     */
    public function test_engagement_filters(): void {
        $this->resetAfterTest();
        $this->seed();
        $names = fn(array $rows) => array_map(fn($r) => $r[0]['v'] . ' ' . $r[5]['v'], $rows);

        $this->assertSame(['Ann Learner 95%'], $names($this->run_report('youtube_engagement', ['f_ytwatched' => ['most']])));
        $this->assertSame(['Bob Learner 60%'], $names($this->run_report('youtube_engagement', ['f_ytwatched' => ['some']])));
        $little = $names($this->run_report('youtube_engagement', ['f_ytwatched' => ['little']]));
        sort($little);
        $this->assertSame(['Ann Learner 40%', 'Cat Learner 10%'], $little);

        $this->assertCount(1, $this->run_report('youtube_engagement', ['f_course' => [$this->c['b']->id]]));
        $this->assertCount(3, $this->run_report('youtube_engagement', ['f_preset' => '30']));
    }

    /**
     * Per-video summary: a learner on two pages counts once, with their best figure.
     */
    public function test_videos_summary(): void {
        $this->resetAfterTest();
        $this->seed();
        $rows = $this->run_report('youtube_videos');
        $this->assertCount(2, $rows);
        $a = $rows[0];
        $this->assertSame('Planning your thesis', $a[0]['v']);
        $this->assertSame('Research methods', $a[1]['v']);
        $this->assertSame('2', $a[2]['v']); // Ann and Bob.
        $this->assertSame('1', $a[3]['v']); // Ann's best is 95%.
        $this->assertSame('78%', $a[4]['v']); // Average of 95 and 60, rounded.
        $this->assertSame('10', $a[5]['v']); // 300 + 120 + 180 seconds.

        $b = $rows[1];
        $this->assertSame(['bbbbbbbbbbb', '1', '0', '10%'], [$b[0]['v'], $b[2]['v'], $b[3]['v'], $b[4]['v']]);
    }
}
