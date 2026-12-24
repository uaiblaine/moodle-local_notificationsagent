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
 * How rules are scheduled where nobody saved them, and what an upgrade leaves scheduled.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent;

use local_notificationsagent\external\update_rule_status;
use local_notificationsagent\form\editrule_form;
use local_notificationsagent\helper\rule_assignment;
use local_notificationsagent\task\notificationsagent_trigger_cron;
use local_notificationsagent\task\schedule_rules_task;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\Group;

/**
 * Each door that brings a rule to a course schedules it there, and none brings back what is long past.
 */
#[CoversClass(schedule_rules_task::class)]
#[CoversClass(notificationsagent::class)]
#[CoversClass(rule::class)]
#[CoversClass(rule_assignment::class)]
#[CoversClass(update_rule_status::class)]
#[CoversClass(\local_notificationsagent_observer::class)]
#[CoversFunction('local_notificationsagent_upgrade_named_recipients')]
#[CoversFunction('local_notificationsagent_upgrade_settle_triggers')]
#[Group('notificationsagent')]
final class rule_schedule_test extends \advanced_testcase {
    /** @var int Now, in every test: Monday 01/01/2024 09:00 UTC */
    private const NOW = 1704099600;

    /** @var \core\clock The frozen clock of the test */
    private \core\clock $clock;

