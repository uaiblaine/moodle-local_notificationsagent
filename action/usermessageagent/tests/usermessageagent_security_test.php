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
 * Who a usermessageagent action may message, and as whom a save is judged.
 *
 * @package    notificationsaction_usermessageagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace notificationsaction_usermessageagent;

use core_message\api;
use local_notificationsagent\evaluationcontext;
use local_notificationsagent\rule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * The door of usermessageagent: the recipient, the sender's messaging rights and the validated owner.
 */
#[CoversClass(usermessageagent::class)]
#[Group('notificationsagent')]
final class usermessageagent_security_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass Editing teacher, a holder of managecourserule. */
    private \stdClass $teacher;

    /** @var \stdClass Student who owns a rule: holds the action's capability, not managecourserule. */
    private \stdClass $owner;

    /** @var \stdClass Another student. */
    private \stdClass $other;

    /** @var rule A rule of the teacher. */
    private rule $rule;

    /**
     * A course with a teacher, two students, and a rule of the teacher.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->owner = $generator->create_and_enrol($this->course, 'student');
        $this->other = $generator->create_and_enrol($this->course, 'student');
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
     * Lets the students hold the action's capabilities in the course.
     */
    private function allow_students(): void {
        global $DB;

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $contextid = \context_course::instance($this->course->id)->id;
        assign_capability('notificationsaction/usermessageagent:usermessageagent', CAP_ALLOW, $roleid, $contextid);
        assign_capability('moodle/site:sendmessage', CAP_ALLOW, $roleid, $contextid);
    }

    /**
     * Runs the action for the rule's owner, as the engine does.
     *
     * @param int $ownerid The rule's owner.
     * @param int $recipientid The recipient the action's parameters name.
     * @return mixed What execute_action() returns.
     */
    private function run_action(int $ownerid, int $recipientid) {
        $this->rule->set_createdby($ownerid);
        $json = json_encode(['title' => 'T', 'message' => 'Body', 'user' => $recipientid]);
        $context = new evaluationcontext();
        $context->set_rule($this->rule);
        $context->set_courseid($this->course->id);
        // The user the rule is evaluated for is the owner; the recipient is the one the parameters name.
        $context->set_userid($ownerid);
        $context->set_params($json);
        $context->set_usertimesfired(1);
        $subplugin = new usermessageagent($this->rule->to_record());
        $subplugin->set_id(1);

        return $subplugin->execute_action($context, $json);
    }

    /**
     * An owner without managecourserule reaches nobody but themself: a demoted teacher's rule stops messaging others.
     */
    public function test_owner_without_managecourserule_messages_only_themself(): void {
        $this->allow_students();
        $sink = $this->redirectMessages();
        $context = \context_course::instance($this->course->id);
        $this->assertFalse(has_capability('local/notificationsagent:managecourserule', $context, $this->owner));
        $this->assertTrue(has_capability('notificationsaction/usermessageagent:usermessageagent', $context, $this->owner));

        $this->assertFalse($this->run_action((int) $this->owner->id, (int) $this->other->id));
        $this->assertSame(0, $sink->count());

        // Control: the owner as the recipient, and a holder of managecourserule as the owner.
        $this->assertNotEmpty($this->run_action((int) $this->owner->id, (int) $this->owner->id));
        $this->assertSame(1, $sink->count());
        $this->assertNotEmpty($this->run_action((int) $this->teacher->id, (int) $this->other->id));
        $this->assertSame(2, $sink->count());
        $sink->close();
    }

    /**
     * A recipient who blocked the owner receives no conversation and no message.
     */
    public function test_blocked_owner_sends_nothing(): void {
        // An editing teacher holds messageanyuser in the course, which passes a block by core's own rule: take it away.
        global $DB;
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability(
            'moodle/site:messageanyuser',
            CAP_PROHIBIT,
            $roleid,
            \context_course::instance($this->course->id)->id
        );
        $sink = $this->redirectMessages();
        api::block_user($this->other->id, $this->teacher->id);

        $this->assertFalse($this->run_action((int) $this->teacher->id, (int) $this->other->id));
        $this->assertSame(0, $sink->count());
        $this->assertFalse(api::get_conversation_between_users([$this->teacher->id, $this->other->id]));

        api::unblock_user($this->other->id, $this->teacher->id);
        $this->assertNotEmpty($this->run_action((int) $this->teacher->id, (int) $this->other->id));
        $this->assertSame(1, $sink->count());
        $sink->close();
    }

    /**
     * Validation judges the recipient as the rule's owner, not as the user who runs the save (a restore by an administrator).
     */
    public function test_validation_reads_the_rule_owner(): void {
        $this->allow_students();
        $this->rule->set_createdby((int) $this->owner->id);
        $subplugin = new usermessageagent($this->rule->to_record());
        $subplugin->set_id(1);

        $subplugin->set_parameters(json_encode(['title' => 'T', 'message' => ['text' => 'B'], 'user' => $this->other->id]));
        $errors = [];
        $this->assertFalse($subplugin->validation($this->course->id, $errors));
        $this->assertNotEmpty($errors);

        $subplugin->set_parameters(json_encode(['title' => 'T', 'message' => ['text' => 'B'], 'user' => $this->owner->id]));
        $errors = [];
        $this->assertTrue($subplugin->validation($this->course->id, $errors));
        $this->assertSame([], $errors);

        // The teacher as the owner may pick the other student.
        $this->rule->set_createdby((int) $this->teacher->id);
        $subplugin = new usermessageagent($this->rule->to_record());
        $subplugin->set_id(1);
        $subplugin->set_parameters(json_encode(['title' => 'T', 'message' => ['text' => 'B'], 'user' => $this->other->id]));
        $errors = [];
        $this->assertTrue($subplugin->validation($this->course->id, $errors));
    }

    /**
     * The picker lists the identity fields the viewer may see and only active participants.
     */
    public function test_picker_hides_email_without_identity_right_and_suspended_users(): void {
        global $DB;

        set_config('showuseridentity', '');
        $suspended = $this->getDataGenerator()->create_and_enrol(
            $this->course,
            'student',
            null,
            'manual',
            0,
            0,
            ENROL_USER_SUSPENDED
        );
        $this->setUser($this->teacher);
        $form = $this->picker_options();
        $this->assertArrayHasKey((int) $this->other->id, $form);
        $this->assertArrayNotHasKey((int) $suspended->id, $form);
        foreach ($form as $label) {
            $this->assertStringNotContainsString('@', $label);
        }

        set_config('showuseridentity', 'email');
        $form = $this->picker_options();
        $this->assertStringContainsString($this->other->email, $form[(int) $this->other->id]);
    }

    /**
     * The options of the recipient select the picker builds for the current user.
     *
     * @return array Label by user id.
     */
    private function picker_options(): array {
        $subplugin = new usermessageagent($this->rule->to_record());
        $form = new \local_notificationsagent\form\editrule_form(new \moodle_url('/'), [
            'rule' => $this->rule->to_record(),
            'timesfired' => rule::MINIMUM_EXECUTION,
            'courseid' => $this->course->id,
            'getaction' => 'add',
        ]);
        $form->definition();
        $form->definition_after_data();
        $mform = \local_notificationsagent\helper\test\phpunitutil::get_property($form, '_form');
        $subplugin->get_ui($mform, $this->course->id, \local_notificationsagent\notificationplugin::TYPE_ACTION);
        $method = \local_notificationsagent\helper\test\phpunitutil::get_method($subplugin, 'get_name_ui');
        $element = $mform->getElement($method->invoke($subplugin, usermessageagent::UI_USER));
        $options = [];
        foreach ($element->_options as $option) {
            $options[(int) $option['attr']['value']] = $option['text'];
        }

        return $options;
    }
}
