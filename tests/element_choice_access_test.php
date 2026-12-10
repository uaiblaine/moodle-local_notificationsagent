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
 * A saved element names only a choice its picker offers the user writing it.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent;

use context_course;
use local_notificationsagent\form\editrule_form;
use local_notificationsagent\form\import_form;
use notificationsaction_addusergroup\addusergroup;
use notificationsaction_removeusergroup\removeusergroup;
use notificationscondition_itemgraded\itemgraded;
use notificationscondition_usergroupadd\usergroupadd;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * The group pickers and the graded-item picker list what the user writing the element may see; the save, the
 * resume and the restore refuse anything else, for that user and not the session's.
 *
 * The fixture is a course in separate groups: the student is a member of group A (visible to all) and of group C
 * (visibility none), and not of group B (visible to all). Core lists A only to the student, every group to the
 * editing teacher, who holds accessallgroups and viewhiddengroups.
 */
#[CoversClass(rule::class)]
#[CoversClass(notificationplugin::class)]
#[CoversClass(usergroupadd::class)]
#[CoversClass(addusergroup::class)]
#[CoversClass(removeusergroup::class)]
#[CoversClass(itemgraded::class)]
#[Group('notificationsagent')]
final class element_choice_access_test extends \advanced_testcase {
    /** @var \stdClass The rules' course, in separate groups. */
    private \stdClass $course;

    /** @var \stdClass Editing teacher of the course. */
    private \stdClass $teacher;

    /** @var \stdClass Student of the course, member of groups A and C. */
    private \stdClass $student;

    /** @var \stdClass Group A: visible to all, the student is a member. */
    private \stdClass $groupa;

    /** @var \stdClass Group B: visible to all, the student is not a member. */
    private \stdClass $groupb;

    /** @var \stdClass Group C: visibility none, the student is a member. */
    private \stdClass $groupc;

    /**
     * The course, its people and its groups.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->student = $generator->create_and_enrol($this->course, 'student');
        $this->groupa = $generator->create_group([
            'courseid' => $this->course->id,
            'name' => 'Group A',
            'visibility' => GROUPS_VISIBILITY_ALL,
        ]);
        $this->groupb = $generator->create_group([
            'courseid' => $this->course->id,
            'name' => 'Group B',
            'visibility' => GROUPS_VISIBILITY_ALL,
        ]);
        $this->groupc = $generator->create_group([
            'courseid' => $this->course->id,
            'name' => 'Group C',
            'visibility' => GROUPS_VISIBILITY_NONE,
        ]);
        $generator->create_group_member(['groupid' => $this->groupa->id, 'userid' => $this->student->id]);
        $generator->create_group_member(['groupid' => $this->groupc->id, 'userid' => $this->student->id]);
    }

    /**
     * An import payload of the elements a student may add, plus one more element.
     *
     * @param string $type notificationplugin::TYPE_CONDITION or notificationplugin::TYPE_ACTION.
     * @param string $pluginname The extra element's subplugin.
     * @param array $fields The extra element's form fields, keyed without the element prefix.
     * @return array
     */
    private function payload(string $type, string $pluginname, array $fields): array {
        $conditions = ['1' => ['pluginname' => 'coursestart', 'action' => editrule_form::FORM_JSON_ACTION_INSERT]];
        $actions = ['1' => ['pluginname' => 'bootstrapnotifications', 'action' => editrule_form::FORM_JSON_ACTION_INSERT]];
        $extra = ['pluginname' => $pluginname, 'action' => editrule_form::FORM_JSON_ACTION_INSERT];
        if ($type === notificationplugin::TYPE_CONDITION) {
            $conditions['2'] = $extra;
        } else {
            $actions['2'] = $extra;
        }
        $data = [
            'title' => 'Imported',
            'type' => (string) rule::RULE_TYPE,
            'timesfired' => '1',
            'runtime_group' => ['runtime_days' => '1', 'runtime_hours' => '0', 'runtime_minutes' => '0'],
            editrule_form::FORM_JSON_AC => '',
            editrule_form::FORM_JSON_CONDITION => json_encode($conditions),
            editrule_form::FORM_JSON_EXCEPTION => '[]',
            editrule_form::FORM_JSON_ACTION => json_encode($actions),
            '1_coursestart_days' => '1',
            '1_bootstrapnotifications_message' => 'Pop-up',
        ];
        foreach ($fields as $name => $value) {
            $data['2_' . $pluginname . '_' . $name] = $value;
        }

        return $data;
    }

