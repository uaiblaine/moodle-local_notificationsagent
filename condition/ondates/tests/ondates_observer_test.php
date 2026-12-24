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
 * Observer tests for ondates condition.
 *
 * @package    notificationscondition_ondates
 * @copyright  2023 Proyecto UNIMOODLE
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace notificationscondition_ondates;

use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * A student who joins a course while a rule about dates of the calendar is going on.
 */
#[CoversClass(\local_notificationsagent_observer::class)]
#[Group('notificationsagent')]
final class ondates_observer_test extends \advanced_testcase {
    /** @var int Course start date */
    public const COURSE_DATESTART = 1704099600;
    /** @var int Start of the condition's interval */
    public const RANGE_START = 1704506700;
    /** @var int End of the condition's interval */
    public const RANGE_END = 1705292399;

    /** @var rule */
    private static $rule;
    /** @var \stdClass */
    private static $course;

    /**
     * Set up a rule and a course.
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        notificationsagent::reset_student_role_ids_cache();
        self::$rule = new rule();
        self::$course = self::getDataGenerator()->create_course([
            'startdate' => self::COURSE_DATESTART,
        ]);
    }

    /**
     * A student enrolled inside the interval after the generic notification gets a trigger.
     */
    public function test_role_assigned_schedules_inside_interval(): void {
        global $DB, $USER;

        $inrange = self::RANGE_START + DAYSECS;
        $this->mock_clock_with_frozen($inrange);

        $this->setAdminUser();
        $dataform = new \stdClass();
        $dataform->title = 'Ondates late enrolment';
        $dataform->type = rule::RULE_TYPE;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 1;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0];
        $USER->id = get_admin()->id;
        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);

        $parameters = json_encode([
            ondates::STARTDATE => self::RANGE_START,
            ondates::ENDDATE => self::RANGE_END,
        ]);
        $conditionid = $DB->insert_record('notificationsagent_condition', (object) [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'type' => 'condition',
            'pluginname' => ondates::NAME,
            'parameters' => $parameters,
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
     * A student enrolled after the interval gets no trigger.
     */
    public function test_role_assigned_skips_after_interval(): void {
        global $DB, $USER;

        $afterrange = self::RANGE_END + DAYSECS;
        $this->mock_clock_with_frozen($afterrange);

        $this->setAdminUser();
        $dataform = new \stdClass();
        $dataform->title = 'Ondates closed interval';
        $dataform->type = rule::RULE_TYPE;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 1;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0];
        $USER->id = get_admin()->id;
        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);

        $parameters = json_encode([
            ondates::STARTDATE => self::RANGE_START,
            ondates::ENDDATE => self::RANGE_END,
        ]);
        $conditionid = $DB->insert_record('notificationsagent_condition', (object) [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'type' => 'condition',
            'pluginname' => ondates::NAME,
            'parameters' => $parameters,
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
        $this->assertFalse($trigger);
    }
}
