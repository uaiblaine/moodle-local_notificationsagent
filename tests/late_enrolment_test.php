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
 * Tests of the late-enrolment scheduling of generic rules.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent;

use local_notificationsagent\engine\notificationsagent_engine;
use local_notificationsagent\task\notificationsagent_trigger_cron;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * A student who joins a course after a generic rule fired there is scheduled once, and only while the rule owes them a send.
 *
 * Every rule fires through the condition tasks, the trigger cron and the engine, as on a site; the role assignments go
 * through core's `role_assign()` and the enrolment API, so the observers get the real event.
 */
#[CoversClass(notificationsagent::class)]
#[CoversClass(notificationsagent_trigger_cron::class)]
#[CoversClass(notificationsagent_engine::class)]
#[CoversClass(evaluationcontext::class)]
#[CoversClass(rule::class)]
#[CoversClass(\notificationscondition_coursestart_observer::class)]
#[CoversClass(\notificationscondition_courseend_observer::class)]
#[Group('notificationsagent')]
final class late_enrolment_test extends \advanced_testcase {
    /** @var int Course start, 01/01/2024 10:00:00 */
    private const COURSE_START = 1704099600;

    /** @var int Course end, 30/01/2024 10:00:00 */
    private const COURSE_END = 1706605200;

    /** @var array Condition tasks by condition name */
    private const CONDITION_TASKS = [
        'coursestart' => \notificationscondition_coursestart\task\coursestart_crontask::class,
        'courseend' => \notificationscondition_courseend\task\courseend_crontask::class,
    ];

    /** @var \stdClass The course */
    private \stdClass $course;

    /** @var \context_course Its context */
    private \context_course $coursecontext;

    /**
     * A course with a start and an end date.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        notificationsagent::reset_student_role_ids_cache();
        rule::reset_isgeneric_cache();
        $this->mock_clock_with_frozen(self::COURSE_START);
        $this->course = $this->getDataGenerator()->create_course([
            'startdate' => self::COURSE_START,
            'enddate' => self::COURSE_END,
        ]);
        $this->coursecontext = \context_course::instance((int) $this->course->id);
    }

    /**
     * Each observed condition: its parameters and the moment its generic notification goes out.
     *
     * @return array
     */
    public static function observed_conditions(): array {
        return [
            'coursestart' => ['coursestart', '{"time":86400}', self::COURSE_START + DAYSECS],
            'courseend' => ['courseend', '{"time":864000}', self::COURSE_END - 10 * DAYSECS],
        ];
    }

    /**
     * A student the generic notification reached gets no late trigger from a second student role or a re-enrolment.
     *
     * @param string $condition Condition name
     * @param string $parameters Its parameters
     * @param int $fireat When the generic notification goes out
     * @return void
     */
    #[DataProvider('observed_conditions')]
    public function test_student_already_sent_gets_no_late_trigger(string $condition, string $parameters, int $fireat): void {
        global $DB;

        $sent = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($sent->id, $this->course->id, 'student');
        $ruleid = $this->generic_rule([$condition => $parameters], 1);
        $this->run_condition_tasks([$condition], self::COURSE_START);
        $this->run_trigger_cron($fireat);

        // It went out for the course, and counts for each student it reached.
        $this->assertSame(1, $this->reports($ruleid, (int) $sent->id));
        $this->assertTrue($DB->record_exists('notificationsagent_launched', [
            'ruleid' => $ruleid,
            'courseid' => $this->course->id,
            'userid' => notificationsagent::GENERIC_USERID,
        ]));
        $this->assertTrue($DB->record_exists('notificationsagent_launched', ['ruleid' => $ruleid, 'userid' => $sent->id]));
        $this->assertFalse(notificationsagent::is_ruleoff($ruleid, (int) $sent->id, (int) $this->course->id));

        $late = $fireat + HOURSECS;
        $this->mock_clock_with_frozen($late);
        $copyrole = $this->student_copy_role();
        role_assign($copyrole, $sent->id, $this->coursecontext->id);
        $this->assertTrue(user_has_role_assignment($sent->id, $copyrole, $this->coursecontext->id));
        $this->assertSame(0, $this->triggers($ruleid, (int) $sent->id), 'a second student role of a student already sent');

        $manual = enrol_get_plugin('manual');
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $manual->unenrol_user($instance, $sent->id);
        $this->assertFalse(user_has_role_assignment($sent->id, $copyrole, $this->coursecontext->id));
        $this->getDataGenerator()->enrol_user($sent->id, $this->course->id, 'student');
        $this->assertTrue(is_enrolled($this->coursecontext, $sent->id, '', true));
        $this->assertSame(0, $this->triggers($ruleid, (int) $sent->id), 'a re-enrolment of a student already sent');

        // Control: a student who joins now was not reached, and is scheduled once.
        $newcomer = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($newcomer->id, $this->course->id, 'student');
        $this->assertSame(1, $this->triggers($ruleid, (int) $newcomer->id));

        $this->run_trigger_cron($late);
        $this->assertSame(1, $this->reports($ruleid, (int) $sent->id));
        $this->assertSame(1, $this->reports($ruleid, (int) $newcomer->id));
    }

