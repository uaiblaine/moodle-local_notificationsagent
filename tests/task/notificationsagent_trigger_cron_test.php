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

namespace local_notificationsagent\task;

use local_notificationsagent\rule;
use local_notificationsagent\evaluationcontext;
use local_notificationsagent\notificationplugin;
use local_notificationsagent\notificationsagent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Testing trigger cron test
 */
#[CoversClass(\local_notificationsagent\task\notificationsagent_trigger_cron::class)]
#[CoversClass(\local_notificationsagent\helper\helper::class)]
#[CoversClass(\local_notificationsagent\notificationsagent::class)]
#[CoversClass(\local_notificationsagent\engine\notificationsagent_engine::class)]
#[Group('notificationsagent')]
final class notificationsagent_trigger_cron_test extends \advanced_testcase {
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
    private static $cmtesttc;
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
        self::getDataGenerator()->create_user_course_lastaccess(self::$user, self::$course, self::USER_LASTACCESS);

        $quizgenerator = self::getDataGenerator()->get_plugin_generator('mod_quiz');
        self::$cmtesttc = $quizgenerator->create_instance([
                'name' => 'Quiz unittest',
                'course' => self::$course->id,
                "timeopen" => self::CM_DATESTART,
                "timeclose" => self::CM_DATEEND,
        ]);

