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
 * Regression tests: dates and day keys keep the day's leading zero.
 *
 * userdate() strips the leading zero from %d unless told not to, so before
 * 2.19.0 the 1st-9th of a month produced "2026-10-3" and 2026103.
 *
 * @package    local_beacon
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_beacon;

use local_beacon\local\filterset;

/**
 * Day-key tests.
 *
 * @covers \local_beacon\local\filterset
 * @covers \local_beacon\task\send_marking_digest
 * @covers \local_beacon\task\record_snapshots
 */
final class daykeys_test extends \advanced_testcase {
    /**
     * A custom date range on the 3rd survives the round trip through URL params
     * (saved views, scheduled deliveries, drill-through links).
     */
    public function test_custom_range_round_trip_on_single_digit_day(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $ctx = \context_system::instance();
        $q = filterset::from_params($ctx, ['f_from' => '2026-10-03', 'f_to' => '2026-10-09']);
        $params = $q->url_params();
        $this->assertSame('2026-10-03', $params['f_from']);
        $this->assertSame('2026-10-09', $params['f_to']);
        $back = filterset::from_params($ctx, $params)->daterange();
        $this->assertSame($q->daterange()['from'], $back['from']);
        $this->assertSame($q->daterange()['to'], $back['to']);
    }

    /**
     * The marking digest still goes out when yesterday's key is from the previous
     * month (the 1st-9th used to compare 2026121 < 20261130), and records an
     * eight-digit key.
     */
    public function test_digest_key_is_eight_digits(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('markingdigest', 1, 'local_beacon');
        $t = $this->getDataGenerator()->create_user();
        $yesterday = (int) userdate(time() - DAYSECS, '%Y%m%d', 99, false);
        $DB->insert_record('local_beacon_marking', (object) ['userid' => $t->id, 'tocount' => 2, 'oldest' => time() - DAYSECS,
            'lastnotified' => $yesterday, 'timecomputed' => time()]);
        $sink = $this->redirectEmails();
        $this->expectOutputRegex('/sent 1 marking digest/');
        (new task\send_marking_digest())->execute();
        $this->assertCount(1, $sink->get_messages());
        $today = (int) $DB->get_field('local_beacon_marking', 'lastnotified', ['userid' => $t->id]);
        $this->assertSame((int) userdate(time(), '%Y%m%d', 99, false), $today);
        $this->assertGreaterThanOrEqual(10000000, $today);
    }

    /**
     * Snapshots are keyed YYYYMMDD.
     */
    public function test_snapshot_key_is_eight_digits(): void {
        global $DB;
        $this->resetAfterTest();
        (new task\record_snapshots())->execute();
        $keys = $DB->get_fieldset_select('local_beacon_snapshot', 'DISTINCT daykey', '1 = 1');
        $this->assertNotEmpty($keys);
        foreach ($keys as $k) {
            $this->assertSame((int) userdate(time(), '%Y%m%d', 99, false), (int) $k);
        }
    }
}
