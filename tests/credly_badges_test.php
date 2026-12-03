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
 * Tests for the Digital badges (Credly) report.
 *
 * @package    local_beacon
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_beacon;

use local_beacon\local\catalogue;
use local_beacon\local\filterset;

/**
 * Digital badges (Credly) tests.
 *
 * @covers \local_beacon\local\catalogue
 */
final class credly_badges_test extends \advanced_testcase {
    /** @var \stdClass[] Courses keyed a, b. */
    private $c = [];

    /**
     * Skip when Credly Badges (local_credly) is not installed.
     */
    protected function setUp(): void {
        parent::setUp();
        global $DB;
        if (!$DB->get_manager()->table_exists('local_credly_issues')) {
            $this->markTestSkipped('local_credly is not installed.');
        }
    }

    /**
     * Insert one issue row.
     *
     * @param \stdClass $user Learner.
     * @param \stdClass $course Course.
     * @param array $f Fields.
     */
    private function issue(\stdClass $user, \stdClass $course, array $f): void {
        global $DB;
        static $n = 0;
        $n++;
        $DB->insert_record('local_credly_issues', (object) ($f + [
            'userid' => $user->id, 'courseid' => $course->id, 'templateid' => "tpl-$n", 'mappingid' => 1,
            'gradeitemid' => 1, 'templatename' => "Badge $n", 'itemname' => "Assessment $n",
            'grade' => 80, 'gradepercent' => 80, 'status' => 'pending', 'attempts' => 0, 'notified' => 0,
            'timecreated' => time(), 'timemodified' => time(), 'timestatechecked' => 0,
        ]));
    }

    /**
     * Seed two courses and five issues: accepted, Credly-pending, failed, issued in
     * 2025, and one for a deleted user (never listed).
     */
    private function seed(): void {
        $gen = $this->getDataGenerator();
        $this->setAdminUser();
        $this->c['a'] = $gen->create_course(['fullname' => 'Leadership']);
        $this->c['b'] = $gen->create_course(['fullname' => 'Safety']);
        $u = [];
        foreach (['ann', 'bob', 'cat', 'dan', 'eve'] as $k) {
            $u[$k] = $gen->create_user(['firstname' => ucfirst($k), 'lastname' => 'Learner', 'email' => "$k@example.com"]);
        }
        $now = time();
        $this->issue($u['ann'], $this->c['a'], ['templatename' => 'Leader', 'itemname' => 'Task 1',
            'gradepercent' => 92.5, 'status' => 'issued', 'timeissued' => $now - DAYSECS, 'credlystate' => 'accepted',
            'timeaccepted' => $now - 3600, 'badgeurl' => 'https://www.credly.com/badges/abc']);
        $this->issue($u['bob'], $this->c['a'], ['status' => 'issued', 'timeissued' => $now - 2 * DAYSECS,
            'credlystate' => 'pending', 'badgeurl' => 'javascript:alert(1)']);
        $this->issue($u['cat'], $this->c['b'], ['status' => 'failed', 'gradepercent' => null]);
        $this->issue($u['dan'], $this->c['b'], ['status' => 'issued', 'timeissued' => make_timestamp(2025, 6, 1),
            'credlystate' => 'revoked']);
        $this->issue($u['eve'], $this->c['b'], ['status' => 'issued', 'timeissued' => $now]);
        delete_user($u['eve']);
    }

    /**
     * Run the report and key the rows by learner first name.
     *
     * @param array $params Filter params.
     * @return array
     */
    private function rows(array $params = []): array {
        $res = catalogue::report('credly_badges')->run(filterset::from_params(\context_system::instance(), $params), 100);
        $this->assertFalse($res['error']);
        $out = [];
        foreach ($res['rows'] as $r) {
            $out[explode(' ', $r[0]['v'])[0]] = $r;
        }
        ksort($out);
        return $out;
    }

    /**
     * Columns, statuses, dates and the badge link.
     */
    public function test_rows(): void {
        $this->resetAfterTest();
        $this->seed();
        $rep = catalogue::report('credly_badges');
        $this->assertTrue($rep->is_available());
        $rows = $this->rows();
        $this->assertSame(['Ann', 'Bob', 'Cat', 'Dan'], array_keys($rows));

        $ann = $rows['Ann'];
        $this->assertSame('ann@example.com', $ann[1]['v']);
        $this->assertSame('Leadership', $ann[2]['v']);
        $this->assertSame('Leader', $ann[3]['v']);
        $this->assertSame('Task 1', $ann[4]['v']);
        $this->assertSame('92.5%', $ann[5]['v']);
        $this->assertSame(['Issued', 'g'], [$ann[6]['v'], $ann[6]['badge']]);
        $this->assertNotSame('—', $ann[7]['v']);
        $this->assertSame(['Accepted', 'g'], [$ann[8]['v'], $ann[8]['badge']]);
        $this->assertNotSame('—', $ann[9]['v']);
        $this->assertSame('https://www.credly.com/badges/abc', $ann[10]['url']);

        $this->assertSame(['Pending', 'w'], [$rows['Bob'][8]['v'], $rows['Bob'][8]['badge']]);
        $this->assertArrayNotHasKey('url', $rows['Bob'][10]); // A non-http URL is never linked.

        $cat = $rows['Cat'];
        $this->assertSame(['Failed', 'b'], [$cat[6]['v'], $cat[6]['badge']]);
        $this->assertSame('—', $cat[5]['v']);
        $this->assertSame('—', $cat[7]['v']);
        $this->assertSame('—', $cat[8]['v']);
        $this->assertSame(['Revoked', 'b'], [$rows['Dan'][8]['v'], $rows['Dan'][8]['badge']]);
    }

    /**
     * Course, Issue status, Credly status and date-issued filters.
     */
    public function test_filters(): void {
        $this->resetAfterTest();
        $this->seed();
        $this->assertSame(['Ann', 'Bob'], array_keys($this->rows(['f_course' => [$this->c['a']->id]])));
        $this->assertSame(['Cat'], array_keys($this->rows(['f_credlyissue' => ['failed']])));
        $this->assertSame(['Ann', 'Bob', 'Dan'], array_keys($this->rows(['f_credlyissue' => ['issued']])));
        $this->assertSame(['Bob', 'Dan'], array_keys($this->rows(['f_credlystate' => ['pending', 'revoked']])));
        $this->assertSame(['Dan'], array_keys($this->rows(['f_from' => '2025-01-01', 'f_to' => '2025-12-31'])));
        $this->assertSame(['Ann', 'Bob'], array_keys($this->rows(['f_preset' => '30'])));
    }
}
