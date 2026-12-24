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
#[CoversClass(engine\gate::class)]
#[CoversFunction('local_notificationsagent_upgrade_named_recipients')]
#[CoversFunction('local_notificationsagent_upgrade_count_students')]
#[CoversFunction('local_notificationsagent_upgrade_record_saves')]
#[CoversFunction('local_notificationsagent_upgrade_drop_old_triggers')]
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
        $student = $this->classmate($course);
        $DB->set_field('user_lastaccess', 'timeaccess', self::NOW - DAYSECS, ['userid' => $student->id]);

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
     * What waits for its day in a course goes on waiting when the course is hidden and shown again: a category shown with
     * thousands of courses must not make all they hold due at one moment.
     *
     * @return void
     */
    public function test_showing_a_course_leaves_what_waits_there(): void {
        global $CFG;

        $CFG->enableavailability = 1;
        $course = $this->course(self::NOW - 3 * DAYSECS);
        $this->classmate($course);
        $start = ['coursestart', '{"time":' . 2 * DAYSECS . '}'];
        [$name, $parameters] = self::rules_without_a_date()['restriction'];
        $waiting = $this->rule($course->id, [$start, [$name, $parameters]]);
        $this->night('coursestart');
        $this->cron(self::NOW);
        $this->assertSame([self::NOW + DAYSECS], $this->dates($waiting, $course->id), 'nobody meets the restriction today');

        $new = $this->rule($course->id, [$start]);
        $this->clock->set_to(self::NOW + HOURSECS);
        course_change_visibility($course->id, false);
        course_change_visibility($course->id, true);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([self::NOW + DAYSECS], $this->dates($waiting, $course->id));
        $this->assertSame([self::NOW + HOURSECS], $this->dates($new, $course->id), 'control: what had nothing scheduled is');
    }

    /**
     * What may happen to a student while their course is hidden, which nothing but an event tells of.
     *
     * @return array Each: the element, and whether it is an exception that ends
     */
    public static function facts_of_a_hidden_course(): array {
        return [
            'added to a group' => ['usergroupadd', false],
            'graded' => ['itemgraded', false],
            'completed' => ['activitycompleted', false],
            'no longer completed' => ['activitycompleted', true],
        ];
    }

    /**
     * What happens to a student while the course is hidden is told once it is shown, though the rule waits there for somebody
     * else; and who has nothing to be told of, or was told, is left alone.
     *
     * @param string $name Name of the condition
     * @param bool $ends Whether it is an exception beside new content, and what happens is that it ends
     * @return void
     */
    #[DataProvider('facts_of_a_hidden_course')]
    public function test_what_happens_in_a_hidden_course_is_told_when_it_is_shown(string $name, bool $ends): void {
        global $CFG, $DB;

        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->libdir . '/gradelib.php');
        set_config('enablecompletion', 1);
        $course = $this->course(self::NOW - 3 * DAYSECS, ['enablecompletion' => 1]);
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id], ['completion' => 1]);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $completion = new \completion_info(get_course($course->id));
        $cm = get_coursemodule_from_id('assign', $assign->cmid);
        $item = \grade_item::fetch(['itemmodule' => 'assign', 'iteminstance' => $assign->id, 'courseid' => $course->id]);
        $cmid = (int) ($name === 'usergroupadd' ? $group->id : $assign->cmid);
        $element = [$name, json_encode(['cmid' => $cmid, 'gradeitemid' => (int) $item->id, 'op' => '>=', 'grade' => 50])];
        $ruleid = $this->rule(
            $course->id,
            $ends ? [['activitynewcontent', '{"modname":"page"}'], [...$element, 1]] : [$element],
            [],
            [],
            3
        );
        $DB->set_field('notificationsagent_rule', 'runtime', 7 * DAYSECS, ['id' => $ruleid]);
        $DB->set_field('notificationsagent_condition', 'cmid', $cmid, ['ruleid' => $ruleid, 'pluginname' => $name]);
        notificationsagent::invalidate_conditions_cache();
        $happens = function (\stdClass $student, bool $on = true) use ($name, $group, $completion, $cm, $course, $assign): void {
            global $DB;

            if ($name === 'usergroupadd') {
                groups_add_member($group->id, $student->id);
                $DB->set_field('groups_members', 'timeadded', $this->clock->time(), ['userid' => $student->id]);
            } else if ($name === 'itemgraded') {
                grade_update('mod/assign', $course->id, 'mod', 'assign', $assign->id, 0, [
                    'userid' => $student->id, 'rawgrade' => 80, 'dategraded' => $this->clock->time(),
                ]);
            } else {
                $completion->update_state($cm, $on ? COMPLETION_COMPLETE : COMPLETION_INCOMPLETE, $student->id);
                $where = ['userid' => $student->id];
                $DB->set_field('course_modules_completion', 'timemodified', $this->clock->time(), $where);
            }
        };
        [$ana, $caio, $davi] = [$this->classmate($course), $this->classmate($course), $this->classmate($course)];
        if ($ends) {
            array_map($happens, [$caio, $davi]);
            $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        } else {
            $happens($ana);
        }
        $sink = $this->redirectMessages();
        $told = fn() => $DB->get_fieldset_select('notificationsagent_report', 'userid', 'ruleid = ? ORDER BY id', [$ruleid]);
        $this->cron(self::NOW);
        $this->assertEquals([$ana->id], $told());
        $waits = $this->dates($ruleid, $course->id);
        $this->assertCount(1, $waits, 'the rule waits for the next time of who was told');

        $this->clock->set_to(self::NOW + DAYSECS);
        course_change_visibility($course->id, false);
        notificationsagent::reset_course_visibility_cache();
        $happens($caio, !$ends);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->cron(self::NOW + 2 * DAYSECS);
        $this->assertEquals([$ana->id], $told(), 'a hidden course waits');

        for ($day = 3; $day < 6; $day++) {
            $this->clock->set_to(self::NOW + $day * DAYSECS);
            course_change_visibility($course->id, false);
            course_change_visibility($course->id, true);
            $this->runAdhocTasks(schedule_rules_task::class);
            $this->assertContains($waits[0], $this->dates($ruleid, $course->id), 'and it goes on waiting');
            $this->cron(self::NOW + $day * DAYSECS);
        }
        $this->assertEquals([$ana->id, $caio->id], $told(), "control: nobody else is told, {$davi->id} among them");
        $this->assertCount(2, $sink->get_messages());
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
        global $DB;

        $category = $this->getDataGenerator()->create_category();
        $direct = $this->course(self::NOW + 3 * DAYSECS);
        $coming = $this->course(self::NOW + 4 * DAYSECS, ['category' => $category->id]);
        $lastweek = $this->course(self::NOW - 8 * DAYSECS, ['category' => $category->id]);
        $lastyear = $this->course(self::NOW - YEARSECS, ['category' => $category->id]);
        $olddirect = $this->course(self::NOW - YEARSECS);
        $ruleid = $this->rule(SITEID);
        $students = $this->rule(SITEID, [['sessionend', '{"time":60}']]);
        $this->classmate($lastyear);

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
        $this->edit($ruleid, (int) $lastyear->id, 2);
        $this->assertSame([self::NOW], $this->dates($ruleid, $lastyear->id));
        $this->night('coursestart');
        $sink = $this->redirectMessages();
        $this->cron(self::NOW + HOURSECS);
        $this->assertSame([$lastyear->id], $DB->get_fieldset('notificationsagent_report', 'courseid', ['ruleid' => $ruleid]));
        $this->assertCount(1, $sink->get_messages());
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
            $students[] = (int) $this->classmate($course)->id;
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
            $student = $this->classmate($course);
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
     * A rule with several dates is due at the latest: one still to come, or of this week, is scheduled though another is long
     * past. Days of the calendar are the same in every course, so they are a date only where the course is under way.
     *
     * @return void
     */
    public function test_a_date_still_to_come_is_scheduled_beside_one_long_past(): void {
        global $DB;

        $course = $this->course(self::NOW - 200 * DAYSECS);
        $over = $this->course(self::NOW - YEARSECS);
        $start = ['coursestart', '{"time":' . 2 * DAYSECS . '}'];
        $coming = $this->rule(SITEID, [$start, ['ondates', self::period(3, 9)]]);
        $begun = $this->rule(SITEID, [$start, ['ondates', self::period(-2, 9)]]);
        $weeks = $this->rule(SITEID, [$start, ['ondates', self::period(-12, 9)]]);
        $student = $this->classmate($course);
        $DB->set_field('user_lastaccess', 'timeaccess', self::NOW - DAYSECS, ['userid' => $student->id]);
        $absent = $this->rule(SITEID, [$start, ['sessionend', '{"time":' . 7 * DAYSECS . '}']]);
        foreach ([$coming, $begun, $weeks, $absent] as $ruleid) {
            rule_assignment::set_assigned_contexts($ruleid, [], [$course->id, $over->id]);
        }
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->assertSame([self::NOW + 3 * DAYSECS], $this->dates($coming, $course->id));
        $this->assertSame([self::NOW], $this->dates($begun, $course->id));
        $this->assertSame([], $this->dates($weeks, $course->id));
        $this->assertSame([self::NOW + 6 * DAYSECS], $this->dates($absent, $course->id));
        foreach ([$coming, $begun, $weeks, $absent] as $ruleid) {
            $this->assertSame([], $this->dates($ruleid, $over->id));
        }
    }

    /**
     * New content waits for a paused rule: the resume, which cannot know of it, takes nothing away.
     *
     * @return void
     */
    public function test_a_resume_keeps_the_new_content_a_rule_was_holding(): void {
        global $DB;

        $course = $this->course(self::NOW - 5 * DAYSECS);
        $this->classmate($course);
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
            $this->classmate($course);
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
        for ($i = 0; $i < 2; $i++) {
            $courses[] = $course = $this->course(self::NOW - YEARSECS, ['category' => $category->id]);
            $ana = $this->classmate($course);
            $this->classmate($course);
        }
        $companion = [$name, $parameters, $complementary];
        $absent = $this->rule(SITEID, [['sessionend', '{"time":' . 7 * DAYSECS . '}'], $companion]);
        rule_assignment::set_assigned_contexts($absent, [$category->id]);
        // Nothing a student does wakes a number of times: such a rule is the calendar's to wake, where the course is under way.
        $counted = $this->rule(SITEID, [['numberoftimes', '{"time":' . DAYSECS . ',"times":1}'], $companion]);
        $current = $this->course(self::NOW - 20 * DAYSECS);
        $this->classmate($current);
        $this->classmate($current);
        rule_assignment::set_assigned_contexts($counted, [], [$current->id]);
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
        $this->assertEquals(
            [$current->id, $current->id],
            $DB->get_fieldset('notificationsagent_report', 'courseid', ['ruleid' => $counted])
        );
        $this->assertCount(3, $sink->get_messages());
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
     * What a rule may ask that has no date and is about nothing a student does.
     *
     * @return array
     */
    public static function rules_without_a_date(): array {
        $law = ['type' => 'profile', 'sf' => 'department', 'op' => 'isequalto', 'v' => 'Law'];

        return [
            'restriction' => [
                'ac',
                json_encode(['op' => '&', 'c' => [['op' => '&', 'c' => [$law], 'show' => true]], 'showc' => [true]]),
                1,
            ],
            'days of the week' => ['weekdays', '{"weekdays":[0,1,2,3,4,5,6]}', 2],
        ];
    }

    /**
     * A rule with no date of its own, which nights or an assignment bring to a category, reaches the courses that are under way:
     * not those that have ended or are still to come nor, where no end date tells, those older than a course lasts.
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
        $courses = array_map(
            fn(array $dates) => $this->course(self::NOW + $dates[0] * DAYSECS, [
                'category' => $category->id,
                'enddate' => isset($dates[1]) ? self::NOW + $dates[1] * DAYSECS : 0,
            ]),
            ['last year' => [-365], 'ended' => [-5, -1], 'to come' => [2], 'dated' => [-400, 30], 'undated' => [-60]]
        );
        foreach ($courses as $which => $course) {
            $seen[$which] = $this->classmate($course);
            $DB->set_field('user', 'department', 'Law', ['id' => $seen[$which]->id]);
            $this->classmate($course);
        }
        $sink = $this->redirectMessages();
        $told = function (int $ruleid) use ($DB, $courses): array {
            $counts = $DB->get_records_sql_menu(
                'SELECT courseid, COUNT(1) FROM {notificationsagent_report} WHERE ruleid = ? GROUP BY courseid',
                [$ruleid]
            );
            return array_filter(array_map(fn($course) => (int) ($counts[$course->id] ?? 0), $courses));
        };
        $underway = ['dated' => $reached, 'undated' => $reached];

        $nightly = $this->rule(SITEID, [[$name, $parameters]], [$category->id]);
        $this->night($name);
        $this->cron(self::NOW);
        $this->assertSame($underway, $told($nightly), 'the night');

        $assigned = $this->rule(SITEID, [[$name, $parameters]]);
        rule_assignment::set_assigned_contexts($assigned, [$category->id]);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->cron(self::NOW);
        $this->assertSame($underway, $told($assigned), 'the assignment');

        // A save there is asked nothing.
        $elements = $name === 'ac' ? [] : [$name => array_fill_keys(
            array_map(fn(int $day): string => "dayofweek{$day}", range(0, 6)),
            1
        )];
        foreach (['last year', 'ended', 'to come'] as $which) {
            $this->save($nightly, (int) $courses[$which]->id, $elements, null, [], $name === 'ac' ? $parameters : null);
        }
        $this->runAdhocTasks(rebuild_rule_triggers_task::class);
        $this->cron(self::NOW);
        $this->assertSame(array_map(fn() => $reached, $courses), $told($nightly), 'control: saved there');

        // A course with no end date lasts as long as the courses of the site do.
        set_config('courseduration', 30 * DAYSECS, 'moodlecourse');
        $later = $this->rule(SITEID, [[$name, $parameters]], [$category->id]);
        $this->night($name);
        $this->cron(self::NOW);
        $this->assertSame(['dated' => $reached], $told($later));
        // And after that for who is seen there, when the rule is asked of each.
        $this->visit($courses['last year'], $seen['last year']);
        $this->visit($courses['ended'], $seen['ended']);
        $this->night($name);
        $this->cron(self::NOW);
        $this->assertSame(($name === 'ac' ? ['last year' => 1] : []) + ['dated' => $reached], $told($later));
        $this->assertNotEmpty($sink->get_messages());
    }

    /**
     * Nothing goes out by itself in a course that has ended, not even what was still to come for a date or a student.
     *
     * @return void
     */
    public function test_a_course_that_has_ended_schedules_nothing_by_itself(): void {
        global $DB;

        $dates = $this->rule(SITEID, [['ondates', self::period(3, 9)]]);
        $absent = $this->rule(SITEID, [['sessionend', '{"time":' . 7 * DAYSECS . '}']]);
        foreach (['ended' => HOURSECS, 'under way' => 30 * DAYSECS] as $which => $left) {
            $courses[$which] = $this->course(self::NOW - 30 * DAYSECS, ['enddate' => self::NOW + $left]);
            $students[$which] = $this->classmate($courses[$which]);
            $this->visit($courses[$which], $students[$which]);
        }
        $this->clock->set_to(self::NOW + 2 * HOURSECS);
        $sink = $this->redirectMessages();
        foreach ([$dates, $absent] as $ruleid) {
            rule_assignment::set_assigned_contexts($ruleid, [], array_column($courses, 'id'));
            $this->runAdhocTasks(schedule_rules_task::class);
            $this->night('ondates');
            $this->assertSame([], $this->dates($ruleid, $courses['ended']->id));
            $this->assertCount(1, $this->dates($ruleid, $courses['under way']->id), 'control');
            // Whoever had scheduled it before the end.
            $this->trigger($ruleid, $courses['ended']->id, $ruleid === $dates ? -1 : (int) $students['ended']->id, self::NOW);
        }
        $this->cron(self::NOW + 3 * DAYSECS);
        $this->cron(self::NOW + 8 * DAYSECS);
        $told = fn(int $ruleid) => $DB->get_fieldset_select(
            'notificationsagent_report',
            'courseid',
            'ruleid = ? ORDER BY id',
            [$ruleid]
        );
        $this->assertEquals([$courses['under way']->id], $told($dates));
        $this->assertEquals([$courses['under way']->id], $told($absent));

        // What a student does there is theirs.
        $this->visit($courses['ended'], $students['ended']);
        $this->cron(self::NOW + 16 * DAYSECS);
        $this->assertEquals([$courses['under way']->id, $courses['ended']->id], $told($absent));
        $this->assertCount(3, $sink->get_messages());
    }

    /**
     * A save of a rule in a course that is over tells what is so then, and not what others do about the students later.
     *
     * @return void
     */
    public function test_a_save_after_the_end_does_not_bring_what_others_do_later(): void {
        global $DB;

        $course = $this->course(self::NOW - 60 * DAYSECS, ['enddate' => self::NOW - 10 * DAYSECS]);
        [$ana, $bia] = [$this->classmate($course), $this->classmate($course)];
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $ruleid = $this->rule($course->id, [['usergroupadd', json_encode(['cmid' => (int) $group->id])]]);
        $DB->set_field('notificationsagent_condition', 'cmid', $group->id, ['ruleid' => $ruleid]);
        notificationsagent::invalidate_conditions_cache();
        $join = function (\stdClass $student) use ($DB, $group): void {
            groups_add_member($group->id, $student->id);
            $DB->set_field('groups_members', 'timeadded', $this->clock->time(), ['userid' => $student->id]);
        };
        $sink = $this->redirectMessages();
        $join($ana);
        $this->cron(self::NOW + HOURSECS);
        $this->assertCount(0, $sink->get_messages(), 'the course is over');

        $this->save($ruleid, (int) $course->id, ['usergroupadd' => ['cmid' => $group->id]]);
        $this->runAdhocTasks(rebuild_rule_triggers_task::class);
        $this->cron(self::NOW + 2 * HOURSECS);
        $join($bia);
        $this->cron(self::NOW + 3 * HOURSECS);
        $this->assertEquals([$ana->id], $DB->get_fieldset('notificationsagent_report', 'userid', ['ruleid' => $ruleid]));
        $this->assertCount(1, $sink->get_messages());
    }

    /**
     * A rule held on some days for longer than a week, a holiday, goes out when they are over; one held by something else for as
     * long does not.
     *
     * @return void
     */
    public function test_a_rule_held_on_some_days_goes_out_when_they_are_over(): void {
        global $DB;

        $course = $this->course(self::NOW - 2 * DAYSECS);
        $ana = $this->classmate($course);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        groups_add_member($group->id, $ana->id);
        $start = ['coursestart', '{"time":' . 2 * DAYSECS . '}'];
        $holiday = $this->rule(SITEID, [$start, ['ondates', self::period(-1, 12), 1]], [], [$course->id]);
        $outside = $this->rule(SITEID, [
            $start,
            ['usergroupadd', json_encode(['cmid' => (int) $group->id]), 1],
        ], [], [$course->id]);
        $DB->set_field('notificationsagent_condition', 'cmid', $group->id, ['pluginname' => 'usergroupadd']);
        notificationsagent::invalidate_conditions_cache();
        $sink = $this->redirectMessages();
        $this->night('coursestart');
        for ($day = 0; $day <= 12; $day++) {
            $this->cron(self::NOW + $day * DAYSECS);
        }
        $this->assertCount(0, $sink->get_messages());
        groups_remove_member($group->id, $ana->id);
        $this->cron(self::NOW + 13 * DAYSECS);
        $this->assertEquals([$holiday], $DB->get_fieldset('notificationsagent_report', 'ruleid', ['courseid' => $course->id]));
        $this->assertCount(1, $sink->get_messages());
        $this->assertSame([], $this->dates($outside, $course->id));
    }

    /**
     * A restriction that was all a rule asked, and that a student no longer meets, is asked again.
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
        $this->trigger($ruleid, $course->id, (int) $student->id, self::NOW, self::NOW - DAYSECS);
        $sink = $this->redirectMessages();

        $this->cron(self::NOW);
        $this->assertSame([self::NOW + DAYSECS], $this->dates($ruleid, $course->id));
        $this->assertCount(0, $sink->get_messages());
        $DB->set_field('user', 'department', 'Law', ['id' => $student->id]);
        $this->cron(self::NOW + DAYSECS);
        $this->assertCount(1, $sink->get_messages());
    }

    /**
     * A repeating site rule whose exception about each student is taken out goes on for whom it had begun for, in a course that
     * began long ago. Whom it had kept out are not told of an old date by an edit elsewhere; a save in their course tells them.
     *
     * @return void
     */
    public function test_an_edit_that_takes_out_an_exception_goes_on_in_every_course(): void {
        global $DB;

        $course = $this->course(self::NOW - 2 * DAYSECS);
        $class = [$this->classmate($course), $this->classmate($course)];
        $outside = $this->classmate($course);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        groups_add_member($group->id, $outside->id);
        $ruleid = $this->rule(SITEID, [
            ['coursestart', '{"time":' . 2 * DAYSECS . '}'],
            ['usergroupadd', json_encode(['cmid' => (int) $group->id]), 1],
        ], [], [$course->id], 5);
        $DB->set_field('notificationsagent_rule', 'runtime', 7 * DAYSECS, ['id' => $ruleid]);
        $sink = $this->redirectMessages();
        $run = function (int $from, int $to) use ($sink): array {
            $sent = [];
            for ($day = $from; $day <= $to; $day++) {
                $this->clock->set_to(self::NOW + $day * DAYSECS);
                $this->night('coursestart');
                $this->cron(self::NOW + $day * DAYSECS);
                $sent[$day] = $sink->count();
                $sink->clear();
            }
            return array_filter($sent);
        };
        $this->assertSame([0 => 2, 7 => 2, 14 => 2], $run(0, 16));

        $start = ['coursestart' => ['days' => 2, 'hours' => 0, 'minutes' => 0]];
        $this->save($ruleid, SITEID, $start + ['usergroupadd' => null]);
        $this->assertTrue(rule::is_rule_generic($ruleid));
        $this->assertSame([21 => 2, 28 => 2], $run(17, 40));
        $told = fn(\stdClass $student) => $DB->count_records(
            'notificationsagent_report',
            ['ruleid' => $ruleid, 'userid' => $student->id]
        );
        $this->assertSame([5, 5, 0], array_map($told, [...$class, $outside]));

        $this->save($ruleid, (int) $course->id, $start);
        $this->assertSame([41 => 1], $run(41, 47));
        $this->assertSame([5, 5, 1], array_map($told, [...$class, $outside]));
    }

    /**
     * Who joins a course before it begins, after a rule of the days of the week went out there, is told once when it begins.
     *
     * @return void
     */
    public function test_who_joins_before_the_course_begins_is_told_when_it_does(): void {
        global $DB;

        $course = $this->course(self::NOW + 10 * DAYSECS);
        $ana = $this->classmate($course);
        $ruleid = $this->rule($course->id, [['weekdays', '{"weekdays":[0,1,2,3,4,5,6]}']]);
        foreach ([notificationsagent::GENERIC_USERID, (int) $ana->id] as $userid) {
            $this->launched($ruleid, $course->id, $userid, 1, self::NOW - 9 * DAYSECS);
        }
        $caio = $this->classmate($course, self::NOW);
        $sink = $this->redirectMessages();
        for ($day = 0; $day < 10; $day++) {
            $this->clock->set_to(self::NOW + $day * DAYSECS);
            $this->night('weekdays');
            $this->cron(self::NOW + $day * DAYSECS);
        }
        $this->assertCount(0, $sink->get_messages(), 'the course is not under way');
        for ($day = 10; $day < 14; $day++) {
            $this->clock->set_to(self::NOW + $day * DAYSECS);
            $this->night('weekdays');
            $this->cron(self::NOW + $day * DAYSECS);
        }
        $told = $DB->get_fieldset('notificationsagent_report', 'userid', ['ruleid' => $ruleid]);
        $this->assertEquals([$caio->id], $told, "control: {$ana->id} was told before");
        $this->assertSame([], $this->dates($ruleid, $course->id));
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
     * student too.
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
        // Who comes now is told once then, and waits out their own interval.
        $students[] = $this->classmate($course, $this->clock->time());
        $this->assertSame([9 => 1, 14 => 2], $run(9, 15));

        $this->save($ruleid, $home, $start + ['usergroupadd' => null]);
        $this->assertTrue(rule::is_rule_generic($ruleid));
        $run(16, 60);
        foreach ([5, 5] as $i => $times) {
            $told = $DB->get_fieldset_select(
                'notificationsagent_report',
                'timestamp',
                'ruleid = ? AND userid = ? ORDER BY timestamp',
                [$ruleid, $students[$i]->id]
            );
            $this->assertCount($times, $told, "student {$i}");
        }
        $reports = $DB->get_records('notificationsagent_report', ['ruleid' => $ruleid], 'userid, timestamp');
        $last = [];
        foreach ($reports as $report) {
            $this->assertGreaterThanOrEqual(7 * DAYSECS, $report->timestamp - ($last[$report->userid] ?? 0));
            $last[$report->userid] = $report->timestamp;
        }
        $this->assertCount(3, $last);
        $this->assertLessThanOrEqual(5, $DB->count_records('notificationsagent_report', ['userid' => $students[2]->id]));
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
        $this->classmate($course);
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
            $this->assertTrue($DB->record_exists('notificationsagent_cache', ['courseid' => $course->id]), $name);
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
        foreach ($courses as $name => $course) {
            $kept = str_starts_with($name, 'kept');
            $this->assertCount((int) $kept, $this->dates($ruleid, $course->id), $name);
            $this->assertSame($kept, $DB->record_exists('notificationsagent_cache', ['courseid' => $course->id]), $name);
        }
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
     * An edit does not end a rule that was repeating, or waiting for its day.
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
        $quiet = $this->course(self::NOW - 60 * DAYSECS);
        $student = $this->classmate($course);
        $this->classmate($quiet);
        $home = $site ? SITEID : $course->id;
        $assigned = $site ? [$course->id, $quiet->id] : [];
        $start = ['coursestart', '{"time":' . 38 * DAYSECS . '}'];
        $generic = notificationsagent::GENERIC_USERID;
        $repeating = $this->rule($home, [$start], [], $assigned, 5);
        foreach ([$generic, (int) $student->id] as $userid) {
            $this->launched($repeating, $course->id, $userid, 2, self::NOW - 2 * HOURSECS);
        }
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
            $this->edit($ruleid, (int) $home, 39);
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
     * A date rule with a restriction, saved in its course, is due for the course at once and not student by student.
     *
     * @return void
     */
    public function test_a_saved_restriction_schedules_nothing_of_its_own(): void {
        global $CFG, $DB;

        $CFG->enableavailability = 1;
        $course = $this->course(self::NOW + 3 * DAYSECS);
        $this->classmate($course);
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
     * After the upgrade nothing goes out that fell due more than a week ago, whatever the version before left scheduled, though
     * its scheduled task had stopped for months. What fell due since does, and so does a repetition in a course under way.
     *
     * @return void
     */
    public function test_an_upgrade_sends_nothing_old(): void {
        global $DB;

        $generic = notificationsagent::GENERIC_USERID;
        $tomorrow = self::NOW + 15 * HOURSECS;
        $start = ['coursestart', '{"time":' . 2 * DAYSECS . '}'];
        $tuesdays = ['weekdays', '{"weekdays":[2]}'];
        $page = ['activitynewcontent', '{"modname":"page"}'];
        $course = $this->course(self::NOW - 60 * DAYSECS);
        $dated = $this->course(self::NOW - 60 * DAYSECS, ['enddate' => self::NOW + 60 * DAYSECS]);
        $recent = $this->course(self::NOW - 5 * DAYSECS);
        $hidden = $this->course(self::NOW - 60 * DAYSECS, ['visible' => 0]);
        foreach ([$course, $recent, $hidden] as $class) {
            $this->classmate($class);
        }
        $student = $this->classmate($dated);
        $rule = fn(\stdClass $in, string $text, array ...$conditions) => $this->rule($in->id, $conditions, [], [], 2, [
            'messageagent',
            json_encode(['title' => 'T', 'message' => ['text' => $text]]),
        ]);

        // Passed by, or moved on by the nightly tasks to the next of the rule's days.
        $this->trigger($rule($hidden, 'Hidden', $start), $hidden->id, $generic, self::NOW - 58 * DAYSECS);
        $this->trigger($rule($course, 'Old date', $start), $course->id, $generic, self::NOW - 58 * DAYSECS);
        $this->trigger($rule($course, 'Old date on Tuesdays', $start, $tuesdays), $course->id, $generic, $tomorrow);
        $this->trigger($rule($recent, 'Date', $start), $recent->id, $generic, self::NOW - 3 * DAYSECS);
        $this->trigger($rule($recent, 'Date on Tuesdays', $start, $tuesdays), $recent->id, $generic, $tomorrow);
        foreach (['Old page' => 30, 'Page' => 2] as $text => $days) {
            foreach (['' => [], ' on Tuesdays' => [$tuesdays]] as $when => $calendar) {
                $news = $rule($course, $text . $when, $page, ...$calendar);
                $this->happened($news, $course->id, $generic, self::NOW - $days * DAYSECS);
                $this->trigger($news, $course->id, $generic, $calendar ? $tomorrow : self::NOW - $days * DAYSECS);
            }
        }
        // Went out once months ago. The course's end date says whether the rest is still to be said.
        foreach (['Undated repeat' => $course, 'Dated repeat' => $dated] as $text => $in) {
            $repeat = $rule($in, $text, $start);
            $this->launched($repeat, $in->id, $generic, 1, self::NOW - 40 * DAYSECS);
            $this->trigger($repeat, $in->id, $generic, self::NOW - 39 * DAYSECS, self::NOW - 40 * DAYSECS);
        }
        // So did one about a first visit, which no task looks for: only what is scheduled brings it back.
        $visit = $rule($dated, 'Visit repeat', ['sessionstart', '{"time":0}']);
        $DB->insert_record('notificationsagent_crseview', (object) [
            'userid' => $student->id, 'courseid' => $dated->id, 'firstaccess' => self::NOW - 45 * DAYSECS,
        ]);
        $this->launched($visit, $dated->id, (int) $student->id, 1, self::NOW - 40 * DAYSECS);
        $this->trigger($visit, $dated->id, (int) $student->id, self::NOW - 39 * DAYSECS, self::NOW - 40 * DAYSECS);
        $done = $rule($dated, 'Done', $start);
        $this->launched($done, $dated->id, $generic, 2, self::NOW - 40 * DAYSECS);
        $this->trigger($done, $dated->id, $generic, self::NOW - 39 * DAYSECS, self::NOW - 40 * DAYSECS);

        // None was written lately.
        $DB->set_field('notificationsagent_rule', 'createdat', self::NOW - 50 * DAYSECS, []);
        $this->upgrade();
        $this->assertSame([], $this->dates($done, $dated->id), 'years of these would hold the queue');
        course_change_visibility($hidden->id, true);

        $sink = $this->redirectMessages();
        for ($day = 0; $day < 3; $day++) {
            $this->clock->set_to(self::NOW + $day * DAYSECS);
            $this->runAdhocTasks(schedule_rules_task::class);
            $this->night('coursestart');
            $this->night('weekdays');
            $this->cron(self::NOW + $day * DAYSECS);
        }
        $sent = array_map(fn($message) => trim(strip_tags($message->fullmessage)), $sink->get_messages());
        $this->assertEqualsCanonicalizing(
            ['Date', 'Date', 'Date on Tuesdays', 'Page', 'Page on Tuesdays', 'Dated repeat', 'Visit repeat'],
            $sent
        );
        $this->assertSame(0, $DB->count_records('notificationsagent_launched', ['ruleid' => $done, 'timesfired' => 3]));
    }

    /**
     * After the upgrade nobody is written to again by a rule that had done with them: neither who was reached with the whole
     * course, nor who was sent it alone for its restriction, nor the person it names. What it had begun goes on.
     *
     * @return void
     */
    public function test_an_upgrade_keeps_what_each_was_sent(): void {
        global $DB;

        $course = $this->course(self::NOW - 5 * DAYSECS);
        [$ana, $bia, $caio] = [$this->classmate($course), $this->classmate($course), $this->classmate($course)];
        $tutor = $this->getDataGenerator()->create_user();
        $generic = notificationsagent::GENERIC_USERID;
        $law = [self::rules_without_a_date()['restriction'][0], self::rules_without_a_date()['restriction'][1]];
        $start = ['coursestart', '{"time":' . 2 * DAYSECS . '}'];
        $DB->set_field_select('user', 'department', 'Law', 'id IN (?, ?)', [$ana->id, $bia->id]);
        $last = self::NOW - 2 * HOURSECS;
        $sent = function (int $ruleid, int $userid, int $times, int $reports) use ($DB, $course, $last): void {
            if ($times) {
                $this->launched($ruleid, $course->id, $userid, $times, $last);
            }
            for ($i = 0; $i < $reports; $i++) {
                $DB->insert_record('notificationsagent_report', (object) [
                    'ruleid' => $ruleid, 'courseid' => $course->id, 'userid' => $userid, 'actionid' => 1, 'actiondetail' => '{}',
                    'timestamp' => $last - $i * DAYSECS,
                ]);
            }
        };

        // To the whole course, twice of three times: only the course was counted. Caio came late, and was sent one alone too.
        $class = $this->rule($course->id, [$start], [], [], 3);
        $sent($class, $generic, 2, 0);
        $sent($class, (int) $ana->id, 0, 2);
        $sent($class, (int) $caio->id, 1, 2);
        // To each who met the restriction: done with Ana, and once more for Bia.
        $restricted = $this->rule($course->id, [$start, $law], [], [], 2);
        $sent($restricted, (int) $ana->id, 2, 2);
        $sent($restricted, (int) $bia->id, 1, 1);
        $this->trigger($restricted, $course->id, (int) $bia->id, self::NOW + 22 * HOURSECS, $last);
        // To a tutor, whose count and interval they were.
        $named = $this->rule($course->id, [$start], [], [], 3, [
            'usermessageagent',
            json_encode(['title' => 'T', 'message' => ['text' => 'Named'], 'user' => $tutor->id]),
        ]);
        $sent($named, (int) $tutor->id, 2, 2);
        $this->trigger($named, $course->id, (int) $tutor->id, self::NOW + 22 * HOURSECS, $last);
        // Bia's own rule, which writes to herself, stays hers.
        $own = $this->rule($course->id, [$start], [], [], 3, [
            'usermessageagent',
            json_encode(['title' => 'T', 'message' => ['text' => 'Own'], 'user' => $bia->id]),
        ]);
        $DB->set_field('notificationsagent_rule', 'createdby', $bia->id, ['id' => $own]);
        $sent($own, (int) $bia->id, 1, 1);

        $this->upgrade();
        $count = fn(int $ruleid, int $userid) => rule::create_instance($ruleid)->get_history((int) $course->id, $userid);
        $this->assertSame([2, $last], $count($class, (int) $ana->id));
        $this->assertSame([0, 0], $count($class, (int) $bia->id));
        $this->assertSame([2, $last], $count($class, (int) $caio->id));
        $this->assertSame([2, $last], $count($named, $generic));
        $this->assertSame([0, 0], $count($own, $generic));
        $this->assertSame([1, $last], $count($own, (int) $bia->id));

        $sink = $this->redirectMessages();
        for ($hour = 0; $hour < 72; $hour++) {
            if ($hour % 24 === 0) {
                $this->clock->set_to(self::NOW + $hour * HOURSECS);
                $this->night('coursestart');
            }
            $this->cron(self::NOW + $hour * HOURSECS);
        }
        $reports = fn(int $ruleid, \stdClass $user) => $DB->count_records(
            'notificationsagent_report',
            ['ruleid' => $ruleid, 'userid' => $user->id]
        );
        $this->assertSame([3, 1, 3], [$reports($class, $ana), $reports($class, $bia), $reports($class, $caio)]);
        $this->assertSame([2, 2, 0], [$reports($restricted, $ana), $reports($restricted, $bia), $reports($restricted, $caio)]);
        $this->assertSame(3, $reports($named, $tutor));
        $this->assertSame(3, $reports($own, $bia));
        $this->assertNotEmpty($sink->get_messages());
    }

    /**
     * A student who joined late, and whom the last firing before the upgrade reached with everybody, is told nothing again by a
     * second role. The version before stamped the report with the time its run began and the count with that of the firing.
     *
     * @return void
     */
    public function test_an_upgrade_owes_nothing_to_whom_the_last_firing_reached(): void {
        global $DB;

        $course = $this->course(self::NOW - 20 * DAYSECS, ['enddate' => self::NOW + 60 * DAYSECS]);
        [$ana, $bia, $caio] = [$this->classmate($course), $this->classmate($course), $this->classmate($course)];
        $ruleid = $this->rule($course->id, [['coursestart', '{"time":' . DAYSECS . '}']], [], [], 3);
        $began = self::NOW - 4 * DAYSECS;
        $this->launched($ruleid, $course->id, notificationsagent::GENERIC_USERID, 3, $began + 90);
        // Ana had it three times. Bia came after the first, and Caio left before the last.
        foreach ([[$ana, [0, 1, 2]], [$bia, [0, 1]], [$caio, [1, 2]]] as [$student, $days]) {
            foreach ($days as $day) {
                $DB->insert_record('notificationsagent_report', (object) [
                    'ruleid' => $ruleid, 'courseid' => $course->id, 'userid' => $student->id, 'actionid' => 1,
                    'actiondetail' => '{}', 'timestamp' => $began - $day * DAYSECS,
                ]);
            }
        }
        $this->upgrade();

        $this->clock->set_to(self::NOW);
        $roleid = (int) $this->getDataGenerator()->create_role(['shortname' => 'studentcopy', 'archetype' => 'student']);
        notificationsagent::reset_student_role_ids_cache();
        foreach ([$ana, $bia, $caio] as $student) {
            role_assign($roleid, $student->id, \context_course::instance($course->id)->id);
        }
        $this->cron(self::NOW);
        $sent = fn(\stdClass $student): int => $DB->count_records('notificationsagent_report', [
            'ruleid' => $ruleid, 'userid' => $student->id,
        ]);
        $this->assertSame([3, 2, 3], [$sent($ana), $sent($bia), $sent($caio)]);
    }

    /**
     * A rule saved in its course before the upgrade for days to come goes out then, though the course began years ago and has no
     * end date to say it is under way.
     *
     * @return void
     */
    public function test_an_upgrade_remembers_that_a_rule_was_written_in_its_course(): void {
        global $DB;

        $course = $this->course(self::NOW - 2 * YEARSECS);
        $this->classmate($course);
        $written = $this->rule($course->id, [['ondates', self::period(1, 3)]]);
        $assigned = $this->rule(SITEID, [['ondates', self::period(1, 3)]], [], [$course->id]);
        $DB->set_field('notificationsagent_rule', 'createdat', self::NOW - 30 * DAYSECS, ['id' => $written]);
        foreach ([$written, $assigned] as $ruleid) {
            $this->trigger($ruleid, $course->id, notificationsagent::GENERIC_USERID, self::NOW + DAYSECS);
        }
        $this->upgrade();
        $sink = $this->redirectMessages();
        $this->cron(self::NOW + DAYSECS);
        $this->assertEquals([$written], $DB->get_fieldset('notificationsagent_report', 'ruleid', ['courseid' => $course->id]));
        $this->assertCount(1, $sink->get_messages());
    }

    /**
     * What holds somebody back when they join, and whether the rule is saved in the course meanwhile.
     *
     * @return array Each: what holds them, and whether it is saved
     */
    public static function holds_on_a_newcomer(): array {
        return [
            'a completion' => ['activitycompleted', false],
            'a completion, saved' => ['activitycompleted', true],
            'a completion some time ago' => ['activitysinceend', false],
            'a completion some time ago, saved' => ['activitysinceend', true],
            'an absence' => ['sessionend', false],
            'an absence, saved' => ['sessionend', true],
            'a submission, saved' => ['activitylastsend', true],
            'a restriction beside an exception, saved' => ['restriction', true],
            'a restriction of the whole course, saved' => ['course restriction', true],
            'a restriction of the whole course, after an upgrade, saved' => ['upgraded restriction', true],
            'days of the whole course, saved' => ['ondates', true],
        ];
    }

    /**
     * Who joins after a rule went out and is held back then is told once when nothing holds them any more, also when the rule was
     * saved in the course meanwhile: what the rule tells of has a date for the course, and none of their own.
     *
     * @param string $hold What holds them back
     * @param bool $saved Whether the rule is saved in the course while it does
     * @return void
     */
    #[DataProvider('holds_on_a_newcomer')]
    public function test_a_newcomer_held_back_is_told_when_nothing_holds_them(string $hold, bool $saved): void {
        global $CFG, $DB;

        require_once($CFG->libdir . '/completionlib.php');
        $CFG->enableavailability = 1;
        set_config('enablecompletion', 1);
        $course = $this->course(self::NOW - 3 * DAYSECS, ['enablecompletion' => 1]);
        $ana = $this->classmate($course);
        $this->visit($course, $ana);
        $DB->set_field('user', 'department', 'Law', ['id' => $ana->id]);
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id], ['completion' => 1]);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $news = ['activitynewcontent', '{"modname":"page"}'];
        $start = ['coursestart', '{"time":' . 2 * DAYSECS . '}'];
        $law = array_slice(self::rules_without_a_date()['restriction'], 0, 2);
        $about = fn(int $cmid, int $time = 0) => json_encode(['time' => $time, 'cmid' => $cmid]);
        $conditions = match ($hold) {
            'sessionend' => [$news, [$hold, '{"time":' . 7 * DAYSECS . '}', 1]],
            'restriction' => [$news, ['usergroupadd', $about((int) $group->id), 1], $law],
            'course restriction', 'upgraded restriction' => [$start, $law],
            'ondates' => [$start, [$hold, self::period(1, 3), 1]],
            default => [$news, [$hold, $about((int) $assign->cmid, HOURSECS), 1]],
        };
        $ruleid = $this->rule($course->id, $conditions);
        $DB->set_field('notificationsagent_condition', 'cmid', $assign->cmid, ['ruleid' => $ruleid, 'pluginname' => $hold]);
        $DB->set_field('notificationsagent_condition', 'cmid', $group->id, ['ruleid' => $ruleid, 'pluginname' => 'usergroupadd']);
        notificationsagent::invalidate_conditions_cache();
        $sink = $this->redirectMessages();
        $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $told = fn() => array_map('intval', $DB->get_fieldset_select(
            'notificationsagent_report',
            'userid',
            'ruleid = ? ORDER BY id',
            [$ruleid]
        ));
        $day = function (int $day) use ($ruleid): void {
            foreach ([0, 9] as $hour) {
                $this->clock->set_to(self::NOW + $day * DAYSECS + $hour * HOURSECS);
                foreach ($this->conditions_of($ruleid) as $name) {
                    if (class_exists("\\notificationscondition_{$name}\\task\\{$name}_crontask")) {
                        $this->night($name);
                    }
                }
                $this->cron(self::NOW + $day * DAYSECS + $hour * HOURSECS);
            }
        };
        $day(0);
        $this->assertSame([(int) $ana->id], $told());
        if ($hold === 'upgraded restriction') {
            // The version before counted such a rule for each student, and its own turn comes a week later.
            $DB->delete_records('notificationsagent_launched', ['userid' => notificationsagent::GENERIC_USERID]);
            $DB->set_field('notificationsagent_rule', 'runtime', 7 * DAYSECS, ['id' => $ruleid]);
        }

        // Two join a day later, and something holds back both.
        $this->clock->set_to(self::NOW + DAYSECS);
        $completion = new \completion_info(get_course($course->id));
        $cm = get_coursemodule_from_id('assign', $assign->cmid);
        $area = [\context_module::instance($assign->cmid)->id, 'assignsubmission_file', 'submission_files'];
        foreach (['caio', 'davi'] as $item => $name) {
            $$name = $this->classmate($course, self::NOW + DAYSECS);
            get_file_storage()->create_file_from_string([
                'contextid' => $area[0], 'component' => $area[1], 'filearea' => $area[2], 'itemid' => $item, 'filepath' => '/',
                'filename' => 'work.txt', 'userid' => $$name->id, 'timemodified' => self::NOW - DAYSECS,
            ], 'Work');
            $completion->update_state($cm, COMPLETION_COMPLETE, $$name->id);
        }
        $DB->set_field('course_modules_completion', 'timemodified', self::NOW, []);
        $day(1);
        $this->assertSame([(int) $ana->id], $told());

        $this->clock->set_to(self::NOW + 2 * DAYSECS);
        if ($saved) {
            $this->save_as_it_is($ruleid, (int) $course->id);
            $this->runAdhocTasks(rebuild_rule_triggers_task::class);
        }
        $day(2);
        $this->assertSame([(int) $ana->id], $told(), 'they are held back still');

        // One is let go; days end for everybody.
        $this->clock->set_to(self::NOW + 4 * DAYSECS);
        match ($hold) {
            'sessionend' => $this->visit($course, $caio),
            'activitylastsend' => get_file_storage()->delete_area_files(...[...$area, 0]),
            'restriction', 'course restriction', 'upgraded restriction'
                => $DB->set_field('user', 'department', 'Law', ['id' => $caio->id]),
            'ondates' => null,
            default => $completion->update_state($cm, COMPLETION_INCOMPLETE, $caio->id),
        };
        array_map($day, range(4, 6));
        $expected = [$ana->id, $caio->id, ...($hold === 'ondates' ? [$davi->id] : [])];
        $this->assertEqualsCanonicalizing($expected, $told(), 'control: who is held back is not told, nor is anybody again');
        array_map($day, range(7, 11));
        $this->assertEqualsCanonicalizing($expected, $told());
        $this->assertCount(count($expected), $sink->get_messages());
    }

    /**
     * Whom a rule of the whole course left out is told by a save there, and by no save elsewhere; whom it told alone is not told
     * again by either.
     *
     * @return void
     */
    public function test_only_a_save_in_the_course_tells_whom_the_rule_left_out(): void {
        global $CFG, $DB;

        $CFG->enableavailability = 1;
        $course = $this->course(self::NOW - 3 * DAYSECS);
        $other = $this->course(self::NOW - 3 * DAYSECS);
        $law = array_slice(self::rules_without_a_date()['restriction'], 0, 2);
        $ruleid = $this->rule(SITEID, [['coursestart', '{"time":' . 2 * DAYSECS . '}'], $law], [], [$course->id, $other->id], 2);
        $join = function (string $department, int $day) use ($DB, $course): int {
            $this->clock->set_to(self::NOW + $day * DAYSECS);
            $student = $this->classmate($course, self::NOW + $day * DAYSECS);
            $DB->set_field('user', 'department', $department, ['id' => $student->id]);
            return (int) $student->id;
        };
        $ana = $join('Law', 0);
        $this->night('coursestart');
        $days = function (int $from, int $to): void {
            for ($day = $from; $day <= $to; $day++) {
                $this->clock->set_to(self::NOW + $day * DAYSECS);
                $this->night('coursestart');
                $this->cron(self::NOW + $day * DAYSECS);
            }
        };
        $sent = fn() => $DB->get_records_sql_menu(
            'SELECT userid, COUNT(1) FROM {notificationsagent_report} WHERE ruleid = ? GROUP BY userid ORDER BY userid',
            [$ruleid]
        );
        $days(0, 1);
        $caio = $join('Law', 2);
        $davi = $join('Arts', 2);
        $days(2, 3);
        $this->assertEquals([$ana => 2, $caio => 1], $sent(), 'one is told alone, and one is not of the restriction');

        $DB->set_field('user', 'department', 'Law', ['id' => $davi]);
        foreach ([SITEID, (int) $other->id] as $elsewhere) {
            $this->save_as_it_is($ruleid, $elsewhere);
            $days(4, 4);
        }
        $this->assertEquals([$ana => 2, $caio => 1], $sent());

        $this->clock->set_to(self::NOW + 5 * DAYSECS);
        $this->save_as_it_is($ruleid, (int) $course->id);
        $days(5, 9);
        $this->save_as_it_is($ruleid, (int) $course->id);
        $days(10, 12);
        $this->assertEquals([$ana => 2, $caio => 1, $davi => 1], $sent());
    }

    /**
     * Whom a rule of the whole course left out is asked about for a week after a save there, though nothing tells since when it
     * is due: who meets its restriction in that week is told, and who does later is not.
     *
     * @return void
     */
    public function test_a_save_asks_about_whom_the_rule_left_out_for_a_week(): void {
        global $CFG, $DB;

        $CFG->enableavailability = 1;
        $course = $this->course(self::NOW - 30 * DAYSECS);
        $law = array_slice(self::rules_without_a_date()['restriction'], 0, 2);
        $ruleid = $this->rule($course->id, [['weekdays', '{"weekdays":[0,1,2,3,4,5,6]}'], $law]);
        [$ana, $caio, $davi] = [$this->classmate($course), $this->classmate($course), $this->classmate($course)];
        $admit = fn(\stdClass $student) => $DB->set_field('user', 'department', 'Law', ['id' => $student->id]);
        $admit($ana);
        $days = function (int $from, int $to): void {
            for ($day = $from; $day <= $to; $day++) {
                $this->clock->set_to(self::NOW + $day * DAYSECS);
                $this->night('weekdays');
                $this->cron(self::NOW + $day * DAYSECS);
            }
        };
        $told = fn() => array_map('intval', $DB->get_fieldset_select(
            'notificationsagent_report',
            'userid',
            'ruleid = ? ORDER BY id',
            [$ruleid]
        ));
        $days(0, 0);
        $this->assertSame([(int) $ana->id], $told());

        $this->clock->set_to(self::NOW + DAYSECS);
        $this->save_as_it_is($ruleid, (int) $course->id);
        $days(1, 4);
        $this->assertCount(2, $this->dates($ruleid, $course->id), 'two are asked about');
        $admit($caio);
        $days(5, 9);
        $this->assertSame([(int) $ana->id, (int) $caio->id], $told(), 'control: within the week');
        $this->assertSame([], $this->dates($ruleid, $course->id), 'nobody is asked about for ever');
        $admit($davi);
        $days(10, 12);
        $this->assertSame([(int) $ana->id, (int) $caio->id], $told());
    }

    /**
     * Rules by whom they are asked of.
     *
     * @return array Each: what the rule asks, whether a student wrote it, and whether a save asks about whom it left out
     */
    public static function rules_by_their_subject(): array {
        $start = ['coursestart', '{"time":' . 2 * DAYSECS . '}'];

        return [
            'of the whole course' => [[$start], false, true],
            'of each student' => [[$start, ['usergroupadd', '{"cmid":0}', 1]], false, false],
            'of the student who wrote it' => [[$start], true, false],
        ];
    }

    /**
     * What a save in a course costs for whom the rule left out does not grow with the class: it is the editor who waits.
     *
     * @param array $conditions What the rule asks
     * @param bool $students Whether a student wrote it
     * @param bool $asks Whether it asks about whom it left out
     * @return void
     */
    #[DataProvider('rules_by_their_subject')]
    public function test_a_save_costs_the_same_in_a_large_class(array $conditions, bool $students, bool $asks): void {
        global $DB;

        $cost = [];
        foreach ([5, 5, 40] as $size) {
            $course = $this->course(self::NOW - 3 * DAYSECS);
            $class = [];
            for ($i = 0; $i < $size; $i++) {
                $class[] = (int) $this->classmate($course)->id;
            }
            $ruleid = $this->rule($course->id, $conditions);
            if ($students) {
                $DB->set_field('notificationsagent_rule', 'createdby', $class[0], ['id' => $ruleid]);
            }
            foreach ([notificationsagent::GENERIC_USERID, $class[0]] as $userid) {
                $this->launched($ruleid, $course->id, $userid, 1, self::NOW - DAYSECS);
            }
            $rule = rule::create_instance($ruleid);
            $before = [$DB->perf_get_reads(), $DB->perf_get_writes()];
            notificationsagent::schedule_left_out($rule, (int) $course->id);
            $cost[] = [$DB->perf_get_reads() - $before[0], $DB->perf_get_writes() - $before[1]];
            $asked = $DB->get_fieldset('notificationsagent_triggers', 'userid', ['ruleid' => $ruleid]);
            $this->assertEqualsCanonicalizing($asks ? array_slice($class, 1) : [], $asked);
        }
        // The first one fills caches.
        $this->assertSame($cost[1], $cost[2]);
    }

    /**
     * What a repeating rule asks, which says whose interval it waits out.
     *
     * @return array
     */
    public static function owners_of_an_interval(): array {
        $start = ['coursestart', '{"time":' . 2 * DAYSECS . '}'];

        return ['the course' => [[$start]], 'each student' => [[$start, ['usergroupadd', '{"cmid":0}', 1]]]];
    }

    /**
     * Saving a repeating rule again does not make it repeat before its interval ends.
     *
     * @param array $conditions What it asks
     * @return void
     */
    #[DataProvider('owners_of_an_interval')]
    public function test_a_save_does_not_shorten_the_interval(array $conditions): void {
        $course = $this->course(self::NOW - 5 * DAYSECS);
        $this->classmate($course);
        $sink = $this->redirectMessages();
        $ruleid = $this->rule($course->id, $conditions, [], [], 3);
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
     * The names of what a rule asks.
     *
     * @param int $ruleid Rule id
     * @return string[]
     */
    private function conditions_of(int $ruleid): array {
        global $DB;

        return $DB->get_fieldset_select('notificationsagent_condition', 'pluginname', 'ruleid = ?', [$ruleid]);
    }

    /**
     * Open a rule in the editor and save it without a change.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course the editor is opened in
     * @return void
     */
    private function save_as_it_is(int $ruleid, int $courseid): void {
        global $DB;

        $elements = [0 => [], 1 => []];
        $fields = [];
        foreach ($DB->get_records('notificationsagent_condition', ['ruleid' => $ruleid]) as $condition) {
            if ($condition->pluginname === 'ac') {
                $fields[editrule_form::FORM_JSON_AC] = $condition->parameters;
                continue;
            }
            $elements[$condition->complementary][$condition->id] = [
                'pluginname' => $condition->pluginname,
                'action' => editrule_form::FORM_JSON_ACTION_UPDATE,
            ];
            $values = json_decode($condition->parameters, true);
            $time = $values['time'] ?? 0;
            $values += ['days' => intdiv($time, DAYSECS), 'hours' => intdiv($time % DAYSECS, HOURSECS), 'minutes' => 0];
            foreach (range(0, 6) as $weekday) {
                $values["dayofweek{$weekday}"] = (int) in_array($weekday, $values['weekdays'] ?? []);
            }
            foreach ($values as $field => $value) {
                $fields["{$condition->id}_{$condition->pluginname}_{$field}"] = $value;
            }
        }
        $rule = $DB->get_record('notificationsagent_rule', ['id' => $ruleid]);
        rule::create_instance($ruleid)->save_form((object) ($fields + [
            'title' => $rule->name,
            'type' => rule::RULE_TYPE,
            'courseid' => $courseid,
            'timesfired' => $rule->timesfired,
            'runtime_group' => ['runtime_days' => $rule->runtime / DAYSECS, 'runtime_hours' => 0, 'runtime_minutes' => 0],
            editrule_form::FORM_JSON_CONDITION => json_encode($elements[0]),
            editrule_form::FORM_JSON_EXCEPTION => json_encode($elements[1]),
            editrule_form::FORM_JSON_ACTION => '[]',
        ]));
        rule::reset_isgeneric_cache();
    }

    /**
     * A student of a course who was last there a year ago.
     *
     * @param \stdClass $course Course
     * @param int|null $joined When they enrolled; a year ago by default
     * @return \stdClass
     */
    private function classmate(\stdClass $course, ?int $joined = null): \stdClass {
        global $DB;

        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->getDataGenerator()->create_user_course_lastaccess($student, $course, self::NOW - YEARSECS);
        // Core stamps the enrolment with the machine's time.
        $DB->set_field('user_enrolments', 'timecreated', $joined ?? self::NOW - YEARSECS, ['userid' => $student->id]);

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
     * Move the data of the version before, as the upgrade does.
     *
     * @return void
     */
    private function upgrade(): void {
        global $CFG;

        require_once($CFG->dirroot . '/local/notificationsagent/db/upgradelib.php');
        local_notificationsagent_upgrade_named_recipients();
        local_notificationsagent_upgrade_count_students();
        local_notificationsagent_upgrade_record_saves();
        local_notificationsagent_upgrade_drop_old_triggers(self::NOW);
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
