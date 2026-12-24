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
 * @package    notificationsaction_removeusergroup
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace notificationsaction_removeusergroup;

use local_notificationsagent\evaluationcontext;
use local_notificationsagent\rule;
use notificationsaction_removeusergroup\removeusergroup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests for the removeusergroup observer action.
 */
#[CoversClass(\notificationsaction_removeusergroup_observer::class)]
#[Group('notificationsagent')]
final class removeusergroup_observer_test extends \advanced_testcase {
    /**
     * @var rule
     */
    private static $rule;
    /**
     * @var removeusergroup
     */
    private static $subplugin;
    /**
     * @var \stdClass
     */
    private static $course;
    /**
     * @var string
     */
    private static $subtype;
    /**
     * @var \stdClass
     */
    private static $user;
    /**
     * @var evaluationcontext
     */
    private static $context;
    /**
     * @var bool|\context|\context_course
     */
    private static $coursecontext;
    /**
     * @var array|string[]
     */
    private static $elements;
    /**
     * @var string
     */
    private static $role;
    /**
     * @var \stdClass
     */
    private static $group;
    /**
     * @var \stdClass
     */
    private static $activity;
    /**
     * id for action
     */
    public const ACTIONID = 1;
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
    }

    /**
     * Check if the group has been deleted.
     */
    public function test_group_deleted(): void {
        global $DB;
        $pluginname = removeusergroup::NAME;
        // Admin.
        self::setUser(2);

        $dataform = new \StdClass();
        $dataform->title = "Rule Test";
        $dataform->type = 1;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 2;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0, 'runtime_seconds' => 30];
        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);

        $objparameters = new \stdClass();
        $objparameters->cmid = self::$group->id;

        $objaction = new \stdClass();
        $objaction->ruleid = self::$rule->get_id();
        $objaction->type = 'action';
        $objaction->pluginname = $pluginname;
        $objaction->parameters = json_encode($objparameters);

        $actionid = $DB->insert_record('notificationsagent_action', $objaction);
        $this->assertIsInt($actionid);

        groups_delete_group(self::$group->id);

        $rule = self::$rule::create_instance($ruleid);
        $this->assertEquals(rule::PAUSE_RULE, $rule->get_status());
    }

    /**
     * Deleting a group pauses only the active rules of its course that name it, and queues one notice for each.
     */
    public function test_deleting_a_group_pauses_only_the_rules_of_its_course_that_name_it(): void {
        global $DB;

        self::setAdminUser();
        $other = self::getDataGenerator()->create_course();
        $keptgroup = self::getDataGenerator()->create_group(['courseid' => self::$course->id]);
        $create = static function (int $courseid, int $groupid, int $status) use ($DB): int {
            $ruleid = (int) (new rule())->create((object) [
                'title' => 'Rule',
                'type' => rule::RULE_TYPE,
                'courseid' => $courseid,
                'timesfired' => 1,
                'runtime_group' => ['runtime_days' => 1, 'runtime_hours' => 0, 'runtime_minutes' => 0],
            ]);
            $DB->set_field('notificationsagent_rule', 'status', $status, ['id' => $ruleid]);
            foreach (['addusergroup', 'removeusergroup'] as $name) {
                $DB->insert_record('notificationsagent_action', (object) [
                    'ruleid' => $ruleid,
                    'type' => 'action',
                    'pluginname' => $name,
                    'parameters' => json_encode(['cmid' => $groupid]),
                ]);
            }

            return $ruleid;
        };
        $groupid = (int) self::$group->id;
        $own = $create((int) self::$course->id, $groupid, rule::RESUME_RULE);
        $kept = $create((int) self::$course->id, (int) $keptgroup->id, rule::RESUME_RULE);
        $paused = $create((int) self::$course->id, $groupid, rule::PAUSE_RULE);
        $elsewhere = $create((int) $other->id, $groupid, rule::RESUME_RULE);

        $sink = $this->redirectMessages();
        groups_delete_group($groupid);

        $status = static fn(int $ruleid): int => (int) $DB->get_field('notificationsagent_rule', 'status', ['id' => $ruleid]);
        $this->assertSame(rule::PAUSE_RULE, $status($own));
        $this->assertSame(rule::RESUME_RULE, $status($kept));
        $this->assertSame(rule::RESUME_RULE, $status($elsewhere));
        $notices = \core\task\manager::get_adhoc_tasks(\local_notificationsagent\task\notify_broken_rule_task::class);
        $this->assertEquals(
            [(object) ['ruleid' => $own, 'courseid' => (int) self::$course->id]],
            array_map(static fn($task) => $task->get_custom_data(), array_values($notices))
        );
        $this->assertSame([], $sink->get_messages());
        $this->assertSame(rule::PAUSE_RULE, $status($paused));
    }
}
