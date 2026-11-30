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
 * Tests for the Unit results report.
 *
 * @package    local_beacon
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_beacon;

use local_beacon\local\catalogue;
use local_beacon\local\filterset;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/assign/locallib.php');
require_once($CFG->libdir . '/gradelib.php');

/**
 * Unit results tests.
 *
 * @covers \local_beacon\local\catalogue
 */
final class unit_results_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;
    /** @var \stdClass[] Learners keyed jorge, allc, nyc, none. */
    private $s = [];

    /**
     * Four scale-graded tasks (Not Yet Competent / Competent). Task 4 uses the
     * marking workflow.
     *
     *  - jorge: Tasks 1–2 C, Task 3 not graded, Task 4 marked NYC but not released.
     *    His Course total is 100% because the gradebook only counts graded tasks.
     *  - allc:  every task C.
     *  - nyc:   Task 1 C, Task 2 NYC (released).
     *  - none:  nothing graded.
     */
    private function seed(): void {
        $gen = $this->getDataGenerator();
        $this->setAdminUser();
        $this->course = $gen->create_course(['fullname' => 'BSBLDR811 Lead strategic transformation']);
        $teacher = $gen->create_user(['firstname' => 'Soumil', 'lastname' => 'Trainer']);
        $gen->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        foreach (['jorge', 'allc', 'nyc', 'none'] as $k) {
            $this->s[$k] = $gen->create_user(['firstname' => ucfirst($k), 'lastname' => 'Learner',
                'email' => "$k@example.com"]);
            $gen->enrol_user($this->s[$k]->id, $this->course->id, 'student');
        }
        $scale = $gen->create_scale(['scale' => 'Not Yet Competent,Competent', 'courseid' => 0]);
        $assigns = [];
        for ($i = 1; $i <= 4; $i++) {
            $a = $gen->create_module('assign', ['course' => $this->course->id, 'name' => "Assessment Task $i",
                'grade' => -$scale->id, 'markingworkflow' => $i === 4 ? 1 : 0]);
            $cm = get_coursemodule_from_instance('assign', $a->id);
            $assigns[$i] = new \assign(\context_module::instance($cm->id), $cm, $this->course);
        }
        $this->setUser($teacher);
        $save = function (int $task, string $who, int $grade, ?string $state = null) use ($assigns) {
            $data = (object) ['grade' => $grade, 'attemptnumber' => 0, 'applytoall' => 0, 'addattempt' => 0,
                'sendstudentnotifications' => false];
            if ($state !== null) {
                $data->workflowstate = $state;
            }
            $assigns[$task]->save_grade($this->s[$who]->id, $data);
        };
        $save(1, 'jorge', 2);
        $save(2, 'jorge', 2);
        $save(4, 'jorge', 1, ASSIGN_MARKING_WORKFLOW_STATE_INMARKING);
        foreach ([1, 2, 3] as $t) {
            $save($t, 'allc', 2);
        }
        $save(4, 'allc', 2, ASSIGN_MARKING_WORKFLOW_STATE_RELEASED);
        $save(1, 'nyc', 2);
        $save(2, 'nyc', 1);
        $this->setAdminUser();
        grade_regrade_final_grades($this->course->id);
    }

    /**
     * Rows keyed by learner first name.
     *
     * @param array $res Report result.
     * @return array<string,array>
     */
    private function bylearner(array $res): array {
        $out = [];
        foreach ($res['rows'] as $row) {
            $out[explode(' ', $row[0]['v'])[0]] = $row;
        }
        return $out;
    }

    /**
     * A Course total of 100% with ungraded tasks is Incomplete, not Competent.
     */
    public function test_unit_results(): void {
        $this->resetAfterTest();
        $this->seed();
        $ctx = \context_system::instance();
        $res = catalogue::report('unit_results')->run(new filterset($ctx, []), 100);
        $rows = $this->bylearner($res);

        // Teachers are not listed; every learner is.
        $this->assertSame(['Allc', 'Jorge', 'None', 'Nyc'], (function ($k) {
            sort($k);
            return $k;
        })(array_keys($rows)));

        // Jorge: Course total 100%, but two tasks are outstanding.
        $j = $rows['Jorge'];
        $this->assertSame('Incomplete', $j[3]['v']);
        $this->assertSame('100%', $j[8]['v']);
        $this->assertSame('2 of 4', $j[4]['v']);
        $this->assertSame('0', $j[5]['v']);
        $this->assertSame('2', $j[6]['v']);
        $this->assertStringContainsString('Assessment Task 3 (not graded)', $j[7]['v']);
        $this->assertStringContainsString('Assessment Task 4 (marked, not released)', $j[7]['v']);

        $this->assertSame('Competent', $rows['Allc'][3]['v']);
        $this->assertSame('—', $rows['Allc'][7]['v']);
        $this->assertSame('NYC', $rows['Nyc'][3]['v']);
        $this->assertStringContainsString('Assessment Task 2 (Not Yet Competent)', $rows['Nyc'][7]['v']);
        $this->assertSame('Incomplete', $rows['None'][3]['v']);
    }

    /**
     * The filters find who is Competent, and who shows 100% without being Competent.
     */
    public function test_unit_result_filters(): void {
        $this->resetAfterTest();
        $this->seed();
        $ctx = \context_system::instance();
        $comp = catalogue::report('unit_results')->run(filterset::from_params($ctx,
            ['f_unitresult' => ['competent']]), 100);
        $this->assertSame(['Allc'], array_keys($this->bylearner($comp)));
        $this->assertSame(1, $comp['total']);

        $risk = catalogue::report('unit_results')->run(filterset::from_params($ctx,
            ['f_coursetotal' => ['reached'], 'f_unitresult' => ['nyc', 'incomplete']]), 100);
        $this->assertSame(['Jorge'], array_keys($this->bylearner($risk)));
    }

    /**
     * Scale words decide which positions pass.
     */
    public function test_scale_passing_positions(): void {
        $this->assertSame([2], catalogue::scale_passing_positions(['NYC', 'C']));
        $this->assertSame([2], catalogue::scale_passing_positions(['Not Yet Competent', 'Competent']));
        $this->assertSame([1], catalogue::scale_passing_positions(['Competent', 'Not Yet Competent']));
        $this->assertSame([2], catalogue::scale_passing_positions(['Unsatisfactory', 'Satisfactory']));
        $this->assertSame([3], catalogue::scale_passing_positions(['Bronze', 'Silver', 'Gold']));
    }
}
