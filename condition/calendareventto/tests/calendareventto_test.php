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
 * @package    notificationscondition_calendareventto
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace notificationscondition_calendareventto;

use local_notificationsagent\evaluationcontext;
use local_notificationsagent\form\editrule_form;
use local_notificationsagent\notificationplugin;
use local_notificationsagent\helper\test\phpunitutil;
use local_notificationsagent\rule;
use notificationscondition_calendareventto\calendareventto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Class for testing the calendareventto observer.
 */
#[CoversClass(\notificationscondition_calendareventto\calendareventto::class)]
#[Group('notificationsagent')]
final class calendareventto_test extends \advanced_testcase {
    /**
     * @var rule
     */
    private static $rule;
    /**
     * @var calendareventto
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
     * @var \stdClass
     */
    private static $caledarevent;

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
     * Duration for the course
     */
    public const DURATION = 30 * 86400;

    /**
     * Set up the test environment.
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
        self::$rule = new rule();

        self::$subplugin = new calendareventto(self::$rule->to_record());
        self::$subplugin->set_id(5);
        self::$coursetest = self::getDataGenerator()->create_course(
            ['startdate' => self::COURSE_DATESTART, 'enddate' => self::COURSE_DATEEND]
        );
        self::$coursecontext = \context_course::instance(self::$coursetest->id);
        self::$user = self::getDataGenerator()->create_and_enrol(self::$coursetest, 'manager');
        // Course events are created by somebody who may manage the course calendar.
        self::setAdminUser();
        self::$caledarevent = self::getDataGenerator()->create_event(
            [
                        'timestart' => self::COURSE_DATESTART,
                        'timeduration' => self::DURATION,
                        'eventtype' => 'course',
                        'courseid' => self::$coursetest->id,
                        'userid' => self::$user->id,
                ]
        );
        self::setUser(self::$user);
        self::$context = new evaluationcontext();
        self::$context->set_userid(self::$user->id);
        self::$context->set_courseid(self::$coursetest->id);
        self::$subtype = 'calendareventto';
        self::$elements = ['[TTTT]', '[CCCC]'];
    }

    /**
     * Test evaluate.
     *
     * @param int $timeaccess
     * @param bool $usecache
     * @param string $param
     * @param string $complementary
     * @param bool $expected
     */
    #[DataProvider('dataprovider')]
    public function test_evaluate($timeaccess, $usecache, $param, $complementary, $expected): void {
        $auxarray = json_decode($param, true);
        $auxarray['cmid'] = self::$caledarevent->id;
        $param = json_encode($auxarray);

        self::$context->set_params($param);
        self::$context->set_timeaccess($timeaccess);
        self::$context->set_complementary($complementary);
        self::$subplugin->set_id(self::CONDITIONID);

        $params = json_decode(self::$context->get_params(), true);

        if ($usecache) {
            global $DB;
            $objdb = new \stdClass();
            $objdb->userid = self::$user->id;
            $objdb->courseid = self::$coursetest->id;
            $objdb->startdate = self::$caledarevent->timestart - $params['time'];
            $objdb->pluginname = self::$subtype;
            $objdb->conditionid = self::CONDITIONID;
            // Insert.
            $DB->insert_record('notificationsagent_cache', $objdb);
        }
        // Test evaluate.
        $result = self::$subplugin->evaluate(self::$context);
        $this->assertSame($expected, $result);
    }