    /**
     * A student who joined late and was told alone is told nothing again by a cohort that enrols them too, nor by enrolling
     * again, however many times the rule went out before they came.
     *
     * @return void
     */
    public function test_a_second_enrolment_method_tells_a_late_student_nothing_again(): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/cohort/lib.php');
        $fireat = self::COURSE_START + DAYSECS;
        $early = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $ruleid = $this->generic_rule(['coursestart' => '{"time":86400}'], 3);
        $this->run_condition_tasks(['coursestart'], self::COURSE_START);
        foreach ([0, 5, 10] as $day) {
            $this->run_trigger_cron($fireat + $day * DAYSECS);
        }
        $this->assertSame(3, $this->generic_waves($ruleid));
        $this->assertSame(3, $this->reports($ruleid, (int) $early->id));

        $joined = $fireat + 11 * DAYSECS;
        $this->mock_clock_with_frozen($joined);
        $late = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->run_trigger_cron($joined);
        $this->assertSame(1, $this->reports($ruleid, (int) $late->id));

        // A cohort brings them again, past their own interval, with somebody new: the control.
        $second = $joined + 6 * DAYSECS;
        $this->mock_clock_with_frozen($second);
        $new = $this->getDataGenerator()->create_user();
        $cohort = $this->getDataGenerator()->create_cohort();
        cohort_add_member($cohort->id, $late->id);
        cohort_add_member($cohort->id, $new->id);
        set_config('enrol_plugins_enabled', 'manual,cohort');
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        enrol_get_plugin('cohort')->add_instance($this->course, ['customint1' => $cohort->id, 'roleid' => $roleid]);
        $this->assertSame(2, $DB->count_records('role_assignments', [
            'contextid' => $this->coursecontext->id, 'userid' => $late->id, 'roleid' => $roleid,
        ]));
        $this->assertSame(1, $this->triggers($ruleid, (int) $new->id));
        $this->assertSame(0, $this->triggers($ruleid, (int) $late->id));
        $this->run_trigger_cron($second);
        $this->assertSame(1, $this->reports($ruleid, (int) $new->id));
        $this->assertSame(1, $this->reports($ruleid, (int) $late->id));

