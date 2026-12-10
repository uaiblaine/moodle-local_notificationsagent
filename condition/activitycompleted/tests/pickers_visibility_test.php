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
 * Pickers of the condition subplugins list only what the editor may see.
 *
 * @package    notificationscondition_activitycompleted
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace notificationscondition_activitycompleted;

use local_notificationsagent\form\editrule_form;
use local_notificationsagent\helper\test\phpunitutil;
use local_notificationsagent\notificationplugin;
use local_notificationsagent\rule;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The pickers that name an activity, forum, graded item or group list what the editor may see, and only that.
 */
#[CoversNothing]
#[Group('notificationsagent')]
final class pickers_visibility_test extends \advanced_testcase {
    /**
     * The condition classes whose picker names an activity.
     *
     * @return array[]
     */
    public static function activitypickers(): array {
        $classes = [];
        foreach (
            ['activityopen', 'activitysinceend', 'activitymodified', 'activitycompleted', 'activityend', 'activityavailable',
                'activitylastsend', 'activitystudentend', 'forumnoreply', ] as $name
        ) {
            $classes[$name] = ["\\notificationscondition_{$name}\\{$name}"];
        }

        return $classes;
    }

    /**
     * Read the values a subplugin's picker offers to the current user.
     *
     * @param string $class The subplugin class.
     * @param \stdClass $course The course.
     * @return int[] The option values.
     */
    private function offered(string $class, \stdClass $course): array {
        $rule = new rule();
        $subplugin = new $class($rule->to_record());
        $form = new editrule_form(new \moodle_url('/'), [
            'rule' => $rule->to_record(),
            'timesfired' => rule::MINIMUM_EXECUTION,
            'courseid' => $course->id,
            'getaction' => 'add',
        ]);
        $form->definition();
        $form->definition_after_data();
        $mform = phpunitutil::get_property($form, '_form');
        $subplugin->get_ui($mform, $course->id, notificationplugin::TYPE_CONDITION);
        $method = phpunitutil::get_method($subplugin, 'get_name_ui');
        $element = $mform->getElement($method->invoke($subplugin, notificationplugin::UI_ACTIVITY));

        return array_map(fn($option) => (int) $option['attr']['value'], phpunitutil::get_property($element, '_options'));
    }

    /**
     * A hidden activity or forum is offered to the teacher and not to the student; the visible one to both.
     *
     * @param string $class The subplugin class.
     */
    #[DataProvider('activitypickers')]
    public function test_hidden_activity_is_not_offered(string $class): void {
        $this->resetAfterTest();
        $course = self::getDataGenerator()->create_course();
        $module = str_starts_with($class, '\\notificationscondition_forumnoreply') ? 'forum' : 'assign';
        $visible = self::getDataGenerator()->create_module($module, ['course' => $course->id]);
        $hidden = self::getDataGenerator()->create_module($module, ['course' => $course->id, 'visible' => 0]);
        $teacher = self::getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = self::getDataGenerator()->create_and_enrol($course, 'student');

        self::setUser($student);
        $seen = $this->offered($class, $course);
        $this->assertNotContains((int) $hidden->cmid, $seen);
        $this->assertContains((int) $visible->cmid, $seen);

        self::setUser($teacher);
        $seen = $this->offered($class, $course);
        $this->assertContains((int) $hidden->cmid, $seen);
        $this->assertContains((int) $visible->cmid, $seen);
    }

    /**
     * The graded-item picker hides a hidden item and a hidden activity from a student, and shows them to a teacher.
     */
    public function test_itemgraded_hides_hidden_items_and_activities(): void {
        $this->resetAfterTest();
        $class = '\\notificationscondition_itemgraded\\itemgraded';
        $course = self::getDataGenerator()->create_course();
        $visible = self::getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $hiddenitem = self::getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $hiddencm = self::getDataGenerator()->create_module('assign', ['course' => $course->id, 'visible' => 0]);
        \grade_item::fetch(['itemmodule' => 'assign', 'iteminstance' => $hiddenitem->id, 'courseid' => $course->id])->set_hidden(1);
        $teacher = self::getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = self::getDataGenerator()->create_and_enrol($course, 'student');

        // The picker's values are grade item ids.
        $itemid = fn(\stdClass $module): int => (int) \grade_item::fetch(
            ['itemmodule' => 'assign', 'iteminstance' => $module->id, 'courseid' => $course->id]
        )->id;

        self::setUser($student);
        $seen = $this->offered($class, $course);
        $this->assertContains($itemid($visible), $seen);
        $this->assertNotContains($itemid($hiddenitem), $seen);
        $this->assertNotContains($itemid($hiddencm), $seen);

        self::setUser($teacher);
        $seen = $this->offered($class, $course);
        $this->assertContains($itemid($visible), $seen);
        $this->assertContains($itemid($hiddenitem), $seen);
        $this->assertContains($itemid($hiddencm), $seen);
    }

    /**
     * The group picker lists every group to somebody who manages the course's rules or sees all groups, and the
     * editor's own groups to anybody else who can reach it.
     */
    public function test_usergroupadd_lists_only_own_groups_without_the_right_to_see_all(): void {
        $this->resetAfterTest();
        $class = '\\notificationscondition_usergroupadd\\usergroupadd';
        $course = self::getDataGenerator()->create_course();
        $mine = self::getDataGenerator()->create_group(['courseid' => $course->id]);
        $theirs = self::getDataGenerator()->create_group(['courseid' => $course->id]);
        $teacher = self::getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = self::getDataGenerator()->create_and_enrol($course, 'student');
        self::getDataGenerator()->create_group_member(['userid' => $student->id, 'groupid' => $mine->id]);

        self::setUser($student);
        $seen = $this->offered($class, $course);
        $this->assertContains((int) $mine->id, $seen);
        $this->assertNotContains((int) $theirs->id, $seen);

        self::setUser($teacher);
        $seen = $this->offered($class, $course);
        $this->assertContains((int) $mine->id, $seen);
        $this->assertContains((int) $theirs->id, $seen);
    }
}
