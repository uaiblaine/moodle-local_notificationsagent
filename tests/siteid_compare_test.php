<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Scanning test: no strict comparison against a bare SITEID.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * SITEID is the site course id as the database returns it, a string in a web request and an int
 * under PHPUnit, so `=== SITEID` passes every test and is false on a real site. Every strict
 * comparison casts it.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class siteid_compare_test extends \basic_testcase {
    /**
     * Every PHP file of the plugin and its subplugins compares SITEID only through a cast.
     *
     * @return void
     */
    public function test_no_strict_comparison_against_a_bare_siteid(): void {
        $root = dirname(__DIR__);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $offenders = [];
        $scanned = 0;
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php' || $file->getPathname() === __FILE__) {
                continue;
            }
            $scanned++;
            foreach (file($file->getPathname()) as $number => $line) {
                if (preg_match('/[!=]==\s*SITEID\b|\bSITEID\s*[!=]==/', $line)) {
                    $offenders[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($number + 1);
                }
            }
        }
        $this->assertGreaterThan(100, $scanned);
        $this->assertSame([], $offenders);
    }
}