    /**
     * An administrator at work.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        notificationsagent::reset_student_role_ids_cache();
        (new \ReflectionProperty(notificationsagent::class, 'coursevisibleforrulescache'))->setValue(null, []);
        rule::reset_isgeneric_cache();
        $this->clock = $this->mock_clock_with_frozen(self::NOW);
        $this->setAdminUser();
    }

    /**
     * A rule prepared in a hidden course is scheduled when the course is shown.
     *
     * @return void
     */
    public function test_showing_a_course_schedules_its_rules(): void {
        global $DB;

        $course = $this->course(self::NOW + 3 * DAYSECS, ['visible' => 0]);
        $dates = $this->rule($course->id);
        $students = $this->rule($course->id, [['sessionend', '{"time":' . 7 * DAYSECS . '}']]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->getDataGenerator()->create_user_course_lastaccess($student, $course, self::NOW - DAYSECS);

        // Control: any other edit of the course schedules nothing.
        update_course((object) ['id' => $course->id, 'fullname' => 'Renamed']);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([], $this->dates($dates, $course->id));

        course_change_visibility($course->id, true);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([self::NOW + 5 * DAYSECS], $this->dates($dates, $course->id));
        $this->assertSame([self::NOW + 6 * DAYSECS], $this->dates($students, $course->id));

        // Shown again, it keeps what is scheduled, the interval between two firings included.
        $DB->execute(
            'UPDATE {notificationsagent_triggers} SET ruleoff = ?, startdate = ? WHERE ruleid = ?',
            [self::NOW, self::NOW + 9 * DAYSECS, $dates]
        );
        course_change_visibility($course->id, false);
        course_change_visibility($course->id, true);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([self::NOW + 9 * DAYSECS], $this->dates($dates, $course->id));
    }

    /**
     * Showing a category schedules the rules of its courses that had to wait.
     *
     * @return void
     */
    public function test_showing_a_category_schedules_the_rules_of_its_courses(): void {
        $top = $this->getDataGenerator()->create_category(['visible' => 0]);
        $inner = $this->getDataGenerator()->create_category(['parent' => $top->id]);
        $course = $this->course(self::NOW + 3 * DAYSECS, ['category' => $inner->id]);
        $own = $this->rule($course->id);
        $shared = $this->rule(SITEID, [], [$top->id]);
        $category = \core_course_category::get($top->id);

        $category->update(['name' => 'Still hidden']);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([], $this->dates($own, $course->id));

        \core_course_category::get($top->id)->show();
        if (!\core_course_category::get($inner->id)->visible) {
            \core_course_category::get($inner->id)->show();
        }
        course_change_visibility($course->id, true);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([self::NOW + 5 * DAYSECS], $this->dates($own, $course->id));
        $this->assertSame([self::NOW + 5 * DAYSECS], $this->dates($shared, $course->id));
    }

    /**
     * A category that is shown schedules the rules of its courses with no edit of the courses themselves.
     *
     * @return void
     */
    public function test_a_shown_category_alone_schedules_its_courses(): void {
        $category = $this->getDataGenerator()->create_category();
        $course = $this->course(self::NOW + 3 * DAYSECS, ['category' => $category->id]);
        $ruleid = $this->rule($course->id);
        \core_course_category::get($category->id)->hide();
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([], $this->dates($ruleid, $course->id));
        \core_course_category::get($category->id)->show();
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([self::NOW + 5 * DAYSECS], $this->dates($ruleid, $course->id));
    }

    /**
     * A rule that is resumed is scheduled, as a restored one, which arrives paused, needs.
     *
     * @return void
     */
    public function test_resuming_a_rule_schedules_it(): void {
        $course = $this->course(self::NOW + 3 * DAYSECS);
        $ruleid = $this->rule($course->id);
        $this->assertSame([], update_rule_status::execute($ruleid, true)['warnings']);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([], $this->dates($ruleid, $course->id), 'a pause schedules nothing');
        $this->assertSame([], update_rule_status::execute($ruleid, false)['warnings']);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([self::NOW + 5 * DAYSECS], $this->dates($ruleid, $course->id));
    }

    /**
     * A rule assigned to a course or a category is scheduled there; a date long past is not announced.
     *
     * @return void
     */
    public function test_an_assignment_schedules_the_rule_and_announces_nothing_long_past(): void {
        $category = $this->getDataGenerator()->create_category();
        $direct = $this->course(self::NOW + 3 * DAYSECS);
        $coming = $this->course(self::NOW + 4 * DAYSECS, ['category' => $category->id]);
        $lastweek = $this->course(self::NOW - 8 * DAYSECS, ['category' => $category->id]);
        $lastyear = $this->course(self::NOW - YEARSECS, ['category' => $category->id]);
        $olddirect = $this->course(self::NOW - YEARSECS);
        $ruleid = $this->rule(SITEID);
        $students = $this->rule(SITEID, [['sessionend', '{"time":60}']]);
        $student = $this->getDataGenerator()->create_and_enrol($lastyear, 'student');
        $this->getDataGenerator()->create_user_course_lastaccess($student, $lastyear, self::NOW - YEARSECS);

        foreach ([$ruleid, $students] as $id) {
            rule_assignment::set_assigned_contexts($id, [$category->id], [$direct->id, $olddirect->id]);
        }
        $this->runAdhocTasks(schedule_rules_task::class);
        $schedule = fn() => array_map(
            fn($course) => $this->dates($ruleid, $course->id),
            [$direct, $coming, $lastweek, $lastyear, $olddirect]
        );
        $expected = [[self::NOW + 5 * DAYSECS], [self::NOW + 6 * DAYSECS], [self::NOW], [], []];
        $this->assertSame($expected, $schedule());
        $this->assertSame([], $this->dates($students, $lastyear->id), 'nobody of last year is written to');

        // The nightly task says the same.
        $this->night('coursestart');
        $this->assertSame($expected, $schedule());

        // Control: a save of the rule in the old course asks for it, and gets it.
        rule::create_instance($ruleid)->rebuild_triggers_for_course(
            (int) $lastyear->id,
            notificationsagent::get_rebuild_token($ruleid, (int) $lastyear->id)
        );
        $this->assertSame([self::NOW], $this->dates($ruleid, $lastyear->id));
    }

    /**
     * The tasks that look at dates run every night, so a date is never a month late.
     *
     * @return void
     */
    public function test_the_date_conditions_catch_up_every_night(): void {
        $checked = 0;
        foreach (\core_component::get_plugin_list('notificationscondition') as $name => $dir) {
            $class = "\\notificationscondition_{$name}\\task\\{$name}_crontask";
            if (class_exists($class)) {
                $task = \core\task\manager::get_default_scheduled_task($class);
                $this->assertSame('*', $task->get_day(), $name);
                $checked++;
            }
        }
        $this->assertGreaterThanOrEqual(13, $checked);
    }

    /**
     * An edited site rule is scheduled again, with its new date, in the courses it was scheduled in.
     *
     * @return void
     */
    public function test_an_edited_site_rule_is_scheduled_again(): void {
        global $DB;

        $course = $this->course(self::NOW + 3 * DAYSECS);
        $ruleid = $this->rule(SITEID, [], [], [$course->id]);
        $this->night('coursestart');
        $this->assertSame([self::NOW + 5 * DAYSECS], $this->dates($ruleid, $course->id));

        $conditionid = $DB->get_field('notificationsagent_condition', 'id', ['ruleid' => $ruleid]);
        $data = (object) [
            'title' => 'Edited',
            'type' => rule::RULE_TYPE,
            'courseid' => SITEID,
            'timesfired' => 1,
            'runtime_group' => ['runtime_days' => 1, 'runtime_hours' => 0, 'runtime_minutes' => 0],
            editrule_form::FORM_JSON_CONDITION => json_encode([
                $conditionid => ['pluginname' => 'coursestart', 'action' => editrule_form::FORM_JSON_ACTION_UPDATE],
            ]),
            editrule_form::FORM_JSON_EXCEPTION => '[]',
            editrule_form::FORM_JSON_ACTION => '[]',
            $conditionid . '_coursestart_days' => 7,
            $conditionid . '_coursestart_hours' => 0,
            $conditionid . '_coursestart_minutes' => 0,
        ];
        rule::create_instance($ruleid)->save_form($data);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([self::NOW + 10 * DAYSECS], $this->dates($ruleid, $course->id));
    }

    /**
     * A date rule with a restriction, saved in its course, is due for the course at once and not student by student.
     *
     * @return void
     */
    public function test_a_saved_restriction_schedules_nothing_of_its_own(): void {
        global $CFG, $DB;

        $CFG->enableavailability = 1;
        $course = $this->course(self::NOW + 3 * DAYSECS);
        $this->getDataGenerator()->create_and_enrol($course, 'student');
        $data = (object) [
            'title' => 'Restricted',
            'type' => rule::RULE_TYPE,
            'courseid' => $course->id,
            'timesfired' => 1,
            'runtime_group' => ['runtime_days' => 1, 'runtime_hours' => 0, 'runtime_minutes' => 0],
            editrule_form::FORM_JSON_AC => json_encode([
                'op' => '&',
                'c' => [['op' => '&', 'c' => [['type' => 'date', 'd' => '>=', 't' => self::NOW - YEARSECS]]]],
                'showc' => [true],
            ]),
            editrule_form::FORM_JSON_CONDITION => json_encode([
                1 => ['pluginname' => 'coursestart', 'action' => editrule_form::FORM_JSON_ACTION_INSERT],
            ]),
            editrule_form::FORM_JSON_EXCEPTION => '[]',
            editrule_form::FORM_JSON_ACTION => '[]',
            '1_coursestart_days' => 2,
            '1_coursestart_hours' => 0,
            '1_coursestart_minutes' => 0,
        ];
        $rule = new rule(null, rule::RULE_TYPE, rule::RULE_ADD);
        $rule->save_form($data);
        $this->assertTrue(rule::restricts_audience($rule->get_id()));
        $rows = $DB->get_records('notificationsagent_triggers', ['ruleid' => $rule->get_id()]);
        $this->assertCount(1, $rows);
        $this->assertEquals(notificationsagent::GENERIC_USERID, reset($rows)->userid);
        $this->assertEquals(self::NOW + 5 * DAYSECS, reset($rows)->startdate);
        $this->assertFalse($DB->record_exists_select('notificationsagent_cache', 'userid > 0'));

        // Control: a rule of the restriction alone is each student's.
        $data->{editrule_form::FORM_JSON_CONDITION} = '[]';
        $alone = new rule(null, rule::RULE_TYPE, rule::RULE_ADD);
        $alone->save_form($data);
        $this->assertFalse(rule::restricts_audience($alone->get_id()));
        $this->assertFalse($DB->record_exists('notificationsagent_triggers', [
            'ruleid' => $alone->get_id(),
            'userid' => notificationsagent::GENERIC_USERID,
        ]));
        $this->assertSame(1, $DB->count_records('notificationsagent_triggers', ['ruleid' => $alone->get_id()]));
    }

    /**
     * After the upgrade nothing old goes out: not the triggers passed by, not a stopped repeat, not a date the nightly
     * task had never announced, and not again what a rule had already sent to the person it names.
     *
     * @return void
     */
    public function test_an_upgrade_sends_nothing_old(): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/local/notificationsagent/db/upgradelib.php');
        $sink = $this->redirectMessages();
        $course = $this->course(self::NOW - 5 * DAYSECS);
        $ana = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $bia = $this->getDataGenerator()->create_and_enrol($course, 'student');
        foreach ([$ana, $bia] as $student) {
            $this->getDataGenerator()->create_user_course_lastaccess($student, $course, self::NOW - 40 * DAYSECS);
        }
        // Never announced: its date passed while the course was hidden, three days before the upgrade.
        $missed = $this->rule($course->id);
        // Passed by for Ana, stopped after a first firing for Bia.
        $absent = $this->rule($course->id, [['sessionend', '{"time":60}']], [], [], 5);
        $this->launched($absent, $course->id, (int) $bia->id, 1, self::NOW - 20 * DAYSECS);
        $this->trigger($absent, $course->id, (int) $ana->id, self::NOW - 10 * DAYSECS);
        $this->trigger($absent, $course->id, (int) $bia->id, self::NOW - 19 * DAYSECS, self::NOW - 20 * DAYSECS);
        // Sent to Ana, the person it names, twice of three times, and counted as hers.
        $named = $this->rule($course->id, [], [], [], 3, [
            'usermessageagent',
            json_encode(['title' => 'T', 'message' => ['text' => 'Named'], 'user' => $ana->id]),
        ]);
        $this->launched($named, $course->id, (int) $ana->id, 2, self::NOW - 2 * HOURSECS);
        $this->trigger($named, $course->id, (int) $ana->id, self::NOW + 22 * HOURSECS, self::NOW - 2 * HOURSECS);
        $this->trigger($named, $course->id, notificationsagent::GENERIC_USERID, self::NOW - 3 * HOURSECS);
        // Bia's own rule, which writes to herself, stays hers.
        $own = $this->rule($course->id, [], [], [], 3, [
            'usermessageagent',
            json_encode(['title' => 'T', 'message' => ['text' => 'Own'], 'user' => $bia->id]),
        ]);
        $DB->set_field('notificationsagent_rule', 'createdby', $bia->id, ['id' => $own]);
        $this->launched($own, $course->id, (int) $bia->id, 1, self::NOW - HOURSECS);
        // Due since the last run, when the upgrade began: nothing old about it.
        $fresh = $this->rule($course->id);
        $this->trigger($fresh, $course->id, notificationsagent::GENERIC_USERID, self::NOW - 60);

        local_notificationsagent_upgrade_named_recipients();
        local_notificationsagent_upgrade_settle_triggers(self::NOW - HOURSECS);
        set_config('catchupsince', self::NOW, 'local_notificationsagent');

        $count = fn(int $ruleid, int $userid) => (int) $DB->get_field(
            'notificationsagent_launched',
            'timesfired',
            ['ruleid' => $ruleid, 'courseid' => $course->id, 'userid' => $userid]
        );
        $this->assertSame(2, $count($named, notificationsagent::GENERIC_USERID));
        $this->assertSame(0, $count($own, notificationsagent::GENERIC_USERID));
        $this->assertSame([self::NOW + 22 * HOURSECS], $this->dates($named, $course->id));

        $this->night('coursestart');
        for ($hour = 0; $hour < 5; $hour++) {
            $this->cron(self::NOW + $hour * HOURSECS);
        }
        $this->assertSame(0, $count($missed, notificationsagent::GENERIC_USERID));
        $this->assertSame(0, $count($absent, (int) $ana->id));
        $this->assertSame(1, $count($absent, (int) $bia->id));
        $this->assertTrue(notificationsagent::is_ruleoff($absent, $bia->id, $course->id));
        $this->assertSame(2, $count($named, notificationsagent::GENERIC_USERID));
        $this->assertSame(1, $count($fresh, notificationsagent::GENERIC_USERID), 'the control went out');
        $this->assertCount(2, $sink->get_messages());

        // The repeat the interval was waiting for goes out at its time, once.
        $this->cron(self::NOW + 22 * HOURSECS);
        $this->cron(self::NOW + 23 * HOURSECS);
        $this->assertSame(3, $count($named, notificationsagent::GENERIC_USERID));
        $this->assertCount(3, $sink->get_messages());
    }