        // Out of the course and in again.
        $third = $second + 6 * DAYSECS;
        $this->mock_clock_with_frozen($third);
        cohort_remove_member($cohort->id, $late->id);
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->unenrol_user($instance, $late->id);
        $this->assertFalse(is_enrolled($this->coursecontext, $late->id));
        $this->getDataGenerator()->enrol_user($late->id, $this->course->id, 'student');
        $this->run_trigger_cron($third);
        $this->assertSame(1, $this->reports($ruleid, (int) $late->id));
    }

    /**
     * With two firings a student is scheduled only for a generic notification that went out without them, and each
     * student's sends stop at two, the generic ones included.
     *
     * @return void
     */
    public function test_timesfired_counts_every_send_to_the_student(): void {
        global $DB;

        $fireat = self::COURSE_START + DAYSECS;
        $runtime = 5 * DAYSECS;
        $early = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($early->id, $this->course->id, 'student');
        $ruleid = $this->generic_rule(['coursestart' => '{"time":86400}'], 2);
        $this->run_condition_tasks(['coursestart'], self::COURSE_START);
        $this->run_trigger_cron($fireat);
        $this->assertSame(1, $this->reports($ruleid, (int) $early->id));

        // The second generic notification is still due and reaches the early student with everybody.
        $this->mock_clock_with_frozen($fireat + HOURSECS);
        $copyrole = $this->student_copy_role();
        role_assign($copyrole, $early->id, $this->coursecontext->id);
        $this->assertSame(0, $this->triggers($ruleid, (int) $early->id), 'sent once, as many as went out');

        // Control: a student who joins now missed the first one.
        $late = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($late->id, $this->course->id, 'student');
        $this->assertSame(1, $this->triggers($ruleid, (int) $late->id));
        $this->run_trigger_cron($fireat + HOURSECS);
        $this->assertSame(1, $this->reports($ruleid, (int) $late->id));

        // The early student misses the second generic notification.
        $manual = enrol_get_plugin('manual');
        $instance = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $manual->update_user_enrol($instance, $early->id, ENROL_USER_SUSPENDED);
        $this->run_trigger_cron($fireat + $runtime);
        // The only one there now is an hour short of their own interval: the rule waits for them.
        $this->assertSame(1, $this->reports($ruleid, (int) $late->id));
        $this->run_trigger_cron($fireat + $runtime + HOURSECS);
        $this->assertSame(2, (int) $DB->get_field('notificationsagent_launched', 'timesfired', [
            'ruleid' => $ruleid,
            'courseid' => $this->course->id,
            'userid' => notificationsagent::GENERIC_USERID,
        ]));
        $this->assertSame(1, $this->reports($ruleid, (int) $early->id));
        $this->assertSame(2, $this->reports($ruleid, (int) $late->id));

        // Back in the course, the early student is owed the one they missed: scheduled once.
        $back = $fireat + $runtime + 2 * HOURSECS;
        $this->mock_clock_with_frozen($back);
        $manual->update_user_enrol($instance, $early->id, ENROL_USER_ACTIVE);
        role_unassign($copyrole, $early->id, $this->coursecontext->id);
        role_assign($copyrole, $early->id, $this->coursecontext->id);
        $this->assertSame(1, $this->triggers($ruleid, (int) $early->id));
        $this->run_trigger_cron($back);
        $this->assertSame(2, $this->reports($ruleid, (int) $early->id));

        role_unassign($copyrole, $early->id, $this->coursecontext->id);
        role_assign($copyrole, $early->id, $this->coursecontext->id);
        $this->run_trigger_cron($back + 7 * DAYSECS);

        // The students' own triggers come due again after the runtime: two sends each is the limit.
        $this->assertSame(2, $this->reports($ruleid, (int) $early->id));
        $this->assertSame(2, $this->reports($ruleid, (int) $late->id));
    }

    /**
     * A generic rule observed by two conditions writes one late trigger for the student and sends once.
     *
     * @return void
     */
    public function test_two_observed_conditions_write_one_late_trigger(): void {
        $fireat = self::COURSE_END - 10 * DAYSECS;
        $ruleid = $this->generic_rule(['coursestart' => '{"time":86400}', 'courseend' => '{"time":864000}'], 2);
        $this->run_condition_tasks(['coursestart', 'courseend'], self::COURSE_START);
        $this->run_trigger_cron($fireat);
        $this->assertSame(1, $this->generic_waves($ruleid));

        // Both observers have a condition of the rule to schedule from.
        $this->assertCount(1, notificationsagent::get_conditions_by_course('coursestart', (int) $this->course->id));
        $this->assertCount(1, notificationsagent::get_conditions_by_course('courseend', (int) $this->course->id));

        $this->mock_clock_with_frozen($fireat + HOURSECS);
        $late = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($late->id, $this->course->id, 'student');
        $this->assertSame(1, $this->triggers($ruleid, (int) $late->id));

        $this->run_trigger_cron($fireat + HOURSECS);
        $this->assertSame(1, $this->reports($ruleid, (int) $late->id));
    }

    /**
     * Two triggers of one rule and student due in the same run send once, and leave nothing behind: a second evaluation would
     * have who is told once of what they missed wait for another turn.
     *
     * Such rows were written before the late scheduling kept one per rule and student, and two observers racing in two
     * requests can still write them.
     *
     * @return void
     */
    public function test_cron_evaluates_a_rule_and_student_once_per_run(): void {
        global $DB;

        $fireat = self::COURSE_END - 20 * DAYSECS;
        $ruleid = $this->generic_rule(['coursestart' => '{"time":86400}', 'courseend' => '{"time":1728000}'], 2);
        $this->run_condition_tasks(['coursestart', 'courseend'], self::COURSE_START);
        $this->run_trigger_cron($fireat);
        $this->run_trigger_cron($fireat + 5 * DAYSECS);
        $this->assertSame(2, $this->generic_waves($ruleid));

        $due = $fireat + 5 * DAYSECS + HOURSECS;
        $this->mock_clock_with_frozen($due);
        $twice = $this->getDataGenerator()->create_user();
        $once = $this->getDataGenerator()->create_user();
        $conditionids = $DB->get_fieldset_select('notificationsagent_condition', 'id', 'ruleid = ?', [$ruleid]);
        $this->assertCount(2, $conditionids);
        foreach ([[$twice, $conditionids], [$once, [reset($conditionids)]]] as [$user, $ids]) {
            $this->getDataGenerator()->enrol_user($user->id, $this->course->id, 'student');
            $DB->delete_records('notificationsagent_triggers', ['ruleid' => $ruleid, 'userid' => $user->id]);
            foreach ($ids as $conditionid) {
                $DB->insert_record('notificationsagent_triggers', (object) [
                    'ruleid' => $ruleid,
                    'courseid' => $this->course->id,
                    'userid' => $user->id,
                    'conditionid' => $conditionid,
                    'startdate' => $due,
                ]);
            }
        }
        $this->assertSame(2, $this->triggers($ruleid, (int) $twice->id));

        $this->run_trigger_cron($due);
        $this->assertSame(1, $this->reports($ruleid, (int) $twice->id));
        // Control: the cron does evaluate a student's own trigger.
        $this->assertSame(1, $this->reports($ruleid, (int) $once->id));

        $this->run_trigger_cron($due + 5 * DAYSECS);
        $this->assertSame(1, $this->reports($ruleid, (int) $twice->id));
        $this->assertSame(1, $this->reports($ruleid, (int) $once->id));
    }

    /**
     * A rule stored with no interval, as an import once let one be, goes out once in a run however many triggers it has there:
     * the engine finds nothing to wait for between them.
     *
     * @return void
     */
    public function test_cron_sends_a_rule_with_no_interval_once_per_run(): void {
        global $DB;

        $fireat = self::COURSE_START + DAYSECS;
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $ruleid = $this->generic_rule(['coursestart' => '{"time":86400}', 'weekdays' => '{"weekdays":[0,1,2,3,4,5,6]}'], 3);
        $DB->set_field('notificationsagent_rule', 'runtime', 0, ['id' => $ruleid]);
        foreach ($DB->get_fieldset('notificationsagent_condition', 'id', ['ruleid' => $ruleid]) as $conditionid) {
            $DB->insert_record('notificationsagent_triggers', (object) [
                'ruleid' => $ruleid,
                'courseid' => $this->course->id,
                'userid' => notificationsagent::GENERIC_USERID,
                'conditionid' => $conditionid,
                'startdate' => $fireat,
            ]);
        }
        $this->assertSame(2, $this->triggers($ruleid, notificationsagent::GENERIC_USERID));

        $this->run_trigger_cron($fireat);
        $this->assertSame(1, $this->reports($ruleid, (int) $student->id));
        // Control: it goes out again in the next run.
        $this->run_trigger_cron($fireat + HOURSECS);
        $this->assertSame(2, $this->reports($ruleid, (int) $student->id));
    }

    /**
     * A suspended account with an active enrolment gets no late trigger; the same account unsuspended gets one.
     *
     * @param string $condition Condition name
     * @param string $parameters Its parameters
     * @param int $fireat When the generic notification goes out
     * @return void
     */
    #[DataProvider('observed_conditions')]
    public function test_suspended_account_gets_no_late_trigger(string $condition, string $parameters, int $fireat): void {
        global $DB;

        $ruleid = $this->generic_rule([$condition => $parameters], 1);
        $this->run_condition_tasks([$condition], self::COURSE_START);
        $this->run_trigger_cron($fireat);
        $this->assertSame(1, $this->generic_waves($ruleid));

        $this->mock_clock_with_frozen($fireat + HOURSECS);
        $suspended = $this->getDataGenerator()->create_user(['suspended' => 1]);
        $this->getDataGenerator()->enrol_user($suspended->id, $this->course->id, 'student');
        $this->assertTrue(is_enrolled($this->coursecontext, $suspended->id, '', true));
        $this->assertSame(0, $this->triggers($ruleid, (int) $suspended->id));

        // Control: the same account, unsuspended, is scheduled on its next student role.
        $DB->set_field('user', 'suspended', 0, ['id' => $suspended->id]);
        role_assign($this->student_copy_role(), $suspended->id, $this->coursecontext->id);
        $this->assertSame(1, $this->triggers($ruleid, (int) $suspended->id));
    }

    /**
     * A newcomer is scheduled for whatever the rule asks, also while it is paused: it is one observer's to say.
     *
     * @return void
     */
    public function test_a_newcomer_of_a_paused_rule_is_told_when_it_is_resumed(): void {
        global $DB;

        $fireat = self::COURSE_START + DAYSECS;
        $ruleid = $this->generic_rule(['weekdays' => '{"weekdays":[0,1,2,3,4,5,6]}', 'coursestart' => '{"time":86400}'], 1);
        $quiet = $this->generic_rule(['courseend' => '{"time":86400}'], 1);
        $this->run_condition_tasks(['coursestart'], $fireat);
        $this->run_trigger_cron($fireat);
        $this->assertSame(1, $this->generic_waves($ruleid));

        $DB->set_field('notificationsagent_rule', 'status', rule::PAUSE_RULE, ['id' => $ruleid]);
        $this->mock_clock_with_frozen($fireat + HOURSECS);
        $late = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($late->id, $this->course->id, 'student');
        $this->assertSame(1, $this->triggers($ruleid, (int) $late->id));
        $this->assertSame(0, $this->triggers($quiet, (int) $late->id), 'a rule that has not gone out reaches them with everybody');
        $this->run_trigger_cron($fireat + HOURSECS);
        $this->assertSame(0, $this->reports($ruleid, (int) $late->id));

        $DB->set_field('notificationsagent_rule', 'status', rule::RESUME_RULE, ['id' => $ruleid]);
        $this->run_trigger_cron($fireat + 2 * HOURSECS);
        $this->assertSame(1, $this->reports($ruleid, (int) $late->id));
    }

    /**
     * A course rule an administrator owns, made only of generic conditions, with one message action.
     *
     * @param array $conditions Parameters by condition name
     * @param int $timesfired How many times it fires
     * @return int Rule id
     */
    private function generic_rule(array $conditions, int $timesfired): int {
        global $DB, $USER;

        $this->setAdminUser();
        $rule = new rule();
        $ruleid = (int) $rule->create((object) [
            'title' => 'Late enrolment',
            'type' => rule::RULE_TYPE,
            'courseid' => $this->course->id,
            'timesfired' => $timesfired,
            'runtime_group' => ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0],
        ]);
        $this->assertSame((int) get_admin()->id, (int) $USER->id);
        foreach ($conditions as $pluginname => $parameters) {
            $DB->insert_record('notificationsagent_condition', (object) [
                'ruleid' => $ruleid,
                'courseid' => $this->course->id,
                'type' => 'condition',
                'pluginname' => $pluginname,
                'parameters' => $parameters,
                'cmid' => 0,
            ]);
        }
        $DB->insert_record('notificationsagent_action', (object) [
            'ruleid' => $ruleid,
            'courseid' => $this->course->id,
            'type' => 'action',
            'pluginname' => 'messageagent',
            'parameters' => '{"title":"Title","message":{"text":"Message to {User_FirstName}"}}',
        ]);
        notificationsagent::invalidate_conditions_cache();
        rule::reset_isgeneric_cache();
        $this->assertTrue(rule::create_instance($ruleid)->get_isgeneric());

        return $ruleid;
    }

    /**
     * Run the named conditions' scheduled tasks, which write the generic triggers.
     *
     * @param string[] $conditions Condition names
     * @param int $time When the tasks run
     * @return void
     */
    private function run_condition_tasks(array $conditions, int $time): void {
        $this->mock_clock_with_frozen($time);
        foreach ($conditions as $condition) {
            $task = \core\task\manager::get_scheduled_task(self::CONDITION_TASKS[$condition]);
            $task->set_timestarted($time);
            $task->execute();
        }
    }

    /**
     * Run the trigger cron.
     *
     * @param int $time When it runs
     * @return void
     */
    private function run_trigger_cron(int $time): void {
        $this->mock_clock_with_frozen($time);
        $task = \core\task\manager::get_scheduled_task(notificationsagent_trigger_cron::class);
        $task->set_timestarted($time);
        ob_start();
        $task->execute();
        ob_end_clean();
    }

    /**
     * A second role of the student archetype.
     *
     * @return int Role id
     */
    private function student_copy_role(): int {
        $roleid = (int) $this->getDataGenerator()->create_role(['shortname' => 'studentcopy', 'archetype' => 'student']);
        notificationsagent::reset_student_role_ids_cache();
        $this->assertTrue(notificationsagent::is_student_role($roleid));

        return $roleid;
    }

    /**
     * Report rows of a rule for a user in the course.
     *
     * @param int $ruleid Rule id
     * @param int $userid User id
     * @return int
     */
    private function reports(int $ruleid, int $userid): int {
        global $DB;

        return $DB->count_records('notificationsagent_report', [
            'ruleid' => $ruleid,
            'courseid' => $this->course->id,
            'userid' => $userid,
        ]);
    }

    /**
     * Trigger rows of a rule for a user in the course.
     *
     * @param int $ruleid Rule id
     * @param int $userid User id
     * @return int
     */
    private function triggers(int $ruleid, int $userid): int {
        global $DB;

        return $DB->count_records('notificationsagent_triggers', [
            'ruleid' => $ruleid,
            'courseid' => $this->course->id,
            'userid' => $userid,
        ]);
    }

    /**
     * How many times the rule's generic notification went out in the course.
     *
     * @param int $ruleid Rule id
     * @return int
     */
    private function generic_waves(int $ruleid): int {
        global $DB;

        return (int) $DB->get_field('notificationsagent_launched', 'timesfired', [
            'ruleid' => $ruleid,
            'courseid' => $this->course->id,
            'userid' => notificationsagent::GENERIC_USERID,
        ]);
    }
}
