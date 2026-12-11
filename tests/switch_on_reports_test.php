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
 * New reports are switched on after an upgrade on sites with a saved report list.
 *
 * @package    local_beacon
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_beacon;

use local_beacon\local\config;

/**
 * Tests for config::switch_on_reports().
 *
 * @covers \local_beacon\local\config
 */
final class switch_on_reports_test extends \advanced_testcase {
    /** @var string[] The reports added in 2.20.0. */
    private const NEW = [
        'scorm_activity',
        'scorm_attempt_detail',
        'scorm_interactions',
        'youtube_engagement',
        'youtube_videos',
    ];

    /**
     * A saved list gains the new reports once, keeping its own order and choices.
     */
    public function test_saved_list_gains_new_reports(): void {
        $this->resetAfterTest();
        set_config('enabledreports', 'learner_roster,scorm_attempts,scorm_activity', 'local_beacon');
        config::switch_on_reports(self::NEW);
        config::switch_on_reports(self::NEW);
        $this->assertSame(
            'learner_roster,scorm_attempts,scorm_activity,scorm_attempt_detail,scorm_interactions,'
                . 'youtube_engagement,youtube_videos',
            get_config('local_beacon', 'enabledreports')
        );
        $ids = array_map(fn($r) => $r->id, config::reports());
        $this->assertContains('scorm_activity', $ids);
        $this->assertContains('scorm_attempt_detail', $ids);
        $this->assertContains('scorm_interactions', $ids);
        $this->assertContains('learner_roster', $ids);
    }

    /**
     * A never-saved list (catalogue defaults) and an empty list (show nothing) are left alone.
     */
    public function test_unsaved_and_empty_lists_left_alone(): void {
        $this->resetAfterTest();
        unset_config('enabledreports', 'local_beacon');
        config::switch_on_reports(self::NEW);
        $this->assertFalse(get_config('local_beacon', 'enabledreports'));
        $ids = array_map(fn($r) => $r->id, config::reports());
        $this->assertContains('scorm_activity', $ids);

        set_config('enabledreports', '', 'local_beacon');
        config::switch_on_reports(self::NEW);
        $this->assertSame('', get_config('local_beacon', 'enabledreports'));
    }
}
