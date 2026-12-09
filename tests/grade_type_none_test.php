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
 * Assignments with Grade type None never enter the Marking Queue or any
 * "awaiting marking" count.
 *
 * @package    local_beacon
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_beacon;

use local_beacon\local\catalogue;
use local_beacon\local\charts;
use local_beacon\local\filterset;
use local_beacon\local\marking;

/**
 * Grade type None tests.
 *
 * @covers \local_beacon\local\catalogue
 * @covers \local_beacon\local\charts
 * @covers \local_beacon\local\marking
 */
final class grade_type_none_test extends \advanced_testcase {
    /** @var \stdClass Point assignment. */
    private $point;
    /** @var \stdClass Grade type None assignment. */
    private $none;
    /** @var \stdClass Trainer. */
    private $trainer;

    /**
     * One learner submits to a Point assignment and a Grade type None
     * (self-assessment checklist) assignment.
     */
    private function seed(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $agen = $gen->get_plugin_generator('mod_assign');
        $this->setAdminUser();
        $course = $gen->create_course(['fullname' => 'BSBOPS304 Deliver and monitor a service']);
        $learner = $gen->create_user(['firstname' => 'Learner', 'lastname' => 'One']);
        $this->trainer = $gen->create_user(['firstname' => 'Tina', 'lastname' => 'Trainer']);
        $gen->enrol_user($learner->id, $course->id, 'student');
        $gen->enrol_user($this->trainer->id, $course->id, 'editingteacher');
        $common = ['course' => $course->id, 'assignsubmission_onlinetext_enabled' => 1];
        $this->point = $agen->create_instance($common + ['name' => 'Assessment Task 1', 'grade' => 100]);
        $this->none = $agen->create_instance($common + ['name' => 'Self-assessment checklist', 'grade' => 0]);
        foreach ([$this->point, $this->none] as $a) {
            $agen->create_submission(['userid' => $learner->id, 'cmid' => $a->cmid,
                'onlinetext_editor' => ['text' => 'Done', 'format' => FORMAT_HTML, 'itemid' => 0]]);
            $DB->set_field('assign_submission', 'status', ASSIGN_SUBMISSION_STATUS_SUBMITTED, ['assignment' => $a->id]);
        }
        \cache::make('local_beacon', 'reports')->purge();
    }

    /**
     * Assessment names in the Marking Queue.
     *
     * @return string[]
     */
    private function queue(): array {
        $res = catalogue::report('marking_queue')->run(new filterset(\context_system::instance(), []), 100);
        $this->assertFalse($res['error']);
        $names = [];
        foreach ($res['rows'] as $row) {
            foreach ($row as $cell) {
                if (in_array($cell['v'] ?? null, ['Assessment Task 1', 'Self-assessment checklist'], true)) {
                    $names[] = $cell['v'];
                }
            }
        }
        sort($names);
        return $names;
    }

    /**
     * Run a metric and return its value.
     *
     * @param string $id Metric id.
     * @return float|null
     */
    private function metric(string $id): ?float {
        return catalogue::metric($id)->compute(\context_system::instance())['value'];
    }

    /**
     * Only the Point assignment is queued, counted and charted; switching it to
     * None removes it everywhere.
     */
    public function test_grade_type_none_is_never_awaiting_marking(): void {
        global $DB;
        $this->resetAfterTest();
        $this->seed();

        $this->assertSame(['Assessment Task 1'], $this->queue());
        $this->assertEquals(1, $this->metric('awaiting_marking'));
        $this->assertEquals(0, $this->metric('feedback_rate'), 'Only the Point submission is in the denominator');
        $submitted = (int) $DB->get_field('assign_submission', 'timemodified', ['assignment' => $this->point->id]);
        $counts = array_map('intval', marking::count_for_trainer($DB, $this->trainer->id));
        $this->assertSame([1, $submitted], $counts);

        $defs = [];
        foreach (charts::definitions() as $d) {
            $defs[$d['id']] = $d;
        }
        $data = charts::data($defs['backlogage'], new filterset(\context_system::instance(), []), 6);
        $this->assertSame(1, array_sum($data['series'][0]['values']));

        // Assignment status: the None assignment shows nothing pending.
        $res = catalogue::report('assignment_status')->run(new filterset(\context_system::instance(), []), 100);
        $pending = [];
        foreach ($res['rows'] as $r) {
            $pending[$r[0]['v']] = (int) $r[4]['v'];
        }
        $this->assertSame(1, $pending['Assessment Task 1']);
        $this->assertSame(0, $pending['Self-assessment checklist']);

        // Change the Point assignment to None: it leaves the queue.
        $DB->set_field('assign', 'grade', 0, ['id' => $this->point->id]);
        \cache::make('local_beacon', 'reports')->purge();
        $this->assertSame([], $this->queue());
        $this->assertEquals(0, $this->metric('awaiting_marking'));
        $this->assertEquals(0, $this->metric('marking_backlog_days'));
        $this->assertNull($this->metric('feedback_rate'), 'Nothing gradable submitted');
        $this->assertSame([0, 0], marking::count_for_trainer($DB, $this->trainer->id));
        $data = charts::data($defs['backlogage'], new filterset(\context_system::instance(), []), 6);
        $this->assertSame(0, array_sum($data['series'][0]['values']));
    }
}
