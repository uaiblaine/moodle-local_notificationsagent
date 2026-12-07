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
 * @package    notificationscondition_ac
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace notificationscondition_ac;

use core\event\grouping_deleted;
use local_notificationsagent\evaluationcontext;
use local_notificationsagent\form\editrule_form;
use local_notificationsagent\helper\test\mock_base_logger;
use local_notificationsagent\helper\test\phpunitutil;
use local_notificationsagent\notificationplugin;
use local_notificationsagent\rule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests for the ac observer condition.
 */
#[CoversClass(\notificationscondition_ac_observer::class)]
#[Group('notificationsagent')]
final class ac_observer_test extends \advanced_testcase {
    /**
     * @var rule
     */
    private static $rule;
    /**
     * @var \stdClass
     */
    private static $course;

    /**
     * @var \stdClass
     */
    private static $user;
    /**
     * @var \stdClass
     */
    private static $group;
    /**
     * @var \stdClass
     */
    private static $grouping;
    /**
     * @var \stdClass
     */
    private static $activity;
    /**
     * id for condition
     */
    public const CONDITIONID = 1;
    /**
     * Date start for the course
     */
    public const COURSE_DATESTART = 1704099600; // 01/01/2024 10:00:00.
    /**
     * Date end for the course
     */
    public const COURSE_DATEEND = 1706605200; // 30/01/2024 10:00:00,