    /**
     * Imports a payload into the course as the current user (the import saves through rule::save_form()) and
     * returns the error code, null when it was saved.
     *
     * @param array $data Payload.
     * @return string|null
     */
    private function import_error(array $data): ?string {
        try {
            import_form::import_rule($data, (int) $this->course->id);
        } catch (\Throwable $e) {
            // A refusal of the plugin names its code; any other failure names its class, so an assertion fails on it.
            return $e instanceof \moodle_exception ? $e->errorcode : get_class($e);
        }

        return null;
    }

    /**
     * The id of the rule the last import created.
     *
     * @return int
     */
    private function last_rule_id(): int {
        global $DB;

        return (int) $DB->get_field_sql('SELECT MAX(id) FROM {notificationsagent_rule}');
    }

    /**
     * The group condition saves only a group the picker lists to its writer: the student is refused group B, of
     * the course and visible to all but not theirs, and group C, theirs but hidden from its members; the same
     * student saves group A, and the editing teacher saves B and C.
     */
    public function test_usergroupadd_save_refuses_a_group_the_picker_does_not_offer(): void {
        global $DB;

        $payload = fn(\stdClass $group): array => $this->payload(
            notificationplugin::TYPE_CONDITION,
            'usergroupadd',
            [notificationplugin::UI_ACTIVITY => (string) $group->id]
        );
        $count = $DB->count_records('notificationsagent_rule');
        $context = context_course::instance($this->course->id);

        $this->setUser($this->student);
        $this->assertTrue(has_capability('notificationscondition/usergroupadd:usergroupadd', $context));
        // Core's list of the student's own groups, which the picker showed before it had a helper: A only.
        $owngroups = array_keys(groups_get_all_groups($this->course->id, $this->student->id));
        $this->assertSame([(int) $this->groupa->id], array_map('intval', $owngroups));
        foreach ([$this->groupb, $this->groupc] as $group) {
            $this->assertSame('invalidruleelement', $this->import_error($payload($group)), $group->name);
            $this->assertSame($count, $DB->count_records('notificationsagent_rule'));
        }
        // Control: the same student and save, with the group the picker lists.
        $this->assertNull($this->import_error($payload($this->groupa)));
        $this->assertSame(++$count, $DB->count_records('notificationsagent_rule'));

        $this->setUser($this->teacher);
        foreach ([$this->groupb, $this->groupc] as $group) {
            $this->assertNull($this->import_error($payload($group)), $group->name);
            $this->assertSame(++$count, $DB->count_records('notificationsagent_rule'));
        }
    }