    /**
     * Data provider for test_evaluate.
     */
    public static function dataprovider(): array {
        return [
                [1704445200, false, '{"time":864000}', notificationplugin::COMPLEMENTARY_CONDITION, false],
                [1701766800, false, '{"time":864000}', notificationplugin::COMPLEMENTARY_CONDITION, false],
                [1703494800, false, '{"time":864000}', notificationplugin::COMPLEMENTARY_CONDITION, true],
                [1704445200, true, '{"time":864000}', notificationplugin::COMPLEMENTARY_EXCEPTION, false],
                [1701766800, true, '{"time":864000}', notificationplugin::COMPLEMENTARY_EXCEPTION, false],
                [1703494800, true, '{"time":864000}', notificationplugin::COMPLEMENTARY_EXCEPTION, true],
                [1703926800, true, '{"time":864000}', notificationplugin::COMPLEMENTARY_EXCEPTION, true],
                [1703926800, true, '{"time":864000}', notificationplugin::COMPLEMENTARY_CONDITION, true],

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
        $this->assertTrue(self::$subplugin->is_generic());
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
        $this->assertSame(
            has_capability('notificationscondition/' . self::$subtype . ':' . self::$subtype, self::$coursecontext),
            self::$subplugin->check_capability(self::$coursecontext)
        );
    }

    /**
     * Test get cmid.
     */
    public function test_getcmid(): void {
        // Test estimate next time.
        $this->assertNull(self::$subplugin->get_cmid(self::$context));
    }

    /**
     * Test for estimate next time
     *
     * @param int $timeaccess
     * @param bool $usecache
     * @param string $param
     * @param bool $complementary
     * @param bool $expected
     */
    #[DataProvider('dataestimate')]
    public function test_estimatenexttime($timeaccess, $usecache, $param, $complementary, $expected): void {
        $this->mock_clock_with_frozen($timeaccess);
        $auxarray = json_decode($param, true);
        $auxarray['cmid'] = self::$caledarevent->id;
        $param = json_encode($auxarray);

        self::$context->set_params($param);
        self::$context->set_timeaccess($timeaccess);
        self::$context->set_complementary($complementary);
        self::$subplugin->set_id(self::CONDITIONID);

        $params = json_decode(self::$context->get_params(), false);
        // Test estimate next time.
        if (self::$context->is_complementary()) {
            if ($timeaccess < self::COURSE_DATESTART - $params->{notificationplugin::UI_TIME}) {
                self::assertEquals($timeaccess, self::$subplugin->estimate_next_time(self::$context));
            } else if (
                $timeaccess >= self::COURSE_DATESTART - $params->{notificationplugin::UI_TIME}
                    && $timeaccess <= self::COURSE_DATESTART
            ) {
                self::assertEquals(self::COURSE_DATESTART, self::$subplugin->estimate_next_time(self::$context));
            } else if ($timeaccess > self::COURSE_DATESTART) {
                self::assertEquals($timeaccess, self::$subplugin->estimate_next_time(self::$context));
            }
        } else {
            if ($timeaccess < self::COURSE_DATESTART - $params->{notificationplugin::UI_TIME}) {
                self::assertEquals(
                    self::COURSE_DATESTART - $params->{notificationplugin::UI_TIME},
                    self::$subplugin->estimate_next_time(self::$context)
                );
            } else if (
                $timeaccess >= self::COURSE_DATESTART - $params->{notificationplugin::UI_TIME}
                    && $timeaccess <= self::COURSE_DATESTART
            ) {
                self::assertEquals($timeaccess, self::$subplugin->estimate_next_time(self::$context));
            } else if ($timeaccess > self::COURSE_DATESTART) {
                self::assertNull(self::$subplugin->estimate_next_time(self::$context));
            }
        }
    }

    /**
     * Data provider for test_estimatenexttime.
     *
     * @return array[]
     */
    public static function dataestimate(): array {
        return [
                [1704445200, false, '{"time":864000}', notificationplugin::COMPLEMENTARY_CONDITION, false],
                [1701766800, false, '{"time":864000}', notificationplugin::COMPLEMENTARY_CONDITION, false],
                [1703494800, false, '{"time":864000}', notificationplugin::COMPLEMENTARY_CONDITION, true],
                [1704445200, true, '{"time":864000}', notificationplugin::COMPLEMENTARY_EXCEPTION, false],
                [1701766800, true, '{"time":864000}', notificationplugin::COMPLEMENTARY_EXCEPTION, false],
                [1703494800, true, '{"time":864000}', notificationplugin::COMPLEMENTARY_EXCEPTION, true],
                [1703926800, true, '{"time":864000}', notificationplugin::COMPLEMENTARY_EXCEPTION, true],
                [1703926800, true, '{"time":864000}', notificationplugin::COMPLEMENTARY_CONDITION, true],

        ];
    }

    /**
     * test get title.
     */
    public function test_gettitle(): void {
        $this->assertNotNull(self::$subplugin->get_title());
        foreach (self::$elements as $element) {
            $this->assertStringContainsString($element, self::$subplugin->get_title());
        }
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
     * Test process markups.
     */
    public function test_processmarkups(): void {
        $time = self::$caledarevent->timestart;
        $params[self::$subplugin::UI_TIME] = $time;
        $params = json_encode($params);
        $expected = str_replace(
            self::$subplugin->get_elements(),
            [\local_notificationsagent\helper\helper::to_human_format($time, true)],
            self::$subplugin->get_title()
        );
        self::$subplugin->set_parameters($params);
        $content = [];
        self::$subplugin->process_markups($content, self::$coursetest->id);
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

        $method = phpunitutil::get_method(self::$subplugin, 'get_name_ui');
        $uiactivityname = $method->invoke(self::$subplugin, self::$subplugin::UI_ACTIVITY);
        $uigroupname = $method->invoke(self::$subplugin, self::$subplugin->get_subtype());
        $uigroupelements = [];
        foreach ($mform->getElement($uigroupname)->getElements() as $element) {
            $uigroupelements[] = $element->getName();
        }
        $uidays = $method->invoke(self::$subplugin, self::$subplugin::UI_DAYS);
        $uihours = $method->invoke(self::$subplugin, self::$subplugin::UI_HOURS);
        $uiminutes = $method->invoke(self::$subplugin, self::$subplugin::UI_MINUTES);

        $this->assertTrue($mform->elementExists($uiactivityname));
        $this->assertTrue($mform->elementExists($uigroupname));
        $this->assertTrue(in_array($uidays, $uigroupelements));
        $this->assertTrue(in_array($uihours, $uigroupelements));
        $this->assertTrue(in_array($uiminutes, $uigroupelements));
    }

    /**
     * Test set default.
     */
    public function test_setdefault(): void {
        // The form renders only the elements its user may edit.
        self::setAdminUser();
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
        $addjson = phpunitutil::get_method($form, 'addjson');
        $addjson->invoke($form, notificationplugin::TYPE_CONDITION, self::$subplugin::NAME);
        $form->definition_after_data();

        $mform = phpunitutil::get_property($form, '_form');
        $jsoncondition = $mform->getElementValue(editrule_form::FORM_JSON_CONDITION);
        $arraycondition = array_keys(json_decode($jsoncondition, true));
        $id = $arraycondition[0];// Temp value.
        self::$subplugin->set_id($id);

        $method = phpunitutil::get_method(self::$subplugin, 'get_name_ui');
        $uigroupname = $method->invoke(self::$subplugin, self::$subplugin->get_subtype());
        $defaulttime = [];
        foreach ($mform->getElement($uigroupname)->getElements() as $element) {
            $defaulttime[$element->getName()] = $element->getValue();
        }

        $uidays = $method->invoke(self::$subplugin, self::$subplugin::UI_DAYS);
        $uihours = $method->invoke(self::$subplugin, self::$subplugin::UI_HOURS);
        $uiminutes = $method->invoke(self::$subplugin, self::$subplugin::UI_MINUTES);

        $this->assertTrue(isset($defaulttime[$uidays]) && $defaulttime[$uidays] == self::$subplugin::UI_DAYS_DEFAULT_VALUE);
        $this->assertTrue(isset($defaulttime[$uihours]) && $defaulttime[$uihours] == self::$subplugin::UI_HOURS_DEFAULT_VALUE);
        $this->assertTrue(
            isset($defaulttime[$uiminutes]) && $defaulttime[$uiminutes] == self::$subplugin::UI_MINUTES_DEFAULT_VALUE
        );
    }

    /**
     * Test convert parameters.
     */
    public function test_convertparameters(): void {
        $id = self::$subplugin->get_id();
        $params = [
                $id . "_calendareventto_days" => "1",
                $id . "_calendareventto_hours" => "0",
                $id . "_calendareventto_minutes" => "1",
                $id . "_calendareventto_cmid" => "7",
        ];
        $expected = '{"time":86460,"cmid":7}';
        $method = phpunitutil::get_method(self::$subplugin, 'convert_parameters');
        $result = $method->invoke(self::$subplugin, $params);
        $this->assertSame($expected, $result);
    }

    /**
     * Test validation.
     */
    public function test_validation(): void {
        self::setUser(2);// Admin.
        $event = self::getDataGenerator()->create_event([
                'eventtype' => 'course',
                'courseid' => self::$coursetest->id,
        ]);

        $objparameters = new \stdClass();
        $objparameters->cmid = $event->id;

        self::$subplugin->set_parameters(json_encode($objparameters));
        $this->assertTrue(self::$subplugin->validation(self::$coursetest->id));
    }

    /**
     * The condition names only a course event of its own course: an event of another course, a user event, or a group
     * event of the same course is refused by validation, never listed, and answers false at run time; the course's
     * own event is the control. A course event's name is listed through format_string(): its markup is not kept.
     */
    public function test_event_is_scoped_to_the_course(): void {
        self::setUser(2);
        $other = self::getDataGenerator()->create_course();
        $foreign = self::getDataGenerator()->create_event([
            'eventtype' => 'course',
            'courseid' => $other->id,
            'name' => 'Foreign <b>event</b>',
            'timestart' => self::COURSE_DATESTART,
        ]);
        $userevent = self::getDataGenerator()->create_event(['eventtype' => 'user', 'userid' => 2, 'timestart' => time()]);
        $group = self::getDataGenerator()->create_group(['courseid' => self::$coursetest->id]);
        $groupevent = self::getDataGenerator()->create_event([
            'eventtype' => 'group',
            'groupid' => $group->id,
            'courseid' => self::$coursetest->id,
            'timestart' => self::COURSE_DATESTART,
        ]);
        // The group event is in the condition's own course: only its type tells it from a course event.
        $this->assertEquals(self::$coursetest->id, $groupevent->courseid);
        $this->assertSame('group', $groupevent->eventtype);
        $marked = self::getDataGenerator()->create_event([
            'eventtype' => 'course',
            'courseid' => self::$coursetest->id,
            'name' => 'Own <b>marked</b> event',
            'timestart' => self::COURSE_DATESTART,
        ]);
        $own = self::$caledarevent;
        $field = notificationplugin::UI_ACTIVITY;

        $cases = [$foreign->id => false, $userevent->id => false, $groupevent->id => false, 99999999 => false, $own->id => true];
        foreach ($cases as $id => $valid) {
            self::$subplugin->set_parameters(json_encode([$field => $id]));
            $this->assertSame($valid, self::$subplugin->validation(self::$coursetest->id), "validation of event {$id}");

            self::$context->set_params(json_encode([
                $field => $id,
                notificationplugin::UI_TIME => 0,
            ]));
            self::$context->set_timeaccess(self::COURSE_DATESTART + DAYSECS);
            self::$context->set_complementary(false);
            if (!$valid) {
                $this->assertFalse(self::$subplugin->evaluate(self::$context), "evaluate of event {$id}");
                $this->assertNull(self::$subplugin->estimate_next_time(self::$context), "estimate of event {$id}");
            }
        }
        self::$context->set_params(json_encode([
            $field => $own->id,
            notificationplugin::UI_TIME => 0,
        ]));
        self::$context->set_timeaccess(self::COURSE_DATESTART - DAYSECS);
        $this->assertNotNull(self::$subplugin->estimate_next_time(self::$context));

        $form = new editrule_form(new \moodle_url('/'), [
            'rule' => self::$rule->to_record(),
            'timesfired' => rule::MINIMUM_EXECUTION,
            'courseid' => self::$coursetest->id,
            'getaction' => 'add',
        ]);
        $form->definition();
        $form->definition_after_data();
        $mform = phpunitutil::get_property($form, '_form');
        self::$subplugin->get_ui($mform, self::$coursetest->id, notificationplugin::TYPE_CONDITION);
        $method = phpunitutil::get_method(self::$subplugin, 'get_name_ui');
        $options = phpunitutil::get_property($mform->getElement($method->invoke(self::$subplugin, $field)), '_options');
        $values = array_map(fn($o) => (int) $o['attr']['value'], $options);
        $this->assertContains((int) $own->id, $values);
        $this->assertNotContains((int) $foreign->id, $values);
        $this->assertNotContains((int) $userevent->id, $values);
        $this->assertNotContains((int) $groupevent->id, $values);
        $this->assertContains((int) $marked->id, $values);
        $texts = implode('', array_column($options, 'text'));
        $this->assertStringNotContainsString('<b>', $texts);
        $this->assertStringContainsString('Own marked event', $texts);
    }

    /**
     * A course event hidden from the calendar (visible 0) is not offered and is refused by validation; the visible
     * course event of the same course is the control.
     */
    public function test_hidden_course_event_is_not_offered(): void {
        global $DB;

        self::setUser(2);
        $hidden = self::getDataGenerator()->create_event([
            'eventtype' => 'course',
            'courseid' => self::$coursetest->id,
            'timestart' => self::COURSE_DATESTART,
        ]);
        $DB->set_field('event', 'visible', 0, ['id' => $hidden->id]);
        $own = self::$caledarevent;
        $this->assertEquals(1, $DB->get_field('event', 'visible', ['id' => $own->id]));
        $field = notificationplugin::UI_ACTIVITY;

        self::$subplugin->set_parameters(json_encode([$field => $hidden->id]));
        $this->assertFalse(self::$subplugin->validation(self::$coursetest->id));
        self::$subplugin->set_parameters(json_encode([$field => $own->id]));
        $this->assertTrue(self::$subplugin->validation(self::$coursetest->id));

        $form = new editrule_form(new \moodle_url('/'), [
            'rule' => self::$rule->to_record(),
            'timesfired' => rule::MINIMUM_EXECUTION,
            'courseid' => self::$coursetest->id,
            'getaction' => 'add',
        ]);
        $form->definition();
        $form->definition_after_data();
        $mform = phpunitutil::get_property($form, '_form');
        self::$subplugin->get_ui($mform, self::$coursetest->id, notificationplugin::TYPE_CONDITION);
        $method = phpunitutil::get_method(self::$subplugin, 'get_name_ui');
        $options = phpunitutil::get_property($mform->getElement($method->invoke(self::$subplugin, $field)), '_options');
        $values = array_map(fn($o) => (int) $o['attr']['value'], $options);
        $this->assertContains((int) $own->id, $values);
        $this->assertNotContains((int) $hidden->id, $values);
    }

    /**
     * Hiding a course event after the rule was saved does not change what the saved rule evaluates (a condition
     * used as an exception would otherwise turn false and let the rule fire); choosing the hidden event is still refused.
     */
    public function test_hidden_saved_event_still_evaluates(): void {
        global $DB;

        self::$context->set_params(json_encode(['time' => 864000, 'cmid' => self::$caledarevent->id]));
        self::$context->set_timeaccess(1703494800);
        self::$context->set_complementary(notificationplugin::COMPLEMENTARY_CONDITION);
        self::$subplugin->set_id(self::CONDITIONID);

        // Control: the visible event evaluates true.
        $this->assertTrue(self::$subplugin->evaluate(self::$context));

        $DB->set_field('event', 'visible', 0, ['id' => self::$caledarevent->id]);
        $this->assertTrue(self::$subplugin->evaluate(self::$context));

        // Choosing it anew is still refused.
        self::$subplugin->set_parameters(json_encode([notificationplugin::UI_ACTIVITY => self::$caledarevent->id]));
        $this->assertFalse(self::$subplugin->validation(self::$coursetest->id));
    }
}
