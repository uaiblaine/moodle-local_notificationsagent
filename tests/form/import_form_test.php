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
 * Tests for import_form.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Proyecto UNIMOODLE
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\form;

use local_notificationsagent\helper\test\phpunitutil;
use local_notificationsagent\rule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests for import_form.
 */
#[CoversClass(\local_notificationsagent\form\import_form::class)]
#[CoversClass(\local_notificationsagent\rule::class)]
#[Group('notificationsagent')]
final class import_form_test extends \advanced_testcase {
    /**
     * Apply the same sanitisation step used during rule import.
     *
     * @param array $data Import payload
     */
    private function sanitise_import_data(array &$data): void {
        $form = new import_form();
        $method = phpunitutil::get_method($form, 'sanitise_import_data');
        $method->invokeArgs($form, [&$data]);
    }

    /**
     * Build an availability JSON payload with a completion condition.
     *
     * @param int $cmid Course module id
     * @return string
     */
    private function get_completion_availability_json(int $cmid): string {
        return '{"op":"&","c":[{"op":"&","c":[{"type":"completion","cm":' . $cmid . ',"e":1}]},'
            . '{"op":"!|","c":[]}],"showc":[true,true],"errors":["availability:error_list_nochildren"]}';
    }

    /**
     * Serialised JSON fields must not be passed through format_text.
     */
    public function test_sanitise_import_data_preserves_serialised_json_fields(): void {
        $this->resetAfterTest();

        $availabilityjson = $this->get_completion_availability_json(76);

        $data = [
            'title' => '<strong>Imported rule</strong>',
            editrule_form::FORM_JSON_AC => $availabilityjson,
            editrule_form::FORM_JSON_CONDITION => '[]',
            editrule_form::FORM_JSON_EXCEPTION => '[]',
            editrule_form::FORM_JSON_ACTION => '{"1":{"pluginname":"messageagent","action":"insert"}}',
            'runtime_group' => [
                'runtime_days' => '1',
            ],
        ];

        $this->sanitise_import_data($data);

        $this->assertSame($availabilityjson, $data[editrule_form::FORM_JSON_AC]);
        $this->assertSame('[]', $data[editrule_form::FORM_JSON_CONDITION]);
        $this->assertSame('[]', $data[editrule_form::FORM_JSON_EXCEPTION]);
        $this->assertSame(
            '{"1":{"pluginname":"messageagent","action":"insert"}}',
            $data[editrule_form::FORM_JSON_ACTION]
        );
        $this->assertIsObject(json_decode($data[editrule_form::FORM_JSON_AC]));
    }

    /**
     * Imported scalars are cleaned to the type the form declares and never decoded: a tag is stripped, an
     * entity stays an entity, so a value held as text cannot become markup at a later sink.
     */
    public function test_sanitise_import_data_cleans_by_type_without_decoding(): void {
        $this->resetAfterTest();

        $availabilityjson = $this->get_completion_availability_json(76);
        $data = [
            'title' => '<strong>Imported rule</strong>',
            '1045_bootstrapnotifications_message' => '{Course_Url}',
            '1_messageagent_title' => '&lt;img src=x onerror=alert(1)&gt;',
            '2_messageagent_title' => '<img src=x onerror=alert(1)>Plain',
            '1_messageagent_message' => [
                'text' => '<script>alert(1)</script>One&lt;!-- pagebreak --&gt;Two',
                'format' => (string) FORMAT_HTML,
            ],
            editrule_form::FORM_JSON_AC => $availabilityjson,
            editrule_form::FORM_JSON_CONDITION => '[]',
            editrule_form::FORM_JSON_EXCEPTION => '[]',
            editrule_form::FORM_JSON_ACTION => '{"1045":{"pluginname":"bootstrapnotifications","action":"insert"}}',
            'runtime_group' => ['runtime_days' => '1abc', 'runtime_hours' => '0', 'runtime_minutes' => '0'],
        ];

        $this->sanitise_import_data($data);

        $this->assertSame('Imported rule', $data['title']);
        $this->assertSame('{Course_Url}', $data['1045_bootstrapnotifications_message']);
        $this->assertSame('&lt;img src=x onerror=alert(1)&gt;', $data['1_messageagent_title']);
        $this->assertSame('Plain', $data['2_messageagent_title']);
        $this->assertStringNotContainsString('<script', $data['1_messageagent_message']['text']);
        $this->assertStringContainsString('One&lt;!-- pagebreak --&gt;Two', $data['1_messageagent_message']['text']);
        $this->assertSame('1', $data['runtime_group']['runtime_days']);
        $this->assertSame($availabilityjson, $data[editrule_form::FORM_JSON_AC]);
    }