    /**
     * The two group actions save only a group their picker lists to the writer: a student given the actions and
     * moodle/course:managegroups, without accessallgroups, is refused groups B and C and saves A; the editing
     * teacher saves B.
     */
    public function test_group_actions_save_refuses_a_group_the_picker_does_not_offer(): void {
        global $DB;

        $context = context_course::instance($this->course->id);
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $capabilities = [
            'moodle/course:managegroups',
            'notificationsaction/addusergroup:addusergroup',
            'notificationsaction/removeusergroup:removeusergroup',
        ];
        foreach ($capabilities as $capability) {
            assign_capability($capability, CAP_ALLOW, $studentrole, $context->id, true);
        }

        foreach (['addusergroup', 'removeusergroup'] as $pluginname) {
            $payload = fn(\stdClass $group): array => $this->payload(
                notificationplugin::TYPE_ACTION,
                $pluginname,
                [notificationplugin::UI_ACTIVITY => (string) $group->id]
            );
            $count = $DB->count_records('notificationsagent_rule');

            $this->setUser($this->student);
            $this->assertTrue(has_capability('moodle/course:managegroups', $context));
            $this->assertFalse(has_capability('moodle/site:accessallgroups', $context));
            foreach ([$this->groupb, $this->groupc] as $group) {
                $this->assertSame('invalidruleelement', $this->import_error($payload($group)), $pluginname . ' ' . $group->name);
                $this->assertSame($count, $DB->count_records('notificationsagent_rule'));
            }
            // Control: the same student and save, with the group the picker lists.
            $this->assertNull($this->import_error($payload($this->groupa)), $pluginname);
            $this->assertSame(++$count, $DB->count_records('notificationsagent_rule'));

            $this->setUser($this->teacher);
            $this->assertNull($this->import_error($payload($this->groupb)), $pluginname);
            $this->assertSame(++$count, $DB->count_records('notificationsagent_rule'));
        }
    }