    /**
     * Saving a repeating rule again does not make it repeat before its interval ends.
     *
     * @return void
     */
    public function test_a_save_does_not_shorten_the_interval(): void {
        global $DB;

        $course = $this->course(self::NOW - 5 * DAYSECS);
        $this->getDataGenerator()->create_and_enrol($course, 'student');
        $sink = $this->redirectMessages();
        $ruleid = $this->rule($course->id, [], [], [], 3);
        $this->trigger($ruleid, $course->id, notificationsagent::GENERIC_USERID, self::NOW);
        $this->cron(self::NOW);
        $this->assertCount(1, $sink->get_messages());

        // What a save leaves: the row that marked the interval is gone, the condition is true.
        $this->clock->set_to(self::NOW + HOURSECS);
        rule::create_instance($ruleid)->rebuild_triggers_for_course(
            (int) $course->id,
            notificationsagent::get_rebuild_token($ruleid, (int) $course->id)
        );
        $this->assertSame([self::NOW + HOURSECS], $this->dates($ruleid, $course->id));
        for ($hour = 1; $hour < 24; $hour++) {
            $this->cron(self::NOW + $hour * HOURSECS);
        }
        $this->assertCount(1, $sink->get_messages());
        $this->cron(self::NOW + DAYSECS);
        $this->assertCount(2, $sink->get_messages());
    }

