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
 * BBB class engagement report.
 *
 * @package    local_beacon
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_beacon;

use local_beacon\local\catalogue;
use local_beacon\local\filterset;

/**
 * BBB class engagement tests. Summary log rows are written the way
 * mod_bigbluebuttonbn writes them after a class (no BigBlueButton server needed).
 *
 * @covers \local_beacon\local\catalogue
 */
final class bbb_engagement_test extends \advanced_testcase {
    /** @var \stdClass Teacher of course one. */
    private $teacher;

    /** @var \stdClass[] Courses keyed a, b. */
    private $c = [];

    /** @var \stdClass[] Activities keyed a, b. */
    private $bbb = [];

    /** @var int Class start (seconds) used for the seeded class. */
    private $classstart = 0;

    /**
     * Write one Summary row: one person in one class.
     *
     * @param \stdClass $bbb Activity.
     * @param \stdClass $user Person.
     * @param string $startms Class start in milliseconds.
     * @param array $data Attendee data (BigBlueButton names).
     * @param int $timecreated When Moodle received it.
     */
    private function summary(\stdClass $bbb, \stdClass $user, string $startms, array $data, int $timecreated): void {
        global $DB;
        $DB->insert_record('bigbluebuttonbn_logs', (object) [
            'courseid' => $bbb->course, 'bigbluebuttonbnid' => $bbb->id, 'userid' => $user->id,
            'timecreated' => $timecreated, 'meetingid' => $bbb->meetingid . '-' . $bbb->course . '-' . $bbb->id,
            'log' => 'Summary',
            'meta' => json_encode(['recordid' => sha1('m' . $bbb->id) . '-' . $startms, 'data' => $data + [
                'ext_user_id' => (string) $user->id, 'name' => fullname($user), 'moderator' => false,
                'joins' => [], 'leaves' => [], 'duration' => 0, 'engagement' => [],
            ]]),
        ]);
    }

    /**
     * Two courses, one BigBlueButton activity each; Ann and the teacher in class one,
     * Cat in class two (an older server with fewer counters), a deleted learner, and
     * a Join row that must not be counted.
     */
    private function seed(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $this->setAdminUser();
        $this->c['a'] = $gen->create_course(['fullname' => 'Food safety & hygiene']);
        $this->c['b'] = $gen->create_course(['fullname' => 'Leadership']);
        $this->bbb['a'] = $gen->create_module('bigbluebuttonbn', ['course' => $this->c['a']->id, 'name' => 'Week 1 live']);
        $this->bbb['b'] = $gen->create_module('bigbluebuttonbn', ['course' => $this->c['b']->id, 'name' => 'Webinar']);
        $u = [];
        foreach (['ann' => 'a', 'cat' => 'b', 'dan' => 'a'] as $k => $ck) {
            $u[$k] = $gen->create_user(['firstname' => ucfirst($k), 'lastname' => 'Learner', 'email' => "$k@example.com"]);
            $gen->enrol_user($u[$k]->id, $this->c[$ck]->id, 'student');
        }
        $this->teacher = $gen->create_user(['firstname' => 'Tess', 'lastname' => 'Trainer']);
        $gen->enrol_user($this->teacher->id, $this->c['a']->id, 'editingteacher');
        $gen->enrol_user($gen->create_user()->id, $this->c['b']->id, 'editingteacher');

        $now = time();
        $this->classstart = $now - 7200;
        $start = (string) ($this->classstart * 1000 + 123);
        $this->summary($this->bbb['a'], $u['ann'], $start, [
            'joins' => ['2026-12-01T09:00:00.000+00:00', '2026-12-01T09:40:00.000+00:00'],
            'leaves' => ['2026-12-01T09:30:00.000+00:00', '2026-12-01T10:00:00.000+00:00'],
            'duration' => 3000,
            'engagement' => ['talk_time' => 125, 'talks' => 4, 'chats' => 7, 'raisehand' => 2, 'poll_votes' => 3,
                'emojis' => 1, 'webcam_time' => 600, 'screen_share_time' => 0],
        ], $now - 3600);
        $this->summary($this->bbb['a'], $this->teacher, $start, ['moderator' => true, 'duration' => 3600,
            'joins' => ['2026-12-01T08:55:00.000+00:00'], 'leaves' => ['2026-12-01T10:00:00.000+00:00'],
            'engagement' => ['talk_time' => 2400, 'chats' => 2]], $now - 3600);
        // An older server: only chats, no time stamps.
        $this->summary($this->bbb['b'], $u['cat'], '1764000000000', ['duration' => 900,
            'engagement' => ['chats' => 1]], make_timestamp(2025, 11, 24));
        $this->summary($this->bbb['a'], $u['dan'], $start, ['duration' => 60], $now - 3600);
        delete_user($u['dan']);
        $DB->insert_record('bigbluebuttonbn_logs', (object) ['courseid' => $this->c['a']->id,
            'bigbluebuttonbnid' => $this->bbb['a']->id, 'userid' => $u['ann']->id, 'timecreated' => $now,
            'meetingid' => 'x', 'log' => 'Join', 'meta' => '{"origin":0}']);
    }