    /**
     * The graded-item condition saves only an item the picker lists to its writer: the student, who sees the
     * activity, is refused it while its grade item is hidden in the gradebook, and saves it once the item is shown;
     * the editing teacher, who holds moodle/grade:viewhidden, saves the hidden one.
     */
    public function test_itemgraded_save_refuses_a_hidden_grade_item(): void {
        global $DB;

        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id]);
        $item = \grade_item::fetch([
            'courseid' => $this->course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'assign',
            'iteminstance' => $assign->id,
        ]);
        $this->assertNotFalse($item);
        $item->set_hidden(1);
        // The picker's value is the grade item, the activity is derived from it.
        $payload = $this->payload(notificationplugin::TYPE_CONDITION, 'itemgraded', [
            notificationplugin::UI_ACTIVITY => (string) $item->id,
            notificationplugin::UI_OP => '0',
            notificationplugin::UI_GRADE => '5',
        ]);
        $count = $DB->count_records('notificationsagent_rule');
        $context = context_course::instance($this->course->id);

        $this->setUser($this->student);
        $this->assertTrue(has_capability('notificationscondition/itemgraded:itemgraded', $context));
        $this->assertFalse(has_capability('moodle/grade:viewhidden', $context));
        $this->assertTrue(get_fast_modinfo($this->course->id)->get_cm($assign->cmid)->uservisible);
        $this->assertSame('invalidruleelement', $this->import_error($payload));
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));

        $this->setUser($this->teacher);
        $this->assertNull($this->import_error($payload));
        $this->assertSame(++$count, $DB->count_records('notificationsagent_rule'));

        // Control: the same student and save, the item shown.
        $item->set_hidden(0);
        $this->setUser($this->student);
        $this->assertNull($this->import_error($payload));
        $this->assertSame(++$count, $DB->count_records('notificationsagent_rule'));
    }

    /**
     * A restore decides with the user it names, not the session's: as the administrator, who sees every group and
     * item, the stored group B and the hidden item are unresolved for the student and accepted for the teacher.
     */
    public function test_restore_verdict_asks_the_picker_of_the_deciding_user(): void {
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id]);
        $item = \grade_item::fetch([
            'courseid' => $this->course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'assign',
            'iteminstance' => $assign->id,
        ]);
        $item->set_hidden(1);

        $this->setUser($this->teacher);
        $elements = [
            'usergroupadd' => [notificationplugin::UI_ACTIVITY => (string) $this->groupb->id],
            'itemgraded' => [
                notificationplugin::UI_ACTIVITY => (string) $item->id,
                notificationplugin::UI_OP => '0',
                notificationplugin::UI_GRADE => '5',
            ],
        ];
        foreach ($elements as $pluginname => $fields) {
            $this->assertNull($this->import_error($this->payload(notificationplugin::TYPE_CONDITION, $pluginname, $fields)));
            $rule = new rule($this->last_rule_id());

            $this->setAdminUser();
            $this->assertSame(
                rule::RESTORE_UNRESOLVED,
                $rule->restore_verdict((int) $this->course->id, (int) $this->student->id),
                $pluginname
            );
            // Control: the same rule, decided as the teacher.
            $this->assertSame(
                rule::RESTORE_ACCEPTED,
                $rule->restore_verdict((int) $this->course->id, (int) $this->teacher->id),
                $pluginname
            );
            $this->setUser($this->teacher);
        }
    }

    /**
     * A graded-item condition stored before its grade item was recorded names the activity only: the restore decides
     * it by the items the picker offers that activity's writer, so the hidden item is unresolved for the student and
     * accepted for the teacher.
     */
    public function test_restore_verdict_asks_the_picker_for_an_activity_only_condition(): void {
        global $DB;

        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id]);
        $item = \grade_item::fetch([
            'courseid' => $this->course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'assign',
            'iteminstance' => $assign->id,
        ]);
        $item->set_hidden(1);

        $this->setUser($this->teacher);
        $this->assertNull($this->import_error($this->payload(notificationplugin::TYPE_CONDITION, 'itemgraded', [
            notificationplugin::UI_ACTIVITY => (string) $item->id,
            notificationplugin::UI_OP => '0',
            notificationplugin::UI_GRADE => '5',
        ])));
        $ruleid = $this->last_rule_id();
        $row = $DB->get_record(
            'notificationsagent_condition',
            ['ruleid' => $ruleid, 'pluginname' => 'itemgraded'],
            '*',
            MUST_EXIST
        );
        $row->parameters = json_encode(['cmid' => (int) $assign->cmid, 'op' => '>', 'grade' => 5.0]);
        $DB->update_record('notificationsagent_condition', $row);
        $rule = new rule($ruleid);

        $this->setAdminUser();
        $this->assertSame(rule::RESTORE_UNRESOLVED, $rule->restore_verdict((int) $this->course->id, (int) $this->student->id));
        // Control: the same rule, decided as the teacher.
        $this->assertSame(rule::RESTORE_ACCEPTED, $rule->restore_verdict((int) $this->course->id, (int) $this->teacher->id));
    }

    /**
     * The rule card prints a group's name through format_string() for the multilang filter, and plain, as the
     * card's template escapes it once.
     */
    public function test_group_names_on_the_card_go_through_format_string(): void {
        filter_set_global_state('multilang', TEXTFILTER_ON);
        filter_set_applies_to_strings('multilang', true);
        \filter_manager::reset_caches();
        $name = '<span lang="en" class="multilang">One & two</span><span lang="es" class="multilang">Uno</span>';
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id, 'name' => $name]);
        $elements = [
            notificationplugin::TYPE_CONDITION => 'usergroupadd',
            notificationplugin::TYPE_ACTION => 'addusergroup',
        ];

        $this->setUser($this->teacher);
        foreach ($elements as $type => $pluginname) {
            $this->assertNull($this->import_error($this->payload($type, $pluginname, [
                notificationplugin::UI_ACTIVITY => (string) $group->id,
            ])));
            $rule = new rule($this->last_rule_id());
            $loaded = $type === notificationplugin::TYPE_CONDITION ? $rule->get_conditions() : $rule->get_actions();
            $content = [];
            foreach ($loaded as $element) {
                if ($element->get_subtype() === $pluginname) {
                    $element->process_markups($content, (int) $this->course->id);
                }
            }
            $this->assertCount(1, $content, $pluginname);
            $this->assertStringContainsString('One & two', $content[0], $pluginname);
            $this->assertStringNotContainsString('Uno', $content[0], $pluginname);
            $this->assertStringNotContainsString('&amp;', $content[0], $pluginname);
        }
    }
}
