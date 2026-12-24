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
use local_notificationsagent\task\rebuild_rule_triggers_task;
use local_notificationsagent\task\schedule_rules_task;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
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
#[CoversFunction('local_notificationsagent_upgrade_restricted_rules')]
#[CoversFunction('local_notificationsagent_upgrade_held_dates')]
#[CoversFunction('local_notificationsagent_upgrade_settle_news')]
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

        // Shown again, it keeps what is scheduled, the interval between two firings included, and wakes nobody else.
        $this->classmate($course);
        $DB->execute(
            'UPDATE {notificationsagent_triggers} SET ruleoff = ?, startdate = ? WHERE ruleid = ?',
            [self::NOW, self::NOW + 9 * DAYSECS, $dates]
        );
        course_change_visibility($course->id, false);
        course_change_visibility($course->id, true);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([self::NOW + 9 * DAYSECS], $this->dates($dates, $course->id));
        $this->assertSame([self::NOW + 6 * DAYSECS], $this->dates($students, $course->id));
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
     * What a rule about the course start may have beside it that is true, or holds nobody back, today.
     *
     * @return array
     */
    public static function companions_of_a_date(): array {
        return [
            'weekend exception' => ['weekend', '{}', 1],
            'course end exception' => ['courseend', '{"time":' . DAYSECS . '}', 1],
            'days of the week' => ['weekdays', '{"weekdays":[0,1,2,3,4,5,6]}', 0],
            'dates that have begun' => ['ondates', self::period(-2, 5), 0],
            'group exception, asked of each student' => ['usergroupadd', '{"cmid":0}', 1],
            'available activity exception' => ['activityavailable', '{"cmid":0}', 1],
        ];
    }

    /**
     * A date long past stays unannounced whatever else the rule asks, by the assignment and by each nightly task.
     *
     * @param string $name Condition name
     * @param string $parameters Its parameters
     * @param int $complementary 1 for an exception
     * @return void
     */
    #[DataProvider('companions_of_a_date')]
    public function test_a_second_element_does_not_announce_what_is_long_past(
        string $name,
        string $parameters,
        int $complementary
    ): void {
        global $DB;

        $category = $this->getDataGenerator()->create_category();
        $ends = ['enddate' => self::NOW + 30 * DAYSECS];
        $lastyear = $this->course(self::NOW - YEARSECS, $ends + ['category' => $category->id]);
        $olddirect = $this->course(self::NOW - YEARSECS, $ends);
        $recent = $this->course(self::NOW - 3 * DAYSECS, $ends);
        foreach ([$lastyear, $olddirect, $recent] as $course) {
            $students[] = (int) $this->getDataGenerator()->create_and_enrol($course, 'student')->id;
        }
        $ruleid = $this->rule(SITEID, [
            ['coursestart', '{"time":' . 2 * DAYSECS . '}'],
            [$name, $parameters, $complementary],
        ]);
        $sink = $this->redirectMessages();

        rule_assignment::set_assigned_contexts($ruleid, [$category->id], [$olddirect->id, $recent->id]);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([], $this->dates($ruleid, $lastyear->id));
        $this->assertSame([], $this->dates($ruleid, $olddirect->id));
        $this->assertSame([self::NOW], $this->dates($ruleid, $recent->id), 'control: what began this week is announced');

        // Saturday too, the one day the weekend is looked at.
        foreach ([self::NOW, self::NOW + 5 * DAYSECS] as $night) {
            $this->clock->set_to($night);
            foreach (['coursestart', $name] as $task) {
                // An element only events wake has no task.
                if (class_exists("\\notificationscondition_{$task}\\task\\{$task}_crontask")) {
                    $this->night($task);
                }
            }
            $this->cron($night);
        }
        $this->assertSame([], $this->dates($ruleid, $lastyear->id));
        $this->assertSame([], $this->dates($ruleid, $olddirect->id));
        $this->assertCount(1, $sink->get_messages());
        $this->assertEquals([$students[2]], $DB->get_fieldset('notificationsagent_report', 'userid', ['ruleid' => $ruleid]));
    }

    /**
     * A rule of old dates with an exception about each student stays quiet by the door it came through and by the task
     * that looks at what students submitted.
     *
     * @return void
     */
    public function test_an_exception_about_each_student_does_not_announce_what_is_long_past(): void {
        global $CFG;

        $CFG->enableavailability = 1;
        $sink = $this->redirectMessages();
        $rules = [];
        foreach (['Old' => YEARSECS, 'Recent' => 3 * DAYSECS] as $name => $age) {
            $course = $this->course(self::NOW - $age, ['visible' => 0]);
            $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
            $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
            get_file_storage()->create_file_from_string([
                'contextid' => \context_module::instance($assign->cmid)->id,
                'component' => 'assignsubmission_file',
                'filearea' => 'submission_files',
                'itemid' => 1,
                'filepath' => '/',
                'filename' => 'work.txt',
                'userid' => $student->id,
                'timemodified' => self::NOW - DAYSECS,
            ], 'Work');
            $start = ['coursestart', '{"time":' . 2 * DAYSECS . '}'];
            $outside = ['usergroupadd', json_encode(['cmid' => (int) $group->id]), 1];
            $open = ['ac', json_encode([
                'op' => '&',
                'c' => [['type' => 'date', 'd' => '>=', 't' => self::NOW - 2 * YEARSECS]],
                'showc' => [true],
            ])];
            $submitted = ['activitylastsend', json_encode(['time' => 7 * DAYSECS, 'cmid' => (int) $assign->cmid]), 1];
            $waits = ['forumnoreply', json_encode(['time' => DAYSECS, 'cmid' => $this->unanswered($course, $student)]), 1];
            $graded = ['itemgraded', json_encode(['cmid' => (int) $assign->cmid, 'op' => '>=', 'grade' => 5]), 1];
            $text = fn(string $text) => ['messageagent', json_encode(['title' => 'T', 'message' => ['text' => "$name $text"]])];
            $rules[$name] = [
                $this->rule($course->id, [$start, $outside], [], [], 1, $text('group')),
                $this->rule($course->id, [$start, $outside, $open], [], [], 1, $text('restricted')),
                $this->rule($course->id, [$start, $submitted], [], [], 1, $text('submitted')),
                $this->rule($course->id, [$start, $graded], [], [], 1, $text('graded')),
                $this->rule($course->id, [$start, $waits], [], [], 1, $text('thread')),
            ];
            $courses[$name] = $course;
            course_change_visibility($course->id, true);
        }
        $this->runAdhocTasks(schedule_rules_task::class);
        foreach ($rules['Recent'] as $ruleid) {
            $this->assertSame([self::NOW], $this->dates($ruleid, $courses['Recent']->id), 'control: this week is announced');
        }
        foreach ($rules['Old'] as $ruleid) {
            $this->assertSame([], $this->dates($ruleid, $courses['Old']->id));
        }
        foreach (['coursestart', 'activitylastsend', 'forumnoreply'] as $task) {
            $this->night($task);
        }
        $this->cron(self::NOW + HOURSECS);
        $sent = fn() => array_map(fn($message) => trim(strip_tags($message->fullmessage)), $sink->get_messages());
        $expected = ['Recent group', 'Recent restricted', 'Recent submitted', 'Recent graded'];
        $this->assertEqualsCanonicalizing($expected, $sent());

        // The thread holds its rule until somebody answers it.
        $this->answer_threads();
        $this->night('forumnoreply');
        $this->cron(self::NOW + 2 * HOURSECS);
        $this->assertEqualsCanonicalizing([...$expected, 'Recent thread'], $sent());
    }

    /**
     * A rule with several dates is due at the latest: one still to come is scheduled though another is long past.
     *
     * @return void
     */
    public function test_a_date_still_to_come_is_scheduled_beside_one_long_past(): void {
        $course = $this->course(self::NOW - YEARSECS);
        $start = ['coursestart', '{"time":' . 2 * DAYSECS . '}'];
        $dates = $this->rule(SITEID, [$start, ['ondates', self::period(3, 9)]]);
        // What a student did or did not do is news whenever the course began.
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->getDataGenerator()->create_user_course_lastaccess($student, $course, self::NOW - DAYSECS);
        $absent = $this->rule(SITEID, [$start, ['sessionend', '{"time":' . 7 * DAYSECS . '}']]);
        foreach ([$dates, $absent] as $ruleid) {
            rule_assignment::set_assigned_contexts($ruleid, [], [$course->id]);
        }
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([self::NOW + 3 * DAYSECS], $this->dates($dates, $course->id));
        $this->assertSame([self::NOW + 6 * DAYSECS], $this->dates($absent, $course->id));
    }

    /**
     * New content waits for a paused rule: the resume, which cannot know of it, takes nothing away.
     *
     * @return void
     */
    public function test_a_resume_keeps_the_new_content_a_rule_was_holding(): void {
        global $DB;

        $course = $this->course(self::NOW - 5 * DAYSECS);
        $this->getDataGenerator()->create_and_enrol($course, 'student');
        $text = fn(string $text) => ['messageagent', json_encode(['title' => 'T', 'message' => ['text' => $text]])];
        $news = ['activitynewcontent', '{"modname":"page"}'];
        $ruleids = [
            $this->rule($course->id, [$news], [], [], 1, $text('Alone')),
            $this->rule($course->id, [$news, ['weekdays', '{"weekdays":[0,1,2,3,4,5,6]}']], [], [], 1, $text('Weekday')),
        ];
        $quiet = $this->rule($course->id, [['activitynewcontent', '{"modname":"quiz"}']], [], [], 1, $text('Quiet'));
        $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $sink = $this->redirectMessages();

        foreach ([...$ruleids, $quiet] as $ruleid) {
            $this->assertSame([], update_rule_status::execute($ruleid, true)['warnings']);
        }
        $this->cron(self::NOW + HOURSECS);
        $this->assertCount(0, $sink->get_messages(), 'a paused rule waits');
        foreach ([...$ruleids, $quiet] as $ruleid) {
            $this->assertSame([], update_rule_status::execute($ruleid, false)['warnings']);
        }
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertCount(2, $DB->get_records('notificationsagent_cache', ['pluginname' => 'activitynewcontent']));
        $this->cron(self::NOW + 2 * HOURSECS);
        $this->cron(self::NOW + 3 * HOURSECS);
        $sent = array_map(fn($message) => trim(strip_tags($message->fullmessage)), $sink->get_messages());
        $this->assertEqualsCanonicalizing(['Alone', 'Weekday'], $sent);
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
     * An edited site rule has its new date where it was waiting, as soon as the trigger task has run.
     *
     * @return void
     */
    public function test_an_edited_site_rule_is_scheduled_again(): void {
        $course = $this->course(self::NOW + 3 * DAYSECS);
        $ruleid = $this->rule(SITEID, [], [], [$course->id]);
        $this->night('coursestart');
        $this->assertSame([self::NOW + 5 * DAYSECS], $this->dates($ruleid, $course->id));

        $this->edit($ruleid, SITEID, 7);
        $this->cron(self::NOW);
        $this->assertSame([self::NOW + 10 * DAYSECS], $this->dates($ruleid, $course->id));
    }

    /**
     * A site rule that had gone out, or had stopped, in the courses of past years does not start again there when it is
     * edited: the marks an upgrade leaves are of what is over.
     *
     * @return void
     */
    public function test_an_edit_of_a_site_rule_leaves_what_is_over(): void {
        global $DB;

        $old = $this->course(self::NOW - YEARSECS);
        $current = $this->course(self::NOW - DAYSECS);
        foreach ([$old, $current] as $course) {
            $this->getDataGenerator()->create_and_enrol($course, 'student');
        }
        $courseids = [$old->id, $current->id];
        $finished = $this->rule(SITEID, [], [], $courseids);
        $stopped = $this->rule(SITEID, [], [], $courseids, 5);
        foreach ([$finished => 1, $stopped => 2] as $ruleid => $timesfired) {
            $this->launched($ruleid, $old->id, notificationsagent::GENERIC_USERID, $timesfired, self::NOW - 300 * DAYSECS);
            $this->trigger($ruleid, $old->id, notificationsagent::GENERIC_USERID, 0, self::NOW - 300 * DAYSECS);
        }
        $DB->set_field('notificationsagent_triggers', 'startdate', null);
        $this->night('coursestart');
        $sink = $this->redirectMessages();

        // One is to go out twice from now on, a word of the other is corrected.
        $this->edit($finished, SITEID, 2, 2);
        $this->edit($stopped, SITEID, 2);
        for ($day = 0; $day < 4; $day++) {
            $this->runAdhocTasks(schedule_rules_task::class);
            $this->cron(self::NOW + $day * DAYSECS);
            $this->night('coursestart');
        }
        foreach ([$finished => 2, $stopped => 3] as $ruleid => $times) {
            $this->assertEquals(
                array_fill(0, $times, $current->id),
                $DB->get_fieldset('notificationsagent_report', 'courseid', ['ruleid' => $ruleid]),
                'control: it goes out in the course that has just begun, and in no other'
            );
        }
        $this->assertCount(5, $sink->get_messages());
    }

    /**
     * One student who opens a course of last year is no reason to write to its class when a site rule is edited.
     *
     * @return void
     */
    public function test_an_edit_of_a_site_rule_reaches_only_whom_it_waited_for(): void {
        global $DB;

        $category = $this->getDataGenerator()->create_category();
        $old = $this->course(self::NOW - YEARSECS, ['category' => $category->id]);
        $ruleid = $this->rule(SITEID, [['sessionend', '{"time":' . 7 * DAYSECS . '}']]);
        [$ana, $bruno] = [$this->classmate($old), $this->classmate($old)];
        rule_assignment::set_assigned_contexts($ruleid, [$category->id]);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->visit($old, $ana);
        $this->assertSame([self::NOW + 7 * DAYSECS], $this->dates($ruleid, $old->id));
        $sink = $this->redirectMessages();

        $this->save($ruleid, SITEID, ['sessionend' => ['days' => 3, 'hours' => 0, 'minutes' => 0]]);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->cron(self::NOW + HOURSECS);
        $this->assertSame([], $sink->get_messages());
        $this->cron(self::NOW + 3 * DAYSECS + HOURSECS);
        $this->assertCount(1, $sink->get_messages());
        $told = $DB->get_fieldset('notificationsagent_report', 'userid', ['ruleid' => $ruleid]);
        $this->assertEquals([$ana->id], $told, "control: the edit counts for whom the rule waited, not for {$bruno->id}");
    }

    /**
     * A site rule about each student that an edit leaves with dates alone is scheduled as after an assignment: what waited
     * for one student does not announce the start of a course that began long ago to its class.
     *
     * @return void
     */
    public function test_an_edit_into_a_rule_of_dates_announces_nothing_long_past(): void {
        global $DB;

        // Over, just begun, and under way since long before the rule's date was news.
        $courses = array_map(fn(int $days) => $this->course(self::NOW - $days * DAYSECS), [365, 1, 60]);
        $class = [];
        foreach ($courses as $course) {
            $class[$course->id] = [$this->classmate($course), $this->classmate($course)];
        }
        $ruleid = $this->rule(SITEID, [
            ['coursestart', '{"time":' . 2 * DAYSECS . '}'],
            ['sessionend', '{"time":' . 7 * DAYSECS . '}'],
        ], [], array_column($courses, 'id'));
        foreach ($courses as $course) {
            $this->visit($course, $class[$course->id][0]);
            $this->assertCount(1, $this->dates($ruleid, $course->id));
        }
        $sink = $this->redirectMessages();

        $this->save($ruleid, SITEID, ['coursestart' => ['days' => 2, 'hours' => 0, 'minutes' => 0], 'sessionend' => null]);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->cron(self::NOW + HOURSECS);
        $this->night('coursestart');
        $this->assertSame([], $this->dates($ruleid, $courses[0]->id));
        $this->assertSame([], $this->dates($ruleid, $courses[2]->id));
        $this->assertSame([self::NOW + DAYSECS], $this->dates($ruleid, $courses[1]->id));
        $this->cron(self::NOW + DAYSECS);
        $this->assertCount(2, $sink->get_messages());
        $this->assertEqualsCanonicalizing(
            array_column($class[$courses[1]->id], 'id'),
            $DB->get_fieldset('notificationsagent_report', 'userid', ['ruleid' => $ruleid])
        );
    }

    /**
     * What a rule about each student may have beside it that tells nothing of the course.
     *
     * @return array
     */
    public static function companions_of_an_absence(): array {
        return [
            'days of the week' => ['weekdays', '{"weekdays":[1]}', 0],
            'weekend exception' => ['weekend', '{}', 1],
            'dates that have begun' => ['ondates', self::period(-2, 9), 0],
            'dates to come' => ['ondates', self::period(3, 9), 0],
        ];
    }

    /**
     * Neither an assignment to a category nor the nights after it write to the class of a past year that it is absent: each
     * student is woken by what they do.
     *
     * @param string $name Condition name
     * @param string $parameters Its parameters
     * @param int $complementary 1 for an exception
     * @return void
     */
    #[DataProvider('companions_of_an_absence')]
    public function test_the_nights_leave_an_old_class_to_what_its_students_do(
        string $name,
        string $parameters,
        int $complementary
    ): void {
        global $DB;

        $category = $this->getDataGenerator()->create_category();
        $courses = [];
        // They have not ended yet, or the calendar would leave them alone too.
        $options = ['category' => $category->id, 'enddate' => self::NOW + 30 * DAYSECS];
        for ($i = 0; $i < 2; $i++) {
            $courses[] = $course = $this->course(self::NOW - YEARSECS, $options);
            $ana = $this->classmate($course);
            $this->classmate($course);
        }
        $companion = [$name, $parameters, $complementary];
        $absent = $this->rule(SITEID, [['sessionend', '{"time":' . 7 * DAYSECS . '}'], $companion]);
        // Nothing a student does wakes a number of times: such a rule is still the calendar's to wake.
        $counted = $this->rule(SITEID, [['numberoftimes', '{"time":' . DAYSECS . ',"times":1}'], $companion]);
        foreach ([$absent, $counted] as $ruleid) {
            rule_assignment::set_assigned_contexts($ruleid, [$category->id]);
        }
        $sink = $this->redirectMessages();
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->visit($course, $ana);

        for ($day = 0; $day <= 7; $day++) {
            $this->clock->set_to(self::NOW + $day * DAYSECS);
            $this->night($name);
            $this->cron(self::NOW + $day * DAYSECS);
            if ($day < 7) {
                $this->assertFalse($DB->record_exists('notificationsagent_report', ['ruleid' => $absent]), "day {$day}");
            }
        }
        $this->assertEquals(
            [$ana->id],
            $DB->get_fieldset('notificationsagent_report', 'userid', ['ruleid' => $absent]),
            'control: who came back, and stayed away again, is told'
        );
        $this->assertSame(4, $DB->count_records('notificationsagent_report', ['ruleid' => $counted]));
        $this->assertCount(5, $sink->get_messages());
    }

    /**
     * A night looks at every course of a rule evaluated student by student, not only at the first one.
     *
     * @return void
     */
    public function test_a_night_schedules_the_students_of_every_course(): void {
        global $CFG, $DB;

        $CFG->enableavailability = 1;
        $category = $this->getDataGenerator()->create_category();
        for ($i = 0; $i < 3; $i++) {
            $course = $this->course(self::NOW - DAYSECS, ['category' => $category->id]);
            $courseids[] = $course->id;
            $this->classmate($course);
        }
        $start = ['coursestart', '{"time":' . 2 * DAYSECS . '}'];
        $dates = $this->rule(SITEID, [$start, ['usergroupadd', '{"cmid":0}', 1]], [$category->id]);
        $restricted = $this->rule(SITEID, [['ac', json_encode([
            'op' => '&',
            'c' => [['type' => 'date', 'd' => '>=', 't' => self::NOW - DAYSECS]],
            'showc' => [true],
        ])]], [$category->id]);
        $this->night('coursestart');
        $this->night('ac');
        foreach ([$dates => self::NOW + DAYSECS, $restricted => self::NOW] as $ruleid => $due) {
            foreach ($courseids as $courseid) {
                $this->assertSame([$due], $this->dates($ruleid, $courseid));
            }
        }
        $this->assertFalse($DB->record_exists('notificationsagent_triggers', ['userid' => notificationsagent::GENERIC_USERID]));
    }

    /**
     * A rule an older version had stopped for a student starts again with what that student does, and for nobody else.
     *
     * @return void
     */
    public function test_a_stopped_rule_starts_again_with_what_the_student_does(): void {
        global $DB;

        $course = $this->course(self::NOW - DAYSECS);
        [$ana, $bruno] = [$this->classmate($course), $this->classmate($course)];
        $ruleid = $this->rule(SITEID, [
            ['sessionend', '{"time":' . 7 * DAYSECS . '}'],
            ['coursestart', '{"time":' . 2 * DAYSECS . '}'],
        ], [], [$course->id], 3);
        foreach ([$ana, $bruno] as $student) {
            $this->launched($ruleid, $course->id, (int) $student->id, 1, self::NOW - 60 * DAYSECS);
            $this->trigger($ruleid, $course->id, (int) $student->id, 0, self::NOW - 60 * DAYSECS);
        }
        $DB->set_field('notificationsagent_triggers', 'startdate', null, []);
        $sink = $this->redirectMessages();

        $this->visit($course, $ana);
        $this->assertSame([self::NOW + 7 * DAYSECS], array_values(array_filter($this->dates($ruleid, $course->id))));
        for ($day = 0; $day <= 7; $day++) {
            $this->clock->set_to(self::NOW + $day * DAYSECS);
            $this->night('coursestart');
            $this->cron(self::NOW + $day * DAYSECS);
        }
        $this->assertCount(1, $sink->get_messages());
        $this->assertEquals([$ana->id], $DB->get_fieldset('notificationsagent_report', 'userid', ['ruleid' => $ruleid]));
        $this->assertTrue(notificationsagent::is_ruleoff($ruleid, $bruno->id, $course->id));

        // An event that gives the rule nothing to wait for leaves the mark: the dates would bring the rule back.
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $outside = ['usergroupadd', json_encode(['cmid' => (int) $group->id]), 1];
        $dates = $this->rule($course->id, [['coursestart', '{"time":' . 2 * DAYSECS . '}'], $outside], [], [], 3);
        $DB->set_field('notificationsagent_condition', 'cmid', $group->id, ['ruleid' => $dates, 'pluginname' => 'usergroupadd']);
        notificationsagent::invalidate_conditions_cache();
        $exceptionid = $DB->get_field('notificationsagent_condition', 'id', ['ruleid' => $dates, 'pluginname' => 'usergroupadd']);
        $this->trigger($dates, $course->id, (int) $bruno->id, 0, self::NOW - 60 * DAYSECS);
        $mark = ['ruleid' => $dates, 'userid' => $bruno->id];
        $DB->set_field('notificationsagent_triggers', 'conditionid', $exceptionid, $mark);
        $DB->set_field('notificationsagent_triggers', 'startdate', null, $mark);
        groups_add_member($group->id, $bruno->id);
        $this->assertTrue(notificationsagent::is_ruleoff($dates, $bruno->id, $course->id));
        groups_remove_member($group->id, $bruno->id);
        $this->assertCount(1, array_filter($this->dates($dates, $course->id)), 'control: leaving the group is news');
    }

    /**
     * What a rule may ask that has no date and is about no student in particular.
     *
     * @return array
     */
    public static function rules_without_a_date(): array {
        $law = ['type' => 'profile', 'sf' => 'department', 'op' => 'isequalto', 'v' => 'Law'];

        return [
            'restriction' => ['ac', json_encode(['op' => '&', 'c' => [$law], 'showc' => [true]]), 1],
            'days of the week' => ['weekdays', '{"weekdays":[0,1,2,3,4,5,6]}', 2],
        ];
    }

    /**
     * A rule with no date of its own that nights or an assignment bring to a category reaches the courses that are under way:
     * not those that have ended, nor, where no end date tells, those from before the upgrade or older than a course lasts.
     *
     * @param string $name Condition name
     * @param string $parameters Its parameters
     * @param int $reached How many of the two students of a course the rule is for
     * @return void
     */
    #[DataProvider('rules_without_a_date')]
    public function test_a_rule_without_a_date_leaves_the_courses_that_are_over(
        string $name,
        string $parameters,
        int $reached
    ): void {
        global $CFG, $DB;

        $CFG->enableavailability = 1;
        $category = $this->getDataGenerator()->create_category();
        $courses = [
            'before the upgrade' => $this->course(self::NOW - 60 * DAYSECS, ['category' => $category->id]),
            'ended' => $this->course(self::NOW - 5 * DAYSECS, ['category' => $category->id, 'enddate' => self::NOW - HOURSECS]),
            'under way' => $this->course(
                self::NOW - 60 * DAYSECS,
                ['category' => $category->id, 'enddate' => self::NOW + 30 * DAYSECS]
            ),
            'just begun' => $this->course(self::NOW - DAYSECS, ['category' => $category->id]),
        ];
        foreach ($courses as $course) {
            $DB->set_field('user', 'department', 'Law', ['id' => $this->classmate($course)->id]);
            $this->classmate($course);
        }
        set_config('catchupsince', self::NOW - 10 * DAYSECS, 'local_notificationsagent');
        $sink = $this->redirectMessages();
        $told = function (int $ruleid) use ($DB, $courses): array {
            $counts = $DB->get_records_sql_menu(
                'SELECT courseid, COUNT(1) FROM {notificationsagent_report} WHERE ruleid = ? GROUP BY courseid',
                [$ruleid]
            );
            return array_filter(array_map(fn($course) => (int) ($counts[$course->id] ?? 0), $courses));
        };
        $underway = ['under way' => $reached, 'just begun' => $reached];

        $upgraded = $this->rule(SITEID, [[$name, $parameters]], [$category->id]);
        $this->night($name);
        $this->cron(self::NOW);
        $this->assertSame($underway, $told($upgraded), 'the night');

        $assigned = $this->rule(SITEID, [[$name, $parameters]]);
        rule_assignment::set_assigned_contexts($assigned, [$category->id]);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->cron(self::NOW);
        $this->assertSame($underway, $told($assigned), 'the assignment');

        // The course a rule was written in is its author's choice, until it ends; a save is asked nothing at all.
        $own = [];
        foreach (['before the upgrade', 'ended'] as $which) {
            $own[$which] = $this->rule((int) $courses[$which]->id, [[$name, $parameters]]);
        }
        $this->night($name);
        $this->cron(self::NOW);
        $this->assertSame(['before the upgrade' => $reached], $told($own['before the upgrade']));
        $this->assertSame([], $told($own['ended']));
        $ended = (int) $courses['ended']->id;
        rule::create_instance($own['ended'])->rebuild_triggers_for_course(
            $ended,
            notificationsagent::get_rebuild_token($own['ended'], $ended)
        );
        $this->cron(self::NOW);
        $this->assertSame(['ended' => $reached], $told($own['ended']), 'control: saved there');

        // Years after the upgrade a course with no end date is taken to last as long as the courses of the site do.
        set_config('catchupsince', self::NOW - 2 * YEARSECS, 'local_notificationsagent');
        set_config('courseduration', 30 * DAYSECS, 'moodlecourse');
        $later = $this->rule(SITEID, [[$name, $parameters]], [$category->id]);
        $this->night($name);
        $this->cron(self::NOW);
        $this->assertSame($underway, $told($later));
        set_config('courseduration', 90 * DAYSECS, 'moodlecourse');
        $this->night($name);
        $this->cron(self::NOW);
        $this->assertArrayHasKey('before the upgrade', $told($later), 'control: such courses last longer');
        $this->assertNotEmpty($sink->get_messages());
    }

    /**
     * Nothing is scheduled by itself in a course that has ended, not even what is still to come for a date or a student.
     *
     * @return void
     */
    public function test_a_course_that_has_ended_schedules_nothing_by_itself(): void {
        $rules = [
            $this->rule(SITEID, [['ondates', self::period(3, 9)]]),
            $this->rule(SITEID, [['sessionend', '{"time":' . 7 * DAYSECS . '}']]),
        ];
        $courses = [];
        foreach ([-HOURSECS, HOURSECS] as $left) {
            $courses[] = $course = $this->course(self::NOW - 30 * DAYSECS, ['enddate' => self::NOW + $left]);
            $this->visit($course, $this->classmate($course));
        }
        foreach ($rules as $ruleid) {
            rule_assignment::set_assigned_contexts($ruleid, [], array_column($courses, 'id'));
            $this->runAdhocTasks(schedule_rules_task::class);
            $this->night('ondates');
            $this->assertSame([], $this->dates($ruleid, $courses[0]->id));
            $this->assertCount(1, $this->dates($ruleid, $courses[1]->id), 'control: a course that ends in an hour');
        }
        // What a student does there is no catch-up.
        $this->visit($courses[0], $this->classmate($courses[0]));
        $this->assertCount(1, $this->dates($rules[1], $courses[0]->id));
    }

    /**
     * A restriction that was all a rule asked, and that a student no longer meets, is asked again: no night brings the rule
     * back to a course that began before the upgrade.
     *
     * @return void
     */
    public function test_a_restriction_alone_is_asked_again(): void {
        global $CFG, $DB;

        $CFG->enableavailability = 1;
        $course = $this->course(self::NOW - 60 * DAYSECS);
        $student = $this->classmate($course);
        [$name, $parameters] = self::rules_without_a_date()['restriction'];
        $ruleid = $this->rule(SITEID, [[$name, $parameters]], [], [$course->id], 2);
        set_config('catchupsince', self::NOW - 10 * DAYSECS, 'local_notificationsagent');
        $this->trigger($ruleid, $course->id, (int) $student->id, self::NOW, self::NOW - DAYSECS);
        $sink = $this->redirectMessages();

        $this->cron(self::NOW);
        $this->night('ac');
        $this->assertSame([self::NOW + DAYSECS], $this->dates($ruleid, $course->id));
        $this->assertCount(0, $sink->get_messages());
        $DB->set_field('user', 'department', 'Law', ['id' => $student->id]);
        $this->cron(self::NOW + DAYSECS);
        $this->assertCount(1, $sink->get_messages());
    }

    /**
     * A repeating site rule whose exception about each student is taken out goes on for the class in a course that began long
     * ago. In a course that is over, one student who came late does not bring the class.
     *
     * @return void
     */
    public function test_an_edit_that_takes_out_an_exception_goes_on_in_every_course(): void {
        global $DB;

        $course = $this->course(self::NOW - 2 * DAYSECS);
        $over = $this->course(self::NOW - 60 * DAYSECS, ['enddate' => self::NOW - DAYSECS]);
        $class = [$this->classmate($course), $this->classmate($course)];
        $outside = $this->classmate($course);
        $past = $this->classmate($over);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        groups_add_member($group->id, $outside->id);
        $ruleid = $this->rule(SITEID, [
            ['coursestart', '{"time":' . 2 * DAYSECS . '}'],
            ['usergroupadd', json_encode(['cmid' => (int) $group->id]), 1],
        ], [], [$course->id, $over->id], 5);
        $DB->set_field('notificationsagent_rule', 'runtime', 7 * DAYSECS, ['id' => $ruleid]);
        $run = function (int $from, int $to) use ($DB, $ruleid, $course): array {
            $sent = [];
            for ($day = $from; $day <= $to; $day++) {
                $this->clock->set_to(self::NOW + $day * DAYSECS);
                $this->night('coursestart');
                $before = $DB->count_records('notificationsagent_report', ['ruleid' => $ruleid, 'courseid' => $course->id]);
                $this->cron(self::NOW + $day * DAYSECS);
                $after = $DB->count_records('notificationsagent_report', ['ruleid' => $ruleid, 'courseid' => $course->id]);
                if ($after > $before) {
                    $sent[$day] = $after - $before;
                }
            }
            return $sent;
        };
        $sink = $this->redirectMessages();
        $this->assertSame([0 => 2, 7 => 2, 14 => 2], $run(0, 16));
        $late = $this->classmate($over);
        $this->cron(self::NOW + 16 * DAYSECS);
        $this->assertSame(1, rule::get_times_sent($ruleid, (int) $over->id, (int) $late->id), 'it waits for one student there');

        $this->save($ruleid, SITEID, [
            'coursestart' => ['days' => 2, 'hours' => 0, 'minutes' => 0],
            'usergroupadd' => null,
        ]);
        $this->assertTrue(rule::is_rule_generic($ruleid));
        $this->assertSame([self::NOW + 21 * DAYSECS], $this->dates($ruleid, $course->id), 'one trigger, the interval kept');
        // Everybody is reminded from now on, each as often as the rule fires.
        $this->assertSame([21 => 3, 28 => 3, 35 => 1, 42 => 1, 49 => 1], $run(17, 60));
        foreach ([...$class, $outside] as $student) {
            $this->assertSame(5, rule::get_times_sent($ruleid, (int) $course->id, (int) $student->id));
        }
        $this->assertSame(0, rule::get_times_sent($ruleid, (int) $over->id, (int) $past->id));
        $this->assertNotEmpty($sink->get_messages());
    }

    /**
     * What a task finds out about each student.
     *
     * @return array
     */
    public static function findings_of_a_task(): array {
        return ['unanswered thread' => ['forumnoreply'], 'last submission' => ['activitylastsend']];
    }

    /**
     * A rule an older version had stopped for a student starts again with what a task finds, when that is news: from after the
     * rule last went out, and from after the upgrade.
     *
     * @param string $name Condition name
     * @return void
     */
    #[DataProvider('findings_of_a_task')]
    public function test_a_stopped_rule_starts_again_with_what_a_task_finds(string $name): void {
        global $DB;

        $course = $this->course(self::NOW - 90 * DAYSECS);
        $modname = $name === 'forumnoreply' ? 'forum' : 'assign';
        $module = $this->getDataGenerator()->create_module($modname, ['course' => $course->id]);
        $ruleid = $this->rule($course->id, [
            [$name, json_encode(['time' => DAYSECS, 'cmid' => (int) $module->cmid])],
        ], [], [], 5);
        // Here what the task finds only holds the rule back.
        $excepted = $this->rule($course->id, [
            ['coursestart', '{"time":' . 85 * DAYSECS . '}'],
            [$name, json_encode(['time' => DAYSECS, 'cmid' => (int) $module->cmid]), 1],
        ], [], [], 5);
        set_config('catchupsince', self::NOW - 10 * DAYSECS, 'local_notificationsagent');
        // When the rule stopped for each, and when what they did became news.
        $students = [
            'new' => [self::NOW - 60 * DAYSECS, self::NOW - DAYSECS],
            'from before the upgrade' => [self::NOW - 60 * DAYSECS, self::NOW - 20 * DAYSECS],
            'already told' => [self::NOW - 5 * DAYSECS, self::NOW - 7 * DAYSECS],
        ];
        foreach ($students as $which => [$stopped, $news]) {
            $ids[$which] = $userid = (int) $this->classmate($course)->id;
            if ($name === 'forumnoreply') {
                $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_discussion((object) [
                    'course' => $course->id,
                    'forum' => $module->id,
                    'userid' => $userid,
                    'timemodified' => $news - DAYSECS,
                ]);
            } else {
                get_file_storage()->create_file_from_string([
                    'contextid' => \context_module::instance($module->cmid)->id,
                    'component' => 'assignsubmission_file',
                    'filearea' => 'submission_files',
                    'itemid' => $userid,
                    'filepath' => '/',
                    'filename' => 'work.txt',
                    'userid' => $userid,
                    'timemodified' => $news - DAYSECS,
                ], 'Work');
            }
            $this->trigger($ruleid, $course->id, $userid, 0, $stopped);
            $this->trigger($excepted, $course->id, $userid, 0, $stopped);
        }
        $DB->set_field('notificationsagent_triggers', 'startdate', null);
        $sink = $this->redirectMessages();

        $this->night($name);
        $this->cron(self::NOW);
        $this->night($name);
        $this->cron(self::NOW + HOURSECS);
        $this->assertEquals([$ids['new']], $DB->get_fieldset('notificationsagent_report', 'userid', ['ruleid' => $ruleid]));
        $this->assertCount(1, $sink->get_messages());
        foreach ($ids as $which => $userid) {
            $this->assertTrue(notificationsagent::is_ruleoff($excepted, $userid, $course->id), $which);
        }
        // Control: with no mark each of them is told.
        $DB->delete_records('notificationsagent_triggers', ['ruleid' => $ruleid]);
        $this->night($name);
        $this->cron(self::NOW + 2 * HOURSECS);
        $told = $DB->get_fieldset('notificationsagent_report', 'userid', ['ruleid' => $ruleid]);
        $this->assertEqualsCanonicalizing(array_values($ids), $told);
    }

    /**
     * What tells that the content of a course is new.
     *
     * @return array
     */
    public static function news_of_a_course(): array {
        return ['a page is added' => ['activitynewcontent'], 'an activity is changed' => ['activitymodified']];
    }

    /**
     * A student who enrols is told of the content the class was told of, when there is any, by a rule evaluated student by
     * student too, and what is recorded for them is when it was added.
     *
     * @param string $name Condition name
     * @return void
     */
    #[DataProvider('news_of_a_course')]
    public function test_a_newcomer_is_told_of_content_only_when_there_is_some(string $name): void {
        global $DB;

        $course = $this->course(self::NOW - DAYSECS);
        $folder = $this->getDataGenerator()->create_module('folder', ['course' => $course->id]);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $modified = $name === 'activitymodified';
        $ruleid = $this->rule($course->id, [
            [$name, $modified ? json_encode(['cmid' => (int) $folder->cmid]) : '{"modname":"page"}'],
            ['usergroupadd', json_encode(['cmid' => (int) $group->id]), 1],
        ]);
        $DB->set_field('notificationsagent_condition', 'cmid', $folder->cmid, ['ruleid' => $ruleid, 'pluginname' => $name]);
        notificationsagent::invalidate_conditions_cache();
        $sink = $this->redirectMessages();
        $students = [$this->classmate($course)];
        $this->cron(self::NOW + HOURSECS);
        $this->assertCount(0, $sink->get_messages(), 'nothing was added');

        if ($modified) {
            get_file_storage()->create_file_from_string([
                'contextid' => \context_module::instance($folder->cmid)->id,
                'component' => 'mod_folder',
                'filearea' => 'content',
                'itemid' => 0,
                'filepath' => '/',
                'filename' => 'new.txt',
                'timemodified' => time(),
            ], 'New');
            \core\event\course_module_updated::create_from_cm(get_coursemodule_from_id('folder', $folder->cmid))->trigger();
        } else {
            $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        }
        $this->cron(self::NOW + 2 * HOURSECS);
        $this->assertCount(1, $sink->get_messages());

        $students[] = $this->classmate($course);
        $recorded = $DB->get_fieldset('notificationsagent_cache', 'startdate', ['pluginname' => $name]);
        $this->assertEquals([self::NOW + HOURSECS, self::NOW + HOURSECS], $recorded);
        $this->cron(self::NOW + 3 * HOURSECS);
        $this->cron(self::NOW + 4 * HOURSECS);
        $this->assertEquals(
            array_column($students, 'id'),
            $DB->get_fieldset_select('notificationsagent_report', 'userid', 'ruleid = ? ORDER BY id', [$ruleid])
        );
    }

    /**
     * A save that changes nothing a rule asks leaves what waits with its dates; one that changes an exception does not.
     *
     * @return void
     */
    public function test_a_save_of_the_text_leaves_the_dates(): void {
        $course = $this->course(self::NOW - DAYSECS);
        $student = $this->classmate($course);
        $ruleid = $this->rule(SITEID, [['sessionend', '{"time":' . 7 * DAYSECS . '}']], [], [$course->id]);
        $this->visit($course, $student);
        $due = [self::NOW + 7 * DAYSECS];
        $this->assertSame($due, $this->dates($ruleid, $course->id));

        $this->clock->set_to(self::NOW + HOURSECS);
        $week = ['sessionend' => ['days' => 7, 'hours' => 0, 'minutes' => 0]];
        $this->save($ruleid, SITEID, $week);
        $this->assertSame($due, $this->dates($ruleid, $course->id));
        $this->save($ruleid, SITEID, $week, null, ['weekend' => []]);
        $this->assertSame([self::NOW + HOURSECS], $this->dates($ruleid, $course->id), 'control: an exception was added');

        $this->clock->set_to(self::NOW + 2 * HOURSECS);
        $this->visit($course, $student);
        $due = [self::NOW + 7 * DAYSECS + 2 * HOURSECS];
        $open = json_encode([
            'op' => '&',
            'c' => [['op' => '&', 'c' => [['type' => 'date', 'd' => '>=', 't' => self::NOW - DAYSECS]]]],
            'showc' => [true],
        ]);
        $this->save($ruleid, SITEID, $week, null, [], $open);
        $this->assertSame([self::NOW + 2 * HOURSECS], $this->dates($ruleid, $course->id), 'control: a restriction was added');
        $this->visit($course, $student);
        $this->save($ruleid, SITEID, $week, null, [], $open);
        $this->assertSame($due, $this->dates($ruleid, $course->id));
    }

    /**
     * A repeating rule that an edit changes from the course's to each student's, or back, goes on: nobody is written to
     * before the interval ends, nor more often than the rule fires.
     *
     * @param bool $site Whether it is a rule of the site, or of the course
     * @return void
     */
    #[DataProvider('homes_of_a_rule')]
    public function test_an_edit_that_changes_whom_a_rule_counts_for_goes_on(bool $site): void {
        global $DB;

        $course = $this->course(self::NOW - 5 * DAYSECS);
        $students = [$this->classmate($course), $this->classmate($course)];
        $group = $this->getDataGenerator()->create_group(['courseid' => $site ? SITEID : $course->id]);
        $home = $site ? SITEID : (int) $course->id;
        $ruleid = $this->rule($home, [], [], $site ? [$course->id] : [], 5);
        $DB->set_field('notificationsagent_rule', 'runtime', 7 * DAYSECS, ['id' => $ruleid]);
        $sink = $this->redirectMessages();
        $run = function (int $from, int $to) use ($sink): array {
            $sent = [];
            for ($day = $from; $day <= $to; $day++) {
                $this->clock->set_to(self::NOW + $day * DAYSECS);
                $this->runAdhocTasks(rebuild_rule_triggers_task::class);
                $this->night('coursestart');
                $this->cron(self::NOW + $day * DAYSECS);
                if ($sink->count()) {
                    $sent[$day] = $sink->count();
                }
                $sink->clear();
            }
            return $sent;
        };
        $this->assertSame([0 => 2, 7 => 2], $run(0, 8));

        $start = ['coursestart' => ['days' => 2, 'hours' => 0, 'minutes' => 0]];
        $this->save($ruleid, $home, $start, null, ['usergroupadd' => ['cmid' => $group->id]]);
        $this->assertFalse(rule::is_rule_generic($ruleid));
        // One who comes now has been sent nothing yet, and waits as the others do.
        $students[] = $this->classmate($course);
        $this->assertSame([14 => 3], $run(9, 15));
        foreach ([3, 3, 1] as $i => $times) {
            $counted = ['ruleid' => $ruleid, 'courseid' => $course->id, 'userid' => $students[$i]->id];
            $this->assertEquals($times, $DB->get_field('notificationsagent_launched', 'timesfired', $counted), "student {$i}");
        }

        $this->save($ruleid, $home, $start + ['usergroupadd' => null]);
        $this->assertTrue(rule::is_rule_generic($ruleid));
        $this->assertSame([21 => 3, 28 => 3], $run(16, 34));
        $run(35, 60);
        foreach ($students as $i => $student) {
            $this->assertLessThanOrEqual(5, rule::get_times_sent($ruleid, (int) $course->id, (int) $student->id), "student {$i}");
        }
        $this->assertSame(5, rule::get_times_sent($ruleid, (int) $course->id, (int) $students[0]->id));
    }

    /**
     * What a rule did once for the whole course is not done again for each student when an edit makes it theirs.
     *
     * @return void
     */
    public function test_an_edit_does_not_repeat_what_a_rule_did_for_the_course(): void {
        $course = $this->course(self::NOW - 5 * DAYSECS);
        $this->classmate($course);
        $this->classmate($course);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $text = json_encode(['title' => 'T', 'message' => ['text' => 'Begun'], 'user' => $teacher->id]);
        $ruleid = $this->rule($course->id, [], [], [], 1, ['usermessageagent', $text]);
        $this->night('coursestart');
        $sink = $this->redirectMessages();
        $this->cron(self::NOW);
        $this->assertCount(1, $sink->get_messages());

        $start = ['coursestart' => ['days' => 2, 'hours' => 0, 'minutes' => 0]];
        $this->save($ruleid, (int) $course->id, $start, null, ['usergroupadd' => ['cmid' => $group->id]]);
        for ($day = 1; $day < 4; $day++) {
            $this->runAdhocTasks(rebuild_rule_triggers_task::class);
            $this->cron(self::NOW + $day * DAYSECS);
        }
        $this->assertCount(1, $sink->get_messages());
        // Control: raised to twice, it is each student's from now on.
        $this->save($ruleid, (int) $course->id, $start, 2);
        $this->runAdhocTasks(rebuild_rule_triggers_task::class);
        $this->cron(self::NOW + 4 * DAYSECS);
        $this->assertCount(3, $sink->get_messages());
    }

    /**
     * Where a rule is saved.
     *
     * @return array
     */
    public static function homes_of_a_rule(): array {
        return ['site rule' => [true], 'rule of the course' => [false]];
    }

    /**
     * An edit keeps the news a rule holds for its day, unless it is now about something else.
     *
     * @param bool $site Whether it is a rule of the site, or of the course
     * @return void
     */
    #[DataProvider('homes_of_a_rule')]
    public function test_an_edit_of_a_site_rule_keeps_the_news_it_holds(bool $site): void {
        global $DB;

        $course = $this->course(self::NOW - 40 * DAYSECS);
        $this->getDataGenerator()->create_and_enrol($course, 'student');
        $home = $site ? SITEID : (int) $course->id;
        $group = $this->getDataGenerator()->create_group(['courseid' => $home]);
        $outside = ['usergroupadd', json_encode(['cmid' => (int) $group->id]), 1];
        $page = ['activitynewcontent', '{"modname":"page"}'];
        $module = $this->getDataGenerator()->create_module('resource', ['course' => $course->id]);
        $changed = ['activitymodified', json_encode(['cmid' => (int) $module->cmid])];
        $tuesdays = ['weekdays', '{"weekdays":[2]}'];
        $rules = [];
        foreach (
            [
                'Same' => [$page, $tuesdays],
                'Other' => [$page, $tuesdays],
                'Each' => [$page, $tuesdays, $outside],
                'Now each' => [$page, $tuesdays],
                'Now all' => [$page, $tuesdays, $outside],
                'Changed' => [$changed, $tuesdays],
                'Alone' => [$page],
            ] as $text => $conditions
        ) {
            $rules[$text] = $this->rule(
                $home,
                $conditions,
                [],
                $site ? [$course->id] : [],
                1,
                ['messageagent', json_encode(['title' => 'T', 'message' => ['text' => $text]])]
            );
        }
        $DB->set_field('notificationsagent_condition', 'cmid', $module->cmid, ['pluginname' => 'activitymodified']);
        $DB->set_field('notificationsagent_condition', 'cmid', $group->id, ['pluginname' => 'usergroupadd']);
        notificationsagent::invalidate_conditions_cache();
        $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        \core\event\course_module_updated::create_from_cm(get_coursemodule_from_id('resource', $module->cmid))->trigger();
        // Files tell a change for a minute, by the machine's time and not by the test's.
        $DB->set_field('files', 'timemodified', self::NOW - DAYSECS, []);
        $alone = $rules['Alone'];
        unset($rules['Alone']);
        $DB->set_field('notificationsagent_rule', 'status', rule::PAUSE_RULE, ['id' => $alone]);
        $this->cron(self::NOW);
        $DB->set_field('notificationsagent_rule', 'status', rule::RESUME_RULE, ['id' => $alone]);
        $sink = $this->redirectMessages();

        $same = ['activitynewcontent' => ['modname' => 'page']];
        $this->save($rules['Same'], $home, $same);
        $this->save($rules['Other'], $home, ['activitynewcontent' => ['modname' => 'quiz']]);
        $this->save($rules['Each'], $home, $same);
        $this->save($rules['Now each'], $home, $same, null, ['usergroupadd' => ['cmid' => $group->id]]);
        $this->save($rules['Now all'], $home, $same + ['usergroupadd' => null]);
        if (!$site) {
            // The editor of a site rule offers no activity of a course.
            $this->save($rules['Changed'], $home, ['activitymodified' => ['cmid' => $module->cmid]]);
        }
        $this->save($alone, $home, $same);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->runAdhocTasks(rebuild_rule_triggers_task::class);
        for ($hour = 1; $hour < 48; $hour++) {
            $this->cron(self::NOW + $hour * HOURSECS);
        }
        $sent = array_map(fn($message) => trim(strip_tags($message->fullmessage)), $sink->get_messages());
        $this->assertEqualsCanonicalizing(['Same', 'Each', 'Now each', 'Now all', 'Changed', 'Alone'], $sent);
    }

    /**
     * A date worked out from what the condition said before an edit does not hold the rule back later.
     *
     * @return void
     */
    public function test_an_edit_forgets_the_dates_of_the_old_condition(): void {
        $course = $this->course(self::NOW - 5 * DAYSECS);
        $student = $this->classmate($course);
        $ruleid = $this->rule(SITEID, [
            ['coursestart', '{"time":' . 90 * DAYSECS . '}'],
            ['sessionend', '{"time":' . 7 * DAYSECS . '}'],
        ], [], [$course->id]);
        $this->night('coursestart');
        $this->assertSame([self::NOW + 85 * DAYSECS], $this->dates($ruleid, $course->id));

        $this->edit($ruleid, SITEID, 10);
        $this->cron(self::NOW);
        $this->assertSame([self::NOW + 5 * DAYSECS], $this->dates($ruleid, $course->id));
        $this->visit($course, $student);
        $this->assertSame([self::NOW + 7 * DAYSECS], $this->dates($ruleid, $course->id));
    }

    /**
     * A rule saved in its course has its new date in the other courses it is assigned to as well.
     *
     * @return void
     */
    public function test_an_edited_rule_has_its_new_date_in_its_other_courses(): void {
        $home = $this->course(self::NOW - DAYSECS);
        $other = $this->course(self::NOW - DAYSECS);
        $ruleid = $this->rule($home->id, [['coursestart', '{"time":' . 90 * DAYSECS . '}']], [], [$other->id]);
        $this->night('coursestart');

        $this->edit($ruleid, (int) $home->id, 10);
        $this->assertSame([self::NOW + 9 * DAYSECS], $this->dates($ruleid, $home->id), 'control: its own course');
        $this->cron(self::NOW);
        $this->assertSame([self::NOW + 9 * DAYSECS], $this->dates($ruleid, $other->id));
    }

    /**
     * A template is offered to teachers and never runs: no door schedules it, and a trigger it has all the same is dropped,
     * as is that of a rule an older version only marked as deleted.
     *
     * @return void
     */
    public function test_a_template_is_neither_scheduled_nor_sent(): void {
        global $DB;

        $category = $this->getDataGenerator()->create_category();
        $course = $this->course(self::NOW - 3 * DAYSECS, ['category' => $category->id]);
        $shown = $this->course(self::NOW - 3 * DAYSECS, ['category' => $category->id, 'visible' => 0]);
        foreach ([$course, $shown] as $class) {
            $this->getDataGenerator()->create_and_enrol($class, 'student');
        }
        $template = $this->rule(SITEID);
        $DB->set_field('notificationsagent_rule', 'template', rule::TEMPLATE_TYPE, ['id' => $template]);
        $ruleid = $this->rule(SITEID);
        $sink = $this->redirectMessages();

        foreach ([$template, $ruleid] as $id) {
            rule_assignment::set_assigned_contexts($id, [$category->id]);
        }
        $this->runAdhocTasks(schedule_rules_task::class);
        course_change_visibility($shown->id, true);
        $this->runAdhocTasks(schedule_rules_task::class);
        foreach ([$course, $shown] as $class) {
            $this->assertSame([], $this->dates($template, $class->id));
            $this->assertSame([self::NOW], $this->dates($ruleid, $class->id), 'control: a rule is scheduled');
        }

        $deleted = $this->rule($course->id);
        $DB->set_field('notificationsagent_rule', 'deleted', 1, ['id' => $deleted]);
        foreach ([$template, $deleted] as $id) {
            $this->trigger($id, $course->id, notificationsagent::GENERIC_USERID, self::NOW - HOURSECS);
        }
        $this->cron(self::NOW);
        $this->assertCount(2, $sink->get_messages());
        $this->assertEquals([$ruleid, $ruleid], $DB->get_fieldset('notificationsagent_report', 'ruleid', []));
        foreach ([$template, $deleted] as $id) {
            $this->assertSame([], $this->dates($id, $course->id));
        }
    }

    /**
     * A rule taken off a course or a category, or whose course moves out of it, sends nothing more there, and starts again
     * where it is brought back.
     *
     * @return void
     */
    public function test_a_rule_taken_off_a_course_sends_nothing_more_there(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        [$wrong, $right] = [$generator->create_category(), $generator->create_category()];
        $below = $generator->create_category(['parent' => $right->id]);
        $start = self::NOW - 3 * DAYSECS;
        $courses = [
            'wrong category' => $this->course($start, ['category' => $wrong->id]),
            'wrong course' => $this->course($start),
            'moved' => $this->course($start, ['category' => $right->id]),
            'kept' => $this->course($start, ['category' => $below->id]),
            'kept course' => $this->course($start),
        ];
        foreach ($courses as $course) {
            $generator->create_and_enrol($course, 'student');
        }
        $ruleid = $this->rule(SITEID, [], [], [], 3);
        $direct = [$courses['wrong course']->id, $courses['kept course']->id];
        rule_assignment::set_assigned_contexts($ruleid, [$wrong->id, $right->id], $direct);
        $this->runAdhocTasks(schedule_rules_task::class);
        foreach ($courses as $name => $course) {
            $this->assertSame([self::NOW], $this->dates($ruleid, $course->id), $name);
        }

        rule_assignment::set_assigned_contexts($ruleid, [$right->id], [$courses['kept course']->id]);
        move_courses([$courses['moved']->id], $generator->create_category()->id);
        $this->runAdhocTasks(schedule_rules_task::class);
        $sink = $this->redirectMessages();
        for ($day = 0; $day < 2; $day++) {
            $this->cron(self::NOW + $day * DAYSECS);
        }
        $this->assertEqualsCanonicalizing(
            [$courses['kept']->id, $courses['kept']->id, $courses['kept course']->id, $courses['kept course']->id],
            $DB->get_fieldset('notificationsagent_report', 'courseid', ['ruleid' => $ruleid])
        );
        $this->assertCount(4, $sink->get_messages());

        // Nothing is left there to pass for a schedule when the rule comes back.
        $this->assertSame([], $this->dates($ruleid, $courses['wrong category']->id));
        rule_assignment::set_assigned_contexts($ruleid, [$right->id, $wrong->id], [$courses['kept course']->id]);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([self::NOW + DAYSECS], $this->dates($ruleid, $courses['wrong category']->id));
    }

    /**
     * What a rule may be doing when it is edited.
     *
     * @return array
     */
    public static function edits_of_a_rule_under_way(): array {
        return [
            'site rule' => [true, false, false],
            'paused site rule' => [true, true, false],
            'site rule, course hidden' => [true, false, true],
            'rule of a hidden course' => [false, false, true],
        ];
    }

    /**
     * An edit does not end a rule that was repeating, or waiting for its day, however old its date is.
     *
     * @param bool $site Whether it is a rule of the site, or of the course
     * @param bool $paused Whether it is edited while paused
     * @param bool $hidden Whether it is edited while the course is hidden
     * @return void
     */
    #[DataProvider('edits_of_a_rule_under_way')]
    public function test_an_edit_does_not_end_a_rule_under_way(bool $site, bool $paused, bool $hidden): void {
        global $DB;

        $course = $this->course(self::NOW - 40 * DAYSECS);
        $quiet = $this->course(self::NOW - 40 * DAYSECS);
        foreach ([$course, $quiet] as $class) {
            $this->getDataGenerator()->create_and_enrol($class, 'student');
        }
        $home = $site ? SITEID : $course->id;
        $assigned = $site ? [$course->id, $quiet->id] : [];
        $start = ['coursestart', '{"time":' . 2 * DAYSECS . '}'];
        $generic = notificationsagent::GENERIC_USERID;
        $repeating = $this->rule($home, [$start], [], $assigned, 5);
        $this->launched($repeating, $course->id, $generic, 2, self::NOW - 2 * HOURSECS);
        $this->trigger($repeating, $course->id, $generic, self::NOW + 22 * HOURSECS, self::NOW - 2 * HOURSECS);
        $waiting = $this->rule($home, [$start, ['weekdays', '{"weekdays":[2]}']], [], $assigned, 5);
        $this->trigger($waiting, $course->id, $generic, self::NOW + 15 * HOURSECS);
        $sink = $this->redirectMessages();

        if ($hidden) {
            course_change_visibility($course->id, false);
            // The editor is another request.
            notificationsagent::reset_course_visibility_cache();
        }
        foreach ([$repeating, $waiting] as $ruleid) {
            if ($paused) {
                $this->assertSame([], update_rule_status::execute($ruleid, true)['warnings']);
            }
            $this->edit($ruleid, (int) $home, 3);
        }
        $this->assertSame([self::NOW + 22 * HOURSECS], $this->dates($repeating, $course->id), 'the interval goes on');
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->runAdhocTasks(rebuild_rule_triggers_task::class);
        $this->cron(self::NOW + HOURSECS);
        $this->assertCount(0, $sink->get_messages(), 'the edit itself sends nothing before its time');
        if ($hidden) {
            course_change_visibility($course->id, true);
        }
        if ($paused) {
            foreach ([$repeating, $waiting] as $ruleid) {
                $this->assertSame([], update_rule_status::execute($ruleid, false)['warnings']);
            }
        }
        $this->runAdhocTasks(schedule_rules_task::class);

        for ($hour = 2; $hour < 5 * 24; $hour++) {
            if ($hour % 24 === 18) {
                $this->clock->set_to(self::NOW + $hour * HOURSECS);
                $this->night('coursestart');
                $this->night('weekdays');
            }
            $this->cron(self::NOW + $hour * HOURSECS);
        }
        $count = fn(int $ruleid) => (int) $DB->get_field(
            'notificationsagent_launched',
            'timesfired',
            ['ruleid' => $ruleid, 'courseid' => $course->id, 'userid' => $generic]
        );
        $this->assertSame(5, $count($repeating));
        $this->assertSame(1, $count($waiting), 'one Tuesday has come');
        $this->assertCount(4, $sink->get_messages());
        $this->assertFalse(
            $DB->record_exists('notificationsagent_report', ['courseid' => $quiet->id]),
            'control: a course where the rule was not scheduled is not told an old date'
        );
    }

    /**
     * A site rule edited while paused waits with its new date, as a rule of a course does.
     *
     * @return void
     */
    public function test_an_edited_paused_site_rule_has_its_new_date(): void {
        $category = $this->getDataGenerator()->create_category();
        $course = $this->course(self::NOW - 40 * DAYSECS, ['category' => $category->id]);
        $ruleid = $this->rule(SITEID, [['coursestart', '{"time":' . 90 * DAYSECS . '}']], [$category->id]);
        $this->night('coursestart');
        $this->assertSame([self::NOW + 50 * DAYSECS], $this->dates($ruleid, $course->id));

        $this->assertSame([], update_rule_status::execute($ruleid, true)['warnings']);
        $this->edit($ruleid, SITEID, 45);
        $this->cron(self::NOW);
        $this->assertSame([], update_rule_status::execute($ruleid, false)['warnings']);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->cron(self::NOW);
        $this->assertSame([self::NOW + 5 * DAYSECS], $this->dates($ruleid, $course->id));
    }

    /**
     * After an upgrade that starts a queue that had stopped for months, what fell due meanwhile does not go out, but for the
     * last week; nor does a date of those months that the nightly tasks moved on to the next of the rule's days.
     *
     * @return void
     */
    public function test_an_upgrade_of_a_stopped_queue_sends_no_backlog(): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/local/notificationsagent/db/upgradelib.php');
        $generic = notificationsagent::GENERIC_USERID;
        $lastread = self::NOW - 90 * DAYSECS;
        $tomorrow = self::NOW + 15 * HOURSECS;
        $start = ['coursestart', '{"time":' . 2 * DAYSECS . '}'];
        $tuesdays = ['weekdays', '{"weekdays":[2]}'];
        $page = ['activitynewcontent', '{"modname":"page"}'];
        $course = $this->course(self::NOW - 60 * DAYSECS);
        $recent = $this->course(self::NOW - 5 * DAYSECS);
        $hidden = $this->course(self::NOW - 60 * DAYSECS, ['visible' => 0]);
        foreach ([$course, $recent, $hidden] as $class) {
            $this->getDataGenerator()->create_and_enrol($class, 'student');
        }
        $rule = fn(\stdClass $in, string $text, array ...$conditions) => $this->rule($in->id, $conditions, [], [], 1, [
            'messageagent',
            json_encode(['title' => 'T', 'message' => ['text' => $text]]),
        ]);

        // A quiet site is not a stopped one: only a hidden course has something nobody read, and this may have been saved today.
        $this->trigger($rule($hidden, 'Hidden', $start), $hidden->id, $generic, self::NOW - 58 * DAYSECS);
        $next = $rule($course, 'Next Tuesday', $start, $tuesdays);
        $this->trigger($next, $course->id, $generic, $tomorrow);
        local_notificationsagent_upgrade_held_dates($lastread);
        $this->assertSame([$tomorrow], $this->dates($next, $course->id));

        $this->trigger($rule($course, 'Old date', $start), $course->id, $generic, self::NOW - 58 * DAYSECS);
        $this->trigger($rule($recent, 'Date of the week', $start), $recent->id, $generic, self::NOW - 3 * DAYSECS);
        $this->trigger($rule($recent, 'Next Tuesday of the week', $start, $tuesdays), $recent->id, $generic, $tomorrow);
        foreach (['Old page' => 30, 'Page of the week' => 2] as $text => $days) {
            $news = $rule($course, $text, $page);
            $this->happened($news, $course->id, $generic, self::NOW - $days * DAYSECS);
            $this->trigger($news, $course->id, $generic, self::NOW - $days * DAYSECS);
        }
        $news = $rule($course, 'Old page on Tuesdays', $page, $tuesdays);
        $this->happened($news, $course->id, $generic, self::NOW - 30 * DAYSECS);
        $this->trigger($news, $course->id, $generic, $tomorrow);
        $repeat = $rule($course, 'Repeat', $start);
        $DB->set_field('notificationsagent_rule', 'timesfired', 2, ['id' => $repeat]);
        $this->launched($repeat, $course->id, $generic, 1, $lastread - DAYSECS);
        $this->trigger($repeat, $course->id, $generic, $lastread + DAYSECS, $lastread - DAYSECS);

        local_notificationsagent_upgrade_held_dates($lastread);
        local_notificationsagent_upgrade_restricted_rules();
        local_notificationsagent_upgrade_named_recipients();
        local_notificationsagent_upgrade_settle_triggers($lastread);
        set_config('catchupsince', self::NOW, 'local_notificationsagent');
        course_change_visibility($hidden->id, true);

        $sink = $this->redirectMessages();
        for ($day = 0; $day < 3; $day++) {
            $this->clock->set_to(self::NOW + $day * DAYSECS);
            $this->night('coursestart');
            $this->night('weekdays');
            for ($hour = 0; $hour < 3; $hour++) {
                $this->cron(self::NOW + $day * DAYSECS + $hour * HOURSECS);
            }
        }
        $sent = array_map(fn($message) => trim(strip_tags($message->fullmessage)), $sink->get_messages());
        $this->assertEqualsCanonicalizing(
            ['Date of the week', 'Next Tuesday of the week', 'Page of the week', 'Repeat'],
            $sent
        );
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
     * What a date rule with a restriction sent student by student before the upgrade is not sent again to all of them.
     *
     * @return void
     */
    public function test_an_upgrade_does_not_repeat_what_a_restricted_rule_sent(): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/local/notificationsagent/db/upgradelib.php');
        $CFG->enableavailability = 1;
        $course = $this->course(self::NOW - YEARSECS);
        foreach (['Ana', 'Bia', 'Caio'] as $name) {
            $user = $this->getDataGenerator()->create_and_enrol($course, 'student', ['firstname' => $name]);
            $ids[$name] = (int) $user->id;
        }
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        foreach (['Ana', 'Bia'] as $name) {
            groups_add_member($group->id, $ids[$name]);
        }
        $member = ['ac', json_encode(['op' => '&', 'c' => [['type' => 'group', 'id' => (int) $group->id]], 'showc' => [true]])];
        $everyday = ['weekdays', '{"weekdays":[0,1,2,3,4,5,6]}'];
        $rule = fn(string $text, int $times, array $date) => $this->rule($course->id, [$date, $member], [], [], $times, [
            'messageagent',
            json_encode(['title' => 'T', 'message' => ['text' => $text . ' {User_FirstName}']]),
        ]);
        $generic = notificationsagent::GENERIC_USERID;

        // Sent to each member long ago, as often as it fires.
        $once = $rule('Once', 1, $everyday);
        $this->launched($once, $course->id, $ids['Ana'], 1, self::NOW - 40 * DAYSECS);
        $this->launched($once, $course->id, $ids['Bia'], 1, self::NOW - 39 * DAYSECS);
        // Sent twice of three times to Ana, once to Bia, who joined the group later; both wait for the next day.
        $repeat = $rule('Repeat', 3, $everyday);
        $this->launched($repeat, $course->id, $ids['Ana'], 2, self::NOW - 2 * HOURSECS);
        $this->launched($repeat, $course->id, $ids['Bia'], 1, self::NOW - 2 * HOURSECS);
        foreach (['Ana', 'Bia'] as $name) {
            $this->trigger($repeat, $course->id, $ids[$name], self::NOW + 22 * HOURSECS, self::NOW - 2 * HOURSECS);
        }
        // Not sent yet: due since the last run, passed by long ago, and with nothing scheduled.
        $due = $rule('Due', 1, ['coursestart', '{"time":' . 2 * DAYSECS . '}']);
        $passed = $rule('Passed', 1, ['coursestart', '{"time":' . 2 * DAYSECS . '}']);
        foreach (['Ana', 'Bia'] as $name) {
            $this->trigger($due, $course->id, $ids[$name], self::NOW - 60);
            $this->trigger($passed, $course->id, $ids[$name], self::NOW - 10 * DAYSECS);
        }
        $rule('New', 1, $everyday);
        // Bia's own rule is hers, its count and its schedule.
        $own = $rule('Own', 3, $everyday);
        $DB->set_field('notificationsagent_rule', 'createdby', $ids['Bia'], ['id' => $own]);
        $this->launched($own, $course->id, $ids['Bia'], 1, self::NOW - 2 * HOURSECS);
        $this->trigger($own, $course->id, $ids['Bia'], self::NOW + 22 * HOURSECS, self::NOW - 2 * HOURSECS);
        // A rule about each student is still counted for each.
        $visits = $rule('Visits', 1, ['sessionend', '{"time":60}']);
        $this->launched($visits, $course->id, $ids['Ana'], 1, self::NOW - DAYSECS);

        local_notificationsagent_upgrade_restricted_rules();
        local_notificationsagent_upgrade_named_recipients();
        local_notificationsagent_upgrade_settle_triggers(self::NOW - HOURSECS);
        set_config('catchupsince', self::NOW, 'local_notificationsagent');

        $count = fn(int $ruleid, int $userid) => (int) $DB->get_field(
            'notificationsagent_launched',
            'timesfired',
            ['ruleid' => $ruleid, 'courseid' => $course->id, 'userid' => $userid]
        );
        $this->assertSame(1, $count($once, $generic));
        $this->assertSame(2, $count($repeat, $generic));
        $this->assertSame([self::NOW + 22 * HOURSECS], $this->dates($repeat, $course->id));
        foreach ([$own, $visits, $due, $passed] as $ruleid) {
            $this->assertSame(0, $count($ruleid, $generic));
        }
        $this->assertTrue($DB->record_exists('notificationsagent_triggers', ['ruleid' => $own, 'userid' => $ids['Bia']]));

        $sink = $this->redirectMessages();
        $texts = function () use ($sink): array {
            $sent = array_map(fn($message) => trim(strip_tags($message->fullmessage)), $sink->get_messages());
            $sink->clear();
            return $sent;
        };
        $this->night('weekdays');
        $this->night('coursestart');
        for ($hour = 0; $hour < 5; $hour++) {
            $this->cron(self::NOW + $hour * HOURSECS);
        }
        $this->assertEqualsCanonicalizing(['Due Ana', 'Due Bia', 'New Ana', 'New Bia'], $texts());

        // The repeat goes on for the course at its time, for the last time.
        for ($day = 1; $day <= 3; $day++) {
            $this->clock->set_to(self::NOW + $day * DAYSECS - 3 * HOURSECS);
            $this->night('weekdays');
            for ($hour = -2; $hour < 2; $hour++) {
                $this->cron(self::NOW + $day * DAYSECS + $hour * HOURSECS);
            }
        }
        $this->assertEqualsCanonicalizing(['Repeat Ana', 'Repeat Bia'], $texts());
    }

    /**
     * Content added or changed before the upgrade, which had its day and was told to nobody, is not told after it; what
     * was still waiting for its day is.
     *
     * @return void
     */
    public function test_an_upgrade_tells_no_old_content(): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/local/notificationsagent/db/upgradelib.php');
        $CFG->enableavailability = 1;
        $course = $this->course(self::NOW - 2 * YEARSECS);
        $ana = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        groups_add_member($group->id, $ana->id);
        $resource = $this->getDataGenerator()->create_module('resource', ['course' => $course->id]);
        $DB->set_field('files', 'timemodified', self::NOW - YEARSECS, []);
        $page = ['activitynewcontent', '{"modname":"page"}'];
        $file = ['activitymodified', json_encode(['cmid' => (int) $resource->cmid])];
        $everyday = ['weekdays', '{"weekdays":[0,1,2,3,4,5,6]}'];
        $tuesdays = ['weekdays', '{"weekdays":[2]}'];
        $member = ['ac', json_encode(['op' => '&', 'c' => [['type' => 'group', 'id' => (int) $group->id]], 'showc' => [true]])];
        $other = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $outside = ['usergroupadd', json_encode(['cmid' => (int) $other->id]), 1];
        $rule = fn(string $text, array ...$conditions) => $this->rule($course->id, $conditions, [], [], 1, [
            'messageagent',
            json_encode(['title' => 'T', 'message' => ['text' => $text]]),
        ]);
        $generic = notificationsagent::GENERIC_USERID;
        $lastread = self::NOW - HOURSECS;

        // Looked at for nobody in particular, so false, and left with nothing scheduled; the last one in the last run.
        $this->happened($rule('Old page', $page, $everyday, $member), $course->id, $generic, self::NOW - YEARSECS);
        $this->happened($rule('Old file', $file, $everyday, $member), $course->id, $generic, self::NOW - YEARSECS);
        $this->happened($rule('Last page', $page, $everyday, $member), $course->id, $generic, $lastread);
        // Fell due while its course was hidden, and passed by.
        $passed = $rule('Passed page', $page, $everyday);
        $this->happened($passed, $course->id, $generic, self::NOW - 30 * DAYSECS);
        $this->trigger($passed, $course->id, $generic, self::NOW - 30 * DAYSECS);
        // Every night the old tasks dated these again for the next of their days, which they had had by the dozen.
        $tomorrow = self::NOW + 15 * HOURSECS;
        foreach ([$page, $file] as $news) {
            $ruleid = $rule('Old on Tuesdays', $news, $tuesdays, $member);
            $this->happened($ruleid, $course->id, $generic, self::NOW - YEARSECS);
            $this->trigger($ruleid, $course->id, $generic, $tomorrow);
        }
        $night = $rule('Old but at the weekend', $page, ['weekend', '{}', 1], $member);
        $this->happened($night, $course->id, $generic, self::NOW - YEARSECS);
        $this->trigger($night, $course->id, $generic, $lastread + 60);
        // The old engine took everybody for a member of the group once it had looked at them.
        $group = $rule('Old but the group', $page, $tuesdays, $outside);
        $this->happened($group, $course->id, (int) $ana->id, self::NOW - YEARSECS);
        $this->trigger($group, $course->id, (int) $ana->id, $tomorrow);
        // Last Tuesday was its day, less than a week ago.
        $week = $rule('Last week', $page, $tuesdays, $member);
        $this->happened($week, $course->id, $generic, self::NOW - 6 * DAYSECS - 5 * HOURSECS);
        $this->trigger($week, $course->id, $generic, $tomorrow);
        // Added on a day the rule does not go out, and waiting for the next one.
        $waiting = $rule('Waiting page', $page, $tuesdays, $member);
        $this->happened($waiting, $course->id, $generic, self::NOW - 2 * DAYSECS);
        $this->trigger($waiting, $course->id, $generic, $tomorrow);
        // Left by a course that is gone.
        $this->happened($rule('Gone', $page, ['courseend', '{"time":60}']), $course->id + 1000, $generic, self::NOW - DAYSECS);
        // Waiting for longer than a week: for dates to come, and for the end of dates that hold it back.
        $period = $rule('Page of the period', $page, ['ondates', self::period(1, 9)], $member);
        $this->happened($period, $course->id, $generic, self::NOW - 40 * DAYSECS);
        $this->trigger($period, $course->id, $generic, self::NOW + DAYSECS);
        $held = $rule('Page of the break', $page, ['ondates', json_encode([
            'startdate' => self::NOW - 25 * DAYSECS,
            'enddate' => self::NOW + DAYSECS,
        ]), 1]);
        $this->happened($held, $course->id, $generic, self::NOW - 20 * DAYSECS);
        $this->trigger($held, $course->id, $generic, self::NOW + DAYSECS + 1);
        // A new page is what holds this one back: forgetting it would let the rule go out.
        $this->happened($rule('Except', $everyday, [...$page, 1]), $course->id, $generic, self::NOW - YEARSECS);
        // A rule about each student was already asked of each: what waits for Ana still does.
        $each = $rule('Each', $page, ['sessionend', '{"time":60}']);
        $this->happened($each, $course->id, (int) $ana->id, $lastread - 1);

        local_notificationsagent_upgrade_restricted_rules();
        local_notificationsagent_upgrade_named_recipients();
        local_notificationsagent_upgrade_settle_triggers($lastread);
        set_config('catchupsince', self::NOW, 'local_notificationsagent');
        $this->assertTrue($DB->record_exists('notificationsagent_cache', ['userid' => $ana->id, 'startdate' => $lastread - 1]));
        $this->assertFalse($DB->record_exists('notificationsagent_cache', ['courseid' => $course->id + 1000]));

        $sink = $this->redirectMessages();
        for ($day = 0; $day < 3; $day++) {
            $this->clock->set_to(self::NOW + $day * DAYSECS);
            $this->night('weekdays');
            for ($hour = 0; $hour < 3; $hour++) {
                $this->cron(self::NOW + $day * DAYSECS + $hour * HOURSECS);
            }
        }
        $sent = array_map(fn($message) => trim(strip_tags($message->fullmessage)), $sink->get_messages());
        $this->assertEqualsCanonicalizing(['Waiting page', 'Page of the period', 'Page of the break'], $sent);
    }

    /**
     * What the old tasks had scheduled for a rule of old dates that the old engine never let go out, for its restriction or
     * for an exception it took to be true for good, does not go out after the upgrade.
     *
     * @return void
     */
    public function test_an_upgrade_announces_no_old_date_that_was_held(): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/local/notificationsagent/db/upgradelib.php');
        $CFG->enableavailability = 1;
        $generic = notificationsagent::GENERIC_USERID;
        $tomorrow = self::NOW + 15 * HOURSECS;
        $start = ['coursestart', '{"time":' . 2 * DAYSECS . '}'];
        $tuesdays = ['weekdays', '{"weekdays":[2]}'];
        foreach (['Old' => YEARSECS, 'Recent' => 5 * DAYSECS] as $name => $age) {
            $course = $this->course(self::NOW - $age, ['enddate' => self::NOW + 5 * DAYSECS]);
            $ana = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
            $other = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
            groups_add_member($group->id, $ana->id);
            $member = [
                'ac',
                json_encode(['op' => '&', 'c' => [['type' => 'group', 'id' => (int) $group->id]], 'showc' => [true]]),
            ];
            $outside = ['usergroupadd', json_encode(['cmid' => (int) $other->id]), 1];
            $waits = ['forumnoreply', json_encode(['time' => DAYSECS, 'cmid' => $this->unanswered($course, $ana)]), 1];
            $rule = fn(string $text, array ...$conditions) => $this->rule($course->id, $conditions, [], [], 1, [
                'messageagent',
                json_encode(['title' => 'T', 'message' => ['text' => "$name $text"]]),
            ]);

            $this->trigger($rule('restricted', $start, $tuesdays, $member), $course->id, $generic, $tomorrow);
            foreach (['group' => [$outside, $tomorrow], 'thread' => [$waits, self::NOW - 60]] as $text => [$exception, $due]) {
                $ruleid = $rule($text, $start, ...($text === 'group' ? [$tuesdays] : []), ...[$exception]);
                $this->happened($ruleid, $course->id, (int) $ana->id, self::NOW - 60, $exception[0]);
                $this->trigger($ruleid, $course->id, (int) $ana->id, $due);
            }
            // The old engine would have sent these itself: saved in the course, begun this week, or due until a date to come.
            $this->trigger($rule('saved', $start, $tuesdays, $member), $course->id, (int) $ana->id, $tomorrow);
            $this->trigger($rule('free', $start, $tuesdays), $course->id, $generic, $tomorrow);
            $end = ['courseend', '{"time":' . 30 * DAYSECS . '}'];
            $this->trigger($rule('end', $end, $tuesdays, $member), $course->id, $generic, $tomorrow);
            // Its dates are old, and what it tells is not.
            $news = $rule('news', ['activitynewcontent', '{"modname":"page"}'], $start, $tuesdays, $member);
            $this->happened($news, $course->id, $generic, self::NOW - 2 * DAYSECS);
            $this->trigger($news, $course->id, $generic, $tomorrow);
            // It goes on repeating.
            $repeat = $rule('repeat', $start, $tuesdays, $member);
            $DB->set_field('notificationsagent_rule', 'timesfired', 2, ['id' => $repeat]);
            $this->launched($repeat, $course->id, $generic, 1, self::NOW - 6 * DAYSECS);
            $this->trigger($repeat, $course->id, $generic, $tomorrow);
        }
        // Left by a course that is gone.
        $gone = $rule('gone', $start, $tuesdays, $member);
        $this->trigger($gone, $course->id + 1000, $generic, $tomorrow);

        $lastread = self::NOW - HOURSECS;
        local_notificationsagent_upgrade_held_dates($lastread);
        local_notificationsagent_upgrade_restricted_rules();
        local_notificationsagent_upgrade_named_recipients();
        local_notificationsagent_upgrade_settle_triggers($lastread);
        set_config('catchupsince', self::NOW, 'local_notificationsagent');

        $this->assertSame([], $this->dates($gone, $course->id + 1000));

        $sink = $this->redirectMessages();
        $this->cron(self::NOW);
        $this->assertCount(0, $sink->get_messages());
        $this->answer_threads();
        for ($day = 0; $day < 3; $day++) {
            $this->clock->set_to(self::NOW + $day * DAYSECS);
            foreach (['coursestart', 'weekdays', 'forumnoreply'] as $task) {
                $this->night($task);
            }
            for ($hour = 0; $hour < 3; $hour++) {
                $this->cron(self::NOW + $day * DAYSECS + $hour * HOURSECS);
            }
        }
        $sent = array_map(fn($message) => trim(strip_tags($message->fullmessage)), $sink->get_messages());
        $this->assertEqualsCanonicalizing([
            'Old saved', 'Old free', 'Old end', 'Old news', 'Old repeat',
            'Recent restricted', 'Recent group', 'Recent thread', 'Recent saved', 'Recent free', 'Recent end', 'Recent news',
            'Recent repeat',
        ], $sent);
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
     * Parameters of the 'on dates' condition.
     *
     * @param int $from First day, in days from now
     * @param int $to Last day, in days from now
     * @return string
     */
    private static function period(int $from, int $to): string {
        return json_encode(['startdate' => self::NOW + $from * DAYSECS, 'enddate' => self::NOW + $to * DAYSECS]);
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
     * @param array $conditions Each: plugin name, parameters, 1 for an exception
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
        foreach ($conditions ?: [['coursestart', '{"time":' . 2 * DAYSECS . '}']] as $condition) {
            $DB->insert_record('notificationsagent_condition', (object) [
                'ruleid' => $ruleid,
                'type' => 'condition',
                'pluginname' => $condition[0],
                'parameters' => $condition[1],
                'complementary' => $condition[2] ?? 0,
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
     * Save a rule in the editor with another number of days after the course start.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course the editor is opened in
     * @param int $days Days after the course start
     * @param int|null $timesfired How many times it fires; as many as before by default
     * @return void
     */
    private function edit(int $ruleid, int $courseid, int $days, ?int $timesfired = null): void {
        $this->save($ruleid, $courseid, ['coursestart' => ['days' => $days, 'hours' => 0, 'minutes' => 0]], $timesfired);
    }

    /**
     * Save a rule in the editor.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course the editor is opened in
     * @param array $conditions Condition name to the values of its fields, or to null to take the condition out
     * @param int|null $timesfired How many times it fires; as many as before by default
     * @param array $added Name of an exception to add to the values of its fields
     * @param string|null $restriction The availability restriction; as it was by default
     * @return void
     */
    private function save(
        int $ruleid,
        int $courseid,
        array $conditions,
        ?int $timesfired = null,
        array $added = [],
        ?string $restriction = null
    ): void {
        global $DB;

        $elements = [];
        $fields = [];
        foreach ($conditions as $name => $values) {
            $id = $DB->get_field('notificationsagent_condition', 'id', ['ruleid' => $ruleid, 'pluginname' => $name], MUST_EXIST);
            $elements[$id] = [
                'pluginname' => $name,
                'action' => $values === null
                    ? editrule_form::FORM_JSON_ACTION_DELETE
                    : editrule_form::FORM_JSON_ACTION_UPDATE,
            ];
            foreach ($values ?? [] as $field => $value) {
                $fields["{$id}_{$name}_{$field}"] = $value;
            }
        }
        $exceptions = [];
        foreach ($added as $name => $values) {
            $id = 'new' . count($exceptions);
            $exceptions[$id] = ['pluginname' => $name, 'action' => editrule_form::FORM_JSON_ACTION_INSERT];
            foreach ($values as $field => $value) {
                $fields["{$id}_{$name}_{$field}"] = $value;
            }
        }
        if ($restriction !== null) {
            $fields[editrule_form::FORM_JSON_AC] = $restriction;
        }
        $runtime = (int) $DB->get_field('notificationsagent_rule', 'runtime', ['id' => $ruleid]);
        rule::create_instance($ruleid)->save_form((object) ($fields + [
            'title' => 'Edited',
            'type' => rule::RULE_TYPE,
            'courseid' => $courseid,
            'timesfired' => $timesfired ?? $DB->get_field('notificationsagent_rule', 'timesfired', ['id' => $ruleid]),
            'runtime_group' => ['runtime_days' => $runtime / DAYSECS, 'runtime_hours' => 0, 'runtime_minutes' => 0],
            editrule_form::FORM_JSON_CONDITION => json_encode($elements),
            editrule_form::FORM_JSON_EXCEPTION => json_encode($exceptions),
            editrule_form::FORM_JSON_ACTION => '[]',
        ]));
        rule::reset_isgeneric_cache();
    }

    /**
     * A student of a course who was last there a year ago.
     *
     * @param \stdClass $course Course
     * @return \stdClass
     */
    private function classmate(\stdClass $course): \stdClass {
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->getDataGenerator()->create_user_course_lastaccess($student, $course, self::NOW - YEARSECS);

        return $student;
    }

    /**
     * A student opens a course now.
     *
     * @param \stdClass $course Course
     * @param \stdClass $student Student
     * @return void
     */
    private function visit(\stdClass $course, \stdClass $student): void {
        global $DB;

        $visited = ['courseid' => $course->id, 'userid' => $student->id];
        $DB->set_field('user_lastaccess', 'timeaccess', $this->clock->time(), $visited);
        $this->setUser($student);
        \core\event\course_viewed::create(['context' => \context_course::instance($course->id)])->trigger();
        $this->setAdminUser();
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
            'conditionid' => $DB->get_field('notificationsagent_condition', 'MIN(id)', ['ruleid' => $ruleid]),
            'courseid' => $courseid,
            'userid' => $userid,
            'startdate' => $startdate,
            'ruleoff' => $ruleoff,
        ]);
    }

    /**
     * A forum with a thread of the student's that nobody has answered for two days.
     *
     * @param \stdClass $course Course
     * @param \stdClass $student Student
     * @return int Course module id of the forum
     */
    private function unanswered(\stdClass $course, \stdClass $student): int {
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id]);
        $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_discussion((object) [
            'course' => $course->id,
            'forum' => $forum->id,
            'userid' => $student->id,
            'timemodified' => self::NOW - 2 * DAYSECS,
        ]);

        return (int) $forum->cmid;
    }

    /**
     * Somebody answers every thread.
     *
     * @return void
     */
    private function answer_threads(): void {
        global $DB;

        foreach ($DB->get_records('forum_discussions') as $discussion) {
            $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_post((object) [
                'discussion' => $discussion->id,
                'parent' => $discussion->firstpost,
                'userid' => get_admin()->id,
            ]);
        }
    }

    /**
     * Write what a condition of a rule, the one about content by default, recorded of an event.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course id
     * @param int $userid User id
     * @param int $time When it happened
     * @param string|null $name Name of another condition
     * @return void
     */
    private function happened(int $ruleid, int $courseid, int $userid, int $time, ?string $name = null): void {
        global $DB;

        $condition = $DB->get_record_select(
            'notificationsagent_condition',
            'ruleid = ? AND ' . ($name ? 'pluginname = ?' : "pluginname IN ('activitynewcontent', 'activitymodified')"),
            $name ? [$ruleid, $name] : [$ruleid],
            'id, pluginname',
            MUST_EXIST
        );
        $DB->insert_record('notificationsagent_cache', (object) [
            'conditionid' => $condition->id,
            'pluginname' => $condition->pluginname,
            'courseid' => $courseid,
            'userid' => $userid,
            'startdate' => $time,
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