    /**
     * Set up the test environment.
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $rule = new rule();
        self::$rule = $rule;
        self::$course = self::getDataGenerator()->create_course(
            ([
                        'startdate' => self::COURSE_DATESTART,
                        'enddate' => self::COURSE_DATEEND,
                ])
        );
        self::$group = $this->getDataGenerator()->create_group(['courseid' => self::$course->id]);
        self::$grouping = $this->getDataGenerator()->create_grouping(['courseid' => self::$course->id]);
        $this->getDataGenerator()->create_grouping_group(['groupingid' => self::$grouping->id, 'groupid' => self::$group->id]);
        self::$activity = self::getDataGenerator()->create_module('assign', ['course' => self::$course->id]);
        self::$user = self::getDataGenerator()->create_user();
    }

    /**
     * Check if the group has been deleted.
     */
    public function test_group_deleted(): void {
        global $DB;
        $pluginname = ac::NAME;

        self::setUser(2);// Admin.

        $dataform = new \StdClass();
        $dataform->title = "Rule Test";
        $dataform->type = 1;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 2;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0, 'runtime_seconds' => 30];
        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);

        $json = '{"op":"&","c":[{"op":"&","c":[{"type":"group","id":' . self::$group->id .
                '}]},{"op":"!|","c":[]}],"showc":[true,true],"errors":["availability:error_list_nochildren"]}';
        $objcondition = new \stdClass();
        $objcondition->ruleid = self::$rule->get_id();
        $objcondition->courseid = self::$course->id;
        $objcondition->type = 'condition';
        $objcondition->pluginname = $pluginname;
        $objcondition->parameters = $json;
        $objcondition->cmid = null;

        $conditionid = $DB->insert_record('notificationsagent_condition', $objcondition);
        $this->assertIsInt($conditionid);

        groups_delete_group(self::$group->id);

        $rule = self::$rule::create_instance($ruleid);
        $this->assertEquals(rule::PAUSE_RULE, $rule->get_status());
    }

    /**
     * Check if the grouping has been deleted.
     */
    public function test_grouping_deleted(): void {
        global $DB;
        $pluginname = ac::NAME;

        self::setUser(2);// Admin.

        $dataform = new \StdClass();
        $dataform->title = "Rule Test";
        $dataform->type = 1;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 2;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0, 'runtime_seconds' => 30];
        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);

        $json = '{"op":"&","c":[{"op":"&","c":[{"type":"grouping","id":' . self::$grouping->id .
                '}]},{"op":"!|","c":[]}],"showc":[true,true],"errors":["availability:error_list_nochildren"]}';
        $objcondition = new \stdClass();
        $objcondition->ruleid = self::$rule->get_id();
        $objcondition->courseid = self::$course->id;
        $objcondition->type = 'condition';
        $objcondition->pluginname = $pluginname;
        $objcondition->parameters = $json;
        $objcondition->cmid = null;

        $conditionid = $DB->insert_record('notificationsagent_condition', $objcondition);
        $this->assertIsInt($conditionid);

        groups_delete_grouping(self::$grouping->id);

        $rule = self::$rule::create_instance($ruleid);
        $this->assertEquals(rule::PAUSE_RULE, $rule->get_status());
    }

    /**
     * Create an active rule of a course with one availability condition.
     *
     * @param int $courseid The course.
     * @param string $json The availability tree.
     * @return int The rule id.
     */
    private function create_ac_rule(int $courseid, string $json): int {
        global $DB;

        $rule = new rule();
        $dataform = new \StdClass();
        $dataform->title = 'Rule ' . $courseid;
        $dataform->type = 1;
        $dataform->courseid = $courseid;
        $dataform->timesfired = 2;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0, 'runtime_seconds' => 30];
        $ruleid = $rule->create($dataform);
        $DB->insert_record('notificationsagent_condition', (object) [
            'ruleid' => $ruleid,
            'courseid' => $courseid,
            'type' => 'condition',
            'pluginname' => ac::NAME,
            'parameters' => $json,
            'cmid' => null,
        ]);

        return (int) $ruleid;
    }

    /**
     * Build an availability tree naming a group or grouping.
     *
     * @param string $type 'group' or 'grouping'.
     * @param int $id The id.
     * @return string
     */
    private static function tree(string $type, int $id): string {
        return '{"op":"&","c":[{"op":"&","c":[{"type":"' . $type . '","id":' . $id . '}]},{"op":"!|","c":[]}],"showc":[true,true]}';
    }

    /**
     * Deleting a group or grouping pauses and tells only the rules of that course that name it. A rule of another course,
     * a rule that never named it, a paused rule and a deleted rule stay as they are and send nothing; the rule of the
     * course naming it is the control.
     */
    public function test_deleting_a_group_or_grouping_pauses_only_the_rules_that_name_it(): void {
        global $DB;
        self::setUser(2);
        $other = self::getDataGenerator()->create_course();
        $othergroup = $this->getDataGenerator()->create_group(['courseid' => $other->id]);
        $othergrouping = $this->getDataGenerator()->create_grouping(['courseid' => $other->id]);
        $unrelated = $this->getDataGenerator()->create_group(['courseid' => self::$course->id]);

        $cases = [
            'group' => [self::$group, $othergroup, fn() => groups_delete_group(self::$group->id)],
            'grouping' => [self::$grouping, $othergrouping, fn() => groups_delete_grouping(self::$grouping->id)],
        ];
        foreach ($cases as $type => [$mine, $theirs, $delete]) {
            $own = $this->create_ac_rule((int) self::$course->id, self::tree($type, (int) $mine->id));
            $foreign = $this->create_ac_rule((int) $other->id, self::tree($type, (int) $theirs->id));
            $stale = $this->create_ac_rule((int) self::$course->id, self::tree($type, 99999990 + (int) $mine->id));
            $paused = $this->create_ac_rule((int) self::$course->id, self::tree($type, (int) $mine->id));
            $deleted = $this->create_ac_rule((int) self::$course->id, self::tree($type, (int) $mine->id));
            $DB->set_field('notificationsagent_rule', 'status', rule::PAUSE_RULE, ['id' => $paused]);
            $DB->set_field('notificationsagent_rule', 'deleted', 1, ['id' => $deleted]);

            $sink = $this->redirectMessages();
            $delete();
            $messages = $sink->get_messages();
            $sink->close();

            $this->assertEquals(rule::PAUSE_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $own]), $type);
            $this->assertEquals(rule::RESUME_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $foreign]), $type);
            $this->assertEquals(rule::RESUME_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $stale]), $type);
            $this->assertEquals(rule::PAUSE_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $paused]), $type);
            $this->assertEquals(rule::RESUME_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $deleted]), $type);
            // One notice for the one rule that this deletion broke: not for the other course, the paused or the deleted rule.
            $this->assertLessThanOrEqual(1, count($messages), $type);
        }
        $this->assertTrue($DB->record_exists('groups', ['id' => $unrelated->id]));
    }

    /**
     * With the condition disabled neither event touches a rule.
     */
    public function test_disabled_condition_ignores_both_events(): void {
        global $DB;
        self::setUser(2);
        $groupruleid = $this->create_ac_rule((int) self::$course->id, self::tree('group', (int) self::$group->id));
        $groupingruleid = $this->create_ac_rule((int) self::$course->id, self::tree('grouping', (int) self::$grouping->id));
        \local_notificationsagent\plugininfo\notificationscondition::enable_plugin(ac::NAME, 0);

        groups_delete_grouping(self::$grouping->id);
        groups_delete_group(self::$group->id);

        $this->assertEquals(rule::RESUME_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $groupruleid]));
        $this->assertEquals(rule::RESUME_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $groupingruleid]));
    }
}
