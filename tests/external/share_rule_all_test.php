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
 * @package    local_notificationsagent
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\external;

use local_notificationsagent\rule;
use external_api;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Testing external share rule
 */
#[CoversClass(\local_notificationsagent\external\share_rule_all::class)]
#[Group('notificationsagent')]
#[RunTestsInSeparateProcesses]
final class share_rule_all_test extends \advanced_testcase {
    /**
     * @var rule
     */
    private static $rule;
    /**
     * @var \stdClass
     */
    /**
     * @var \stdClass
     */
    private static $user;

    /**
     * @var \stdClass
     */
    private static $course;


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
    public const USER_FIRSTACCESS = 1704099600; // 30/01/2024 10:00:00,

    /**
     * User last access to a course
     */
    public const USER_LASTACCESS = 1704099600; // 01/01/2024 10:00:00.

    /**
     * Settin up test context
     *
     * @return void
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $rule = new rule();
        self::$rule = $rule;
        self::$user = self::getDataGenerator()->create_user();
        self::$course = self::getDataGenerator()->create_course(
            ([
                        'startdate' => self::COURSE_DATESTART,
                        'enddate' => self::COURSE_DATEEND,
                ])
        );
    }

    /**
     *  Testing execute share rule
     *
     * @param int $user
     * @param int $useinstance
     * @param string $expected
     *
     * @return void
     */
    #[DataProvider('dataprovider')]
    public function test_execute($user, $useinstance, $expected): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/local/notificationsagent/externalcompatibility.php');
        $coursecontext = \context_course::instance(self::$course->id);
        self::$user = self::getDataGenerator()->create_and_enrol($coursecontext, 'manager');
        self::setUser($user === 0 ? self::$user->id : 2);
        $dataform = new \StdClass();
        $dataform->title = "Rule Test";
        $dataform->type = 1;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 2;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0];

        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);

        $courseid = self::$course->id;

        // Conditions.
        $objdb = new \stdClass();
        $objdb->ruleid = $ruleid;
        $objdb->courseid = $courseid;
        $objdb->type = 'condition';
        $objdb->pluginname = 'sesssionstart';
        $objdb->parameters = '{"time":84600}';
        // Insert.
        $conditionid = $DB->insert_record('notificationsagent_condition', $objdb);
        $this->assertIsNumeric($conditionid);
        // Conditions.
        $objdb = new \stdClass();
        $objdb->ruleid = $ruleid;
        $objdb->courseid = $courseid;
        $objdb->type = 'action';
        $objdb->pluginname = 'addusergroup';
        $objdb->parameters = '{"cmid":"0"}';
        // Insert.
        $actionid = $DB->insert_record('notificationsagent_action', $objdb);
        $this->assertIsNumeric($actionid);

        // The owner offered the rule; only an offered rule is reviewed.
        $DB->set_field('notificationsagent_rule', 'shared', \local_notificationsagent\rule::SHARED_RULE, ['id' => $ruleid]);
        $instance = self::$rule::create_instance($ruleid);

        try {
            $result = share_rule_all::execute(
                $useinstance == 0 ? $useinstance : $instance->get_id()
            );
            $result = external_api::clean_returnvalue(share_rule_all::execute_returns(), $result);
        } catch (\Exception $e) {
            $this->assertEquals('requireloginerror', $e->errorcode);
            $this->assertEquals("Course or activity not accessible. (Not enrolled)", $e->getMessage());
        }
        if ($user == 2) {
            $this->assertEmpty($result['warnings']);
        } else if ((isset($result['warnings'][0]['warningcode']))) {
            $this->assertEquals($expected, $result['warnings'][0]['warningcode']);
        }
    }

    /**
     * Turning an offered rule into a site template asks the template rule of every other door: managesiterule.
     *
     * The manager holds shareruleall (the door's capability) and createrule, and is refused until
     * managesiterule is granted; the control is the same call after the grant.
     *
     * @return void
     */
    public function test_template_creation_needs_managesiterule(): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/local/notificationsagent/externalcompatibility.php');

        $this->setAdminUser();
        $ruleid = self::$rule->create((object) [
            'title' => 'Offered rule',
            'type' => rule::RULE_TYPE,
            'courseid' => self::$course->id,
            'timesfired' => 2,
            'runtime_group' => ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0],
        ]);
        $DB->set_field('notificationsagent_rule', 'shared', rule::SHARED_RULE, ['id' => $ruleid]);
        $coursecontext = \context_course::instance(self::$course->id);
        $manager = self::getDataGenerator()->create_and_enrol(self::$course, 'manager');
        $this->setUser($manager);
        $this->assertTrue(has_capability('local/notificationsagent:shareruleall', $coursecontext));
        $this->assertTrue(has_capability('local/notificationsagent:createrule', $coursecontext));
        $this->assertFalse(has_capability('local/notificationsagent:managesiterule', $coursecontext));
        $before = $DB->count_records('notificationsagent_rule');
        $default = $DB->get_field('notificationsagent_rule', 'defaultrule', ['id' => $ruleid]);

        $result = external_api::clean_returnvalue(share_rule_all::execute_returns(), share_rule_all::execute($ruleid));
        $this->assertSame('nopermissions', $result['warnings'][0]['warningcode']);
        $this->assertSame($before, $DB->count_records('notificationsagent_rule'));
        $this->assertEquals($default, $DB->get_field('notificationsagent_rule', 'defaultrule', ['id' => $ruleid]));

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        assign_capability('local/notificationsagent:managesiterule', CAP_ALLOW, $roleid, \context_system::instance()->id, true);
        role_assign($roleid, $manager->id, \context_system::instance()->id);
        $this->assertTrue(has_capability('local/notificationsagent:managesiterule', \context_course::instance(SITEID)));
        $result = external_api::clean_returnvalue(share_rule_all::execute_returns(), share_rule_all::execute($ruleid));
        $this->assertEmpty($result['warnings']);
        $this->assertSame($before + 1, $DB->count_records('notificationsagent_rule'));
    }

    /**
     * Data provider for execute
     *
     * @return array[]
     */
    public static function dataprovider(): array {
        return [
                'No instance' => [1, 0, 'nopermissions'],
                'Permissions' => [2, 1, ''],
                'No Permissions' => [0, 1, 'nopermissions'],
        ];
    }
}
