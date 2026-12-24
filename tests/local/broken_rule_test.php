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
use local_notificationsagent\task\notify_broken_rule_task;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests of {@see broken_rule::rules_applying_to_course()}.
 */
#[CoversClass(broken_rule::class)]
#[CoversClass(notify_broken_rule_task::class)]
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

    /**
     * Rules that name a group, by a condition and by an action.
     *
     * @return array
     */
    public static function group_rule_provider(): array {
        return [
            'A condition on the group' => ['condition', 'usergroupadd'],
            'An action on the group' => ['action', 'addusergroup'],
        ];
    }

    /**
     * Deleting a course tells nobody that its rules are broken, and leaves a rule of another course running; deleting
     * the group alone pauses the rule and tells its owner, an hour later, once.
     *
     * @param string $type Where the group is named: 'condition' or 'action'
     * @param string $name The subplugin that names it
     */
    #[DataProvider('group_rule_provider')]
    public function test_a_deleted_course_breaks_no_rule(string $type, string $name): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/group/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $clock = $this->mock_clock_with_frozen(time());
        $generator = $this->getDataGenerator();
        $build = function () use ($DB, $generator, $type, $name): array {
            $course = $generator->create_course();
            $group = $generator->create_group(['courseid' => $course->id]);
            $rules = [$this->create_rule((int) $course->id), $this->create_rule((int) $course->id)];
            $DB->insert_record('notificationsagent_context', [
                'ruleid' => $rules[1],
                'contextid' => CONTEXT_COURSE,
                'objectid' => $generator->create_course()->id,
            ]);
            foreach ($rules as $ruleid) {
                $DB->insert_record('notificationsagent_' . $type, (object) [
                    'ruleid' => $ruleid,
                    'type' => $type,
                    'pluginname' => $name,
                    'parameters' => json_encode(['cmid' => $group->id]),
                    'cmid' => $group->id,
                ]);
            }

            return [$course, $group, ...$rules];
        };
        $sink = $this->redirectMessages();
        $status = static fn(int $ruleid) => $DB->get_field('notificationsagent_rule', 'status', ['id' => $ruleid]);

        [$course, , $own, $shared] = $build();
        delete_course($course, false);
        $this->assertFalse($status($own));
        $this->assertEquals(rule::RESUME_RULE, $status($shared));
        $this->assertSame([], \core\task\manager::get_adhoc_tasks(notify_broken_rule_task::class));

        // Control: the group alone.
        [$course, $group, $own, $shared] = $build();
        groups_delete_group($group->id);
        $this->assertEquals(rule::PAUSE_RULE, $status($own));
        $this->assertEquals(rule::PAUSE_RULE, $status($shared));
        $tasks = array_values(\core\task\manager::get_adhoc_tasks(notify_broken_rule_task::class));
        $this->assertCount(2, $tasks);
        $this->assertEquals($clock->time() + HOURSECS, $tasks[0]->get_next_run_time());
        // The owner of one of them has already mended it.
        $DB->set_field('notificationsagent_rule', 'status', rule::RESUME_RULE, ['id' => $shared]);
        foreach ($tasks as $task) {
            $task->execute();
        }
        $this->assertCount(1, $sink->get_messages());
    }
}
