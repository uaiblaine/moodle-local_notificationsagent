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
 * Each action asks, when it runs, whether the rule's owner may still have it run.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent;

use context_course;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The run-time door of every action that acts in the owner's name.
 *
 * The owner is an editing teacher of course A, who holds every action's capability by default; each
 * refusal prohibits the one capability of the action in the course and asserts that nothing happened,
 * and its control runs the same action with the capability back.
 */
#[CoversClass(notificationactionplugin::class)]
#[CoversClass(\notificationsaction_addusergroup\addusergroup::class)]
#[CoversClass(\notificationsaction_removeusergroup\removeusergroup::class)]
#[CoversClass(\notificationsaction_bootstrapnotifications\bootstrapnotifications::class)]
#[CoversClass(\notificationsaction_messageagent\messageagent::class)]
#[CoversClass(\notificationsaction_usermessageagent\usermessageagent::class)]
#[CoversClass(\notificationsaction_privateforummessage\privateforummessage::class)]
#[CoversClass(\notificationsaction_forummessage\forummessage::class)]
#[Group('notificationsagent')]
final class action_owner_test extends \advanced_testcase {
    /** @var \stdClass Course A, the rule's course. */
    private \stdClass $coursea;

    /** @var \stdClass Course B, another course. */
    private \stdClass $courseb;

    /** @var \stdClass Editing teacher of course A, the rule's owner. */
    private \stdClass $teacher;

    /** @var \stdClass Student of course A, the user the action runs for. */
    private \stdClass $student;

    /** @var rule The teacher's rule in course A. */
    private rule $rule;

    /**
     * A course rule of the teacher, run by the cron (the administrator's session in a test).
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $this->coursea = $generator->create_course();
        $this->courseb = $generator->create_course();
        $this->teacher = $generator->create_and_enrol($this->coursea, 'editingteacher');
        $this->student = $generator->create_and_enrol($this->coursea, 'student');

        $this->setUser($this->teacher);
        $ruleid = (new rule())->create((object) [
            'title' => 'Rule',
            'type' => rule::RULE_TYPE,
            'courseid' => $this->coursea->id,
            'timesfired' => 1,
            'runtime_group' => ['runtime_days' => 1, 'runtime_hours' => 0, 'runtime_minutes' => 0],
        ]);
        $this->rule = rule::create_instance($ruleid);
        $this->setAdminUser();
    }

    /**
     * Runs an action of the rule for the student in course A, as the engine does.
     *
     * @param string $pluginname The action subplugin.
     * @param array $params The action's stored parameters.
     * @param int|null $userid The user the rule is evaluated for; the student by default.
     * @return mixed What execute_action() returns.
     */
    private function run_action(string $pluginname, array $params, ?int $userid = null) {
        $json = json_encode($params);
        $context = new evaluationcontext();
        $context->set_rule($this->rule);
        $context->set_courseid($this->coursea->id);
        $context->set_userid($userid ?? (int) $this->student->id);
        $context->set_params($json);
        $context->set_usertimesfired(1);
        $class = '\\notificationsaction_' . $pluginname . '\\' . $pluginname;
        $subplugin = new $class($this->rule->to_record());
        $subplugin->set_id(1);

        return $subplugin->execute_action($context, $json);
    }

    /**
     * Takes an action's capability away from the owner's role in course A, or gives it back.
     *
     * @param string $pluginname The action subplugin.
     * @param bool $prohibit True to prohibit, false to restore the default.
     */
    private function prohibit(string $pluginname, bool $prohibit): void {
        global $DB;

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $capability = 'notificationsaction/' . $pluginname . ':' . $pluginname;
        $contextid = context_course::instance($this->coursea->id)->id;
        if ($prohibit) {
            assign_capability($capability, CAP_PROHIBIT, $roleid, $contextid);
        } else {
            unassign_capability($capability, $roleid, $contextid);
        }
        $this->assertSame(
            !$prohibit,
            has_capability($capability, context_course::instance($this->coursea->id), $this->teacher)
        );
    }

