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
 * Whole rules run over several cron runs.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent;

use local_notificationsagent\engine\notificationsagent_engine;
use local_notificationsagent\task\notificationsagent_trigger_cron;
use local_notificationsagent\task\schedule_rules_task;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Each person gets each message once, when the rule says, and nobody else does.
 *
 * A rule runs here as on a site: the condition tasks at night, the observers through the core call that raises their
 * event, and the trigger cron once an hour.
 */
#[CoversClass(notificationsagent::class)]
#[CoversClass(notificationsagent_engine::class)]
#[CoversClass(notificationsagent_trigger_cron::class)]
#[CoversClass(rule::class)]
#[CoversClass(evaluationcontext::class)]
#[Group('notificationsagent')]
final class rule_run_test extends \advanced_testcase {
    /** @var int Course start: Monday 01/01/2024 09:00 UTC */
    private const START = 1704099600;

    /** @var string A message to each student */
    private const MESSAGE = '{"title":"Title","message":{"text":"Hello {User_FirstName}"}}';

    /** @var \core\clock The frozen clock of the test */
    private \core\clock $clock;

    /** @var \stdClass The course */
    private \stdClass $course;

    /** @var \stdClass A student */
    private \stdClass $ana;

    /** @var \stdClass Another student */
    private \stdClass $bia;

    /** @var \phpunit_message_sink Messages sent */
    private \phpunit_message_sink $sink;

