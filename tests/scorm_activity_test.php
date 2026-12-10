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
 * SCORM activity, attempt detail and question response reports.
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
require_once($CFG->dirroot . '/mod/scorm/locallib.php');

/**
 * SCORM report tests.
 *
 * @covers \local_beacon\local\catalogue
 * @covers \local_beacon\local\filterset
 */
final class scorm_activity_test extends \advanced_testcase {
    /** @var \stdClass Teacher of course one only. */
    private $teacher;

    /**
     * Record SCORM values as the SCORM player would.
     *
     * @param \stdClass $user Learner.
     * @param \stdClass $scorm SCORM instance.
     * @param int $attempt Attempt number.
     * @param array $values Element => value.
     */
    private function track(\stdClass $user, \stdClass $scorm, int $attempt, array $values): void {
        global $DB;
        $scoid = (int) $DB->get_field_select(
            'scorm_scoes',
            'id',
            "scorm = ? AND launch <> ''",
            [$scorm->id],
            IGNORE_MULTIPLE
        );
        foreach ($values as $el => $val) {
            scorm_insert_track($user->id, $scorm->id, $scoid, $attempt, $el, $val);
        }
    }

    /**
     * Course one: Ann (SCORM 1.2 style, failed then passed) and Bob (SCORM 2004
     * style, completed but failed, with two question responses). Course two, taught
     * by someone else: Cat, incomplete.
     */
    private function seed(): void {
        $gen = $this->getDataGenerator();
        $this->setAdminUser();
        $c1 = $gen->create_course(['fullname' => 'Workplace safety']);
        $c2 = $gen->create_course(['fullname' => 'Leadership']);
        $s1 = $gen->create_module('scorm', ['course' => $c1->id, 'name' => 'Hazard spotting']);
        $s2 = $gen->create_module('scorm', ['course' => $c2->id, 'name' => 'Team culture']);
        $u = [];
        foreach (['ann' => $c1, 'bob' => $c1, 'cat' => $c2] as $k => $course) {
            $u[$k] = $gen->create_user(['firstname' => ucfirst($k), 'lastname' => 'Learner', 'email' => "$k@example.com"]);
            $gen->enrol_user($u[$k]->id, $course->id, 'student');
        }
        $this->teacher = $gen->create_user();
        $gen->enrol_user($this->teacher->id, $c1->id, 'editingteacher');
        $gen->enrol_user($gen->create_user()->id, $c2->id, 'editingteacher');

        $this->track($u['ann'], $s1, 1, ['cmi.core.lesson_status' => 'failed', 'cmi.core.score.raw' => '40',
            'cmi.core.score.max' => '100', 'cmi.core.total_time' => '00:10:00', 'cmi.core.lesson_location' => 'page-4',
            'cmi.core.exit' => 'suspend']);
        $this->track($u['ann'], $s1, 2, ['cmi.core.lesson_status' => 'passed', 'cmi.core.score.raw' => '85',
            'cmi.core.total_time' => '00:05:30', 'cmi.core.session_time' => '00:05:30', 'cmi.suspend_data' => 'abcdef']);
        $this->track($u['bob'], $s1, 1, ['x.start.time' => (string) (time() - 600),
            'cmi.completion_status' => 'completed', 'cmi.success_status' => 'failed',
            'cmi.score.raw' => '55', 'cmi.score.scaled' => '0.55', 'cmi.total_time' => 'PT1H2M',
            'cmi.progress_measure' => '1', 'cmi.interactions.0.id' => 'Q1', 'cmi.interactions.0.type' => 'choice',
            'cmi.interactions.0.learner_response' => 'b', 'cmi.interactions.0.correct_responses.0.pattern' => 'b',
            'cmi.interactions.0.result' => 'correct', 'cmi.interactions.0.latency' => 'PT12S',
            'cmi.interactions.1.id' => 'Q2', 'cmi.interactions.1.type' => 'true-false',
            'cmi.interactions.1.learner_response' => 'false', 'cmi.interactions.1.correct_responses.0.pattern' => 'true',
            'cmi.interactions.1.result' => 'incorrect', 'cmi.objectives.0.id' => 'OBJ1']);
        $this->track($u['cat'], $s2, 1, ['cmi.core.lesson_status' => 'incomplete', 'cmi.core.total_time' => '00:01:00']);
    }

