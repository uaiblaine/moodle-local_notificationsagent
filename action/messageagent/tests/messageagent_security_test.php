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
 * A messageagent action reaches only recipients core lets the owner message.
 *
 * @package    notificationsaction_messageagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace notificationsaction_messageagent;

use core_message\api;
use local_notificationsagent\evaluationcontext;
use local_notificationsagent\rule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * The messaging privacy of messageagent.
 */
#[CoversClass(messageagent::class)]
#[Group('notificationsagent')]
final class messageagent_security_test extends \advanced_testcase {
    /**
     * A user who blocked the owner gets no message; unblocked, they get it.
     */
    public function test_blocked_owner_sends_nothing(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        $student = $generator->create_and_enrol($course, 'student');
        // An editing teacher holds messageanyuser in the course, which passes a block by core's own rule: take it away.
        global $DB;
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/site:messageanyuser', CAP_PROHIBIT, $roleid, \context_course::instance($course->id)->id);
        $this->setUser($teacher);
        $ruleid = (new rule())->create((object) [
            'title' => 'Rule',
            'type' => rule::RULE_TYPE,
            'courseid' => $course->id,
            'timesfired' => 1,
            'runtime_group' => ['runtime_days' => 1, 'runtime_hours' => 0, 'runtime_minutes' => 0],
        ]);
        $rule = rule::create_instance($ruleid);
        $this->setAdminUser();
        $json = json_encode(['title' => 'T', 'message' => 'Body']);
        $context = new evaluationcontext();
        $context->set_rule($rule);
        $context->set_courseid($course->id);
        $context->set_userid($student->id);
        $context->set_params($json);
        $context->set_usertimesfired(1);
        $subplugin = new messageagent($rule->to_record());
        $subplugin->set_id(1);
        $sink = $this->redirectMessages();

        api::block_user($student->id, $teacher->id);
        $this->assertFalse($subplugin->execute_action($context, $json));
        $this->assertSame(0, $sink->count());
        $this->assertFalse(api::get_conversation_between_users([$teacher->id, $student->id]));

        api::unblock_user($student->id, $teacher->id);
        $this->assertNotEmpty($subplugin->execute_action($context, $json));
        $this->assertSame(1, $sink->count());
        $sink->close();
    }
}
