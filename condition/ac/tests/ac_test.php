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
// Funded by the European Union - Next GenerationEU".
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

use local_notificationsagent\evaluationcontext;
use local_notificationsagent\notificationplugin;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\helper\test\phpunitutil;
use local_notificationsagent\rule;
use notificationscondition_ac\ac;
use notificationscondition_ac\custominfo;
use local_notificationsagent\form\editrule_form;
use local_notificationsagent\helper\test\mock_base_logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Class for testing the ac.
 */
#[CoversClass(\notificationscondition_ac\ac::class)]
#[Group('notificationsagent')]
final class ac_test extends \advanced_testcase {
    /**
     * @var rule
     */
    private static $rule;
    /**
     * @var ac
     */
    private static $subplugin;
    /**
     * @var \stdClass
     */
    private static $coursetest;
    /**
     * @var string
     */
    private static $subtype;
    /**
     * @var \stdClass
     */
    private static $user;
    /**
     * @var \stdClass The rule's owner, a teacher of the course.
     */
    private static $owner;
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
     * Set up the test environment.
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enableavailability', 1);
        self::$rule = new rule();

        self::$subplugin = new ac(self::$rule->to_record());
        self::$subplugin->set_id(5);
        self::$coursetest = self::getDataGenerator()->create_course(
            ['startdate' => self::COURSE_DATESTART, 'enddate' => self::COURSE_DATEEND]
        );
        self::$coursecontext = \context_course::instance(self::$coursetest->id);
        self::$user = self::getDataGenerator()->create_user(['firstname' => 'Fernando']);
        self::setUser(self::$user);
        // The rule's owner is the one whose right to use availability is checked when the condition is evaluated.
        self::$owner = self::getDataGenerator()->create_and_enrol(self::$coursetest, 'editingteacher');
        self::$rule->set_createdby(self::$owner->id);
        self::$context = new evaluationcontext();
        self::$context->set_userid(self::$user->id);
        self::$context->set_courseid(self::$coursetest->id);
        self::$context->set_rule(self::$rule);
        self::$subtype = 'ac';
        self::$elements = null;
    }

    /**
     * Test evaluate.
     *
     * @param string $conditionjson
     * @param bool $expected
     */
    #[DataProvider('dataprovider')]
    public function test_evaluate(string $conditionjson, bool $expected): void {
        self::$context->set_params($conditionjson);

        // Test evaluate.
        $result = self::$subplugin->evaluate(self::$context);
        $this->assertSame($expected, $result);
    }

    /**
     * Data provider for test_evaluate.
     */
    public static function dataprovider(): array {
        return [
                [
                        '{"op":"&","c":[{"op":"&","c":[{"type":"profile","sf":"firstname","op":"isequalto","v":"Fernando"}]},
                        {"op":"!|","c":[]}],"showc":[true,true],"errors":["availability:error_list_nochildren"]}',
                        true,
                ],
                [
                        '{"op":"&","c":[{"op":"&","c":[{"type":"profile","sf":"firstname","op":"isequalto","v":"Miguel"}]},
                        {"op":"!|","c":[]}],"showc":[true,true],"errors":["availability:error_list_nochildren"]}',
                        false,
                ],
        ];
    }

    /**
     * Test get subtype.
     */
    public function test_getsubtype(): void {
        $this->assertSame(self::$subtype, self::$subplugin->get_subtype());
    }

    /**
     * Test is generic.
     */
    public function test_isgeneric(): void {
        $this->assertFalse(self::$subplugin->is_generic());
    }

    /**
     * Test get elements.
     */
    public function test_getelements(): void {
        $this->assertSame(self::$elements, self::$subplugin->get_elements());
    }

    /**
     * Test check capability.
     */
    public function test_checkcapability(): void {
        $this->assertFalse(self::$subplugin->check_capability(self::$coursecontext));
    }

    /**
     * Test estimate next time
     *
     * @param string $conditionjson
     * @param int|null $expected
     *
     * @return void
     * @throws \coding_exception
     */
    #[DataProvider('dataestimate')]
    public function test_estimatenexttime($conditionjson, $expected): void {
        $this->mock_clock_with_frozen(1704099600);

        self::$context->set_params($conditionjson);

        $result = self::$subplugin->estimate_next_time(self::$context);

        $this->assertEquals($expected, $result);
    }

    /**
     * Data provider for test_estimatenexttime
     *
     * @return array[]
     */
    public static function dataestimate(): array {
        return [
                'condition. available' => [
                        '{"op":"&","c":[{"op":"&","c":[{"type":"profile","sf":"firstname","op":"isequalto","v":"Fernando"}]},
                        {"op":"!|","c":[]}],"showc":[true,true],"errors":["availability:error_list_nochildren"]}',
                        1704099600,
                ],
                'condition. not available' => [
                        '{"op":"&","c":[{"op":"&","c":[{"type":"profile","sf":"firstname","op":"isequalto","v":"Miguel"}]},
                        {"op":"!|","c":[]}],"showc":[true,true],"errors":["availability:error_list_nochildren"]}',
                        null,
                ],
        ];
    }

    /**
     * Test get title.
     */
    public function test_gettitle(): void {
        $this->assertNotNull(self::$subplugin->get_title());
        $this->assertIsString(self::$subplugin->get_title());
    }

    /**
     * Test get description.
     */
    public function test_getdescription(): void {
        $this->assertSame(
            self::$subplugin->get_description(),
            [
                        'title' => self::$subplugin->get_title(),
                        'name' => self::$subplugin->get_subtype(),
                ]
        );
    }

    /**
     * Test convert parameters.
     */
    public function test_convertparameters(): void {
        $json =
                '{"op":"&","c":[{"op":"&","c":[{"type":"profile","sf":"firstname","op":"isequalto","v":"Fernando"}]},
                {"op":"!|","c":[]}],"showc":[true,true],"errors":["availability:error_list_nochildren"]}';
        $params = [
                editrule_form::FORM_JSON_AC => $json,
        ];
        $expected = $json;
        $method = phpunitutil::get_method(self::$subplugin, 'convert_parameters');
        $result = $method->invoke(self::$subplugin, $params);
        $this->assertSame($expected, $result);
    }

    /**
     * Test process markups.
     */
    public function test_processmarkups(): void {
        $expected = 'Your First name is Fernando';
        $json =
                '{"op":"&","c":[{"op":"&","c":[{"type":"profile","sf":"firstname","op":"isequalto","v":"Fernando"}]},
                {"op":"!|","c":[]}],"showc":[true,true],"errors":["availability:error_list_nochildren"]}';
        self::$subplugin->set_parameters($json);
        $content = [];
        self::$subplugin->process_markups($content, self::$coursetest->id, false);
        $this->assertSame([$expected], $content);
    }

    /**
     * Test get ui.
     */
    public function test_getui(): void {
        $courseid = self::$coursetest->id;
        $typeaction = "add";
        $customdata = [
                'rule' => self::$rule->to_record(),
                'timesfired' => rule::MINIMUM_EXECUTION,
                'courseid' => $courseid,
                'getaction' => $typeaction,
        ];

        $form = new editrule_form(new \moodle_url('/'), $customdata);
        $form->definition();
        $form->definition_after_data();
        $mform = phpunitutil::get_property($form, '_form');
        $subtype = notificationplugin::TYPE_CONDITION;
        self::$subplugin->get_ui($mform, $courseid, $subtype);
        $this->assertEmpty(self::$subplugin->get_ui($mform, $courseid, $subtype));
    }

    /**
     * Test update after restore method
     *
     * @return void
     */
    public function test_update_after_restore(): void {
        $logger = new mock_base_logger(0);
        $this->assertFalse(self::$subplugin->update_after_restore('restoreid', self::$coursecontext->id, $logger));
    }

    /**
     * Test validation.
     *
     * @param array $params
     * @param bool $expected
     */
    #[DataProvider('datavalidation')]
    public function test_validation($params, $expected): void {
        $quizgenerator = self::getDataGenerator()->get_plugin_generator('mod_quiz');
        $cmtestaa = $quizgenerator->create_instance([
                'name' => 'Quiz unittest',
                'course' => self::$coursetest->id,
                "timeopen" => self::CM_DATESTART,
                "timeclose" => self::CM_DATEEND,
                'visible' => true,
        ]);
        $params = str_replace('|CMID|', $cmtestaa->cmid, $params);
        self::$subplugin->set_parameters($params);
        $this->assertSame(self::$subplugin->validation(self::$coursetest->id), $expected);
    }

    /**
     * Dataprovider for validation
     *
     * @return array[]
     */
    public static function datavalidation(): array {
        return [
                'Activity completion' => ['{"op":"&","c":[{"op":"&","c":[{"type":"completion","cm":|CMID|,"e":1}]},
                {"op":"!|","c":[]}],"showc":[true,true],"errors":["availability:error_list_nochildren"]}',
                        true],
                'Activity completion2' => ['{"op":"&","c":[{"op":"&","c":[{"type":"completion","cm":100,"e":1}]},
                {"op":"!|","c":[]}],"showc":[true,true],"errors":["availability:error_list_nochildren"]}',
                        false],
                'Empty availability' => ['', true],
                'Invalid availability JSON' => ['{"op":"&","c":[{"op":"&","c":[{"type":"completion","cm":76,"e":1}]},', false],
        ];
    }

    /**
     * Test load_dataform.
     */
    public function test_loaddataform(): void {
        $json =
                '{"op":"&","c":[{"op":"&","c":[{"type":"profile","sf":"firstname","op":"isequalto","v":"Fernando"}]},
                {"op":"!|","c":[]}],"showc":[true,true],"errors":["availability:error_list_nochildren"]}';
        self::$subplugin->set_parameters($json);

        $expected = [
                editrule_form::FORM_JSON_AC => $json,
        ];

        $this->assertSame($expected, self::$subplugin->load_dataform());
    }

    /**
     * Availability is evaluated only for an owner who may use it: a student owner, a suspended or deleted owner
     * account, the site switch off, the condition disabled and a context with no rule all answer false for a tree
     * that matches; the teacher is the control. The suspended and deleted owner still holds managecourserule (a
     * row marked deleted keeps its roles until the deletion's cleanup), so only the account check refuses them.
     */
    public function test_evaluate_requires_an_owner_allowed_to_use_availability(): void {
        global $CFG, $DB;
        $json = '{"op":"&","c":[{"op":"&","c":[{"type":"profile","sf":"firstname","op":"isequalto","v":"Fernando"}]},'
            . '{"op":"!|","c":[]}],"showc":[true,true]}';
        self::$context->set_params($json);
        $this->assertTrue(self::$subplugin->evaluate(self::$context));

        $student = self::getDataGenerator()->create_and_enrol(self::$coursetest, 'student');
        self::$rule->set_createdby($student->id);
        $this->assertFalse(self::$subplugin->evaluate(self::$context));
        $this->assertNull(self::$subplugin->estimate_next_time(self::$context));

        self::$rule->set_createdby(self::$owner->id);
        $this->assertTrue(self::$subplugin->evaluate(self::$context));

        $coursecontext = \context_course::instance(self::$coursetest->id);
        foreach (['suspended', 'deleted'] as $field) {
            $DB->set_field('user', $field, 1, ['id' => self::$owner->id]);
            $this->assertTrue(
                has_capability('local/notificationsagent:managecourserule', $coursecontext, self::$owner->id),
                $field
            );
            $this->assertFalse(self::$subplugin->evaluate(self::$context), $field);
            $DB->set_field('user', $field, 0, ['id' => self::$owner->id]);
            $this->assertTrue(self::$subplugin->evaluate(self::$context), $field);
        }

        $CFG->enableavailability = 0;
        $this->assertFalse(self::$subplugin->evaluate(self::$context));
        $CFG->enableavailability = 1;
        $this->assertTrue(self::$subplugin->evaluate(self::$context));

        $norule = new evaluationcontext();
        $norule->set_userid(self::$user->id);
        $norule->set_courseid(self::$coursetest->id);
        $norule->set_params($json);
        $this->assertFalse(self::$subplugin->evaluate($norule));
    }

    /**
     * An owner set to "nologin" runs no availability, as an action of the owner would not run: the account keeps
     * managecourserule, so only the account check refuses; the same owner set back to a login method is the control.
     */
    public function test_evaluate_refuses_a_nologin_owner(): void {
        global $DB;
        $json = '{"op":"&","c":[{"op":"&","c":[{"type":"profile","sf":"firstname","op":"isequalto","v":"Fernando"}]},'
            . '{"op":"!|","c":[]}],"showc":[true,true]}';
        self::$context->set_params($json);
        $coursecontext = \context_course::instance(self::$coursetest->id);

        $DB->set_field('user', 'auth', 'nologin', ['id' => self::$owner->id]);
        $this->assertTrue(has_capability('local/notificationsagent:managecourserule', $coursecontext, self::$owner->id));
        $this->assertFalse(self::$subplugin->evaluate(self::$context));

        $DB->set_field('user', 'auth', 'manual', ['id' => self::$owner->id]);
        $this->assertTrue(self::$subplugin->evaluate(self::$context));
    }

    /**
     * An owner whose managecourserule comes only from a course role runs no availability once the enrolment is
     * suspended or ended, although the role (and so the capability) outlives it; reactivated, the same owner runs it.
     */
    public function test_evaluate_refuses_an_owner_whose_enrolment_is_not_active(): void {
        global $DB;
        $json = '{"op":"&","c":[{"op":"&","c":[{"type":"profile","sf":"firstname","op":"isequalto","v":"Fernando"}]},'
            . '{"op":"!|","c":[]}],"showc":[true,true]}';
        self::$context->set_params($json);
        $coursecontext = \context_course::instance(self::$coursetest->id);
        $above = $coursecontext->get_parent_context();
        $this->assertFalse(has_capability('local/notificationsagent:managecourserule', $above, self::$owner->id));

        $enrolment = $DB->get_record_sql(
            'SELECT ue.* FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid
              WHERE e.courseid = :courseid AND ue.userid = :userid',
            ['courseid' => self::$coursetest->id, 'userid' => self::$owner->id],
            MUST_EXIST
        );
        $states = [
            'suspended' => ['status' => ENROL_USER_SUSPENDED, 'timeend' => 0],
            'ended' => ['status' => ENROL_USER_ACTIVE, 'timeend' => time() - DAYSECS],
        ];
        foreach ($states as $name => $fields) {
            $DB->update_record('user_enrolments', (object) (['id' => $enrolment->id] + $fields));
            $this->assertTrue(has_capability('local/notificationsagent:managecourserule', $coursecontext, self::$owner->id), $name);
            $this->assertFalse(is_enrolled($coursecontext, self::$owner->id, '', true), $name);
            $this->assertFalse(self::$subplugin->evaluate(self::$context), $name);

            $DB->update_record('user_enrolments', (object) [
                'id' => $enrolment->id,
                'status' => ENROL_USER_ACTIVE,
                'timeend' => 0,
            ]);
            $this->assertTrue(self::$subplugin->evaluate(self::$context), $name);
        }
    }

    /**
     * A persisted rule of the course with one availability condition that is true for the course's student.
     *
     * @param int $ownerid The rule's owner.
     * @return array The rule id, the condition row id and the student.
     */
    private function create_rule_with_true_tree(int $ownerid): array {
        global $DB;

        $student = self::getDataGenerator()->create_and_enrol(self::$coursetest, 'student', ['firstname' => 'Fernando']);
        self::setUser($ownerid);
        $ruleid = (new rule())->create((object) [
            'title' => 'Availability rule',
            'type' => rule::RULE_TYPE,
            'courseid' => self::$coursetest->id,
            'timesfired' => 1,
            'runtime_group' => ['runtime_days' => 1, 'runtime_hours' => 0, 'runtime_minutes' => 0],
        ]);
        $json = '{"op":"&","c":[{"op":"&","c":[{"type":"profile","sf":"firstname","op":"isequalto","v":"Fernando"}]},'
            . '{"op":"!|","c":[]}],"showc":[true,true]}';
        $conditionid = $DB->insert_record('notificationsagent_condition', [
            'ruleid' => $ruleid,
            'pluginname' => ac::NAME,
            'type' => notificationplugin::TYPE_CONDITION,
            'complementary' => notificationplugin::COMPLEMENTARY_CONDITION,
            'parameters' => $json,
        ]);
        rule::reset_isgeneric_cache();

        return [$ruleid, $conditionid, $student];
    }

    /**
     * Saving the availability condition of a rule schedules a student whose tree is true for now, as the engine does;
     * the same rule owned by a user who may not manage course rules schedules nobody.
     */
    public function test_save_schedules_a_true_tree_for_an_owner_who_manages_rules(): void {
        global $DB;

        $this->mock_clock_with_frozen(1735689600);
        [$ruleid, $conditionid, $student] = $this->create_rule_with_true_tree((int) self::$owner->id);
        $this->assertTrue(has_capability('local/notificationsagent:managecourserule', self::$coursecontext, self::$owner->id));
        $save = function () use ($ruleid, $conditionid, $student): void {
            $timer = [];
            $subplugin = notificationplugin::create_instance(
                $conditionid,
                notificationplugin::TYPE_CONDITION,
                ac::NAME,
                $ruleid
            );
            $subplugin->save(
                editrule_form::FORM_JSON_ACTION_UPDATE,
                (object) [
                    'courseid' => self::$coursetest->id,
                    editrule_form::FORM_JSON_AC => $subplugin->get_parameters(),
                ],
                notificationplugin::COMPLEMENTARY_CONDITION,
                $timer,
                [$student]
            );
        };
        $where = ['conditionid' => $conditionid, 'userid' => $student->id, 'courseid' => self::$coursetest->id];

        // A student owner may not use availability: nothing is scheduled.
        $DB->set_field('notificationsagent_rule', 'createdby', $student->id, ['id' => $ruleid]);
        $save();
        $this->assertFalse($DB->record_exists('notificationsagent_cache', $where));

        // Control: the teacher owns it, and the student is scheduled for now.
        $DB->set_field('notificationsagent_rule', 'createdby', self::$owner->id, ['id' => $ruleid]);
        $save();
        $this->assertSame(1735689600, (int) $DB->get_field('notificationsagent_cache', 'startdate', $where, MUST_EXIST));
    }

    /**
     * A rebuild of a course schedules the true availability tree for its student as the engine does; the same rule owned
     * by a user who may not manage course rules writes no availability trigger.
     */
    public function test_rebuild_schedules_a_true_tree_for_an_owner_who_manages_rules(): void {
        global $DB;

        $this->mock_clock_with_frozen(1735689600);
        [$ruleid, $conditionid, $student] = $this->create_rule_with_true_tree((int) self::$owner->id);
        $rebuild = function () use ($ruleid): void {
            $token = notificationsagent::bump_rebuild_token($ruleid, (int) self::$coursetest->id);
            rule::create_instance($ruleid)->rebuild_triggers_for_course((int) self::$coursetest->id, $token);
        };
        $where = ['conditionid' => $conditionid, 'courseid' => self::$coursetest->id];
        $DB->set_field('course', 'enddate', 1735689600 + DAYSECS, ['id' => self::$coursetest->id]);

        $DB->set_field('notificationsagent_rule', 'createdby', $student->id, ['id' => $ruleid]);
        $rebuild();
        $this->assertFalse($DB->record_exists('notificationsagent_triggers', $where));

        // Control: the teacher owns it, and the trigger is written for now.
        $DB->set_field('notificationsagent_rule', 'createdby', self::$owner->id, ['id' => $ruleid]);
        $rebuild();
        $this->assertSame(
            1735689600,
            (int) $DB->get_field('notificationsagent_triggers', 'startdate', $where + ['userid' => $student->id], MUST_EXIST)
        );
    }

    /**
     * A tree that core cannot build never throws out of the condition: validation, emptiness and the markup fail closed.
     */
    #[DataProvider('datamalformed')]
    public function test_malformed_tree_fails_closed(string $json): void {
        self::$subplugin->set_parameters($json);
        $this->assertFalse(custominfo::is_empty($json));
        $this->assertFalse(self::$subplugin->validation(self::$coursetest->id));
        $content = [];
        self::$subplugin->process_markups($content, self::$coursetest->id, false);
        self::$context->set_params($json);
        $this->assertFalse(self::$subplugin->evaluate(self::$context));
        // Core reports the tree it cannot read, once, while the condition answers false.
        $this->assertDebuggingCalled();
    }

    /**
     * Data provider for test_malformed_tree_fails_closed.
     *
     * @return array[]
     */
    public static function datamalformed(): array {
        return [
            'children not a list' => ['{"op":"&","c":"x","showc":[true]}'],
            'unknown operator' => ['{"op":"zz","c":[{"type":"profile","sf":"firstname","op":"isequalto","v":"a"}],"showc":[true]}'],
            'show flags missing' => ['{"op":"&","c":[{"type":"profile","sf":"firstname","op":"isequalto","v":"a"}]}'],
            'nested garbage' => ['{"op":"&","c":[{"op":"&","c":5}],"showc":[true]}'],
        ];
    }

    /**
     * A group or grouping of another course is not a valid reference: only the rule's own course counts.
     */
    public function test_validation_scopes_groups_and_groupings_to_the_course(): void {
        $other = self::getDataGenerator()->create_course();
        $own = self::getDataGenerator()->create_group(['courseid' => self::$coursetest->id]);
        $foreign = self::getDataGenerator()->create_group(['courseid' => $other->id]);
        $owngrouping = self::getDataGenerator()->create_grouping(['courseid' => self::$coursetest->id]);
        $foreigngrouping = self::getDataGenerator()->create_grouping(['courseid' => $other->id]);
        $tree = '{"op":"&","c":[{"op":"&","c":[{"type":"%s","id":%d}]},{"op":"!|","c":[]}],"showc":[true,true]}';

        foreach (['group' => [$own, $foreign], 'grouping' => [$owngrouping, $foreigngrouping]] as $type => [$mine, $theirs]) {
            self::$subplugin->set_parameters(sprintf($tree, $type, $theirs->id));
            $this->assertFalse(self::$subplugin->validation(self::$coursetest->id), $type . ' of another course');
            self::$subplugin->set_parameters(sprintf($tree, $type, $mine->id));
            $this->assertTrue(self::$subplugin->validation(self::$coursetest->id), $type . ' of the course');
        }
    }

    /**
     * A group node that omits its id (core's "any group" form) validates without a PHP warning, which
     * PHPUnit fails on; the node naming a group of another course is still refused beside it.
     */
    public function test_validation_accepts_a_group_node_without_an_id(): void {
        $other = self::getDataGenerator()->create_course();
        $foreign = self::getDataGenerator()->create_group(['courseid' => $other->id]);
        $tree = '{"op":"&","c":[{"op":"&","c":[%s]},{"op":"!|","c":[]}],"showc":[true,true]}';

        // The warning is collected here, since a run without --fail-on-warning would not fail on it.
        $warnings = [];
        set_error_handler(function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;
            return true;
        }, E_WARNING);
        try {
            self::$subplugin->set_parameters(sprintf($tree, '{"type":"group"}'));
            $valid = self::$subplugin->validation(self::$coursetest->id);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $warnings);
        $this->assertTrue($valid);
        self::$subplugin->set_parameters(sprintf($tree, '{"type":"group","id":' . $foreign->id . '}'));
        $this->assertFalse(self::$subplugin->validation(self::$coursetest->id));
    }
}
