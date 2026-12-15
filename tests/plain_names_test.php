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
 * Names containing "&" reach report cells as plain text, not HTML-escaped.
 *
 * @package    local_beacon
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_beacon;

use local_beacon\local\catalogue;
use local_beacon\local\filterset;

/**
 * Plain-text names tests.
 *
 * @covers \local_beacon\local\catalogue
 */
final class plain_names_test extends \advanced_testcase {
    /**
     * The helper applies filters but never escapes.
     */
    public function test_plain(): void {
        $this->resetAfterTest();
        $this->assertSame('Food safety & hygiene', catalogue::plain('Food safety & hygiene'));
    }

    /**
     * A course named with "&" is one "&" in the report, not "&amp;" (the template escapes it once).
     */
    public function test_course_cell_is_not_escaped(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Food safety & hygiene']);
        $this->getDataGenerator()->enrol_user($this->getDataGenerator()->create_user()->id, $course->id, 'student');
        $fs = filterset::from_params(\context_system::instance(), []);
        $res = catalogue::report('course_health')->run($fs, 100);
        $this->assertFalse($res['error']);
        $names = array_map(fn($r) => $r[0]['v'], $res['rows']);
        $this->assertContains('Food safety & hygiene', $names);
        $this->assertNotContains('Food safety &amp; hygiene', $names);
    }
}