        self::getDataGenerator()->enrol_user(self::$user->id, self::$course->id);
    }

    /**
     * Testing execute methd of
     *
     * @param int $date
     * @param array $conditiondata
     * @param array $exceptiondata
     * @param array $actiondata
     * @param bool $genericuser
     * @param bool $expected
     *
     * @return void
     */
    #[DataProvider('dataprovider_cron')]
    public function test_execute(
        int $date,
        array $conditiondata,
        array $exceptiondata,
        array $actiondata,
        bool $genericuser,
        bool $expected
    ): void {
        global $DB, $USER;

        $conditions = [];
        $conditionid = 1;
        $exceptions = [];
        $dataform = new \StdClass();
        $dataform->title = "Rule Test";
        $dataform->type = 1;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 2;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0];
        $USER->id = self::$user->id;
        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);
        self::$cmtesttc->cmid = self::$cmtesttc->id;
        $userid = $genericuser ? -1 : self::$user->id;
        $courseid = self::$course->id;

        // Context.
        $context = new evaluationcontext();
        $context->set_userid($userid);
        $context->set_courseid($courseid);
        $context->set_timeaccess($date);

        foreach ($conditiondata as $condition) {
            // Conditions.
            $objdb = new \stdClass();
            $objdb->ruleid = $ruleid;
            $objdb->courseid = $courseid;
            $objdb->type = 'condition';
            $objdb->pluginname = $condition['pluginname'];
            $objdb->parameters = $condition['params'];
            $objdb->cmid = self::$cmtesttc->id;
            // Insert.
            $conditionid = $DB->insert_record('notificationsagent_condition', $objdb);
            $context->set_triggercondition($conditionid);
            $conditions[] = $condition;
        }

        $context->set_conditions($conditions);

        foreach ($exceptiondata as $exception) {
            // An empty name means no exception: a row naming no subplugin stops the rule.
            if (empty($exception['pluginname'])) {
                continue;
            }
            $objdb = new \stdClass();
            $objdb->ruleid = $ruleid;
            $objdb->courseid = $courseid;
            $objdb->type = 'condition';
            $objdb->pluginname = $exception['pluginname'];
            $objdb->parameters = $exception['params'];
            $objdb->cmid = self::$cmtesttc->id;
            $objdb->complementary = notificationplugin::COMPLEMENTARY_EXCEPTION;
            // Insert.
            $DB->insert_record('notificationsagent_condition', $objdb);
            $exceptions[] = $exception;
        }

        $context->set_exceptions($exceptions);

        foreach ($actiondata as $action) {
            // Usermessagent case.
            $actionparams = json_decode($action['params'], true);
            $hasuser = $actionparams[notificationplugin::UI_USER] ?? false;
            if ($hasuser) {
                $auxarray = json_decode($action['params'], true);
                $auxarray[notificationplugin::UI_USER] = self::$user->id;
                $action['params'] = json_encode($auxarray);
            }
            // Conditions.
            $objdb = new \stdClass();
            $objdb->ruleid = $ruleid;
            $objdb->courseid = $courseid;
            $objdb->type = 'action';
            $objdb->pluginname = $action['pluginname'];
            $objdb->parameters = $action['params'];
            // Insert.
            $DB->insert_record('notificationsagent_action', $objdb);
        }

        self::$rule::create_instance($ruleid);

        $DB->insert_record(
            'notificationsagent_triggers',
            [
                        'ruleid' => self::$rule->get_id(),
                        'conditionid' => $conditionid,
                        'courseid' => self::$course->id,
                        'userid' => $userid,
                        'startdate' => $date,
                ]
        );

        $task = \core\task\manager::get_scheduled_task(notificationsagent_trigger_cron::class);
        $task->set_timestarted($date);
        $task->execute();

        $results = $DB->get_records('notificationsagent_report');

        if ($expected) {
            $this->assertNotEmpty($results);
            foreach ($results as $result) {
                $this->assertEquals($result->ruleid, self::$rule->get_id());
                $this->assertEquals($result->courseid, self::$course->id);
                $this->assertEquals($result->userid, self::$user->id);
            }
        } else {
            $this->assertEmpty($results);
        }
    }

    /**
     * Provider for cron trigger
     *
     * @return array[]
     */
    public static function dataprovider_cron(): array {
        return [
                [ // ACCION A UNO.
                        1706173200,
                        [
                                ['pluginname' => 'sessionend', 'params' => '{"time":864001}'],
                        ],
                        [['pluginname' => '', 'params' => '']],
                        [
                                [
                                        'pluginname' => 'messageagent',
                                        'params' => '{
                        "title":"Title" ,"message":{"text":"Message to {User_FirstName}"}
                        }',
                                ],
                        ],
                        false,
                        true,
                ],
                [ // Action for all users.
                        1706173200,
                        [
                                ['pluginname' => 'coursestart', 'params' => '{"time":864001}'],
                                ['pluginname' => 'courseend', 'params' => '{"time":864001}'],
                        ],
                        [['pluginname' => '', 'params' => '']],
                        [
                                [
                                        'pluginname' => 'messageagent',
                                        'params' => '{
                        "title":"Title" ,"message":{"text":"Message to {User_FirstName}"}
                        }',
                                ],
                        ],
                        true,
                        true,
                ],
                [
                        1706173200,
                        [
                                ['pluginname' => 'sessionend', 'params' => '{"time":864001}'],
                        ],
                        [['pluginname' => '', 'params' => '']],
                        [
                                [
                                        'pluginname' => 'messageagent',
                                        'params' => '{
                        "title":"Title" ,"message":{"text":"Message to {User_FirstName}"}
                        }',
                                ],
                        ],
                        true,
                        true,
                ],
                [
                        1706173200,
                        [
                                ['pluginname' => 'coursestart', 'params' => '{"time":864001}'],
                                ['pluginname' => 'sessionend', 'params' => '{"time":864001}'],
                        ],
                        [['pluginname' => '', 'params' => '']],
                        [
                                [
                                        'pluginname' => 'messageagent',
                                        'params' => '{
                        "title":"Title" ,"message":{"text":"Message to {User_FirstName}"}
                        }',
                                ],
                        ],
                        true,
                        true,
                ],
                [
                        1706173200,
                        [
                                ['pluginname' => 'coursestart', 'params' => '{"time":864001}'],

                        ],
                        [['pluginname' => '', 'params' => '']],
                        [
                                [
                                        'pluginname' => 'messageagent',
                                        'params' => '{
                        "title":"Title" ,"message":{"text":"Message to {User_FirstName}"}
                        }',
                                ],
                        ],
                        true,
                        true,
                ],
                [
                        1706173200,
                        [
                                ['pluginname' => 'sessionend', 'params' => '{"time":864001}'],
                        ],
                        [['pluginname' => '', 'params' => '']],
                        [
                                [
                                        'pluginname' => 'usermessageagent',
                                        'params' => '{"title":"Title" ,"message":{"text":"Message"}, "user":"104000"}',
                                ],
                                [
                                        'pluginname' => 'messageagent',
                                        'params' => '{
                        "title":"Title" ,"message":{"text":"Message to {User_FirstName}"}
                        }',
                                ],
                        ],
                        true,
                        true,
                ],
                [
                        1706173200,
                        [
                                ['pluginname' => 'coursestart', 'params' => '{"time":86400000}'],

                        ],
                        [['pluginname' => '', 'params' => '']],
                        [
                                [
                                        'pluginname' => 'messageagent',
                                        'params' => '{
                        "title":"Title" ,"message":{"text":"Message to {User_FirstName}"}
                        }',
                                ],
                        ],
                        true,
                        false,
                ],
        ];
    }

    /**
     * Get name test
     *
     * @return void
     */
    public function test_get_name(): void {
        $task = \core\task\manager::get_scheduled_task(notificationsagent_trigger_cron::class);

        $this->assertIsString($task->get_name());
    }

    /**
     * A consolidated rule trigger must only produce one report entry per cron run.
     */
    public function test_execute_consolidated_trigger_runs_once_per_user(): void {
        global $DB, $USER;

        $date = 1706173200;
        $dataform = new \stdClass();
        $dataform->title = 'Consolidated trigger rule';
        $dataform->type = 1;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 2;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0];
        $USER->id = self::$user->id;
        $ruleid = self::$rule->create($dataform);
        self::$rule->set_id($ruleid);

        $conditionid = $DB->insert_record('notificationsagent_condition', (object) [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'type' => 'condition',
            'pluginname' => 'sessionend',
            'parameters' => '{"time":864001}',
            'cmid' => self::$cmtesttc->id,
        ]);
        $DB->insert_record('notificationsagent_action', (object) [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'type' => 'action',
            'pluginname' => 'messageagent',
            'parameters' => '{"title":"Title","message":{"text":"Message to {User_FirstName}"}}',
        ]);

        $DB->insert_record('notificationsagent_triggers', (object) [
            'ruleid' => $ruleid,
            'conditionid' => $conditionid,
            'courseid' => self::$course->id,
            'userid' => self::$user->id,
            'startdate' => $date,
        ]);

        set_config('cronlastrun', $date - HOURSECS, 'local_notificationsagent');

        $task = \core\task\manager::get_scheduled_task(notificationsagent_trigger_cron::class);
        $task->set_timestarted($date);
        $task->execute();

        $reports = $DB->get_records('notificationsagent_report', [
            'ruleid' => $ruleid,
            'courseid' => self::$course->id,
            'userid' => self::$user->id,
        ]);
        $this->assertCount(1, $reports);
    }

    /**
     * A trigger whose action throws is isolated: its rule is paused, its owner told, and later triggers still run.
     *
     * The poison rule's first action records a report row and a launched count before its second action,
     * whose stored message is not text, throws. The healthy rule's trigger sorts after it,
     * and its report row is the control: a cron that stopped at the poison trigger would leave none.
     *
     * @param bool $genericuser Run the triggers for every user of the course instead of one user
     * @return void
     */
    #[DataProvider('poison_trigger_provider')]
    public function test_a_poison_trigger_does_not_stop_the_cron(bool $genericuser): void {
        global $DB;

        // The engine's transaction must be the outermost one, as in a cron run, for its rollback to happen.
        $this->preventResetByRollback();
        $date = 1706173200;

        // A message stored as a list instead of text, as a hand-edited import leaves it, makes the action throw.
        $poisonid = $this->create_cron_rule('Poison rule', [
            ['pluginname' => 'messageagent', 'params' => '{"title":"First","message":{"text":"Sent before the throw"}}'],
            ['pluginname' => 'messageagent', 'params' => '{"title":"Second","message":{"text":["not","text"]}}'],
        ], $date - 60, $genericuser);
        $healthyid = $this->create_cron_rule('Healthy rule', [
            ['pluginname' => 'messageagent', 'params' => '{"title":"Second","message":{"text":"Still delivered"}}'],
        ], $date, $genericuser);
        set_config('cronlastrun', $date - 3600, 'local_notificationsagent');

        $sink = $this->redirectMessages();
        $task = \core\task\manager::get_scheduled_task(notificationsagent_trigger_cron::class);
        $task->set_timestarted($date);
        $this->expectOutputRegex('/Rule ' . $poisonid . ' failed in course ' . self::$course->id . '.*paused/');
        $task->execute();
        $messages = $sink->get_messages();
        $sink->close();

        $this->assertFalse($DB->is_transaction_started());

        // Control: the trigger sorted after the poison one ran and was recorded.
        $healthyreports = $DB->get_records('notificationsagent_report', ['ruleid' => $healthyid]);
        $this->assertNotEmpty($healthyreports);
        foreach ($healthyreports as $report) {
            $this->assertArrayNotHasKey('error', json_decode($report->actiondetail, true));
        }
        $this->assertEquals(rule::RESUME_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $healthyid]));
        $this->assertEquals($date, (int) get_config('local_notificationsagent', 'cronlastrun'));

        // The poison rule is paused and its half-run is undone, in the database and in the shared cache.
        $this->assertEquals(rule::PAUSE_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $poisonid]));
        $this->assertFalse($DB->record_exists('notificationsagent_report', ['ruleid' => $poisonid]));
        $this->assertFalse($DB->record_exists('notificationsagent_launched', ['ruleid' => $poisonid]));
        $this->assertFalse(\cache::make('local_notificationsagent', 'launched')->get($poisonid));

        // Its owner is told, as the broken-rule path of the observers does.
        $subjects = array_column($messages, 'subject');
        $this->assertContains('Poison rule ' . get_string('status_broken', 'local_notificationsagent'), $subjects);
        $this->assertNotContains('Healthy rule ' . get_string('status_broken', 'local_notificationsagent'), $subjects);
    }

    /**
     * A failing trigger of a rule assigned to other courses too drops that trigger and leaves the rule
     * running elsewhere; the rule of this course alone, failing the same way, is paused. Both owners are told.
     *
     * @return void
     */
    public function test_a_poison_trigger_pauses_only_a_rule_of_that_course_alone(): void {
        global $DB;

        $this->preventResetByRollback();
        $date = 1706173200;
        $poison = [['pluginname' => 'messageagent', 'params' => '{"title":"T","message":{"text":["not","text"]}}']];
        // A trigger for every user of the course is evaluated per user in a transaction that the failure rolls back,
        // which restores the trigger row: only the cron's own delete removes it.
        $shared = $this->create_cron_rule('Shared rule', $poison, $date - 120, true);
        $other = self::getDataGenerator()->create_course();
        $DB->insert_record('notificationsagent_context', (object) [
            'ruleid' => $shared,
            'contextid' => CONTEXT_COURSE,
            'objectid' => $other->id,
        ]);
        // Its trigger of the other course is not due and must stay.
        $alone = $this->create_cron_rule('Lone rule', $poison, $date - 60, false);
        set_config('cronlastrun', $date - 3600, 'local_notificationsagent');
        $sharedtrigger = $DB->get_field('notificationsagent_triggers', 'id', ['ruleid' => $shared], MUST_EXIST);
        $othertrigger = $DB->insert_record('notificationsagent_triggers', (object) [
            'ruleid' => $shared,
            'conditionid' => $DB->get_field('notificationsagent_condition', 'id', ['ruleid' => $shared], MUST_EXIST),
            'courseid' => $other->id,
            'userid' => self::$user->id,
            'startdate' => $date + DAYSECS,
        ]);

        $sink = $this->redirectMessages();
        $task = \core\task\manager::get_scheduled_task(notificationsagent_trigger_cron::class);
        $task->set_timestarted($date);
        $this->expectOutputRegex('/Rule ' . $shared . ' failed.*trigger was dropped.*Rule ' . $alone . ' failed.*paused/s');
        $task->execute();
        $subjects = array_column($sink->get_messages(), 'subject');
        $sink->close();

        $this->assertEquals(rule::RESUME_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $shared]));
        $this->assertFalse($DB->record_exists('notificationsagent_triggers', ['id' => $sharedtrigger]));
        // Control: only the failing trigger goes; the rule's trigger of the other course stays.
        $this->assertTrue($DB->record_exists('notificationsagent_triggers', ['id' => $othertrigger]));
        $this->assertContains('Shared rule ' . get_string('status_broken', 'local_notificationsagent'), $subjects);

        // Control: the same failure in a rule of this course alone pauses it.
        $this->assertEquals(rule::PAUSE_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $alone]));
        $this->assertContains('Lone rule ' . get_string('status_broken', 'local_notificationsagent'), $subjects);
    }

    /**
     * A rule contained once in a run is not evaluated again by its later triggers of the same batch: a rule of
     * this course alone is paused once and its owner told once, a shared rule loses that course's trigger once.
     * The control rule's triggers, before, between and after the poison ones, all run.
     *
     * @param bool $shared Assign the poison rule to a second course, so its trigger is dropped instead of the rule paused
     * @return void
     */
    #[DataProvider('contained_rule_provider')]
    public function test_a_contained_rule_is_skipped_for_the_rest_of_the_run(bool $shared): void {
        global $DB;

        $this->preventResetByRollback();
        $date = 1706173200;
        $poison = [['pluginname' => 'messageagent', 'params' => '{"title":"T","message":{"text":["not","text"]}}']];
        $healthy = [['pluginname' => 'messageagent', 'params' => '{"title":"H","message":{"text":"Still delivered"}}']];
        $before = $this->create_cron_rule('Control rule', $healthy, $date - 300, false);
        $poisonid = $this->create_cron_rule('Poison rule', $poison, $date - 240, false);
        if ($shared) {
            $DB->insert_record('notificationsagent_context', (object) [
                'ruleid' => $poisonid,
                'contextid' => CONTEXT_COURSE,
                'objectid' => self::getDataGenerator()->create_course()->id,
            ]);
        }
        // A second learner's trigger of each rule, later in the same batch.
        $second = self::getDataGenerator()->create_and_enrol(self::$course);
        self::getDataGenerator()->create_user_course_lastaccess($second, self::$course, self::USER_LASTACCESS);
        foreach ([$poisonid => $date - 120, $before => $date - 60] as $ruleid => $startdate) {
            $DB->insert_record('notificationsagent_triggers', (object) [
                'ruleid' => $ruleid,
                'conditionid' => $DB->get_field('notificationsagent_condition', 'id', ['ruleid' => $ruleid], MUST_EXIST),
                'courseid' => self::$course->id,
                'userid' => $second->id,
                'startdate' => $startdate,
            ]);
        }
        $this->assertSame(2, $DB->count_records('notificationsagent_triggers', ['ruleid' => $poisonid]));
        set_config('cronlastrun', $date - 3600, 'local_notificationsagent');

        $sink = $this->redirectMessages();
        $task = \core\task\manager::get_scheduled_task(notificationsagent_trigger_cron::class);
        $task->set_timestarted($date);
        ob_start();
        $task->execute();
        $output = ob_get_clean();
        $subjects = array_column($sink->get_messages(), 'subject');
        $sink->close();

        $this->assertSame(1, substr_count($output, 'Rule ' . $poisonid . ' failed'), $output);
        $notice = 'Poison rule ' . get_string('status_broken', 'local_notificationsagent');
        $this->assertSame(1, count(array_keys($subjects, $notice, true)));
        $this->assertEquals(
            $shared ? rule::RESUME_RULE : rule::PAUSE_RULE,
            $DB->get_field('notificationsagent_rule', 'status', ['id' => $poisonid])
        );
        // The second learner's row was never reached, so nobody evaluated, rescheduled or dropped it. (The evaluation
        // rewrites the first learner's trigger before it fails, so the rows are not counted.)
        $this->assertTrue($DB->record_exists(
            'notificationsagent_triggers',
            ['ruleid' => $poisonid, 'userid' => $second->id, 'startdate' => $date - 120]
        ));

        // Control: both learners' triggers of the healthy rule ran, one before the poison rule and one after it.
        $this->assertSame(2, $DB->count_records('notificationsagent_report', ['ruleid' => $before]));
        $this->assertEquals($date - 60, (int) get_config('local_notificationsagent', 'cronlastrun'));
    }

    /**
     * The two ways a failing rule is contained: paused, or its course's trigger dropped.
     *
     * @return array
     */
    public static function contained_rule_provider(): array {
        return [
            'Rule of this course alone' => [false],
            'Rule shared with another course' => [true],
        ];
    }

    /**
     * Both engine paths: one user's trigger, and a generic trigger run for every user.
     *
     * @return array
     */
    public static function poison_trigger_provider(): array {
        return [
            'One user' => [false],
            'Every user of the course' => [true],
        ];
    }

    /**
     * Create an active rule with a session-end condition, the given actions and one trigger.
     *
     * @param string $name Rule name
     * @param array $actions Actions, each with pluginname and params
     * @param int $startdate Trigger time
     * @param bool $genericuser Trigger for every user of the course
     * @return int Rule id
     */
    private function create_cron_rule(string $name, array $actions, int $startdate, bool $genericuser): int {
        global $DB, $USER;

        $dataform = new \stdClass();
        $dataform->title = $name;
        $dataform->type = 1;
        $dataform->courseid = self::$course->id;
        $dataform->timesfired = 2;
        $dataform->runtime_group = ['runtime_days' => 5, 'runtime_hours' => 0, 'runtime_minutes' => 0];
        $teacher = self::getDataGenerator()->create_user();
        self::getDataGenerator()->enrol_user($teacher->id, self::$course->id, 'editingteacher');
        $USER->id = $teacher->id;
        $ruleid = (new rule())->create($dataform);

        $conditionid = $DB->insert_record('notificationsagent_condition', (object) [
            'ruleid' => $ruleid,
            'type' => 'condition',
            'pluginname' => 'sessionend',
            'parameters' => '{"time":864001}',
            'cmid' => self::$cmtesttc->cmid,
        ]);
        foreach ($actions as $action) {
            $DB->insert_record('notificationsagent_action', (object) [
                'ruleid' => $ruleid,
                'type' => 'action',
                'pluginname' => $action['pluginname'],
                'parameters' => $action['params'],
            ]);
        }
        $DB->insert_record('notificationsagent_triggers', (object) [
            'ruleid' => $ruleid,
            'conditionid' => $conditionid,
            'courseid' => self::$course->id,
            'userid' => $genericuser ? notificationsagent::GENERIC_USERID : self::$user->id,
            'startdate' => $startdate,
        ]);

        return (int) $ruleid;
    }
}