    /**
     * Run the report, optionally as the teacher of course one.
     *
     * @param array $params Filter params.
     * @param bool $asteacher Scope to the teacher.
     * @return array Rows keyed by first cell.
     */
    private function rows(array $params = [], bool $asteacher = false): array {
        $fs = filterset::from_params(\context_system::instance(), $params);
        if ($asteacher) {
            $this->setUser($this->teacher);
            $fs->enable_viewer_scope($this->teacher->id);
        }
        $res = catalogue::report('bbb_engagement')->run($fs, 100);
        $this->setAdminUser();
        $this->assertFalse($res['error']);
        $out = [];
        foreach ($res['rows'] as $r) {
            $out[$r[0]['v']] = $r;
        }
        return $out;
    }

    /**
     * One row per person per class, with every figure read from the JSON.
     */
    public function test_rows(): void {
        $this->resetAfterTest();
        $this->seed();
        $rows = $this->rows();
        $this->assertSame(['Ann Learner', 'Tess Trainer', 'Cat Learner'], array_keys($rows)); // Newest first; Dan deleted.

        $ann = $rows['Ann Learner'];
        $this->assertSame('Food safety & hygiene', $ann[2]['v']); // Plain text: the template escapes it.
        $this->assertSame('Week 1 live', $ann[3]['v']);
        $cmid = get_coursemodule_from_instance('bigbluebuttonbn', $this->bbb['a']->id)->id;
        $this->assertStringContainsString('/mod/bigbluebuttonbn/view.php?id=' . $cmid, $ann[3]['url']);
        $this->assertSame($this->classstart, $ann[4]['sort']); // Class start from the recordid, in seconds.
        $this->assertSame(get_string('bbbviewer', 'local_beacon'), $ann[5]['v']);
        $this->assertSame(strtotime('2026-12-01T09:00:00+00:00'), $ann[6]['sort']);
        $this->assertSame(strtotime('2026-12-01T10:00:00+00:00'), $ann[7]['sort']);
        $this->assertSame('2', $ann[8]['v']);
        $this->assertSame(3000.0, $ann[9]['sort']);
        $this->assertSame(format_time(3000), $ann[9]['v']);
        $this->assertSame(125.0, $ann[10]['sort']);
        $this->assertSame(['4', '7', '2', '3', '1'], [$ann[11]['v'], $ann[12]['v'], $ann[13]['v'], $ann[14]['v'],
            $ann[15]['v']]);
        $this->assertSame(600.0, $ann[16]['sort']);
        $this->assertSame(['0', 0.0], [$ann[17]['v'], $ann[17]['sort']]);

        $this->assertSame(get_string('bbbmoderator', 'local_beacon'), $rows['Tess Trainer'][5]['v']);

        // Older server: missing counters show a dash, never 0.
        $cat = $rows['Cat Learner'];
        $this->assertSame(1764000000, $cat[4]['sort']);
        $this->assertSame(['—', '—'], [$cat[6]['v'], $cat[7]['v']]);
        $this->assertSame('0', $cat[8]['v']);
        $this->assertSame('1', $cat[12]['v']);
        foreach ([10, 11, 13, 14, 15, 16, 17] as $i) {
            $this->assertSame('—', $cat[$i]['v'], "column $i");
        }
    }

    /**
     * Course and date filters, and teacher scope.
     */
    public function test_filters_and_teacher_scope(): void {
        $this->resetAfterTest();
        $this->seed();
        $this->assertSame(['Cat Learner'], array_keys($this->rows(['f_course' => [$this->c['b']->id]])));
        $this->assertSame(['Ann Learner', 'Tess Trainer'], array_keys($this->rows(['f_preset' => '30'])));
        $scoped = array_keys($this->rows([], true));
        $this->assertContains('Ann Learner', $scoped);
        $this->assertNotContains('Cat Learner', $scoped);
    }

    /**
     * Bad or partial JSON never breaks the report.
     */
    public function test_summary_parsing(): void {
        $this->resetAfterTest();
        $empty = catalogue::bbb_summary('not json');
        $this->assertNull($empty['start']);
        $this->assertNull($empty['duration']);
        $this->assertNull($empty['chats']);
        $this->assertSame(0, $empty['joins']);
        $this->assertFalse($empty['moderator']);

        $odd = catalogue::bbb_summary(json_encode(['recordid' => 'abc-xyz', 'data' => ['joins' => ['now', 5],
            'duration' => 'long', 'engagement' => ['chats' => '3', 'talks' => 'many']]]));
        $this->assertNull($odd['start']);
        $this->assertSame(0, $odd['joins']);
        $this->assertNull($odd['duration']);
        $this->assertSame(3, $odd['chats']);
        $this->assertNull($odd['talks']);
    }
}
