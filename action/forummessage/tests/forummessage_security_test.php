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
 * The forum rights of the owner of a forummessage action.
 *
 * @package    notificationsaction_forummessage
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace notificationsaction_forummessage;

use local_notificationsagent\evaluationcontext;
use local_notificationsagent\form\editrule_form;
use local_notificationsagent\helper\test\phpunitutil;
use local_notificationsagent\notificationplugin;
use local_notificationsagent\rule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * The picker and the group rule of forummessage.
 */
#[CoversClass(forummessage::class)]
#[Group('notificationsagent')]
final class forummessage_security_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass Editing teacher, the rule's owner. */
    private \stdClass $teacher;

    /** @var rule The teacher's rule. */
    private rule $rule;

    /**
     * A course with a teacher who owns a rule.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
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
     * A forum the viewer cannot see is no choice.
     */
    public function test_picker_hides_forums_the_viewer_cannot_see(): void {
        $generator = $this->getDataGenerator();
        $student = $generator->create_and_enrol($this->course, 'student');
        $visible = $generator->create_module('forum', ['course' => $this->course->id, 'name' => 'Open forum']);
        $hidden = $generator->create_module('forum', ['course' => $this->course->id, 'name' => 'Secret forum', 'visible' => 0]);

        $this->setUser($student);
        $options = $this->picker_options();
        $this->assertArrayHasKey((int) $visible->cmid, $options);
        $this->assertArrayNotHasKey((int) $hidden->cmid, $options);

        // Control: the teacher sees both.
        $this->setUser($this->teacher);
        $options = $this->picker_options();
        $this->assertArrayHasKey((int) $visible->cmid, $options);
        $this->assertArrayHasKey((int) $hidden->cmid, $options);
    }

    /**
     * A discussion for all participants of a separate-groups forum needs accessallgroups in the owner.
     */
    public function test_separate_groups_forum_needs_accessallgroups(): void {
        global $DB;

        $forum = $this->getDataGenerator()->create_module('forum', [
            'course' => $this->course->id,
            'groupmode' => SEPARATEGROUPS,
        ]);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $contextid = \context_course::instance($this->course->id)->id;
        $json = json_encode(['title' => 'T', 'message' => 'Body', 'cmid' => $forum->cmid]);

        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $contextid);
        $this->assertFalse(has_capability('moodle/site:accessallgroups', \context_module::instance($forum->cmid), $this->teacher));
        $this->assertFalse($this->run_action($json));
        $this->assertSame(0, $DB->count_records('forum_discussions', ['forum' => $forum->id]));

        unassign_capability('moodle/site:accessallgroups', $roleid, $contextid);
        $this->assertNotEmpty($this->run_action($json));
        $this->assertSame(1, $DB->count_records('forum_discussions', ['forum' => $forum->id]));
    }

    /**
     * Core asks accessallgroups for an all-participants discussion in a visible-groups forum too.
     *
     * The no-groups forum is the control that the prohibited owner still posts where core allows it.
     */
    public function test_visible_groups_forum_needs_accessallgroups(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $visible = $generator->create_module('forum', ['course' => $this->course->id, 'groupmode' => VISIBLEGROUPS]);
        $plain = $generator->create_module('forum', ['course' => $this->course->id, 'groupmode' => NOGROUPS]);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $contextid = \context_course::instance($this->course->id)->id;
        $jsonvisible = json_encode(['title' => 'T', 'message' => 'Body', 'cmid' => $visible->cmid]);
        $jsonplain = json_encode(['title' => 'T', 'message' => 'Body', 'cmid' => $plain->cmid]);

        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $contextid);
        $modulecontext = \context_module::instance($visible->cmid);
        $this->assertFalse(has_capability('moodle/site:accessallgroups', $modulecontext, $this->teacher));
        $this->assertFalse($this->run_action($jsonvisible));
        $this->assertSame(0, $DB->count_records('forum_discussions', ['forum' => $visible->id]));
        $this->assertNotEmpty($this->run_action($jsonplain));
        $this->assertSame(1, $DB->count_records('forum_discussions', ['forum' => $plain->id]));

        unassign_capability('moodle/site:accessallgroups', $roleid, $contextid);
        $this->assertNotEmpty($this->run_action($jsonvisible));
        $this->assertSame(1, $DB->count_records('forum_discussions', ['forum' => $visible->id]));
    }

    /**
     * Runs the action for the rule's owner.
     *
     * @param string $json The action's parameters.
     * @return mixed What execute_action() returns.
     */
    private function run_action(string $json) {
        $context = new evaluationcontext();
        $context->set_rule($this->rule);
        $context->set_courseid($this->course->id);
        $context->set_userid($this->teacher->id);
        $context->set_params($json);
        $context->set_usertimesfired(1);
        $subplugin = new forummessage($this->rule->to_record());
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
        $subplugin = new forummessage($record);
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
        $element = $mform->getElement($method->invoke($subplugin, forummessage::UI_ACTIVITY));
        $options = [];
        foreach ($element->_options as $option) {
            $options[(int) $option['attr']['value']] = $option['text'];
        }

        return $options;
    }
}
