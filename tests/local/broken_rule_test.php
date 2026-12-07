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
 * The rules an observer that finds a deleted item in a course may pause.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\local;

use local_notificationsagent\rule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests of {@see broken_rule::rules_applying_to_course()}.
 */
#[CoversClass(broken_rule::class)]
#[Group('notificationsagent')]
final class broken_rule_test extends \advanced_testcase {
    /**
     * Creates a rule assigned to a course as the administrator.
     *
     * @param int $courseid The course.
     * @return int Rule id.
     */
    private function create_rule(int $courseid): int {
        return (int) (new rule())->create((object) [
            'title' => 'Rule',
            'type' => rule::RULE_TYPE,
            'courseid' => $courseid,
            'timesfired' => 1,
            'runtime_group' => ['runtime_days' => 1, 'runtime_hours' => 0, 'runtime_minutes' => 0],
        ]);
    }

    /**
     * Active rules of the course and of its categories apply; a paused or deleted rule of the course, and a rule of
     * another course or of a sibling category, do not.
     */
    public function test_rules_applying_to_course(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $parent = $generator->create_category();
        $child = $generator->create_category(['parent' => $parent->id]);
        $sibling = $generator->create_category();
        $course = $generator->create_course(['category' => $child->id]);
        $other = $generator->create_course(['category' => $sibling->id]);

        $own = $this->create_rule((int) $course->id);
        $paused = $this->create_rule((int) $course->id);
        $deleted = $this->create_rule((int) $course->id);
        $foreign = $this->create_rule((int) $other->id);
        $byparent = $this->create_rule(SITEID);
        $bysibling = $this->create_rule(SITEID);
        $DB->set_field('notificationsagent_rule', 'status', rule::PAUSE_RULE, ['id' => $paused]);
        $DB->set_field('notificationsagent_rule', 'deleted', 1, ['id' => $deleted]);
        foreach ([$byparent => $parent->id, $bysibling => $sibling->id] as $ruleid => $categoryid) {
            $DB->insert_record('notificationsagent_context', [
                'ruleid' => $ruleid,
                'contextid' => CONTEXT_COURSECAT,
                'objectid' => $categoryid,
            ]);
        }

        $applying = broken_rule::rules_applying_to_course((int) $course->id);
        $this->assertEqualsCanonicalizing([$own, $byparent], array_keys($applying));
        $applying = broken_rule::rules_applying_to_course((int) $other->id);
        $this->assertEqualsCanonicalizing([$foreign, $bysibling], array_keys($applying));

        // Control: resumed, the paused rule applies.
        $DB->set_field('notificationsagent_rule', 'status', rule::RESUME_RULE, ['id' => $paused]);
        $applying = broken_rule::rules_applying_to_course((int) $course->id);
        $this->assertEqualsCanonicalizing([$own, $paused, $byparent], array_keys($applying));
    }
}
