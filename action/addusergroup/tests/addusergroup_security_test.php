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
 * The addusergroup action offers and acts on the groups its owner may manage.
 *
 * @package    notificationsaction_addusergroup
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace notificationsaction_addusergroup;

use local_notificationsagent\evaluationcontext;
use local_notificationsagent\form\editrule_form;
use local_notificationsagent\helper\test\phpunitutil;
use local_notificationsagent\notificationplugin;
use local_notificationsagent\rule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * The capability and the picker of addusergroup.
 */
#[CoversClass(addusergroup::class)]
#[Group('notificationsagent')]
final class addusergroup_security_test extends \advanced_testcase {
    /**
     * The action needs the right to manage groups, besides its own capability.
     */
    public function test_check_capability_needs_managegroups(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $context = \context_course::instance($course->id);
        $ruleobj = new \stdClass();
        $ruleobj->template = rule::RULE_TYPE;
        $subplugin = new addusergroup($ruleobj);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);

        $this->assertTrue($subplugin->check_capability($context, $teacher->id));
        assign_capability('moodle/course:managegroups', CAP_PROHIBIT, $roleid, $context->id);
        $this->assertFalse(has_capability('moodle/course:managegroups', $context, $teacher));
        $this->assertTrue(has_capability('notificationsaction/addusergroup:addusergroup', $context, $teacher));
        $this->assertFalse($subplugin->check_capability($context, $teacher->id));
    }

    /**
     * The picker lists every group for a holder of managecourserule and only their own groups for a rule author without it.
     */
    public function test_picker_lists_own_groups_without_managecourserule(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $author = $generator->create_and_enrol($course, 'student');
        $mine = $generator->create_group(['courseid' => $course->id, 'name' => 'Mine']);
        $theirs = $generator->create_group(['courseid' => $course->id, 'name' => 'Theirs']);
        $generator->create_group_member(['groupid' => $mine->id, 'userid' => $author->id]);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('local/notificationsagent:manageownrule', CAP_ALLOW, $roleid, \context_course::instance($course->id)->id);

        $this->setUser($author);
        $options = $this->picker_options($course);
        $this->assertSame([(int) $mine->id], array_keys($options));

        // Control: a holder of managecourserule sees both, and so does a holder of accessallgroups.
        $this->setUser($teacher);
        $this->assertEqualsCanonicalizing([(int) $mine->id, (int) $theirs->id], array_keys($this->picker_options($course)));
        assign_capability('moodle/site:accessallgroups', CAP_ALLOW, $roleid, \context_course::instance($course->id)->id);
        $this->setUser($author);
        $this->assertEqualsCanonicalizing([(int) $mine->id, (int) $theirs->id], array_keys($this->picker_options($course)));
    }

    /**
     * The options of the group select for the current user.
     *
     * @param \stdClass $course The course.
     * @return array Label by group id.
     */
    private function picker_options(\stdClass $course): array {
        $current = $GLOBALS['USER'];
        $this->setUser(get_admin());
        $ruleid = (new rule())->create((object) [
            'title' => 'Rule',
            'type' => rule::RULE_TYPE,
            'courseid' => $course->id,
            'timesfired' => 1,
            'runtime_group' => ['runtime_days' => 1, 'runtime_hours' => 0, 'runtime_minutes' => 0],
        ]);
        $ruleobj = rule::create_instance($ruleid)->to_record();
        $this->setUser($current);
        $subplugin = new addusergroup($ruleobj);
        $form = new editrule_form(new \moodle_url('/'), [
            'rule' => $ruleobj,
            'timesfired' => rule::MINIMUM_EXECUTION,
            'courseid' => $course->id,
            'getaction' => 'add',
        ]);
        $form->definition();
        $form->definition_after_data();
        $mform = phpunitutil::get_property($form, '_form');
        $subplugin->get_ui($mform, $course->id, notificationplugin::TYPE_ACTION);
        $method = phpunitutil::get_method($subplugin, 'get_name_ui');
        $element = $mform->getElement($method->invoke($subplugin, addusergroup::UI_ACTIVITY));
        $options = [];
        foreach ($element->_options as $option) {
            $options[(int) $option['attr']['value']] = $option['text'];
        }

        return $options;
    }

    /**
     * At run time the owner must still be offered the group by the picker's rule: an owner who holds the action's
     * capability and managegroups but neither accessallgroups nor managecourserule is refused once they have
     * left the group (the control is the same call while they are in it).
     */
    public function test_execute_action_asks_the_owner_group_scope(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $owner = $generator->create_and_enrol($course, 'editingteacher');
        $group = $generator->create_group(['courseid' => $course->id]);
        $coursecontext = \context_course::instance($course->id);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $coursecontext->id);
        assign_capability('local/notificationsagent:managecourserule', CAP_PROHIBIT, $roleid, $coursecontext->id);

        $rule = new rule();
        $rule->set_createdby((int) $owner->id);
        $evalcontext = new evaluationcontext();
        $evalcontext->set_userid((int) $owner->id);
        $evalcontext->set_courseid((int) $course->id);
        $evalcontext->set_rule($rule);
        $subplugin = new addusergroup($rule->to_record());
        $params = json_encode([notificationplugin::UI_ACTIVITY => $group->id]);

        // Convenient facts: the owner holds both capabilities of the action and neither of the wide ones.
        $this->assertTrue($subplugin->check_capability($coursecontext, (int) $owner->id));
        $this->assertFalse(has_capability('moodle/site:accessallgroups', $coursecontext, $owner));
        $this->assertFalse(has_capability('local/notificationsagent:managecourserule', $coursecontext, $owner));

        // Control: while a member of the group, the action runs.
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $owner->id]);
        $this->assertTrue($subplugin->execute_action($evalcontext, $params));
        $this->assertTrue(groups_is_member($group->id, $owner->id));

        // Removed from the group, the same action no longer runs and adds nobody.
        groups_remove_member($group->id, $owner->id);
        $this->assertFalse($subplugin->execute_action($evalcontext, $params));
        $this->assertFalse(groups_is_member($group->id, $owner->id));
    }
}