    /**
     * addusergroup adds nobody for an owner without its capability.
     */
    public function test_addusergroup_asks_the_owner(): void {
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->coursea->id]);

        $this->prohibit('addusergroup', true);
        $this->assertFalse($this->run_action('addusergroup', ['cmid' => $group->id]));
        $this->assertFalse(groups_is_member($group->id, $this->student->id));

        $this->prohibit('addusergroup', false);
        $this->assertTrue($this->run_action('addusergroup', ['cmid' => $group->id]));
        $this->assertTrue(groups_is_member($group->id, $this->student->id));
    }

    /**
     * addusergroup adds nobody to a group of another course, whatever the stored id says.
     */
    public function test_addusergroup_refuses_a_group_of_another_course_at_run_time(): void {
        $foreign = $this->getDataGenerator()->create_group(['courseid' => $this->courseb->id]);
        $own = $this->getDataGenerator()->create_group(['courseid' => $this->coursea->id]);
        // Enrolled in course B too, so only the action's own check keeps them out of its group.
        $this->getDataGenerator()->enrol_user($this->student->id, $this->courseb->id, 'student');

        $this->assertFalse($this->run_action('addusergroup', ['cmid' => $foreign->id]));
        $this->assertFalse(groups_is_member($foreign->id, $this->student->id));

        $this->assertTrue($this->run_action('addusergroup', ['cmid' => $own->id]));
        $this->assertTrue(groups_is_member($own->id, $this->student->id));
    }

    /**
     * removeusergroup removes nobody for an owner without its capability.
     */
    public function test_removeusergroup_asks_the_owner(): void {
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->coursea->id]);
        groups_add_member($group, $this->student->id);

        $this->prohibit('removeusergroup', true);
        $this->assertFalse($this->run_action('removeusergroup', ['cmid' => $group->id]));
        $this->assertTrue(groups_is_member($group->id, $this->student->id));

        $this->prohibit('removeusergroup', false);
        $this->assertTrue($this->run_action('removeusergroup', ['cmid' => $group->id]));
        $this->assertFalse(groups_is_member($group->id, $this->student->id));
    }

    /**
     * removeusergroup removes nobody from a group of another course, whatever the stored id says.
     */
    public function test_removeusergroup_refuses_a_group_of_another_course_at_run_time(): void {
        $foreign = $this->getDataGenerator()->create_group(['courseid' => $this->courseb->id]);
        $own = $this->getDataGenerator()->create_group(['courseid' => $this->coursea->id]);
        $this->getDataGenerator()->enrol_user($this->student->id, $this->courseb->id, 'student');
        groups_add_member($foreign, $this->student->id);
        groups_add_member($own, $this->student->id);

        $this->assertFalse($this->run_action('removeusergroup', ['cmid' => $foreign->id]));
        $this->assertTrue(groups_is_member($foreign->id, $this->student->id));

        $this->assertTrue($this->run_action('removeusergroup', ['cmid' => $own->id]));
        $this->assertFalse(groups_is_member($own->id, $this->student->id));
    }

    /**
     * bootstrapnotifications queues no pop-up for an owner without its capability.
     */
    public function test_bootstrapnotifications_asks_the_owner(): void {
        global $DB;

        $params = ['message' => 'Pop-up'];
        $this->prohibit('bootstrapnotifications', true);
        $this->assertFalse($this->run_action('bootstrapnotifications', $params));
        $this->assertSame(0, $DB->count_records('notificationsagent_bootstrap', ['userid' => $this->student->id]));

        $this->prohibit('bootstrapnotifications', false);
        $this->assertTrue($this->run_action('bootstrapnotifications', $params));
        $this->assertSame(1, $DB->count_records('notificationsagent_bootstrap', ['userid' => $this->student->id]));
    }

    /**
     * messageagent sends nothing for an owner without its capability.
     */
    public function test_messageagent_asks_the_owner(): void {
        $params = ['title' => 'Title', 'message' => 'Body'];
        $sink = $this->redirectMessages();

        $this->prohibit('messageagent', true);
        $this->assertFalse($this->run_action('messageagent', $params));
        $this->assertSame(0, $sink->count());

        $this->prohibit('messageagent', false);
        $this->assertNotEmpty($this->run_action('messageagent', $params));
        $this->assertSame(1, $sink->count());
        $sink->close();
    }

    /**
     * usermessageagent sends nothing for an owner without its capability.
     */
    public function test_usermessageagent_asks_the_owner(): void {
        $recipient = $this->getDataGenerator()->create_and_enrol($this->coursea, 'student');
        $params = ['title' => 'Title', 'message' => 'Body', 'user' => $recipient->id];
        $sink = $this->redirectMessages();

        $this->prohibit('usermessageagent', true);
        $this->assertFalse($this->run_action('usermessageagent', $params));
        $this->assertSame(0, $sink->count());

        $this->prohibit('usermessageagent', false);
        $this->assertNotEmpty($this->run_action('usermessageagent', $params));
        $this->assertSame(1, $sink->count());
        $sink->close();
    }

    /**
     * privateforummessage replies to nobody for an owner without its capability.
     */
    public function test_privateforummessage_asks_the_owner(): void {
        $forum = $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_instance([
            'course' => $this->coursea->id,
        ]);
        $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_discussion((object) [
            'course' => $this->coursea->id,
            'forum' => $forum->id,
            'userid' => $this->student->id,
            'timestart' => 0,
            'timeend' => 0,
            'timemodified' => notificationsagent::now() - HOURSECS,
        ]);
        $params = ['title' => 'Reply', 'message' => 'Body', 'cmid' => $forum->cmid];

        $this->prohibit('privateforummessage', true);
        $this->assertFalse($this->run_action('privateforummessage', $params));
        $this->assertSame(0, $this->count_private_replies((int) $forum->id));

        $this->prohibit('privateforummessage', false);
        $this->assertNotEmpty($this->run_action('privateforummessage', $params));
        $this->assertSame(1, $this->count_private_replies((int) $forum->id));
    }

    /**
     * The private replies the student received in a forum.
     *
     * @param int $forumid Forum id.
     * @return int
     */
    private function count_private_replies(int $forumid): int {
        global $DB;

        return $DB->count_records_sql(
            'SELECT COUNT(1)
               FROM {forum_posts} p
               JOIN {forum_discussions} d ON d.id = p.discussion
              WHERE d.forum = :forum AND p.privatereplyto = :userid',
            ['forum' => $forumid, 'userid' => $this->student->id]
        );
    }

    /**
     * forummessage asks the owner before it reads the course's news forum, which reading creates: a refused owner
     * leaves the course without one.
     */
    public function test_forummessage_refused_owner_creates_no_news_forum(): void {
        global $DB;

        $params = ['title' => 'Post', 'message' => 'Body', 'cmid' => notificationsagent::FORUM_NEWS_CMID];
        $news = ['course' => $this->coursea->id, 'type' => 'news'];
        $this->assertFalse($DB->record_exists('forum', $news));

        $this->prohibit('forummessage', true);
        $this->assertFalse($this->run_action('forummessage', $params));
        $this->assertFalse($DB->record_exists('forum', $news));

        $this->prohibit('forummessage', false);
        $this->assertNotEmpty($this->run_action('forummessage', $params));
        $forumid = $DB->get_field('forum', 'id', $news, MUST_EXIST);
        $this->assertSame(1, $DB->count_records('forum_discussions', ['forum' => $forumid]));
    }

    /**
     * Turns the owner from an editing teacher of course A into a student of it, or back; the enrolment stays.
     *
     * @param bool $demote True to demote, false to restore the editing teacher role.
     */
    private function demote_owner(bool $demote): void {
        global $DB;

        $context = context_course::instance($this->coursea->id);
        $teacherrole = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        if ($demote) {
            role_unassign($teacherrole, $this->teacher->id, $context->id);
            role_assign($studentrole, $this->teacher->id, $context->id);
        } else {
            role_unassign($studentrole, $this->teacher->id, $context->id);
            role_assign($teacherrole, $this->teacher->id, $context->id);
        }
        $this->assertTrue(is_enrolled($context, $this->teacher->id, '', true));
        $this->assertSame(!$demote, has_capability('local/notificationsagent:managecourserule', $context, $this->teacher));
    }

    /**
     * A demoted owner keeps the action's capability (students hold it) and their own trigger rows, but their
     * rule no longer reaches the other users of the course; it still runs for the owner themself.
     */
    public function test_demoted_owner_reaches_only_themself(): void {
        global $DB;

        $params = ['message' => 'Pop-up'];
        $this->demote_owner(true);
        $this->assertTrue(has_capability(
            'notificationsaction/bootstrapnotifications:bootstrapnotifications',
            context_course::instance($this->coursea->id),
            $this->teacher
        ));

        $this->assertFalse($this->run_action('bootstrapnotifications', $params));
        $this->assertSame(0, $DB->count_records('notificationsagent_bootstrap', ['userid' => $this->student->id]));
        $this->assertFalse($this->run_action('bootstrapnotifications', $params, notificationsagent::GENERIC_USERID));
        $this->assertSame(0, $DB->count_records('notificationsagent_bootstrap', ['userid' => notificationsagent::GENERIC_USERID]));

        $this->assertTrue($this->run_action('bootstrapnotifications', $params, (int) $this->teacher->id));
        $this->assertSame(1, $DB->count_records('notificationsagent_bootstrap', ['userid' => $this->teacher->id]));

        $this->demote_owner(false);
        $this->assertTrue($this->run_action('bootstrapnotifications', $params));
        $this->assertSame(1, $DB->count_records('notificationsagent_bootstrap', ['userid' => $this->student->id]));
    }

    /**
     * The recipient an action names, not the user the rule is evaluated for, is the target owner_may_execute()
     * asks about: a demoted owner's rule evaluated for the owner may not message somebody else.
     */
    public function test_owner_may_execute_asks_about_the_recipient(): void {
        $context = new evaluationcontext();
        $context->set_rule($this->rule);
        $context->set_courseid($this->coursea->id);
        $context->set_userid((int) $this->teacher->id);
        $subplugin = new \notificationsaction_usermessageagent\usermessageagent($this->rule->to_record());
        $method = new \ReflectionMethod($subplugin, 'owner_may_execute');

        $this->demote_owner(true);
        $this->assertFalse($method->invoke($subplugin, $context, null, (int) $this->student->id));
        $this->assertTrue($method->invoke($subplugin, $context, null, (int) $this->teacher->id));
        $this->assertTrue($method->invoke($subplugin, $context));

        $this->demote_owner(false);
        $this->assertTrue($method->invoke($subplugin, $context, null, (int) $this->student->id));
    }

    /**
     * usermessageagent of a demoted owner sends nothing to another user, though the rule is evaluated for the owner.
     */
    public function test_usermessageagent_of_demoted_owner_sends_to_nobody_else(): void {
        $recipient = $this->getDataGenerator()->create_and_enrol($this->coursea, 'student');
        $params = ['title' => 'Title', 'message' => 'Body', 'user' => $recipient->id];
        $sink = $this->redirectMessages();

        $this->demote_owner(true);
        $this->assertFalse($this->run_action('usermessageagent', $params, (int) $this->teacher->id));
        $this->assertSame(0, $sink->count());

        $this->demote_owner(false);
        $this->assertNotEmpty($this->run_action('usermessageagent', $params, (int) $this->teacher->id));
        $this->assertSame(1, $sink->count());
        $sink->close();
    }

    /**
     * Every action and the state its run changes.
     *
     * @return array
     */
    public static function every_action_provider(): array {
        return [
            'addusergroup' => ['addusergroup'],
            'removeusergroup' => ['removeusergroup'],
            'bootstrapnotifications' => ['bootstrapnotifications'],
            'messageagent' => ['messageagent'],
            'usermessageagent' => ['usermessageagent'],
            'privateforummessage' => ['privateforummessage'],
            'forummessage' => ['forummessage'],
        ];
    }

    /**
     * The fixture an action needs in course A, and its stored parameters.
     *
     * @param string $pluginname The action subplugin.
     * @return array The parameters.
     */
    private function prepare(string $pluginname): array {
        $generator = $this->getDataGenerator();
        switch ($pluginname) {
            case 'addusergroup':
                return ['cmid' => $generator->create_group(['courseid' => $this->coursea->id])->id];
            case 'removeusergroup':
                $group = $generator->create_group(['courseid' => $this->coursea->id]);
                groups_add_member($group, $this->student->id);
                return ['cmid' => $group->id];
            case 'bootstrapnotifications':
                return ['message' => 'Pop-up'];
            case 'messageagent':
                return ['title' => 'Title', 'message' => 'Body'];
            case 'usermessageagent':
                $recipient = $generator->create_and_enrol($this->coursea, 'student');
                return ['title' => 'Title', 'message' => 'Body', 'user' => $recipient->id];
            case 'privateforummessage':
                $forum = $generator->get_plugin_generator('mod_forum')->create_instance(['course' => $this->coursea->id]);
                $generator->get_plugin_generator('mod_forum')->create_discussion((object) [
                    'course' => $this->coursea->id,
                    'forum' => $forum->id,
                    'userid' => $this->student->id,
                    'timestart' => 0,
                    'timeend' => 0,
                    'timemodified' => notificationsagent::now() - HOURSECS,
                ]);
                return ['title' => 'Reply', 'message' => 'Body', 'cmid' => $forum->cmid];
            case 'forummessage':
                $forum = $generator->get_plugin_generator('mod_forum')->create_instance(['course' => $this->coursea->id]);
                return ['title' => 'Post', 'message' => 'Body', 'cmid' => $forum->cmid];
        }

        return [];
    }

    /**
     * What every action can change: group memberships, pop-ups, forum posts and messages sent.
     *
     * @param \phpunit_message_sink $sink The message sink.
     * @return array
     */
    private function effects(\phpunit_message_sink $sink): array {
        global $DB;

        return [
            'members' => $DB->count_records('groups_members'),
            'popups' => $DB->count_records('notificationsagent_bootstrap'),
            'posts' => $DB->count_records('forum_posts'),
            'messages' => $sink->count(),
        ];
    }

    /**
     * An owner who can no longer log in runs no action: suspended, set to "nologin" or deleted. Unsuspending is
     * the control, run on the same fixture.
     *
     * @param string $pluginname The action subplugin.
     */
    #[DataProvider('every_action_provider')]
    public function test_owner_who_cannot_log_in_runs_nothing(string $pluginname): void {
        global $DB;

        $params = $this->prepare($pluginname);
        $sink = $this->redirectMessages();
        $before = $this->effects($sink);

        $DB->set_field('user', 'suspended', 1, ['id' => $this->teacher->id]);
        \core\session\manager::destroy_user_sessions($this->teacher->id);
        // The capability a suspended account keeps is the convenient fact; the account is the right one.
        $this->assertTrue(has_capability(
            'notificationsaction/' . $pluginname . ':' . $pluginname,
            context_course::instance($this->coursea->id),
            $this->teacher->id
        ));
        $this->assertFalse($this->run_action($pluginname, $params));
        $this->assertSame($before, $this->effects($sink));

        $DB->set_field('user', 'suspended', 0, ['id' => $this->teacher->id]);
        $DB->set_field('user', 'auth', 'nologin', ['id' => $this->teacher->id]);
        $this->assertFalse($this->run_action($pluginname, $params));
        $this->assertSame($before, $this->effects($sink));

        $DB->set_field('user', 'auth', 'manual', ['id' => $this->teacher->id]);
        $this->assertNotEmpty($this->run_action($pluginname, $params));
        $this->assertNotSame($before, $this->effects($sink));
        $sink->close();
    }

    /**
     * A deleted owner runs no action, and the same rule of an active owner does (the control).
     *
     * delete_user() also removes the owner's enrolments, role assignments and user context, and is_enrolled() skips
     * a row marked deleted, so an owner who holds the capability in the course only is refused before the account
     * check. The account check is kept as defence in depth for an owner who holds the capability above the course
     * (a category manager, who needs no enrolment) and whose row is marked deleted while the deletion's cleanup has
     * not run: the first case builds that owner with set_field(), so only the account check can refuse.
     */
    public function test_deleted_owner_runs_nothing(): void {
        global $DB;

        $params = ['message' => 'Pop-up'];
        $coursecontext = context_course::instance($this->coursea->id);
        $capability = 'notificationsaction/bootstrapnotifications:bootstrapnotifications';
        $rows = fn(): int => $DB->count_records('notificationsagent_bootstrap', ['userid' => $this->student->id]);
        $manager = $this->getDataGenerator()->create_user();
        $categorycontext = $coursecontext->get_parent_context();
        $managerroleid = (int) $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        $this->getDataGenerator()->role_assign($managerroleid, $manager->id, $categorycontext->id);
        // The manager's role is given the course rules too, as a site that delegates them to category managers does.
        assign_capability('local/notificationsagent:managecourserule', CAP_ALLOW, $managerroleid, $categorycontext->id);
        $this->rule->set_createdby($manager->id);

        $DB->set_field('user', 'deleted', 1, ['id' => $manager->id]);
        $this->assertTrue(has_capability($capability, $categorycontext, $manager->id));
        $this->assertTrue(has_capability('local/notificationsagent:managecourserule', $coursecontext, $manager->id));
        $this->assertFalse($this->run_action('bootstrapnotifications', $params));
        $this->assertSame(0, $rows());

        // Control: the same owner, not deleted, runs it.
        $DB->set_field('user', 'deleted', 0, ['id' => $manager->id]);
        $this->assertTrue($this->run_action('bootstrapnotifications', $params));
        $this->assertSame(1, $rows());

        // The teacher's own rule, through core's deletion.
        $this->rule->set_createdby($this->teacher->id);
        $this->assertTrue($this->run_action('bootstrapnotifications', $params));
        $this->assertSame(2, $rows());

        delete_user($DB->get_record('user', ['id' => $this->teacher->id]));
        $this->assertFalse($this->run_action('bootstrapnotifications', $params));
        $this->assertSame(2, $rows());
    }
}