    /**
     * A course that starts at a moment.
     *
     * @param int $startdate Its start
     * @param array $options Other fields
     * @return \stdClass
     */
    private function course(int $startdate, array $options = []): \stdClass {
        return $this->getDataGenerator()->create_course($options + ['startdate' => $startdate, 'enddate' => 0]);
    }

    /**
     * An active rule, by default 'two days after the course start', with nothing scheduled.
     *
     * @param int $courseid Its course, or the site course
     * @param array $conditions Each: plugin name, parameters
     * @param int[] $categoryids Categories it is assigned to
     * @param int[] $courseids Other courses it is assigned to
     * @param int $timesfired How many times it fires, a day apart
     * @param array|null $action Plugin name, parameters; a message to each student by default
     * @return int
     */
    private function rule(
        int $courseid,
        array $conditions = [],
        array $categoryids = [],
        array $courseids = [],
        int $timesfired = 1,
        ?array $action = null
    ): int {
        global $DB;

        $ruleid = (int) (new rule())->create((object) [
            'title' => 'Rule',
            'type' => rule::RULE_TYPE,
            'courseid' => $courseid,
            'timesfired' => $timesfired,
            'runtime_group' => ['runtime_days' => 1, 'runtime_hours' => 0, 'runtime_minutes' => 0],
        ]);
        foreach ([CONTEXT_COURSECAT => $categoryids, CONTEXT_COURSE => $courseids] as $level => $objectids) {
            foreach ($objectids as $objectid) {
                $DB->insert_record('notificationsagent_context', (object) [
                    'ruleid' => $ruleid,
                    'contextid' => $level,
                    'objectid' => $objectid,
                ]);
            }
        }
        foreach ($conditions ?: [['coursestart', '{"time":' . 2 * DAYSECS . '}']] as [$name, $parameters]) {
            $DB->insert_record('notificationsagent_condition', (object) [
                'ruleid' => $ruleid,
                'type' => 'condition',
                'pluginname' => $name,
                'parameters' => $parameters,
            ]);
        }
        [$name, $parameters] = $action ?? ['messageagent', '{"title":"T","message":{"text":"Hello"}}'];
        $DB->insert_record('notificationsagent_action', (object) [
            'ruleid' => $ruleid,
            'type' => 'action',
            'pluginname' => $name,
            'parameters' => $parameters,
        ]);
        notificationsagent::invalidate_conditions_cache();
        rule::reset_isgeneric_cache();

        return $ruleid;
    }

