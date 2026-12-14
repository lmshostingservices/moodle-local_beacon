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
 * Tests for Beacon's spreadsheet-safe CSV cells.
 *
 * @package    local_beacon
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_beacon;

use local_beacon\local\export;

/**
 * Tests for export::csv_cell.
 *
 * @covers \local_beacon\local\export::csv_cell
 */
final class csv_cell_test extends \basic_testcase {
    /**
     * Values a spreadsheet would run as formulas get a leading apostrophe.
     */
    public function test_formula_values_are_made_text(): void {
        $this->assertSame("'=HYPERLINK(\"http://x\")", export::csv_cell('=HYPERLINK("http://x")'));
        $this->assertSame("'+cmd", export::csv_cell('+cmd'));
        $this->assertSame("'-2+3", export::csv_cell('-2+3'));
        $this->assertSame("'@SUM(A1)", export::csv_cell('@SUM(A1)'));
        $this->assertSame("'\tx", export::csv_cell("\tx"));
    }

    /**
     * Ordinary values and plain numbers are left alone.
     */
    public function test_ordinary_values_are_unchanged(): void {
        $this->assertSame('Jane Citizen', export::csv_cell('Jane Citizen'));
        $this->assertSame('-5', export::csv_cell('-5'));
        $this->assertSame('-2.5', export::csv_cell(-2.5));
        $this->assertSame('42', export::csv_cell(42));
        $this->assertSame('', export::csv_cell(''));
    }
}