    /**
     * Run a report, optionally scoped to the teacher.
     *
     * @param string $id Report id.
     * @param array $params Filter params.
     * @param bool $asteacher Run as the teacher of course one.
     * @return array Rows keyed by learner first name (plus attempt / question when present).
     */
    private function rows(string $id, array $params = [], bool $asteacher = false): array {
        $fs = filterset::from_params(\context_system::instance(), $params);
        if ($asteacher) {
            $this->setUser($this->teacher);
            $fs->enable_viewer_scope($this->teacher->id);
        }
        $res = catalogue::report($id)->run($fs, 100);
        $this->setAdminUser();
        $this->assertFalse($res['error']);
        $out = [];
        foreach ($res['rows'] as $r) {
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Summary: best status across attempts, scores, time, attempts.
     */
    public function test_activity_summary(): void {
        $this->resetAfterTest();
        $this->seed();
        $by = [];
        foreach ($this->rows('scorm_activity') as $r) {
            $by[$r[0]['v']] = $r;
        }
        $this->assertCount(3, $by);
        $ann = $by['Ann Learner'];
        $this->assertSame(['Passed', 'g'], [$ann[4]['v'], $ann[4]['badge']]);
        $this->assertSame(['85', '85'], [$ann[5]['v'], $ann[6]['v']]); // Best and latest.
        $this->assertSame(930, (int) $ann[7]['sort']); // 10:00 + 5:30.
        $this->assertSame('2', $ann[8]['v']);
        // Bob: completed but failed in the same attempt counts as failed.
        $this->assertSame(['Failed', 'b'], [$by['Bob Learner'][4]['v'], $by['Bob Learner'][4]['badge']]);
        $this->assertSame(3720, (int) $by['Bob Learner'][7]['sort']); // PT1H2M.
        $this->assertSame(['Incomplete', '—'], [$by['Cat Learner'][4]['v'], $by['Cat Learner'][5]['v']]);
    }

    /**
     * Status filter and teacher scoping.
     */
    public function test_status_filter_and_teacher_scope(): void {
        $this->resetAfterTest();
        $this->seed();
        $names = fn(array $rows) => array_map(fn($r) => $r[0]['v'], $rows);
        $this->assertSame(['Ann Learner'], $names($this->rows('scorm_activity', ['f_scormstatus' => ['passed']])));
        $this->assertSame(['Bob Learner'], $names($this->rows('scorm_activity', ['f_scormstatus' => ['failed']])));
        $this->assertSame(['Cat Learner'], $names($this->rows('scorm_activity', ['f_scormstatus' => ['incomplete']])));

        foreach (['scorm_activity', 'scorm_attempt_detail', 'scorm_interactions'] as $report) {
            $seen = array_unique($names($this->rows($report, [], true)));
            $this->assertNotContains('Cat Learner', $seen, $report);
        }
        $this->assertCount(2, $this->rows('scorm_activity', [], true));
    }

    /**
     * Attempt detail: every recorded value, one row per attempt.
     */
    public function test_attempt_detail(): void {
        $this->resetAfterTest();
        $this->seed();
        $by = [];
        foreach ($this->rows('scorm_attempt_detail') as $r) {
            $by[$r[0]['v'] . ' #' . $r[5]['v']] = $r;
        }
        $this->assertCount(4, $by);
        $a1 = $by['Ann Learner #1'];
        $this->assertSame(['failed', 'failed', '40', '100'], [$a1[6]['v'], $a1[7]['v'], $a1[8]['v'], $a1[10]['v']]);
        $this->assertSame(['page-4', 'suspend'], [$a1[15]['v'], $a1[17]['v']]);
        $this->assertSame('6', $by['Ann Learner #2'][23]['v']); // Suspend data length.
        $bob = $by['Bob Learner #1'];
        $this->assertSame(
            ['completed', 'failed', '55', '0.55', '1'],
            [$bob[6]['v'], $bob[7]['v'], $bob[8]['v'], $bob[11]['v'], $bob[14]['v']]
        );
        $this->assertSame(['2', '1', '1'], [$bob[20]['v'], $bob[21]['v'], $bob[22]['v']]);
        $this->assertEqualsWithDelta(time() - 600, $bob[25]['sort'], 5); // Started (x.start.time).
        $this->assertSame('—', $a1[25]['v']); // Not recorded for that attempt.
    }

    /**
     * Question responses: one row per interaction.
     */
    public function test_interactions(): void {
        $this->resetAfterTest();
        $this->seed();
        $rows = $this->rows('scorm_interactions');
        $this->assertCount(2, $rows);
        $q = [];
        foreach ($rows as $r) {
            $q[$r[6]['v']] = $r;
        }
        $this->assertSame(
            ['choice', 'b', 'b', 'correct', 'g'],
            [$q['Q1'][8]['v'], $q['Q1'][9]['v'], $q['Q1'][10]['v'], $q['Q1'][11]['v'], $q['Q1'][11]['badge']]
        );
        $this->assertSame(12, (int) $q['Q1'][13]['sort']);
        $this->assertSame(
            ['true-false', 'false', 'true', 'incorrect'],
            [$q['Q2'][8]['v'], $q['Q2'][9]['v'], $q['Q2'][10]['v'], $q['Q2'][11]['v']]
        );
    }

    /**
     * SCORM time formats.
     */
    public function test_duration_parsing(): void {
        $m = new \ReflectionMethod(catalogue::class, 'scorm_duration_seconds');
        $this->assertSame(3725, $m->invoke(null, '01:02:05'));
        $this->assertSame(3725, $m->invoke(null, '0001:02:05.00'));
        $this->assertSame(3725, $m->invoke(null, 'PT1H2M5S'));
        $this->assertSame(90061, $m->invoke(null, 'P1DT1H1M1S'));
        $this->assertSame(0, $m->invoke(null, 'PT'));
        $this->assertSame(0, $m->invoke(null, 'rubbish'));
    }
}