    /**
     * When the rule's triggers in a course are due.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course id
     * @return int[]
     */
    private function dates(int $ruleid, int $courseid): array {
        global $DB;

        return array_map('intval', $DB->get_fieldset_select(
            'notificationsagent_triggers',
            'startdate',
            'ruleid = ? AND courseid = ? ORDER BY startdate',
            [$ruleid, $courseid]
        ));
    }

    /**
     * Write a trigger row.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course id
     * @param int $userid User id
     * @param int $startdate When it is due
     * @param int|null $ruleoff When the rule fired, for the row that marks the interval
     * @return void
     */
    private function trigger(int $ruleid, int $courseid, int $userid, int $startdate, ?int $ruleoff = null): void {
        global $DB;

        $DB->insert_record('notificationsagent_triggers', (object) [
            'ruleid' => $ruleid,
            'conditionid' => $DB->get_field('notificationsagent_condition', 'id', ['ruleid' => $ruleid]),
            'courseid' => $courseid,
            'userid' => $userid,
            'startdate' => $startdate,
            'ruleoff' => $ruleoff,
        ]);
    }

    /**
     * Write a count of firings.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course id
     * @param int $userid User id
     * @param int $timesfired How many
     * @param int $time When it last fired
     * @return void
     */
    private function launched(int $ruleid, int $courseid, int $userid, int $timesfired, int $time): void {
        global $DB;

        $DB->insert_record('notificationsagent_launched', (object) [
            'ruleid' => $ruleid,
            'courseid' => $courseid,
            'userid' => $userid,
            'timesfired' => $timesfired,
            'timecreated' => $time,
            'timemodified' => $time,
        ]);
    }

    /**
     * Run a condition's task now.
     *
     * @param string $name Condition name
     * @return void
     */
    private function night(string $name): void {
        $task = \core\task\manager::get_scheduled_task("\\notificationscondition_{$name}\\task\\{$name}_crontask");
        $task->set_timestarted($this->clock->time());
        $this->expectOutputRegex('/.*/s');
        $task->execute();
    }

    /**
     * Run the trigger cron.
     *
     * @param int $time When
     * @return void
     */
    private function cron(int $time): void {
        $this->clock->set_to($time);
        $task = \core\task\manager::get_scheduled_task(notificationsagent_trigger_cron::class);
        $task->set_timestarted($time);
        $this->expectOutputRegex('/.*/s');
        $task->execute();
    }
}
