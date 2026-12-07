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
 * The forum rights of the owner of a privateforummessage action.
 *
 * @package    notificationsaction_privateforummessage
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace notificationsaction_privateforummessage;

use local_notificationsagent\evaluationcontext;
use local_notificationsagent\form\editrule_form;
use local_notificationsagent\helper\test\phpunitutil;
use local_notificationsagent\notificationplugin;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * The capabilities, the picker and the group rule of privateforummessage.
 */
#[CoversClass(privateforummessage::class)]
#[Group('notificationsagent')]
final class privateforummessage_security_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass Editing teacher, the rule's owner. */
    private \stdClass $teacher;

    /** @var \stdClass A student, whose discussions the action replies to. */
    private \stdClass $student;

    /** @var rule The teacher's rule. */
    private rule $rule;

    /**
     * A course with a teacher who owns a rule, and a student.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($this->teacher);
        $ruleid = (new rule())->create((object) [
            'title' => 'Rule',
            'type' => rule::RULE_TYPE,
            'courseid' => $this->course->id,
            'timesfired' => 1,
            'runtime_group' => ['runtime_days' => 1, 'runtime_hours' => 0, 'runtime_minutes' => 0],
        ]);
        $this->rule = rule::create_instance($ruleid);
        $this->setAdminUser();
    }

    /**
     * Replying needs the forum's own reply rights, besides the action's capability.
     */
    public function test_check_capability_needs_the_forum_reply_rights(): void {
        global $DB;

        $subplugin = new privateforummessage($this->rule->to_record());
        $context = \context_course::instance($this->course->id);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $this->assertTrue($subplugin->check_capability($context, $this->teacher->id));

        foreach (['mod/forum:postprivatereply', 'mod/forum:replypost'] as $capability) {
            assign_capability($capability, CAP_PROHIBIT, $roleid, $context->id);
            $this->assertFalse(has_capability($capability, $context, $this->teacher));
            $own = 'notificationsaction/privateforummessage:privateforummessage';
            $this->assertTrue(has_capability($own, $context, $this->teacher));
            $this->assertFalse($subplugin->check_capability($context, $this->teacher->id), $capability);
            unassign_capability($capability, $roleid, $context->id);
        }
        $this->assertTrue($subplugin->check_capability($context, $this->teacher->id));
    }

    /**
     * An owner outside a thread's group, without accessallgroups, cannot reply to it in a separate-groups forum.
     */
    public function test_separate_groups_thread_needs_the_owner_in_its_group(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $group = $generator->create_group(['courseid' => $this->course->id]);
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $this->student->id]);
        $forum = $generator->create_module('forum', ['course' => $this->course->id, 'groupmode' => SEPARATEGROUPS]);
        $generator->get_plugin_generator('mod_forum')->create_discussion((object) [
            'course' => $this->course->id,
            'forum' => $forum->id,
            'userid' => $this->student->id,
            'groupid' => $group->id,
            'timestart' => 0,
            'timeend' => 0,
            'timemodified' => notificationsagent::now() - HOURSECS,
        ]);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $contextid = \context_course::instance($this->course->id)->id;
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $contextid);

        $this->assertFalse($this->run_action((int) $forum->cmid));
        $this->assertSame(0, $this->count_replies());

        // Control: the owner joins the group, and the reply is written.
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $this->teacher->id]);
        $this->assertNotEmpty($this->run_action((int) $forum->cmid));
        $this->assertSame(1, $this->count_replies());
    }

    /**
     * A forum the viewer cannot see is no choice.
     */
    public function test_picker_hides_forums_the_viewer_cannot_see(): void {
        $generator = $this->getDataGenerator();
        $visible = $generator->create_module('forum', ['course' => $this->course->id, 'name' => 'Open forum']);
        $hidden = $generator->create_module('forum', ['course' => $this->course->id, 'name' => 'Secret forum', 'visible' => 0]);

        $this->setUser($this->student);
        $options = $this->picker_options();
        $this->assertArrayHasKey((int) $visible->cmid, $options);
        $this->assertArrayNotHasKey((int) $hidden->cmid, $options);

        $this->setUser($this->teacher);
        $options = $this->picker_options();
        $this->assertArrayHasKey((int) $hidden->cmid, $options);
    }

    /**
     * The private replies the student received.
     *
     * @return int
     */
    private function count_replies(): int {
        global $DB;

        return $DB->count_records_select('forum_posts', 'privatereplyto = :u', ['u' => $this->student->id]);
    }

    /**
     * Runs the action for the student, as the engine does.
     *
     * @param int $cmid The forum's course module.
     * @return mixed What execute_action() returns.
     */
    private function run_action(int $cmid) {
        $json = json_encode(['title' => 'T', 'message' => 'Body', 'cmid' => $cmid]);
        $context = new evaluationcontext();
        $context->set_rule($this->rule);
        $context->set_courseid($this->course->id);
        $context->set_userid($this->student->id);
        $context->set_params($json);
        $context->set_usertimesfired(1);
        $subplugin = new privateforummessage($this->rule->to_record());
        $subplugin->set_id(1);

        return $subplugin->execute_action($context, $json);
    }

    /**
     * The options of the forum select for the current user.
     *
     * @return array Label by course module id.
     */
    private function picker_options(): array {
        $record = $this->rule->to_record();
        $subplugin = new privateforummessage($record);
        $form = new editrule_form(new \moodle_url('/'), [
            'rule' => $record,
            'timesfired' => rule::MINIMUM_EXECUTION,
            'courseid' => $this->course->id,
            'getaction' => 'add',
        ]);
        $form->definition();
        $form->definition_after_data();
        $mform = phpunitutil::get_property($form, '_form');
        $subplugin->get_ui($mform, $this->course->id, notificationplugin::TYPE_ACTION);
        $method = phpunitutil::get_method($subplugin, 'get_name_ui');
        $element = $mform->getElement($method->invoke($subplugin, privateforummessage::UI_ACTIVITY));
        $options = [];
        foreach ($element->_options as $option) {
            $options[(int) $option['attr']['value']] = $option['text'];
        }

        return $options;
    }
}