    /**
     * A course with two students.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setTimezone('UTC');
        notificationsagent::reset_student_role_ids_cache();
        $this->forget_course_visibility();
        rule::reset_isgeneric_cache();
        $this->clock = $this->mock_clock_with_frozen(self::START);
        $this->course = $this->getDataGenerator()->create_course([
            'startdate' => self::START,
            'enddate' => self::START + 90 * DAYSECS,
            'enablecompletion' => 1,
        ]);
        $this->ana = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['firstname' => 'Ana']);
        $this->bia = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['firstname' => 'Bia']);
        $this->setAdminUser();
        unset_config('noemailever');
        $this->sink = $this->redirectMessages();
    }

    /**
     * A date rule with several actions runs each action for everybody it is for, once.
     *
     * @return void
     */
    public function test_every_action_of_a_generic_rule_reaches_everybody_once(): void {
        global $DB;

        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id]);
        $post = ['title' => 'Post', 'message' => ['text' => 'Hi {User_FirstName}'], 'cmid' => $forum->cmid];
        $ruleid = $this->make_rule([['coursestart', '{"time":' . DAYSECS . '}']], [
            ['messageagent', self::MESSAGE],
            ['addusergroup', json_encode(['cmid' => $group->id])],
            ['usermessageagent', $this->message_to($this->bia, 'Only for Bia')],
            ['usermessageagent', $this->message_to($teacher, 'Only for the teacher')],
            ['forummessage', json_encode($post)],
            ['bootstrapnotifications', '{"message":"Pop-up"}'],
        ]);
        $this->night(self::START);
        $this->hours(self::START, 3);
        $this->assertSame([], $this->texts(), 'nothing before the day the rule names');

        $this->hours(self::START + DAYSECS, 4);
        $this->night(self::START + 2 * DAYSECS);
        $this->hours(self::START + 2 * DAYSECS, 2);

        $this->assertEqualsCanonicalizing(
            ['Hello Ana', 'Hello Bia', 'Only for Bia', 'Only for the teacher'],
            $this->texts()
        );
        $this->assertEqualsCanonicalizing([$this->ana->id, $this->bia->id], array_keys(groups_get_members($group->id, 'u.id')));
        $this->assertSame(2, $DB->count_records('notificationsagent_bootstrap', ['courseid' => $this->course->id]));
        $this->assertSame(1, $DB->count_records('forum_discussions', ['forum' => $forum->id]));
        $this->assertStringNotContainsString('Bia', $DB->get_field('forum_posts', 'message', []));
        $this->assertSame(1, $this->launched($ruleid, notificationsagent::GENERIC_USERID));
        $this->assertSame([], $this->due(self::START + 3 * DAYSECS), 'an evaluated trigger leaves the queue');
    }

    /**
     * A date rule that writes to one named student keeps its interval, and stops at its number of firings.
     *
     * @return void
     */
    public function test_a_named_recipient_is_written_to_at_the_interval(): void {
        $ruleid = $this->make_rule(
            [['coursestart', '{"time":0}']],
            [['usermessageagent', $this->message_to($this->ana, 'Reminder')]],
            3
        );
        $this->night(self::START);
        $this->hours(self::START, 5);
        $this->assertCount(1, $this->texts());
        $this->assertSame(1, $this->launched($ruleid, notificationsagent::GENERIC_USERID));

        for ($day = 1; $day <= 5; $day++) {
            $this->night(self::START + $day * DAYSECS);
            $this->hours(self::START + $day * DAYSECS, 3);
            $this->assertCount(min(3, $day + 1), $this->texts(), "day $day");
        }
    }

    /**
     * A student who enrols after a date rule fired gets what is addressed to them, and repeats nothing for the others.
     *
     * @return void
     */
    public function test_a_late_student_repeats_nothing_for_the_others(): void {
        global $DB;

        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id]);
        $post = ['forummessage', json_encode(['title' => 'Post', 'message' => ['text' => 'Hi'], 'cmid' => $forum->cmid])];
        $tostaff = ['usermessageagent', $this->message_to($teacher, 'For the teacher')];
        $mixed = $this->make_rule([['coursestart', '{"time":0}']], [$post, $tostaff, ['messageagent', self::MESSAGE]]);
        $shared = $this->make_rule([['coursestart', '{"time":0}']], [$post, $tostaff]);
        $this->night(self::START);
        $this->hours(self::START, 2);
        $this->assertSame(2, $DB->count_records('forum_discussions', ['forum' => $forum->id]));
        $this->assertCount(4, $this->texts());

        $this->clock->set_to(self::START + 2 * HOURSECS);
        $caio = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['firstname' => 'Caio']);
        $this->assertSame(1, $this->triggers($mixed, (int) $caio->id));
        $this->assertSame(0, $this->triggers($shared, (int) $caio->id), 'no action of the rule is for the student');
        // A second student role of somebody the rule had already reached.
        $roleid = (int) $this->getDataGenerator()->create_role(['shortname' => 'studentcopy', 'archetype' => 'student']);
        notificationsagent::reset_student_role_ids_cache();
        role_assign($roleid, $this->ana->id, \context_course::instance($this->course->id)->id);
        $this->assertSame(0, $this->triggers($mixed, (int) $this->ana->id));
        $this->assertSame(0, $this->triggers($shared, (int) $this->ana->id));

        $this->hours(self::START + 2 * HOURSECS, 4);
        $this->assertSame(2, $DB->count_records('forum_discussions', ['forum' => $forum->id]));
        $this->assertEqualsCanonicalizing(
            ['Hello Ana', 'Hello Bia', 'Hello Caio', 'For the teacher', 'For the teacher'],
            $this->texts()
        );
    }

    /**
     * Over three firings a late student is written to as often as the others, never sooner than the interval: told alone on day
     * 1, they are told again on day 6, and not with the others on day 5.
     *
     * @return void
     */
    public function test_a_late_student_is_never_written_to_more_often_than_the_rule_fires(): void {
        $ruleid = $this->make_rule([['coursestart', '{"time":0}']], [['messageagent', self::MESSAGE]], 3, 5);
        $this->night(self::START);
        $this->hours(self::START, 1);
        $this->clock->set_to(self::START + DAYSECS);
        $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['firstname' => 'Caio']);
        $days = [];
        for ($day = 1; $day <= 20; $day++) {
            $this->night(self::START + $day * DAYSECS);
            $before = $this->texts();
            $this->hours(self::START + $day * DAYSECS, 2);
            if (in_array('Hello Caio', array_slice($this->texts(), count($before)))) {
                $days[] = $day;
            }
        }
        $this->assertSame([1, 6, 11], $days);
        $counts = array_count_values($this->texts());
        $this->assertSame(3, $this->launched($ruleid, notificationsagent::GENERIC_USERID));
        $this->assertEquals(['Hello Ana' => 3, 'Hello Bia' => 3, 'Hello Caio' => 3], $counts);
    }

    /**
     * An availability restriction beside date conditions decides who is written to, student by student.
     *
     * @return void
     */
    public function test_a_restricted_date_rule_reaches_only_who_meets_the_restriction(): void {
        global $CFG, $DB;

        $CFG->enableavailability = 1;
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        groups_add_member($group->id, $this->ana->id);
        $empty = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id]);
        $tree = fn(int $groupid, string $op) => json_encode([
            'op' => $op,
            'c' => [['type' => 'group', 'id' => $groupid]],
            $op === '&' ? 'showc' : 'show' => $op === '&' ? [true] : true,
        ]);
        $start = ['coursestart', '{"time":' . DAYSECS . '}'];
        $text = fn(string $text) => [
            ['messageagent', json_encode(['title' => 'T', 'message' => ['text' => $text . ' {User_FirstName}']])],
            ['forummessage', json_encode(['title' => $text, 'message' => ['text' => 'Post'], 'cmid' => $forum->cmid])],
        ];
        // Bia, named by an action of the members' rule, is no member.
        $named = ['usermessageagent', $this->message_to($this->bia, 'Named')];
        $this->make_rule([$start, ['ac', $tree((int) $group->id, '&')]], array_merge($text('Member'), [$named]));
        $this->make_rule([$start, ['ac', $tree((int) $group->id, '!&')]], $text('Other'));
        $nobody = $this->make_rule([$start, ['ac', $tree((int) $empty->id, '&')]], $text('Nobody'));

        for ($day = 0; $day <= 3; $day++) {
            $this->night(self::START + $day * DAYSECS);
            $this->hours(self::START + $day * DAYSECS, 3);
        }
        $this->assertEqualsCanonicalizing(['Member Ana', 'Other Bia'], $this->texts());
        $this->assertEqualsCanonicalizing(
            ['Member', 'Other'],
            $DB->get_fieldset_select('forum_discussions', 'name', 'forum = ?', [$forum->id])
        );
        $this->assertSame(0, $this->launched($nobody, notificationsagent::GENERIC_USERID));
    }

    /**
     * Nobody meeting the restriction on the day delays a date rule: it goes out once somebody does, for a week.
     *
     * @return void
     */
    public function test_a_restricted_date_rule_waits_for_somebody_to_meet_the_restriction(): void {
        global $CFG;

        $CFG->enableavailability = 1;
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        groups_add_member($group->id, $this->ana->id);
        $empty = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $later = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $member = fn(\stdClass $group) => [
            'ac',
            json_encode(['op' => '&', 'c' => [['type' => 'group', 'id' => (int) $group->id]], 'showc' => [true]]),
        ];
        $start = ['coursestart', '{"time":0}'];
        $weekly = $this->make_rule(
            [$start, ['weekdays', '{"weekdays":[1]}'], $member($group)],
            [['messageagent', '{"title":"T","message":{"text":"Monday {User_FirstName}"}}']],
            10,
            7
        );
        $first = $this->make_rule(
            [$start, $member($empty)],
            [['messageagent', '{"title":"T","message":{"text":"First {User_FirstName}"}}']]
        );
        $never = $this->make_rule(
            [$start, $member($later)],
            [['messageagent', '{"title":"T","message":{"text":"Too late {User_FirstName}"}}']]
        );

        $sent = [];
        $told = 0;
        for ($day = 0; $day <= 36; $day++) {
            $this->clock->set_to(self::START + $day * DAYSECS - HOURSECS);
            if ($day === 13) {
                groups_remove_member($group->id, $this->ana->id);
            } else if ($day === 5) {
                groups_add_member($empty->id, $this->bia->id);
            } else if ($day === 23) {
                groups_add_member($group->id, $this->ana->id);
                groups_add_member($later->id, $this->bia->id);
            }
            $this->night(self::START + $day * DAYSECS);
            $this->hours(self::START + $day * DAYSECS, 3);
            foreach (array_slice($this->texts(), $told) as $text) {
                $sent[] = "$day $text";
                $told++;
            }
        }
        $expected = ['0 Monday Ana', '5 First Bia', '7 Monday Ana', '28 Monday Ana', '35 Monday Ana'];
        $this->assertSame($expected, $sent);
        $this->assertSame(4, $this->launched($weekly, notificationsagent::GENERIC_USERID));
        $this->assertSame([], $this->dates($never), 'nor does it go on asking');

        // Of two who came after it went out, the one who does not meet the restriction is not asked about every day.
        $caio = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['firstname' => 'Caio']);
        $davi = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['firstname' => 'Davi']);
        groups_add_member($empty->id, $davi->id);
        $this->assertSame(1, $this->triggers($first, (int) $caio->id));
        $this->hours(self::START + 36 * DAYSECS + 4 * HOURSECS, 1);
        $this->assertSame(['First Davi'], array_slice($this->texts(), $told));
        $this->assertSame(0, $this->triggers($first, (int) $caio->id));
    }

    /**
     * New content for a group that has no members yet waits for the first one: nothing but the rule itself asks again, for no
     * task looks for content.
     *
     * @return void
     */
    public function test_new_content_waits_for_somebody_to_meet_the_restriction(): void {
        global $CFG;

        $CFG->enableavailability = 1;
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $ruleid = $this->make_rule([
            ['activitynewcontent', '{"modname":"page"}'],
            ['ac', json_encode(['op' => '&', 'c' => [['type' => 'group', 'id' => (int) $group->id]], 'showc' => [true]])],
        ], [['messageagent', self::MESSAGE]]);
        $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        for ($day = 0; $day < 3; $day++) {
            $this->night(self::START + $day * DAYSECS);
            $this->hours(self::START + $day * DAYSECS, 3);
        }
        $this->assertSame([], $this->texts());

        groups_add_member($group->id, $this->bia->id);
        $this->night(self::START + 3 * DAYSECS);
        $this->hours(self::START + 3 * DAYSECS, 3);
        $this->assertSame(['Hello Bia'], $this->texts());
        $this->assertSame(1, $this->launched($ruleid, notificationsagent::GENERIC_USERID));
    }

    /**
     * Exceptions whose end no event tells: how each applies and how it ends.
     *
     * @return array
     */
    public static function exceptions_only_a_task_sees_end(): array {
        return [
            'activity available' => ['activityavailable'],
            'submitted a while ago' => ['activitylastsend'],
        ];
    }

    /**
     * A date rule held back by such an exception goes out when the exception ends, however old the date is by then.
     *
     * @param string $exception Condition name
     * @return void
     */
    #[DataProvider('exceptions_only_a_task_sees_end')]
    public function test_a_date_rule_waits_for_an_exception_only_a_task_sees_end(string $exception): void {
        $this->item = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id]);
        $cmid = (int) $this->item->cmid;
        $this->submit_file(self::START - 9 * DAYSECS);
        $this->make_rule([
            ['coursestart', '{"time":0}'],
            [$exception, json_encode(['cmid' => $cmid, 'time' => 7 * DAYSECS]), 1, $cmid],
        ], [['messageagent', self::MESSAGE]]);
        for ($day = 0; $day <= 10; $day++) {
            $this->night(self::START + $day * DAYSECS);
            $this->hours(self::START + $day * DAYSECS, 2);
        }
        $this->assertNotContains('Hello Ana', $this->texts());

        $this->clock->set_to(self::START + 11 * DAYSECS);
        $exception === 'activityavailable'
            ? set_coursemodule_visible($cmid, 0)
            : $this->submit_file(self::START + 11 * DAYSECS);
        for ($day = 11; $day <= 13; $day++) {
            $this->night(self::START + $day * DAYSECS);
            $this->hours(self::START + $day * DAYSECS, 2);
        }
        $this->assertEqualsCanonicalizing(['Hello Ana', 'Hello Bia'], $this->texts());
    }

    /**
     * Who joins after new content was told, and is held back by an old submission, is told of it once when the submission is
     * taken back, for the rule asks about them again every day: no task looks for a file that is gone, and the one that looks at
     * submissions every hour must not take the question away.
     *
     * @return void
     */
    public function test_a_newcomer_held_by_a_submission_is_told_when_it_is_taken_back(): void {
        global $DB;

        $this->item = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id]);
        $cmid = (int) $this->item->cmid;
        $ruleid = $this->make_rule([
            ['activitynewcontent', '{"modname":"page"}'],
            ['activitylastsend', json_encode(['cmid' => $cmid, 'time' => DAYSECS]), 1, $cmid],
        ], [['messageagent', self::MESSAGE]], 2);
        $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $this->hours(self::START, 2);
        $told = ['Hello Ana', 'Hello Bia'];
        $this->assertEqualsCanonicalizing($told, $this->texts());

        // Two who had left the course after submitting come back.
        $this->clock->set_to(self::START + DAYSECS);
        $submitted = ['Caio' => self::START - 5 * DAYSECS, 'Davi' => self::START - 6 * DAYSECS];
        foreach ($submitted as $name => $time) {
            $student = $this->getDataGenerator()->create_user(['firstname' => $name]);
            $this->submit_file($time, $student);
            $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
            // Core stamps the enrolment with the machine's time.
            $DB->set_field('user_enrolments', 'timecreated', self::START + DAYSECS, ['userid' => $student->id]);
        }
        $day = function (int $day): void {
            foreach ([0, 9, 18] as $hour) {
                $this->night(self::START + $day * DAYSECS + $hour * HOURSECS);
                $this->hours(self::START + $day * DAYSECS + $hour * HOURSECS, 1);
            }
        };
        $day(1);
        $day(2);
        $this->assertEqualsCanonicalizing($told, $this->texts());

        $area = [\context_module::instance($cmid)->id, 'assignsubmission_file', 'submission_files'];
        get_file_storage()->delete_area_files(...[...$area, $submitted['Caio']]);
        array_map($day, range(3, 7));
        $this->assertEqualsCanonicalizing([...$told, 'Hello Caio'], $this->texts(), 'control: Davi is held back still');

        // A week after they came it is no news, and nothing goes on asking.
        array_map($day, range(8, 9));
        $this->assertSame([], $this->dates($ruleid));
        get_file_storage()->delete_area_files(...[...$area, $submitted['Davi']]);
        array_map($day, range(10, 11));
        $this->assertEqualsCanonicalizing([...$told, 'Hello Caio'], $this->texts());
    }

    /**
     * Who joins and is held back by an old submission, in a rule nothing gives a date to, is asked about every day: the hourly
     * task that looks at submissions leaves that question alone, and nothing else asks.
     *
     * @return void
     */
    public function test_a_newcomer_of_a_rule_with_no_date_is_asked_about_every_day(): void {
        $this->item = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id]);
        $cmid = (int) $this->item->cmid;
        $ruleid = $this->make_rule([
            ['numberoftimes', '{"time":' . DAYSECS . ',"times":1}'],
            ['activitylastsend', json_encode(['cmid' => $cmid, 'time' => DAYSECS]), 1, $cmid],
        ], [['messageagent', self::MESSAGE]]);
        $this->clock->set_to(self::START + DAYSECS);
        $submitted = ['Caio' => self::START - 5 * DAYSECS, 'Davi' => self::START - 6 * DAYSECS];
        foreach ($submitted as $name => $time) {
            $student = $this->getDataGenerator()->create_user(['firstname' => $name]);
            $this->submit_file($time, $student);
            $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        }
        $day = function (int $day): void {
            foreach ([0, 9, 18] as $hour) {
                $this->night(self::START + $day * DAYSECS + $hour * HOURSECS);
                $this->hours(self::START + $day * DAYSECS + $hour * HOURSECS, 1);
            }
        };
        array_map($day, [1, 2]);
        $this->assertSame([], $this->texts());
        $this->assertCount(2, $this->dates($ruleid));

        $contextid = \context_module::instance($cmid)->id;
        get_file_storage()->delete_area_files($contextid, 'assignsubmission_file', 'submission_files', $submitted['Caio']);
        array_map($day, [3, 4, 5]);
        $this->assertSame(['Hello Caio'], $this->texts(), 'control: Davi is held back still');
    }

    /**
     * Rules about a date still to come, saved through the rule form: the condition, its parameters and when it is due.
     *
     * @return array
     */
    public static function future_moments(): array {
        return [
            'activity opening' => ['activityopen', [], 10 * DAYSECS + 2 * DAYSECS],
            'calendar event, from its start' => ['calendarstart', ['radio' => 1], 10 * DAYSECS + 2 * DAYSECS],
            'calendar event, from its end' => ['calendarstart', ['radio' => 2], 10 * DAYSECS + HOURSECS + 2 * DAYSECS],
        ];
    }

    /**
     * 'Two days after' a date still to come goes out two days after it: not at once, and not at the end of a month.
     *
     * @param string $condition Condition name
     * @param array $parameters Its parameters besides the time and the item
     * @param int $delay Seconds from now until the rule is due
     * @return void
     */
    #[DataProvider('future_moments')]
    public function test_a_rule_about_a_date_to_come_waits_for_it(string $condition, array $parameters, int $delay): void {
        global $DB;

        $opens = self::START + 10 * DAYSECS;
        if ($condition === 'activityopen') {
            $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $this->course->id, 'timeopen' => $opens]);
            $itemid = (int) $quiz->cmid;
        } else {
            $itemid = (int) $this->getDataGenerator()->create_event([
                'courseid' => $this->course->id,
                'eventtype' => 'course',
                'userid' => get_admin()->id,
                'timestart' => $opens,
                'timeduration' => HOURSECS,
            ])->id;
        }
        $ruleid = $this->make_rule(
            [[$condition, json_encode($parameters + ['time' => 2 * DAYSECS, 'cmid' => $itemid]), 0, $itemid]],
            [['messageagent', self::MESSAGE]]
        );
        $element = notificationplugin::create_instance(
            $DB->get_field('notificationsagent_condition', 'id', ['ruleid' => $ruleid]),
            'condition',
            $condition,
            $ruleid
        );
        // What a save writes for the course.
        notificationsagent::generate_cache_triggers($element, $this->context_for($element));
        $this->assertSame([self::START + $delay], $this->dates($ruleid));

        $this->hours(self::START, 3);
        $this->hours($opens, 3);
        $this->hours(self::START + $delay - HOURSECS, 1);
        $this->assertSame([], $this->texts());
        $this->hours(self::START + $delay, 3);
        $this->assertEqualsCanonicalizing(['Hello Ana', 'Hello Bia'], $this->texts());
    }

    /**
     * Triggers whose rule is false now leave the queue, so the triggers behind them are read.
     *
     * @return void
     */
    public function test_triggers_evaluated_false_do_not_hold_the_queue(): void {
        global $DB;

        set_config('max_rules_cron', 2, 'local_notificationsagent');
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $this->course->id]);
        $stuck = $this->make_rule([
            ['sessionend', '{"time":60}'],
            ['itemgraded', json_encode(['cmid' => $quiz->cmid, 'op' => '<', 'grade' => 5]), 0, (int) $quiz->cmid],
        ], [['messageagent', self::MESSAGE]]);
        $first = (int) $DB->get_field('notificationsagent_condition', 'id', ['ruleid' => $stuck, 'pluginname' => 'sessionend']);
        foreach ([$this->ana, $this->bia, $this->getDataGenerator()->create_and_enrol($this->course, 'student')] as $student) {
            $this->getDataGenerator()->create_user_course_lastaccess($student, $this->course, self::START - DAYSECS);
            $this->put_trigger($stuck, $first, (int) $student->id, self::START);
        }
        $free = $this->make_rule([['coursestart', '{"time":0}']], [['messageagent', self::MESSAGE]]);
        $this->night(self::START + 60);
        $this->assertSame([self::START + 60], $this->dates($free));

        $this->hours(self::START + HOURSECS, 3);
        $this->assertSame(0, $this->launched($stuck, (int) $this->ana->id));
        $this->assertSame(1, $this->launched($free, notificationsagent::GENERIC_USERID));
        $this->assertSame([], $this->dates($stuck));
    }

    /**
     * Ways a due trigger is held back, each with whether it runs once the hold ends.
     *
     * @return array
     */
    public static function holds(): array {
        return [
            'hidden course' => ['course', true],
            'paused rule' => ['rule', true],
            // Decision N4 of docs/security-audit-2026-12-07.md: what fell due meanwhile is not replayed.
            'disabled subplugin' => ['subplugin', false],
        ];
    }

    /**
     * A trigger that comes due while its course is hidden or its rule paused runs when that ends.
     *
     * @param string $hold What holds it back
     * @param bool $runs Whether it runs afterwards
     * @return void
     */
    #[DataProvider('holds')]
    public function test_a_trigger_held_back_runs_when_the_hold_ends(string $hold, bool $runs): void {
        $other = $this->getDataGenerator()->create_course(['startdate' => self::START]);
        $this->getDataGenerator()->create_and_enrol($other, 'student', ['firstname' => 'Other']);
        $held = $this->make_rule([['courseend', '{"time":' . 89 * DAYSECS . '}']], [['messageagent', self::MESSAGE]]);
        $later = [['coursestart', '{"time":' . (DAYSECS + HOURSECS) . '}']];
        $this->make_rule($later, [['messageagent', self::MESSAGE]], 1, 1, $other);
        $this->night(self::START);
        $this->assertSame([self::START + DAYSECS], $this->dates($held));

        $this->hold($hold, $held, true);
        $this->hours(self::START + DAYSECS, 3);
        $this->assertSame(['Hello Other'], $this->texts(), 'the other rule, due later, ran');

        $this->hold($hold, $held, false);
        $this->runAdhocTasks(schedule_rules_task::class);
        $this->hours(self::START + DAYSECS + 3 * HOURSECS, 3);
        $expected = $runs ? ['Hello Other', 'Hello Ana', 'Hello Bia'] : ['Hello Other'];
        $this->assertEqualsCanonicalizing($expected, $this->texts());
    }

    /**
     * Conditions about something that may stop being so: how it starts and how it stops.
     *
     * @return array
     */
    public static function passing_facts(): array {
        return [
            'absent from the course' => ['sessionend'],
            'thread without an answer' => ['forumnoreply'],
            'in a group' => ['usergroupadd'],
            'activity completed' => ['activitycompleted'],
            'submitted a while ago' => ['activitylastsend'],
            'new content' => ['activitynewcontent'],
            'activity file changed' => ['activitymodified'],
        ];
    }

    /**
     * A rule that repeats does not go out again once what it is about is over, and does while it lasts or comes back.
     *
     * @param string $condition Condition name
     * @return void
     */
    #[DataProvider('passing_facts')]
    public function test_a_repeating_rule_stops_with_the_fact_it_is_about(string $condition): void {
        $ruleid = $this->make_passing_rule($condition);
        $this->fact($condition, true, self::START);
        $day = self::START + 2 * DAYSECS;
        $this->pulse($condition, $day);
        $this->hours($day, 2);
        $this->assertSame(1, $this->launched($ruleid, $this->subject($condition)), 'the rule went out for the fact');

        $this->fact($condition, false, $day + 4 * HOURSECS);
        for ($next = 1; $next <= 3; $next++) {
            $this->pulse($condition, $day + $next * DAYSECS + HOURSECS / 2);
            $this->hours($day + $next * DAYSECS + HOURSECS, 2);
        }
        $this->assertSame(1, $this->launched($ruleid, $this->subject($condition)), 'and not again once it was over');

        // Control: the fact comes back and the rule, not used up, goes out again.
        $this->fact($condition, true, $day + 4 * DAYSECS);
        $this->pulse($condition, $day + 6 * DAYSECS);
        $this->hours($day + 6 * DAYSECS, 2);
        $this->assertSame(2, $this->launched($ruleid, $this->subject($condition)));
    }

    /**
     * What is new while the rule waits out its interval is told when the interval ends.
     *
     * @return void
     */
    public function test_new_content_during_the_interval_is_told_after_it(): void {
        $ruleid = $this->make_passing_rule('activitynewcontent');
        $this->fact('activitynewcontent', true, self::START);
        $this->hours(self::START, 2);
        $this->assertSame(1, $this->launched($ruleid, notificationsagent::GENERIC_USERID));
        $this->fact('activitynewcontent', true, self::START + 5 * HOURSECS);
        $this->hours(self::START + 5 * HOURSECS, 3);
        $this->assertSame(1, $this->launched($ruleid, notificationsagent::GENERIC_USERID), 'the interval holds');
        $this->hours(self::START + DAYSECS, 3);
        $this->assertSame(2, $this->launched($ruleid, notificationsagent::GENERIC_USERID));
    }

    /**
     * A repeating rule evaluated student by student tells each of them what is new once, and again when there is more.
     *
     * @return void
     */
    public function test_new_content_is_told_to_each_student_once(): void {
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $this->make_rule([
            ['activitynewcontent', '{"modname":"page"}'],
            ['usergroupadd', json_encode(['cmid' => (int) $group->id]), 1, (int) $group->id],
        ], [['messageagent', self::MESSAGE]], 5);
        $this->fact('activitynewcontent', true, self::START);
        for ($day = 0; $day < 3; $day++) {
            $this->hours(self::START + $day * DAYSECS, 3);
        }
        $this->assertEqualsCanonicalizing(['Hello Ana', 'Hello Bia'], $this->texts());

        $this->fact('activitynewcontent', true, self::START + 3 * DAYSECS);
        $this->hours(self::START + 3 * DAYSECS, 3);
        $this->assertEqualsCanonicalizing(['Hello Ana', 'Hello Bia', 'Hello Ana', 'Hello Bia'], $this->texts());
    }

    /**
     * Somebody who joins late and is told alone of what is new takes it away from nobody else, and is told of it once.
     *
     * @return void
     */
    public function test_a_late_student_takes_no_news_from_the_others(): void {
        $this->make_rule([['activitynewcontent', '{"modname":"page"}']], [['messageagent', self::MESSAGE]], 5, 3);
        $page = function (int $time): void {
            $this->clock->set_to($time);
            $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        };
        $page(self::START);
        $this->hours(self::START, 2);
        $this->assertEqualsCanonicalizing(['Hello Ana', 'Hello Bia'], $this->texts());

        $page(self::START + DAYSECS);
        $this->clock->set_to(self::START + DAYSECS + HOURSECS);
        $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['firstname' => 'Caio']);
        $this->hours(self::START + DAYSECS + HOURSECS, 2);
        $this->assertSame(['Hello Caio'], array_slice($this->texts(), 2));

        // The cron comes back when the late student's own interval is over too.
        $this->hours(self::START + 5 * DAYSECS, 3);
        $this->assertEqualsCanonicalizing(['Hello Ana', 'Hello Bia'], array_slice($this->texts(), 3));

        $page(self::START + 9 * DAYSECS);
        $this->hours(self::START + 9 * DAYSECS, 3);
        $this->assertEqualsCanonicalizing(['Hello Ana', 'Hello Bia', 'Hello Caio'], array_slice($this->texts(), 5));
    }

    /**
     * The grades of a blind-marked assignment reach the students when its identities are revealed, whenever each was given.
     *
     * @return void
     */
    public function test_grades_given_weeks_before_they_are_revealed_are_told(): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        // Core stamps the grades with the machine's time.
        $now = time();
        $this->clock->set_to($now - 12 * DAYSECS);
        $course = $this->getDataGenerator()->create_course(['startdate' => $now - 30 * DAYSECS, 'enddate' => $now + 90 * DAYSECS]);
        $module = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'blindmarking' => 1]);
        $assign = new \assign(\context_module::instance($module->cmid), false, false);
        $item = \grade_item::fetch(['itemmodule' => 'assign', 'iteminstance' => $module->id, 'courseid' => $course->id]);
        $this->make_rule([[
            'itemgraded',
            json_encode(['cmid' => (int) $module->cmid, 'gradeitemid' => (int) $item->id, 'op' => '>=', 'grade' => 50]),
            0,
            (int) $module->cmid,
        ]], [['messageagent', self::MESSAGE]], 1, 1, $course);
        foreach (['Early' => [11, 80], 'Late' => [1, 80], 'Low' => [1, 20]] as $name => [$days, $mark]) {
            $student = $this->getDataGenerator()->create_and_enrol($course, 'student', ['firstname' => $name]);
            $grade = $assign->get_user_grade($student->id, true);
            $DB->update_record('assign_grades', (object) [
                'id' => $grade->id, 'grade' => $mark, 'timemodified' => $now - $days * DAYSECS,
            ]);
        }
        $this->hours($now - HOURSECS, 1);
        $this->assertSame([], $this->texts(), 'nobody has a grade yet');

        $this->clock->set_to($now);
        $this->assertNotFalse($assign->reveal_identities());
        $marked = $DB->get_field_sql('SELECT MIN(timemodified) FROM {grade_grades} WHERE itemid = ?', [$item->id]);
        $this->assertEquals($now - 11 * DAYSECS, $marked, 'the gradebook keeps when it was given');
        $this->hours($now, 2);
        $this->assertEqualsCanonicalizing(['Hello Early', 'Hello Late'], $this->texts());
    }

    /**
     * What a repetition may have to wait for longer than a week, in a course with no end date.
     *
     * @return array Each: the element beside "opened the course", and the days of the messages
     */
    public static function long_waits(): array {
        return [
            'a number of times' => [['numberoftimes', '{"time":' . 14 * DAYSECS . ',"times":3}'], [0, 14]],
            'a date it leaves out the days before' => [
                ['calendareventto', '{"time":' . 14 * DAYSECS . ',"cmid":0}', 1],
                [0, 1, 16],
            ],
        ];
    }

    /**
     * A repetition that waited for its own number of times, or for a date an exception is about, was not late.
     *
     * @param array $element The element
     * @param int[] $days The days of the messages
     * @return void
     */
    #[DataProvider('long_waits')]
    public function test_a_repetition_waits_as_long_as_the_rule_says(array $element, array $days): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['startdate' => self::START, 'enddate' => 0]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student', ['firstname' => 'Dora']);
        // Core stamps an enrolment with the machine's time: who joined this week is seen this week.
        $DB->set_field('user_enrolments', 'timecreated', self::START, ['userid' => $student->id]);
        $event = $this->getDataGenerator()->create_event([
            'eventtype' => 'course', 'courseid' => $course->id, 'timestart' => self::START + 16 * DAYSECS,
        ]);
        $element[1] = str_replace('"cmid":0', '"cmid":' . $event->id, $element[1]);
        $this->make_rule([['sessionstart', '{"time":0}'], $element], [['messageagent', self::MESSAGE]], 3, 1, $course);
        $this->view_course($student, self::START, $course);
        $sent = [];
        for ($hour = 0; $hour <= 20 * 24; $hour += 6) {
            $before = count($this->texts());
            $this->hours(self::START + $hour * HOURSECS, 1);
            $sent = array_merge($sent, array_fill(0, count($this->texts()) - $before, intdiv($hour, 24)));
        }
        $this->assertSame($days, $sent);
    }

    /**
     * Exceptions about a date that hold a rule back for most of a year.
     *
     * @return array Each: the condition, its days, whether it ends, and whether the course is not over then
     */
    public static function long_exceptions(): array {
        return [
            'for good, once the activity has opened' => ['activityopen', 1, false, false],
            'until an event' => ['calendareventto', 320, true, true],
            'until the course ends' => ['courseend', 360, true, false],
        ];
    }

    /**
     * Asking whether a rule had to wait costs the same however long it has waited, for the tasks ask it of each student every
     * hour; and the answer is the same: what waited for the end of an exception goes out then.
     *
     * @param string $name Condition name
     * @param int $days How many days it is about
     * @param bool $ends Whether it ends
     * @param bool $told Whether the course is not over then
     * @return void
     */
    #[DataProvider('long_exceptions')]
    public function test_a_long_wait_costs_no_more_than_a_short_one(string $name, int $days, bool $ends, bool $told): void {
        global $DB;

        $DB->set_field('course', 'enddate', self::START + 360 * DAYSECS, ['id' => $this->course->id]);
        $this->item = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id]);
        $cmid = (int) $this->item->cmid;
        $event = $this->getDataGenerator()->create_event([
            'eventtype' => 'course', 'courseid' => $this->course->id, 'timestart' => self::START + 320 * DAYSECS,
        ]);
        $about = $name === 'calendareventto' ? (int) $event->id : $cmid;
        $this->submit_file(self::START + 2 * DAYSECS);
        $this->make_rule([
            ['activitylastsend', json_encode(['cmid' => $cmid, 'time' => DAYSECS]), 0, $cmid],
            [$name, json_encode(['cmid' => $about, 'time' => $days * DAYSECS]), 1, $about],
        ], [['messageagent', self::MESSAGE]]);
        $class = '\\notificationscondition_activitylastsend\\task\\activitylastsend_crontask';
        $reads = [];
        foreach ([20, 20, 30, 300] as $day) {
            $this->clock->set_to(self::START + $day * DAYSECS);
            $task = \core\task\manager::get_default_scheduled_task($class);
            $task->set_timestarted($this->clock->time());
            $before = $DB->perf_get_reads();
            ob_start();
            $task->execute();
            ob_end_clean();
            $reads[] = $DB->perf_get_reads() - $before;
            $this->hours($this->clock->time(), 1);
        }
        $dates = $DB->count_records('notificationsagent_cache', ['userid' => $this->ana->id]);
        $this->assertSame($ends, $dates > 0, 'who is held back for good is not scheduled');
        // The first run fills caches.
        $this->assertSame([$reads[1], $reads[1]], array_slice($reads, 2));
        $this->assertSame([], $this->texts());

        $this->hours(self::START + 319 * DAYSECS, 1);
        $this->assertSame([], $this->texts());
        foreach ([321, 322] as $day) {
            $this->night(self::START + $day * DAYSECS);
            $this->hours(self::START + $day * DAYSECS, 2);
        }
        $this->assertSame($told ? ['Hello Ana'] : [], $this->texts());
    }

    /**
     * What an exception held back until an event waited for that, and for nothing since: it goes out in the week after it only,
     * whatever the hour of the event.
     *
     * @return void
     */
    public function test_a_wait_that_ended_long_ago_is_no_wait(): void {
        global $DB;

        $DB->set_field('course', 'enddate', self::START + 360 * DAYSECS, ['id' => $this->course->id]);
        $this->item = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id]);
        $cmid = (int) $this->item->cmid;
        $this->submit_file(self::START + 2 * DAYSECS);
        // At nine in the morning, and at midnight. The first run of the tasks is so many days after the event.
        foreach ([[0, 100], [-9, 100], [0, 8], [-9, 8], [0, 5], [-9, 5]] as [$hours, $days]) {
            $asked = self::START + 200 * DAYSECS;
            $event = $this->getDataGenerator()->create_event([
                'eventtype' => 'course', 'courseid' => $this->course->id,
                'timestart' => $asked - $days * DAYSECS + $hours * HOURSECS,
            ]);
            $ruleid = $this->make_rule([
                ['activitylastsend', json_encode(['cmid' => $cmid, 'time' => DAYSECS]), 0, $cmid],
                ['calendareventto', json_encode(['cmid' => (int) $event->id, 'time' => 199 * DAYSECS]), 1, (int) $event->id],
            ], [['messageagent', self::MESSAGE]]);
            $this->night($asked);
            $this->hours($asked, 1);
            $this->assertSame($days < 7 ? 1 : 0, $this->launched($ruleid, (int) $this->ana->id), "{$days} days, {$hours} hours");
        }
    }

    /**
     * A second condition that is false when the repeat is due delays the repeat and does not end it.
     *
     * @return void
     */
    public function test_a_repeat_waits_for_its_other_condition(): void {
        $ruleid = $this->make_rule([
            ['sessionstart', '{"time":0}'],
            ['numberoftimes', '{"time":' . 2 * DAYSECS . ',"times":3}'],
        ], [['messageagent', self::MESSAGE]], 5);
        $this->view_course($this->ana, self::START);
        $sent = [];
        for ($hour = 0; $hour <= 8 * 24; $hour++) {
            $before = count($this->texts());
            $this->hours(self::START + $hour * HOURSECS, 1);
            if (count($this->texts()) > $before) {
                $sent[] = intdiv($hour, 24);
            }
        }
        $this->assertSame([0, 2, 4], $sent, 'every two days, three times');
        $this->assertSame(3, $this->launched($ruleid, (int) $this->ana->id));
        $this->assertSame([], $this->dates($ruleid));
    }

    /**
     * An exception that applies takes away the trigger that found it, and the event that ends it brings the rule back.
     *
     * @return void
     */
    public function test_an_exception_that_ends_lets_the_rule_go_out(): void {
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $this->make_rule([
            ['sessionstart', '{"time":' . DAYSECS . '}'],
            ['usergroupadd', json_encode(['cmid' => $group->id]), 1, (int) $group->id],
        ], [['messageagent', self::MESSAGE]]);
        groups_add_member($group->id, $this->ana->id);
        $this->view_course($this->ana, self::START);
        $this->view_course($this->bia, self::START);
        $this->hours(self::START + DAYSECS, 3);
        $this->assertSame(['Hello Bia'], $this->texts(), 'the member is the exception');
        $this->assertSame([], $this->due(self::START + 2 * DAYSECS));

        $this->clock->set_to(self::START + 2 * DAYSECS);
        groups_remove_member($group->id, $this->ana->id);
        $this->hours(self::START + 2 * DAYSECS, 3);
        $this->assertSame(['Hello Bia', 'Hello Ana'], $this->texts());
    }

    /**
     * A rule that starts from an event is for the course's active students, as the rules the tasks start are.
     *
     * @return void
     */
    public function test_an_event_rule_is_for_active_students_only(): void {
        global $DB;

        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher', ['firstname' => 'Tutor']);
        $ended = $this->getDataGenerator()->create_user(['firstname' => 'Ended']);
        $this->getDataGenerator()->enrol_user($ended->id, $this->course->id, 'student');
        $ruleid = $this->make_rule([['sessionend', '{"time":' . 7 * DAYSECS . '}']], [
            ['messageagent', self::MESSAGE],
            ['bootstrapnotifications', '{"message":"Pop-up"}'],
        ]);
        foreach ([$teacher, $ended, $this->ana] as $user) {
            $this->view_course($user, self::START);
        }
        $this->assertSame(0, $this->triggers($ruleid, (int) $teacher->id));
        $this->assertSame(1, $this->triggers($ruleid, (int) $ended->id), 'still a student when the event came');
        $DB->set_field('user_enrolments', 'timeend', self::START + 2 * DAYSECS, ['userid' => $ended->id]);
        // A row an earlier version wrote for somebody who is no student.
        $conditionid = (int) $DB->get_field('notificationsagent_condition', 'id', ['ruleid' => $ruleid]);
        $this->put_trigger($ruleid, $conditionid, (int) $teacher->id, self::START + 7 * DAYSECS);

        $this->hours(self::START + 7 * DAYSECS, 3);
        $this->assertSame(['Hello Ana'], $this->texts());
        $this->assertSame(
            [(int) $this->ana->id],
            array_map('intval', $DB->get_fieldset_select('notificationsagent_bootstrap', 'userid', '1 = 1'))
        );
        foreach ([$teacher, $ended] as $user) {
            $this->assertSame(0, $this->triggers($ruleid, (int) $user->id));
            $this->assertFalse($DB->record_exists('notificationsagent_cache', ['userid' => $user->id]));
        }
    }

    /**
     * A student's own rule is theirs: it runs for them, and for nobody else.
     *
     * @return void
     */
    public function test_a_students_own_rule_runs_for_them(): void {
        $this->setUser($this->ana);
        $this->make_rule(
            [['coursestart', '{"time":0}']],
            [['usermessageagent', $this->message_to($this->ana, 'Note to self')]],
            2
        );
        $this->setAdminUser();
        $this->night(self::START);
        $this->hours(self::START, 3);
        $this->assertSame(['Note to self'], $this->texts());
        $this->hours(self::START + DAYSECS, 3);
        $this->assertSame(['Note to self', 'Note to self'], $this->texts());
    }

    /**
     * {Follow_Link} of a condition that names a group or an event, and of an activity without a page, is the course.
     *
     * @return void
     */
    public function test_follow_link_reads_only_an_activity_as_an_activity(): void {
        global $DB;

        // A group whose id is the id of an activity of this course too.
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $label = $this->getDataGenerator()->create_module('label', ['course' => $this->course->id]);
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $event = $this->getDataGenerator()->create_event([
            'courseid' => $this->course->id,
            'eventtype' => 'course',
            'userid' => get_admin()->id,
            'timestart' => self::START,
        ]);
        $DB->execute('UPDATE {groups} SET id = ? WHERE id = ?', [$page->cmid, $group->id]);
        $actions = [['messageagent', '{"title":"T","message":{"text":"{Follow_Link}"}}']];
        $courseurl = (new \moodle_url('/course/view.php', ['id' => $this->course->id]))->out(false);
        $pageurl = (new \moodle_url('/mod/page/view.php', ['id' => $page->cmid]))->out(false);

        $links = [];
        $conditions = [
            'usergroupadd' => [(int) $page->cmid, []],
            'calendarstart' => [(int) $event->id, ['radio' => 1]],
            'calendareventto' => [(int) $event->id, []],
            'activityopen' => [(int) $page->cmid, []],
            'activityend' => [(int) $label->cmid, []],
        ];
        foreach ($conditions as $condition => [$itemid, $more]) {
            $ruleid = $this->make_rule([[$condition, json_encode($more + ['time' => 0, 'cmid' => $itemid]), 0, $itemid]], $actions);
            $rule = rule::create_instance($ruleid);
            $context = $this->context_for(null);
            $context->set_rule($rule);
            $context->set_userid((int) $this->ana->id);
            $context->set_triggercondition((int) array_key_first($rule->get_conditions()));
            $links[$condition] = json_decode($rule->replace_placeholders($context, '{"text":"{Follow_Link}"}'), true)['text'];
        }
        $this->assertSame([
            'usergroupadd' => $courseurl,
            'calendarstart' => $courseurl,
            'calendareventto' => $courseurl,
            'activityopen' => $pageurl,
            'activityend' => $courseurl,
        ], array_map(fn($link) => html_entity_decode($link), $links));
    }

    /**
     * Rules of categories are found by the course's place in the tree: not by who is looking, nor by ids that match.
     *
     * @return void
     */
    public function test_category_rules_are_found_by_the_course_path(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $parent = $generator->create_category();
        $child = $generator->create_category(['parent' => $parent->id]);
        $this->assertFalse($DB->record_exists('course', ['id' => $child->id]), 'a category id no course has');
        $archive = $this->category_with_the_id_of((int) $this->course->id, 0);
        $course = $generator->create_course(['category' => $child->id, 'startdate' => self::START]);
        $student = $generator->create_and_enrol($course, 'student', ['firstname' => 'Dora']);
        $condition = [['sessionstart', '{"time":0}']];
        $actions = [['messageagent', self::MESSAGE]];
        $inchild = $this->make_rule($condition, $actions, 1, 1, null, ['category' => $child->id]);
        $inparent = $this->make_rule($condition, $actions, 1, 1, null, ['category' => $parent->id]);
        $elsewhere = $this->make_rule($condition, $actions, 1, 1, null, ['category' => $archive->id]);
        $own = $this->make_rule($condition, $actions, 1, 1, $course);

        $this->view_course($student, self::START, $course);
        foreach ([[$inchild, 1], [$inparent, 1], [$own, 1], [$elsewhere, 0]] as [$ruleid, $expected]) {
            $this->assertSame($expected, $this->triggers($ruleid, (int) $student->id, $course));
        }
        $this->assertDebuggingNotCalled();
    }

    /**
     * A rule assigned to a course and to a category of the same id applies to both.
     *
     * @return void
     */
    public function test_a_course_and_a_category_of_one_id_are_both_targets(): void {
        global $DB;

        $category = $this->category_with_the_id_of((int) $this->course->id, 1);
        $inside = $this->getDataGenerator()->create_course();
        $DB->set_field('course', 'category', $category->id, ['id' => $inside->id]);
        $ruleid = $this->make_rule(
            [['coursestart', '{"time":0}']],
            [['messageagent', self::MESSAGE]],
            1,
            1,
            null,
            ['category' => $category->id, 'course' => $category->id]
        );
        $this->assertEqualsCanonicalizing(
            [(int) $category->id, (int) $inside->id],
            array_values(array_map('intval', notificationsagent::get_all_courses_by_ruleid($ruleid)))
        );
    }

    /**
     * After a course reset the rules read the new dates and count from zero; a reset that moves no date keeps the counts.
     *
     * @return void
     */
    public function test_a_course_reset_starts_the_rules_again_with_the_new_dates(): void {
        $ruleid = $this->make_rule([['coursestart', '{"time":' . 3 * DAYSECS . '}']], [['messageagent', self::MESSAGE]]);
        $this->night(self::START);
        $this->hours(self::START + 3 * DAYSECS, 2);
        $this->assertCount(2, $this->texts());

        // Control: the course is emptied of posts only, and the rule stays used up.
        $moment = self::START + 60 * DAYSECS;
        $this->clock->set_to($moment);
        $options = ['id' => $this->course->id, 'courseid' => $this->course->id,
            'reset_start_date_old' => self::START,
            'reset_end_date_old' => self::START + 90 * DAYSECS];
        reset_course_userdata((object) ($options + ['reset_notes' => 1]));
        $this->assertSame(1, $this->launched($ruleid, notificationsagent::GENERIC_USERID));
        $this->night($moment);
        $this->hours($moment, 2);
        $this->assertCount(2, $this->texts());

        $newstart = self::START + 180 * DAYSECS;
        reset_course_userdata((object) ($options + ['reset_start_date' => $newstart, 'unenrol_users' => []]));
        $caio = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['firstname' => 'Caio']);
        $this->runAdhocTasks();
        $this->night($moment + DAYSECS);
        $this->hours($moment + DAYSECS, 3);
        $this->assertCount(2, $this->texts(), 'months before the new start');
        $this->assertSame(0, $this->launched($ruleid, notificationsagent::GENERIC_USERID));

        $this->hours($newstart + 3 * DAYSECS, 3);
        $this->assertCount(5, $this->texts());
        $this->assertContains('Hello Caio', $this->texts());
    }

    /**
     * A reset that only removes the class forgets those who left, and leaves the course's and the others' counts.
     *
     * @return void
     */
    public function test_a_reset_that_removes_the_class_forgets_who_left(): void {
        global $DB;

        $rule = $this->make_rule([['sessionend', '{"time":' . DAYSECS . '}']], [['messageagent', self::MESSAGE]]);
        $dates = $this->make_rule([['coursestart', '{"time":0}']], [['messageagent', self::MESSAGE]]);
        $this->view_course($this->ana, self::START);
        $this->view_course($this->bia, self::START);
        $this->night(self::START);
        $this->hours(self::START + DAYSECS, 2);
        $roles = $DB->get_records_menu('role', null, '', 'shortname, id');
        // Bia has another role, so the reset leaves her enrolled.
        role_assign($roles['teacher'], $this->bia->id, \context_course::instance($this->course->id)->id);

        reset_course_userdata((object) [
            'id' => $this->course->id,
            'courseid' => $this->course->id,
            'reset_start_date_old' => self::START,
            'reset_end_date_old' => self::START + 90 * DAYSECS,
            'unenrol_users' => [$roles['student']],
        ]);
        $this->assertFalse(is_enrolled(\context_course::instance($this->course->id), $this->ana->id));
        $this->assertSame(0, $this->launched($rule, (int) $this->ana->id));
        $this->assertSame(1, $this->launched($rule, (int) $this->bia->id));
        $this->assertSame(1, $this->launched($dates, notificationsagent::GENERIC_USERID));
    }

    /**
     * After a reset with new dates the first visits of the last term are forgotten, the log's included; without, they stay.
     *
     * @return void
     */
    public function test_a_reset_forgets_the_first_visits(): void {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $first = $this->make_rule([['sessionstart', '{"time":' . 3 * DAYSECS . '}']], [['messageagent', self::MESSAGE]]);
        $this->make_rule([[
            'activitystudentend',
            json_encode(['time' => 3 * DAYSECS, 'cmid' => (int) $page->cmid]),
            0,
            $page->cmid,
        ]], [['messageagent', '{"title":"T","message":{"text":"Read"}}']]);
        $read = function (int $time) use ($page): void {
            $this->clock->set_to($time);
            $this->setUser($this->ana);
            $this->trigger_at(\mod_page\event\course_module_viewed::create([
                'context' => \context_module::instance($page->cmid),
                'objectid' => $page->id,
            ]), $time);
            $this->setAdminUser();
        };
        $this->view_course($this->ana, self::START);
        $read(self::START);
        $this->hours(self::START + 3 * DAYSECS, 2);
        $this->assertEqualsCanonicalizing(['Hello Ana', 'Read'], $this->texts());

        $term = self::START + 60 * DAYSECS;
        $this->clock->set_to($term);
        reset_course_userdata((object) [
            'id' => $this->course->id, 'courseid' => $this->course->id,
            'reset_start_date_old' => self::START, 'reset_end_date_old' => self::START + 90 * DAYSECS,
            'reset_start_date' => $term,
        ]);
        $this->runAdhocTasks();
        $this->night($term);
        $this->hours($term, 2);
        $this->assertCount(2, $this->texts(), 'nobody has been there this term');
        $this->assertSame(0, $this->triggers($first, (int) $this->ana->id));

        // Control: she comes for the first time.
        $this->view_course($this->ana, $term + DAYSECS);
        $read($term + DAYSECS);
        $this->hours($term + 4 * DAYSECS, 2);
        $this->assertCount(4, $this->texts());
    }

    /**
     * Exceptions about when a student was in the course, and visits that keep them false.
     *
     * @return array
     */
    public static function exceptions_about_visits(): array {
        return ['last visit' => ['sessionend'], 'first visit' => ['sessionstart']];
    }

    /**
     * An exception about a visit leaves the rule to its own date for who is not excepted, and holds it back for who is.
     *
     * @param string $exception Condition name
     * @return void
     */
    #[DataProvider('exceptions_about_visits')]
    public function test_an_exception_does_not_wait_for_itself(string $exception): void {
        $this->make_rule(
            [['coursestart', '{"time":' . 2 * DAYSECS . '}'], [$exception, '{"time":' . 7 * DAYSECS . '}', 1]],
            [['messageagent', self::MESSAGE]]
        );
        // Ana comes every day from the first one on; Bia was last there a fortnight before.
        $this->view_course($this->bia, self::START - 14 * DAYSECS);
        $sent = [];
        for ($day = 0; $day < 12; $day++) {
            $this->view_course($this->ana, self::START + $day * DAYSECS);
            $this->night(self::START + $day * DAYSECS + HOURSECS);
            $before = count($this->texts());
            $this->hours(self::START + $day * DAYSECS + 2 * HOURSECS, 3);
            foreach (array_slice($this->texts(), $before) as $text) {
                $sent[] = "{$day} {$text}";
            }
        }
        $this->assertSame(['2 Hello Ana'], $sent);
    }

    /** @var int The rule {@see self::pause_rule()} pauses */
    private static int $pauses = 0;

    /**
     * Somebody pauses a rule while the trigger task is at another one.
     *
     * @return void
     */
    public static function pause_rule(): void {
        global $DB;

        $DB->set_field('notificationsagent_rule', 'status', rule::PAUSE_RULE, ['id' => self::$pauses]);
    }

    /**
     * A rule paused after the trigger task read what was due is not sent, and waits.
     *
     * @return void
     */
    public function test_a_rule_paused_while_the_task_runs_is_not_sent(): void {
        global $DB;

        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id]);
        $start = [['coursestart', '{"time":0}']];
        $this->make_rule($start, [
            ['forummessage', json_encode(['title' => 'T', 'message' => ['text' => 'Post'], 'cmid' => $forum->cmid])],
        ]);
        self::$pauses = $this->make_rule($start, [['messageagent', self::MESSAGE]]);
        foreach ($DB->get_records('notificationsagent_condition') as $condition) {
            $this->put_trigger($condition->ruleid, $condition->id, notificationsagent::GENERIC_USERID, self::START);
        }
        \core\event\manager::phpunit_replace_observers([[
            'eventname' => '\mod_forum\event\assessable_uploaded',
            'callback' => self::class . '::pause_rule',
        ]]);
        $this->hours(self::START, 1);
        $this->assertSame(1, $DB->count_records('forum_discussions'), 'the first rule ran');
        $this->assertSame([], $this->texts());
        $this->assertSame(1, $this->triggers(self::$pauses, notificationsagent::GENERIC_USERID));

        $DB->set_field('notificationsagent_rule', 'status', rule::RESUME_RULE, ['id' => self::$pauses]);
        $this->hours(self::START + HOURSECS, 1);
        $this->assertCount(2, $this->texts());
    }

    /**
     * A course view costs the same whatever the number of students the rule has already seen.
     *
     * @return void
     */
    public function test_a_course_view_does_the_work_of_one_student(): void {
        global $DB;

        $this->make_rule([['sessionend', '{"time":' . 7 * DAYSECS . '}']], [['messageagent', self::MESSAGE]]);
        $this->view_course($this->ana, self::START);
        $cost = function (int $time) use ($DB): array {
            $reads = $DB->perf_get_reads();
            $writes = $DB->perf_get_writes();
            $this->view_course($this->ana, $time);
            return [$DB->perf_get_reads() - $reads, $DB->perf_get_writes() - $writes];
        };
        $this->view_course($this->bia, self::START);
        $few = $cost(self::START + 10);
        for ($i = 0; $i < 12; $i++) {
            $this->view_course($this->getDataGenerator()->create_and_enrol($this->course, 'student'), self::START + 20);
        }
        $cost(self::START + 25);
        $this->assertSame($few, $cost(self::START + 30));
    }

    /**
     * The count of firings is the one in the database, whatever another node read before.
     *
     * @return void
     */
    public function test_the_firing_count_is_read_from_the_database(): void {
        global $DB;

        $ruleid = $this->make_rule([['sessionend', '{"time":60}']], [['messageagent', self::MESSAGE]], 2);
        $this->getDataGenerator()->create_user_course_lastaccess($this->ana, $this->course, self::START);
        $conditionid = (int) $DB->get_field('notificationsagent_condition', 'id', ['ruleid' => $ruleid]);
        $this->put_trigger($ruleid, $conditionid, (int) $this->ana->id, self::START + HOURSECS);
        $this->hours(self::START + HOURSECS, 1);
        $rule = rule::create_instance($ruleid);
        $course = (int) $this->course->id;
        $this->assertSame([1, self::START + HOURSECS], $rule->get_history($course, (int) $this->ana->id));
        // The other node's cron fires the second time.
        $DB->set_field('notificationsagent_launched', 'timesfired', 2, ['ruleid' => $ruleid, 'userid' => $this->ana->id]);
        $this->assertSame([2, self::START + HOURSECS], $rule->get_history($course, (int) $this->ana->id));
        $limits = rule::get_limit_reached_by_users($course, $ruleid, 2, [$this->ana->id, $this->bia->id]);
        $this->assertSame([(int) $this->ana->id => true, (int) $this->bia->id => false], $limits);
    }

    /**
     * A tutor chosen as the recipient is told about each student; a student chosen as the recipient, about themselves.
     *
     * @return void
     */
    public function test_a_chosen_tutor_is_told_about_each_student(): void {
        $tutor = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $context = \context_course::instance($this->course->id);
        $this->assertFalse(has_capability('local/notificationsagent:managecourserule', $context, $tutor));
        $away = [['sessionend', '{"time":' . DAYSECS . '}']];
        $this->make_rule($away, [['usermessageagent', $this->message_to($tutor, '{User_FirstName} is away')]]);
        $this->make_rule($away, [['usermessageagent', $this->message_to($this->bia, 'To Bia about {User_FirstName}')]]);
        $this->view_course($this->ana, self::START);
        $this->view_course($this->bia, self::START);

        $this->hours(self::START + DAYSECS + HOURSECS, 2);

        $this->assertEqualsCanonicalizing(['Ana is away', 'Bia is away', 'To Bia about Bia'], $this->texts());
    }

    /**
     * Rules that name an activity of one course: alone, and beside a condition any course meets.
     *
     * @return array
     */
    public static function other_course_provider(): array {
        return [
            'The activity alone' => [false],
            'Beside a date of the course' => [true],
        ];
    }

    /**
     * A category rule about an activity of one course says nothing in the others.
     *
     * @param bool $withdate Whether the rule has a condition that brings it to every course
     * @return void
     */
    #[DataProvider('other_course_provider')]
    public function test_a_rule_about_an_activity_stays_in_its_course(bool $withdate): void {
        global $DB;

        $other = $this->getDataGenerator()->create_course(['startdate' => self::START, 'enddate' => self::START + 90 * DAYSECS]);
        $this->getDataGenerator()->create_and_enrol($other, 'student', ['firstname' => 'Caio']);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $ending = json_encode(['time' => 90 * DAYSECS, 'cmid' => $page->cmid]);
        $conditions = [['activityend', $ending, 0, $page->cmid]];
        if ($withdate) {
            $conditions[] = ['coursestart', '{"time":0}'];
        }
        $ruleid = $this->make_rule($conditions, [['messageagent', self::MESSAGE]], 1, 1, null, [
            'category' => $this->course->category,
        ]);

        $this->night(self::START + HOURSECS);
        $scheduled = $DB->record_exists('notificationsagent_triggers', ['ruleid' => $ruleid, 'courseid' => $other->id]);
        $this->assertSame($withdate, $scheduled, 'only the date is scheduled in the other course');
        $this->hours(self::START + 2 * HOURSECS, 1);

        $this->assertEqualsCanonicalizing(['Hello Ana', 'Hello Bia'], $this->texts());
        $this->assertFalse($DB->record_exists('notificationsagent_triggers', ['courseid' => $other->id]));
    }

    /**
     * Somebody logged in as a student leaves the student's pop-up and first visits to the student.
     *
     * @return void
     */
    public function test_a_login_as_a_student_is_not_the_student(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $this->make_rule([['sessionstart', '{"time":' . DAYSECS . '}']], [['messageagent', self::MESSAGE]]);
        $this->make_rule(
            [['activitystudentend', json_encode(['time' => DAYSECS, 'cmid' => $page->cmid]), 0, $page->cmid]],
            [['messageagent', self::MESSAGE]]
        );
        $popup = new \notificationsaction_bootstrapnotifications\bootstrapmessages();
        $popup->set('userid', $this->ana->id)->set('courseid', $this->course->id)->set('message', 'For Ana')->save();
        $anas = ['userid' => $this->ana->id];
        $visit = function () use ($page): void {
            $this->trigger_at(
                \core\event\course_viewed::create(['context' => \context_course::instance($this->course->id)]),
                self::START
            );
            $event = \mod_page\event\course_module_viewed::create([
                'context' => \context_module::instance($page->cmid),
                'objectid' => $page->id,
            ]);
            $this->trigger_at($event, self::START);
        };

        \core\session\manager::loginas($this->ana->id, \context_system::instance());
        $visit();
        foreach (['crseview', 'cmview', 'triggers'] as $table) {
            $this->assertFalse($DB->record_exists('notificationsagent_' . $table, $anas), $table);
        }
        $this->assertTrue($DB->record_exists('notificationsagent_bootstrap', $anas));

        // What the site's log says of that visit is not hers either.
        foreach (
            [
                ['\\core\\event\\course_viewed', \context_course::instance($this->course->id), $this->course->id],
                ['\\mod_page\\event\\course_module_viewed', \context_module::instance($page->cmid), $page->cmid],
            ] as [$name, $context, $instanceid]
        ) {
            $DB->insert_record('logstore_standard_log', (object) [
                'eventname' => $name, 'component' => 'core', 'action' => 'viewed', 'target' => 'course', 'crud' => 'r',
                'edulevel' => 2, 'contextid' => $context->id, 'contextlevel' => $context->contextlevel,
                'contextinstanceid' => $instanceid, 'userid' => $this->ana->id, 'courseid' => $this->course->id,
                'timecreated' => self::START - DAYSECS, 'realuserid' => get_admin()->id,
            ]);
        }

        // Control: her own visit shows the pop-up and starts both counts, from that moment.
        $this->setUser($this->ana);
        $visit();
        $this->assertFalse($DB->record_exists('notificationsagent_bootstrap', $anas));
        $this->assertEquals(self::START, $DB->get_field('notificationsagent_crseview', 'firstaccess', $anas));
        $this->assertEquals(self::START, $DB->get_field('notificationsagent_cmview', 'firstaccess', $anas));
        $this->assertSame(2, $DB->count_records('notificationsagent_triggers', $anas));
    }

    /**
     * An active rule, through the same rows a save writes.
     *
     * @param array $conditions Each: plugin name, parameters, complementary, item id
     * @param array $actions Each: plugin name, parameters
     * @param int $timesfired How many times it fires
     * @param int $days Days between firings
     * @param \stdClass|null $course Its course; the test's by default
     * @param array $targets Assignment instead of the course: 'category' and 'course' ids
     * @return int Rule id
     */
    private function make_rule(
        array $conditions,
        array $actions,
        int $timesfired = 1,
        int $days = 1,
        ?\stdClass $course = null,
        array $targets = []
    ): int {
        global $DB;

        $ruleid = (int) (new rule())->create((object) [
            'title' => 'Rule',
            'type' => rule::RULE_TYPE,
            'courseid' => $targets ? SITEID : ($course ?? $this->course)->id,
            'timesfired' => $timesfired,
            'runtime_group' => ['runtime_days' => $days, 'runtime_hours' => 0, 'runtime_minutes' => 0],
        ]);
        foreach ($targets as $level => $objectid) {
            $DB->insert_record('notificationsagent_context', (object) [
                'ruleid' => $ruleid,
                'contextid' => $level === 'category' ? CONTEXT_COURSECAT : CONTEXT_COURSE,
                'objectid' => $objectid,
            ]);
        }
        foreach ($conditions as $condition) {
            $DB->insert_record('notificationsagent_condition', (object) [
                'ruleid' => $ruleid,
                'type' => 'condition',
                'pluginname' => $condition[0],
                'parameters' => $condition[1],
                'complementary' => $condition[2] ?? 0,
                'cmid' => $condition[3] ?? null,
            ]);
        }
        foreach ($actions as [$name, $parameters]) {
            $DB->insert_record('notificationsagent_action', (object) [
                'ruleid' => $ruleid,
                'type' => 'action',
                'pluginname' => $name,
                'parameters' => $parameters,
            ]);
        }
        notificationsagent::invalidate_conditions_cache();
        rule::reset_isgeneric_cache();

        return $ruleid;
    }

    /**
     * A category whose id is a course's.
     *
     * @param int $courseid The course
     * @param int $visible Whether the category is shown
     * @return \stdClass
     */
    private function category_with_the_id_of(int $courseid, int $visible): \stdClass {
        global $DB;

        $category = $DB->get_record('course_categories', ['id' => $this->getDataGenerator()->create_category()->id]);
        $category->id = $courseid;
        $category->path = '/' . $courseid;
        $category->visible = $visible;
        $DB->import_record('course_categories', $category);
        \context_coursecat::instance($courseid);

        return $category;
    }

    /**
     * Parameters of a message to one person.
     *
     * @param \stdClass $user The recipient
     * @param string $text The message
     * @return string
     */
    private function message_to(\stdClass $user, string $text): string {
        return json_encode(['title' => 'Title', 'message' => ['text' => $text], 'user' => $user->id]);
    }

    /**
     * The evaluation context of the course at the clock's time.
     *
     * @param notificationconditionplugin|null $element The condition evaluated
     * @return evaluationcontext
     */
    private function context_for(?notificationconditionplugin $element): evaluationcontext {
        $context = new evaluationcontext();
        $context->set_courseid((int) $this->course->id);
        $context->set_timeaccess($this->clock->time());
        if ($element) {
            $context->set_params($element->get_parameters());
            $context->set_complementary((bool) $element->get_iscomplementary());
        }

        return $context;
    }

    /**
     * Run the condition tasks (that they do run every night is held by rule_schedule_test).
     *
     * @param int $time When they run
     * @return void
     */
    private function night(int $time): void {
        $this->clock->set_to($time);
        ob_start();
        foreach (array_keys(\core_component::get_plugin_list('notificationscondition')) as $name) {
            $class = "\\notificationscondition_{$name}\\task\\{$name}_crontask";
            $task = class_exists($class) ? \core\task\manager::get_default_scheduled_task($class) : null;
            if ($task) {
                $task->set_timestarted($time);
                $task->execute();
            }
        }
        ob_end_clean();
    }

    /**
     * Run the trigger cron once an hour.
     *
     * @param int $from The first run
     * @param int $runs How many runs
     * @return void
     */
    private function hours(int $from, int $runs): void {
        for ($run = 0; $run < $runs; $run++) {
            $time = $from + $run * HOURSECS;
            $this->clock->set_to($time);
            $task = \core\task\manager::get_scheduled_task(notificationsagent_trigger_cron::class);
            $task->set_timestarted($time);
            ob_start();
            $task->execute();
            $output = ob_get_clean();
            $this->assertStringNotContainsString('failed in course', $output);
        }
    }

    /**
     * The messages the rules sent, oldest first.
     *
     * @return string[]
     */
    private function texts(): array {
        $sent = array_filter(
            $this->sink->get_messages(),
            fn($message) => ($message->component ?? '') !== 'moodle'
        );

        return array_values(array_map(fn($message) => trim(strip_tags($message->fullmessage)), $sent));
    }

    /**
     * How often the rule fired for a user in the course.
     *
     * @param int $ruleid Rule id
     * @param int $userid User id
     * @return int
     */
    private function launched(int $ruleid, int $userid): int {
        global $DB;

        return (int) $DB->get_field('notificationsagent_launched', 'timesfired', [
            'ruleid' => $ruleid,
            'courseid' => $this->course->id,
            'userid' => $userid,
        ]);
    }

    /**
     * Trigger rows of a rule for a user.
     *
     * @param int $ruleid Rule id
     * @param int $userid User id
     * @param \stdClass|null $course The course; the test's by default
     * @return int
     */
    private function triggers(int $ruleid, int $userid, ?\stdClass $course = null): int {
        global $DB;

        return $DB->count_records('notificationsagent_triggers', [
            'ruleid' => $ruleid,
            'courseid' => ($course ?? $this->course)->id,
            'userid' => $userid,
        ]);
    }

    /**
     * When the rule's triggers are due.
     *
     * @param int $ruleid Rule id
     * @return int[]
     */
    private function dates(int $ruleid): array {
        global $DB;

        return array_map('intval', $DB->get_fieldset_select(
            'notificationsagent_triggers',
            'startdate',
            'ruleid = ? ORDER BY startdate',
            [$ruleid]
        ));
    }

    /**
     * Triggers a cron run would read.
     *
     * @param int $time When it runs
     * @return array
     */
    private function due(int $time): array {
        global $DB;

        return $DB->get_records_select('notificationsagent_triggers', 'startdate <= ? AND ruleoff IS NULL', [$time]);
    }

    /**
     * Write a trigger row.
     *
     * @param int $ruleid Rule id
     * @param int $conditionid Condition id
     * @param int $userid User id
     * @param int $startdate When it is due
     * @return void
     */
    private function put_trigger(int $ruleid, int $conditionid, int $userid, int $startdate): void {
        global $DB;

        $DB->insert_record('notificationsagent_triggers', (object) [
            'ruleid' => $ruleid,
            'conditionid' => $conditionid,
            'courseid' => $this->course->id,
            'userid' => $userid,
            'startdate' => $startdate,
        ]);
    }

    /**
     * A user opens a course.
     *
     * @param \stdClass $user The user
     * @param int $time When
     * @param \stdClass|null $course The course; the test's by default
     * @return void
     */
    private function view_course(\stdClass $user, int $time, ?\stdClass $course = null): void {
        global $DB;

        $course ??= $this->course;
        $this->clock->set_to($time);
        $this->setUser($user);
        $DB->delete_records('user_lastaccess', ['userid' => $user->id, 'courseid' => $course->id]);
        $this->getDataGenerator()->create_user_course_lastaccess($user, $course, $time);
        $this->trigger_at(\core\event\course_viewed::create(['context' => \context_course::instance($course->id)]), $time);
        $this->setAdminUser();
    }

    /**
     * Trigger an event as of a moment: core stamps events with the machine's time, not the clock's.
     *
     * @param \core\event\base $event The event
     * @param int $time When it happens
     * @return void
     */
    private function trigger_at(\core\event\base $event, int $time): void {
        $property = new \ReflectionProperty(\core\event\base::class, 'data');
        $property->setValue($event, array_replace($property->getValue($event), ['timecreated' => $time]));
        $event->trigger();
    }

    /**
     * Hold a rule back, or let it go.
     *
     * @param string $hold 'course', 'rule' or 'subplugin'
     * @param int $ruleid Rule id
     * @param bool $on Hold it back
     * @return void
     */
    private function hold(string $hold, int $ruleid, bool $on): void {
        if ($hold === 'course') {
            course_change_visibility($this->course->id, !$on);
        } else if ($hold === 'rule') {
            \local_notificationsagent\external\update_rule_status::execute($ruleid, $on);
        } else {
            \local_notificationsagent\plugininfo\notificationscondition::enable_plugin('courseend', $on ? 0 : 1);
        }
        $this->forget_course_visibility();
    }

    /**
     * Forget what this process knows of the courses' visibility, as a new cron process does.
     *
     * @return void
     */
    private function forget_course_visibility(): void {
        (new \ReflectionProperty(notificationsagent::class, 'coursevisibleforrulescache'))->setValue(null, []);
    }

    /** @var \stdClass|null What the rule of {@see self::make_passing_rule()} is about */
    private ?\stdClass $item = null;

    /**
     * Who a rule of {@see self::passing_facts()} is evaluated for.
     *
     * @param string $condition Condition name
     * @return int
     */
    private function subject(string $condition): int {
        return in_array($condition, ['activitynewcontent', 'activitymodified'])
            ? notificationsagent::GENERIC_USERID : (int) $this->ana->id;
    }

    /**
     * A rule that fires up to five times, a day apart, about something that may stop being so.
     *
     * @param string $condition Condition name
     * @return int Rule id
     */
    private function make_passing_rule(string $condition): int {
        $generator = $this->getDataGenerator();
        $courseid = $this->course->id;
        $this->item = match ($condition) {
            'forumnoreply' => $generator->create_module('forum', ['course' => $courseid]),
            'usergroupadd' => $generator->create_group(['courseid' => $courseid]),
            'activitycompleted' => $generator->create_module('page', ['course' => $courseid], ['completion' => 1]),
            'activitylastsend' => $generator->create_module('assign', ['course' => $courseid]),
            'activitymodified' => $generator->create_module('resource', ['course' => $courseid]),
            default => null,
        };
        $itemid = (int) ($this->item->cmid ?? $this->item->id ?? 0);
        $parameters = match ($condition) {
            'activitynewcontent' => ['modname' => 'page'],
            'usergroupadd', 'activitycompleted', 'activitymodified' => ['cmid' => $itemid],
            'sessionend' => ['time' => DAYSECS],
            default => ['time' => DAYSECS, 'cmid' => $itemid],
        };

        return $this->make_rule(
            [[$condition, json_encode($parameters), 0, $itemid ?: null]],
            [['messageagent', self::MESSAGE]],
            5
        );
    }

    /**
     * What a rule of {@see self::make_passing_rule()} is about begins, or is over.
     *
     * @param string $condition Condition name
     * @param bool $on Whether it begins
     * @param int $time When
     * @return void
     */
    private function fact(string $condition, bool $on, int $time): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/group/lib.php');
        $this->clock->set_to($time);
        switch ($condition) {
            case 'sessionend':
                // Absent since a visit; over when she comes every day.
                foreach ($on ? [0] : [0, 20, 40, 60] as $hours) {
                    $this->view_course($this->ana, $time + $hours * HOURSECS);
                }
                break;
            case 'forumnoreply':
                $forum = $this->getDataGenerator()->get_plugin_generator('mod_forum');
                if ($on) {
                    $forum->create_discussion((object) [
                        'course' => $this->course->id,
                        'forum' => $this->item->id,
                        'userid' => $this->ana->id,
                        'timemodified' => $time,
                    ]);
                    break;
                }
                foreach ($DB->get_records('forum_discussions', ['forum' => $this->item->id]) as $discussion) {
                    $forum->create_post((object) [
                        'discussion' => $discussion->id,
                        'parent' => $discussion->firstpost,
                        'userid' => $this->bia->id,
                    ]);
                }
                break;
            case 'usergroupadd':
                $on ? groups_add_member($this->item->id, $this->ana->id) : groups_remove_member($this->item->id, $this->ana->id);
                break;
            case 'activitycompleted':
                $cm = get_coursemodule_from_id('', $this->item->cmid);
                (new \completion_info($this->course))
                    ->update_state($cm, $on ? COMPLETION_COMPLETE : COMPLETION_INCOMPLETE, $this->ana->id);
                break;
            case 'activitylastsend':
                // Submitted long enough ago; over with a submission a day until the control.
                if (!$on) {
                    foreach ([0, 20, 40, 60, 80] as $hours) {
                        $this->submit_file($time + $hours * HOURSECS);
                    }
                    break;
                }
                $DB->delete_records('files', ['userid' => $this->ana->id]);
                $this->submit_file($time);
                break;
            case 'activitynewcontent':
                if ($on) {
                    $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
                }
                break;
            case 'activitymodified':
                if ($on) {
                    $contextid = \context_module::instance($this->item->cmid)->id;
                    $DB->set_field('files', 'timemodified', $time, ['contextid' => $contextid]);
                    $cm = get_coursemodule_from_id('', $this->item->cmid);
                    $this->trigger_at(\core\event\course_module_updated::create_from_cm($cm), $time);
                }
                break;
        }
    }

    /**
     * A file of a student's in the activity.
     *
     * @param int $time When
     * @param \stdClass|null $student The student; Ana by default
     * @return void
     */
    private function submit_file(int $time, ?\stdClass $student = null): void {
        get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($this->item->cmid)->id,
            'component' => 'assignsubmission_file',
            'filearea' => 'submission_files',
            'itemid' => $time,
            'filepath' => '/',
            'filename' => 'work.txt',
            'userid' => ($student ?? $this->ana)->id,
            'timemodified' => $time,
            'timecreated' => $time,
        ], 'Work');
    }

    /**
     * The condition tasks that run every few minutes or hours, at one moment.
     *
     * @param string $condition Condition name
     * @param int $time When
     * @return void
     */
    private function pulse(string $condition, int $time): void {
        if (in_array($condition, ['activitylastsend', 'forumnoreply'])) {
            $this->night((int) $time);
        }
    }
}