    /**
     * The importing door end to end: a title that is an escaped tag is stored as the escaped text (the
     * form's own PARAM_TEXT path stores the same), and the escaped page break still splits the message.
     */
    public function test_import_rule_stores_text_and_keeps_the_pagebreak_separator(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        $quiz = $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_instance(['course' => $course->id]);

        $payload = static fn(string $title, string $text): array => [
            'title' => 'Imported',
            'type' => (string) rule::RULE_TYPE,
            'timesfired' => '1',
            'runtime_group' => ['runtime_days' => '1', 'runtime_hours' => '0', 'runtime_minutes' => '0'],
            editrule_form::FORM_JSON_AC => '{"op":"&","c":[{"op":"&","c":[{"type":"completion","cm":' . $quiz->cmid
                . ',"e":1}]},{"op":"!|","c":[]}],"showc":[true,true],"errors":["availability:error_list_nochildren"]}',
            editrule_form::FORM_JSON_CONDITION => '[]',
            editrule_form::FORM_JSON_EXCEPTION => '[]',
            '1_messageagent_title' => $title,
            '1_messageagent_message' => ['text' => $text, 'format' => FORMAT_HTML],
            editrule_form::FORM_JSON_ACTION => json_encode([
                '1' => ['pluginname' => 'messageagent', 'action' => editrule_form::FORM_JSON_ACTION_INSERT],
            ]),
        ];

        $rule = import_form::import_rule(
            $payload('&lt;img src=x onerror=alert(1)&gt;', 'One&lt;!-- pagebreak --&gt;Two'),
            (int) $course->id
        );
        $actions = rule::create_instance($rule->get_id())->get_actions();
        $parameters = (string) reset($actions)->get_parameters();
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $parameters);
        $this->assertStringNotContainsString('<img', $parameters);
        $decoded = json_decode($parameters, true);
        $message = $decoded['message']['text'] ?? $decoded['message'];
        $parts = preg_split('/{' . rule::SEPARATOR . '}|&lt;!-- pagebreak --&gt;/', $message);
        $this->assertCount(2, $parts);

        // Control: the raw tag of the same title is stripped, not stored.
        $control = import_form::import_rule($payload('<img src=x onerror=alert(1)>Hello', 'x'), (int) $course->id);
        $actions = rule::create_instance($control->get_id())->get_actions();
        $controlparameters = (string) reset($actions)->get_parameters();
        $this->assertStringNotContainsString('<img', $controlparameters);
        $this->assertStringContainsString('Hello', $controlparameters);
    }

    /**
     * Import sanitisation followed by save_form must persist AC parameters intact.
     */
    public function test_import_payload_save_form_persists_rule_with_intact_ac_parameters(): void {
        global $USER;

        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);

        $quiz = $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id,
            'name' => 'Import quiz',
        ]);

        $availabilityjson = $this->get_completion_availability_json($quiz->cmid);
        $data = [
            'title' => 'Imported rule test',
            'type' => (string) rule::RULE_TYPE,
            'timesfired' => '1',
            'runtime_group' => [
                'runtime_days' => '1',
                'runtime_hours' => '0',
                'runtime_minutes' => '0',
            ],
            editrule_form::FORM_JSON_AC => $availabilityjson,
            editrule_form::FORM_JSON_CONDITION => '[]',
            editrule_form::FORM_JSON_EXCEPTION => '[]',
            '1_messageagent_title' => 'Hello',
            '1_messageagent_message' => [
                'text' => 'World',
                'format' => FORMAT_HTML,
            ],
            editrule_form::FORM_JSON_ACTION => json_encode([
                '1' => [
                    'pluginname' => 'messageagent',
                    'action' => editrule_form::FORM_JSON_ACTION_INSERT,
                ],
            ]),
        ];

        $this->sanitise_import_data($data);

        $form = new import_form();
        $importdata = $form->array_to_object($data, 0);
        $importdata->courseid = $course->id;

        $rule = new rule();
        $rule->save_form($importdata);

        $instance = rule::create_instance($rule->get_id());

        $this->assertSame('Imported rule test', $instance->get_name());
        $this->assertNotNull($instance->get_ac());
        $this->assertSame($availabilityjson, $instance->get_ac()->get_parameters());
        $this->assertTrue($instance->validation($course->id));
        $this->assertCount(1, $instance->get_actions());
    }

    /**
     * A teacher whose enrolment is suspended holds the import capability and is refused by the form's access check;
     * reactivating the enrolment is the control.
     */
    public function test_check_access_refuses_a_suspended_teacher(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        $context = \context_course::instance($course->id);
        $form = new import_form(null, null, 'post', '', [], true, ['courseid' => $course->id], true);
        $check = phpunitutil::get_method($form, 'check_access_for_dynamic_submission');

        $check->invoke($form);

        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $teacher->id]);
        // A fresh session user: is_enrolled() memoises on $USER.
        $this->setUser($teacher);
        $this->assertTrue(has_capability('local/notificationsagent:importrule', $context));
        try {
            $check->invoke($form);
            $this->fail('A suspended teacher must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('importrulemissingcapability', $e->errorcode);
        }

        $DB->set_field('user_enrolments', 'status', ENROL_USER_ACTIVE, ['userid' => $teacher->id]);
        $this->setUser($teacher);
        $check->invoke($form);
    }
}
