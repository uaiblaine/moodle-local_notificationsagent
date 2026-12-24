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

// Project implemented by the "Recovery, Transformation and Resilience Plan.
// Funded by the European Union - Next GenerationEU\".
//
// Produced by the UNIMOODLE University Group: Universities of
// Valladolid, Complutense de Madrid, UPV/EHU, León, Salamanca,
// Illes Balears, Valencia, Rey Juan Carlos, La Laguna, Zaragoza, Málaga,
// Córdoba, Extremadura, Vigo, Las Palmas de Gran Canaria y Burgos.

/**
 * Version details
 *
 * @package    notificationscondition_calendarstart
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace notificationscondition_calendarstart;

use local_notificationsagent\helper\test\phpunitutil;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Calendar start observer test
 */
#[CoversClass(\notificationscondition_calendarstart_observer::class)]
#[Group('notificationsagent')]
final class calendarstart_observer_test extends \advanced_testcase {
    /**
     * @var rule
     */
    private static $rule;
    /**
     * @var \stdClass
     */
    private static $user;
    /**
     * @var \stdClass
     */
    private static $course;
    /**
     * @var \stdClass
     */
    private static $calendarevent;
    /**
     * Date start for the course
     */
    public const COURSE_DATESTART = 1704099600; // 01/01/2024 10:00:00.
    /**
     * Date end for the course
     */
    public const COURSE_DATEEND = 1706605200; // 30/01/2024 10:00:00,
    /**
     * Activity date start
     */
    public const CM_DATESTART = 1704099600; // 01/01/2024 10:00:00,
    /**
     * Activity date end
     */
    public const CM_DATEEND = 1705741200; // 20/01/2024 10:00:00,
    /**
     * User first access to a course
     */
    public const USER_FIRSTACCESS = 1704099600;
    /**
     * User last access to a course
     */
    public const USER_LASTACCESS = 1704099600;
    /**
     * Time duration
     */
    public const DURATION = 30 * 86400;

    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        notificationsagent::reset_student_role_ids_cache();
        $rule = new rule();
        self::$rule = $rule;
        self::$course = self::getDataGenerator()->create_course(
            ([
                        'startdate' => self::COURSE_DATESTART,
                        'enddate' => self::COURSE_DATEEND,
                ])
        );
        $coursecontext = \context_course::instance(self::$course->id);
        self::$user = self::getDataGenerator()->create_and_enrol($coursecontext, 'manager');
        self::setAdminUser();
        self::$calendarevent = self::getDataGenerator()->create_event(
            [
                        'timestart' => self::COURSE_DATESTART,
                        'timeduration' => self::DURATION,
                        'eventtype' => 'course',
                        'courseid' => self::$course->id,
                        'userid' => self::$user->id,
                ]
        );
        self::setUser(self::$user);
    }

    /**
     * An updated calendar event writes the condition's cache and trigger rows for the rule's owner, or
     * for every user (GENERIC_USERID) when the owner is the admin.
     *
     * @param $time
     * @param $radio
     *
     * @return void
     */
    #[DataProvider('dataprovider')]
    public function test_calendar_updated($time, $radio, $user): void {
        global $DB, $USER;

        $this->mock_clock_with_frozen(self::COURSE_DATESTART + DAYSECS);
        $dataform = new \StdClass();
        $dataform->title = "Rule Test";
        $dataform->type = 1;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 2;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0];
        $USER->id = empty($user) ? self::$user->id : $user;
        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);

        $pluginname = calendarstart::NAME;
        $objdb = new \stdClass();
        $objdb->ruleid = self::$rule->get_id();
        $objdb->courseid = self::$course->id;
        $objdb->type = 'condition';
        $objdb->pluginname = $pluginname;
        $objdb->parameters = '{"time":"' . $time . '", "cmid":"' . self::$calendarevent->id . '", "radio":"' . $radio . '"}';
        $objdb->cmid = self::$calendarevent->id;
        // Insert.
        $conditionid = $DB->insert_record('notificationsagent_condition', $objdb);
        $this->assertIsInt($conditionid);
        self::$rule::create_instance($ruleid);

        $event = \core\event\calendar_event_updated::create([
                'context' => \context_course::instance(self::$course->id),
                'userid' => self::$user->id,
                'courseid' => self::$course->id,
                'objectid' => self::$calendarevent->id,
                'other' => [
                        'repeatid' => 0,
                        'name' => 'Calendar event',
                        'timestart' => self::COURSE_DATESTART,
                        'timeduration' => self::DURATION,
                ],
        ]);
        $event->trigger();

        $cache = $DB->get_record('notificationsagent_cache', ['conditionid' => $conditionid]);
        $trigger = $DB->get_record('notificationsagent_triggers', ['conditionid' => $conditionid]);

        if ($radio === 1) {
            $this->assertEquals($pluginname, $cache->pluginname);
            $this->assertEquals(self::$course->id, $cache->courseid);
            $this->assertEquals((empty($user) ? self::$user->id : notificationsagent::GENERIC_USERID), $cache->userid);
            $this->assertEquals(self::$course->id, $trigger->courseid);
            $this->assertEquals(self::$rule->get_id(), $trigger->ruleid);
            $this->assertEquals((empty($user) ? self::$user->id : notificationsagent::GENERIC_USERID), $trigger->userid);
        } else {
            $this->assertEquals($pluginname, $cache->pluginname);
            $this->assertEquals(self::$course->id, $cache->courseid);
            $this->assertEquals((empty($user) ? self::$user->id : notificationsagent::GENERIC_USERID), $cache->userid);
            $this->assertEquals(self::$course->id, $trigger->courseid);
            $this->assertEquals(self::$rule->get_id(), $trigger->ruleid);
            $this->assertEquals((empty($user) ? self::$user->id : notificationsagent::GENERIC_USERID), $trigger->userid);
        }
    }

    /**
     * Generates a data provider for testing the `dataprovider` method.
     *
     * @return array An array of arrays, where each inner array contains two elements:
     *               - The first element is an integer representing the number of seconds.
     *               - The second element is an integer representing a flag.
     */
    public static function dataprovider(): array {
        return [
                [86400, 1, 0],
                [86400 * 3, 1, 0],
                [86400, 0, 0],
                [86400 * 3, 0, 0],
                [86400, 1, 2],
                [86400 * 3, 1, 2],
                [86400, 0, 2],
                [86400 * 3, 0, 2],
        ];
    }

    /**
     * Role assigned schedules after calendar offset.
     */
    public function test_role_assigned_schedules_after_calendar_offset(): void {
        global $DB, $USER;

        $offset = 3600;
        $afteroffset = self::COURSE_DATESTART + $offset + HOURSECS;
        $this->mock_clock_with_frozen($afteroffset);

        $this->setAdminUser();
        $dataform = new \stdClass();
        $dataform->title = 'Calendar start late enrolment';
        $dataform->type = rule::RULE_TYPE;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 1;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0];
        $USER->id = get_admin()->id;
        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);

        $conditionid = $DB->insert_record('notificationsagent_condition', (object) [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'type' => 'condition',
            'pluginname' => calendarstart::NAME,
            'parameters' => '{"time":"' . $offset . '", "cmid":"' . self::$calendarevent->id . '", "radio":"1"}',
            'cmid' => self::$calendarevent->id,
        ]);
        // What the late student is owed.
        $DB->insert_record('notificationsagent_action', (object) [
            'ruleid' => $ruleid,
            'type' => 'action',
            'pluginname' => 'messageagent',
            'parameters' => '{"title":"Title","message":{"text":"Message"}}',
        ]);
        self::$rule::create_instance($ruleid);
        notificationsagent::invalidate_conditions_cache();

        $now = notificationsagent::now();
        $DB->insert_record('notificationsagent_launched', (object) [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'userid' => notificationsagent::GENERIC_USERID,
            'timesfired' => 1,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);

        $lateuser = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($lateuser->id, self::$course->id);

        $trigger = $DB->get_record('notificationsagent_triggers', [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'conditionid' => $conditionid,
            'userid' => $lateuser->id,
        ]);
        $this->assertNotFalse($trigger);
    }

    /**
     * Deleting the calendar event a condition names pauses the rule.
     *
     * @return void
     * @throws \coding_exception
     * @throws \dml_exception
     */
    public function test_calendar_event_deleted(): void {
        global $DB;
        $frozen = self::COURSE_DATESTART;
        $this->mock_clock_with_frozen($frozen);

        self::setUser(2);// Admin.

        $dataform = new \StdClass();
        $dataform->title = "Rule Test";
        $dataform->type = 1;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 2;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0];

        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);

        $pluginname = calendarstart::NAME;
        $objdb = new \stdClass();
        $objdb->ruleid = self::$rule->get_id();
        $objdb->courseid = self::$course->id;
        $objdb->type = 'condition';
        $objdb->pluginname = $pluginname;
        $objdb->parameters = '{"time":"60", "cmid":"' . self::$calendarevent->id . '"}';
        $objdb->cmid = self::$calendarevent->id;
        // Insert.
        $conditionid = $DB->insert_record('notificationsagent_condition', $objdb);
        $this->assertIsInt($conditionid);

        // Delete the event.
        $DB->delete_records('event', ['id' => self::$calendarevent->id]);

        // Trigger an event for the delete action.
        $eventargs = [
                'context' => \context_course::instance(self::$course->id),
                'userid' => self::$user->id,
                'courseid' => self::$course->id,
                'objectid' => self::$calendarevent->id,
                'other' => [
                        'repeatid' => 0,
                        'name' => 'Calendar event',
                        'timestart' => self::COURSE_DATESTART,
                        'timeduration' => self::DURATION,
                ],
        ];
        $event = \core\event\calendar_event_deleted::create($eventargs);
        phpunitutil::set_event_timecreated($event, $frozen);
        $event->trigger();
        $rule = self::$rule::create_instance($ruleid);

        $this->assertEquals(rule::PAUSE_RULE, $rule->get_status());
    }

    /**
     * Create an active rule of a course with one condition whose column and parameters are given, owned by a user.
     *
     * @param int $courseid The course the rule belongs to.
     * @param int $column The value of the condition's cmid column.
     * @param string $parameters The condition's parameters.
     * @param int $ownerid The rule's owner.
     * @return int The rule id.
     */
    private function create_rule_with_condition(int $courseid, int $column, string $parameters, int $ownerid): int {
        global $DB;

        $dataform = new \StdClass();
        $dataform->title = 'Rule ' . $courseid . ' ' . $column;
        $dataform->type = 1;
        $dataform->courseid = $courseid;
        $dataform->timesfired = 2;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0, 'runtime_seconds' => 30];
        $ruleid = (new rule())->create($dataform);
        $DB->set_field('notificationsagent_rule', 'createdby', $ownerid, ['id' => $ruleid]);
        $DB->insert_record('notificationsagent_condition', (object) [
            'ruleid' => $ruleid,
            'courseid' => $courseid,
            'type' => 'condition',
            'pluginname' => calendarstart::NAME,
            'parameters' => $parameters,
            'cmid' => $column,
        ]);

        return (int) $ruleid;
    }

    /**
     * Deleting a calendar event pauses and tells only the owners of the active rules of its course whose column and
     * parameters both name it. A rule of another course whose column names the event (one saved before the event
     * was bound to its course, or a crafted restore), and a rule of the course whose parameters name something
     * else, stay active and send nothing; the rule of the course naming the event is the control.
     */
    public function test_deleting_an_event_pauses_only_the_rules_of_its_course_that_name_it(): void {
        global $DB;
        self::setUser(2);
        $other = self::getDataGenerator()->create_course();
        $otherevent = self::getDataGenerator()->create_event([
            'timestart' => self::COURSE_DATESTART,
            'timeduration' => self::DURATION,
            'eventtype' => 'course',
            'courseid' => $other->id,
        ]);
        $ownerid = (int) self::getDataGenerator()->create_user()->id;
        $foreignownerid = (int) self::getDataGenerator()->create_user()->id;
        $staleownerid = (int) self::getDataGenerator()->create_user()->id;
        $id = (int) self::$calendarevent->id;
        $named = json_encode(['time' => 60, 'cmid' => $id]);

        $own = $this->create_rule_with_condition((int) self::$course->id, $id, $named, $ownerid);
        $naming = $this->create_rule_with_condition((int) $other->id, $id, $named, $foreignownerid);
        $crafted = $this->create_rule_with_condition(
            (int) $other->id,
            $id,
            json_encode(['time' => 60, 'cmid' => (int) $otherevent->id]),
            $foreignownerid
        );
        $stale = $this->create_rule_with_condition(
            (int) self::$course->id,
            $id,
            json_encode(['time' => 60, 'cmid' => 99999990]),
            $staleownerid
        );

        $sink = $this->redirectMessages();
        \calendar_event::load($id)->delete();
        $messages = $sink->get_messages();
        $sink->close();

        $status = fn(int $ruleid): int => (int) $DB->get_field('notificationsagent_rule', 'status', ['id' => $ruleid]);
        $this->assertEquals(rule::PAUSE_RULE, $status($own));
        $this->assertEquals(rule::RESUME_RULE, $status($naming));
        $this->assertEquals(rule::RESUME_RULE, $status($crafted));
        $this->assertEquals(rule::RESUME_RULE, $status($stale));
        $recipients = array_map(fn($message) => (int) $message->useridto, $messages);
        $this->assertSame([$ownerid], $recipients);
    }
}
