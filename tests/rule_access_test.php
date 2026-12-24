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
 * Refusals of the rule doors, each beside the accepted call it must not hide.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent;

use context_course;
use context_coursecat;
use context_system;
use core_external\external_api;
use core_reportbuilder\local\helpers\user_filter_manager;
use core_reportbuilder\system_report_factory;
use core_reportbuilder\table\system_report_table;
use local_notificationsagent\form\editrule_form;
use local_notificationsagent\form\import_form;
use local_notificationsagent\reportbuilder\local\systemreports\rules;
use notificationsaction_forummessage\forummessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Every door that takes a rule id, a rule element or a target asks the rule's own decision.
 *
 * The actors hold the door's capability and not the effect: a student of the rule's course (who
 * holds deleterule, updaterulestatus and checkrulecontext by default), a teacher of another
 * course, a non-editing teacher who may import but not add a message action.
 */
#[CoversClass(rule::class)]
#[CoversClass(helper\rule_assignment::class)]
#[CoversClass(form\import_form::class)]
#[CoversClass(notificationactionplugin::class)]
#[CoversClass(notificationsagent::class)]
#[CoversClass(local\rule_eraser::class)]
#[Group('notificationsagent')]
final class rule_access_test extends \advanced_testcase {
    /** @var \stdClass Course A, the rules' course. */
    private \stdClass $coursea;

    /** @var \stdClass Course B, another course. */
    private \stdClass $courseb;

    /** @var \stdClass Editing teacher of course A, owner of the rules. */
    private \stdClass $teacher;

    /** @var \stdClass Student of course A. */
    private \stdClass $student;

    /** @var \stdClass Editing teacher of course B only. */
    private \stdClass $teacherb;

    /** @var \stdClass Non-editing teacher of course A. */
    private \stdClass $assistant;

    /**
     * Two courses and their people.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $this->coursea = $generator->create_course();
        $this->courseb = $generator->create_course();
        $this->teacher = $generator->create_and_enrol($this->coursea, 'editingteacher');
        $this->student = $generator->create_and_enrol($this->coursea, 'student');
        $this->teacherb = $generator->create_and_enrol($this->courseb, 'editingteacher');
        $this->assistant = $generator->create_and_enrol($this->coursea, 'teacher');
    }

    /**
     * Creates a rule as the current user, as the editor's save does.
     *
     * @param int $courseid Course of the rule.
     * @param int $type rule::RULE_TYPE or rule::TEMPLATE_TYPE.
     * @param string $title Rule title.
     * @return int Rule id.
     */
    private function create_rule(int $courseid, int $type = rule::RULE_TYPE, string $title = 'Rule'): int {
        $rule = new rule();

        return (int) $rule->create((object) [
            'title' => $title,
            'type' => $type,
            'courseid' => $courseid,
            'timesfired' => 1,
            'runtime_group' => ['runtime_days' => 1, 'runtime_hours' => 0, 'runtime_minutes' => 0],
        ]);
    }

    /**
     * Calls one of the plugin's web services as the current user, as the AJAX door does.
     *
     * @param string $name Function name without the component prefix.
     * @param array $args Arguments.
     * @return array The response: error, exception, data.
     */
    private function call(string $name, array $args): array {
        $_POST['sesskey'] = sesskey();

        return external_api::call_external_function('local_notificationsagent_' . $name, $args);
    }

    /**
     * The warning code of a web service answer, or null when it has none.
     *
     * @param array $response Response of {@see self::call()}.
     * @return string|null
     */
    private function warning(array $response): ?string {
        $this->assertFalse($response['error'], json_encode($response['exception'] ?? null));

        return $response['data']['warnings'][0]['warningcode'] ?? null;
    }

    /**
     * Runs an entry script of the plugin in this process, with its request parameters.
     *
     * @param string $script File name under the plugin root.
     * @param array $params Request parameters.
     * @return string What the script printed.
     */
    private function run_script(string $script, array $params): string {
        // The scripts read these as their top-level globals.
        global $CFG, $DB, $PAGE, $OUTPUT, $COURSE, $USER, $SITE, $SESSION;

        $_GET = $params;
        $_POST = isset($params['sesskey']) ? ['sesskey' => $params['sesskey']] : [];
        $PAGE = new \moodle_page();
        $OUTPUT = new \bootstrap_renderer();
        // The test runner has printed already, so a script's header() calls warn here and only here.
        $previous = set_error_handler(static function (int $errno, string $errstr, ...$rest) use (&$previous): bool {
            if (str_starts_with($errstr, 'Cannot modify header information')) {
                return true;
            }
            return $previous ? (bool) $previous($errno, $errstr, ...$rest) : false;
        });
        ob_start();
        try {
            require($CFG->dirroot . '/local/notificationsagent/' . $script);
        } finally {
            $output = ob_get_clean();
            restore_error_handler();
            $_GET = [];
            $_POST = [];
        }

        return (string) $output;
    }

    /**
     * Runs an entry script and returns the error code it stopped with.
     *
     * @param string $script File name under the plugin root.
     * @param array $params Request parameters.
     * @return string|null The moodle_exception error code, null when the script ended normally.
     */
    private function script_error(string $script, array $params): ?string {
        try {
            $this->run_script($script, $params);
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }

        return null;
    }

    /**
     * An import payload with one action and an availability condition on a quiz of course A.
     *
     * @param array $action Action entry fields, keyed by the subplugin's form element names.
     * @param array $json The action map.
     * @return array
     */
    private function import_payload(array $action, array $json): array {
        $quiz = $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $this->coursea->id,
        ]);
        $availability = '{"op":"&","c":[{"op":"&","c":[{"type":"completion","cm":' . $quiz->cmid . ',"e":1}]},'
            . '{"op":"!|","c":[]}],"showc":[true,true],"errors":["availability:error_list_nochildren"]}';

        return [
            'title' => 'Imported',
            'type' => (string) rule::RULE_TYPE,
            'timesfired' => '1',
            'runtime_group' => ['runtime_days' => '1', 'runtime_hours' => '0', 'runtime_minutes' => '0'],
            editrule_form::FORM_JSON_AC => $availability,
            editrule_form::FORM_JSON_CONDITION => '[]',
            editrule_form::FORM_JSON_EXCEPTION => '[]',
            editrule_form::FORM_JSON_ACTION => json_encode($json),
        ] + $action;
    }

    /**
     * Imports a payload into a course and returns the error code, null when it was saved.
     *
     * @param array $data Payload.
     * @param int $courseid Course.
     * @return string|null
     */
    private function import_error(array $data, int $courseid): ?string {
        try {
            import_form::import_rule($data, $courseid);
        } catch (\Throwable $e) {
            // A refusal of the plugin names its code; any other failure names its class, so an assertion fails on it.
            return $e instanceof \moodle_exception ? $e->errorcode : get_class($e);
        }

        return null;
    }

    /**
     * The delete_rule service refuses a student of the course who holds deleterule, and a missing rule alike;
     * the owner's delete leaves no row that names the rule.
     */
    public function test_delete_rule_refuses_non_owner_and_missing_rule_alike(): void {
        global $DB;

        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id);
        $children = $this->create_rule_children($ruleid, (int) $this->coursea->id);

        $this->setUser($this->student);
        $this->assertTrue(has_capability('local/notificationsagent:deleterule', context_course::instance($this->coursea->id)));
        $refused = $this->call('delete_rule', ['ruleid' => $ruleid]);
        $this->assertSame('nopermissions', $this->warning($refused));
        $this->assertEquals(0, $DB->get_field('notificationsagent_rule', 'deleted', ['id' => $ruleid]));
        $this->assertSame(array_fill_keys(array_keys($children), 1), $this->count_rule_children($children));

        $missing = $this->call('delete_rule', ['ruleid' => $ruleid + 1000]);
        $this->assertSame('nopermissions', $this->warning($missing));
        $this->assertSame($refused['data']['warnings'][0]['message'], $missing['data']['warnings'][0]['message']);

        $this->setUser($this->teacher);
        $this->assertNull($this->warning($this->call('delete_rule', ['ruleid' => $ruleid])));
        $this->assertFalse($DB->record_exists('notificationsagent_rule', ['id' => $ruleid]));
        $this->assertSame(array_fill_keys(array_keys($children), 0), $this->count_rule_children($children));
    }

    /**
     * Course deletion drops the course's assignment of every rule type; a rule left with none is erased.
     */
    public function test_delete_all_by_course_detaches_every_rule_type(): void {
        global $DB;

        $this->setUser($this->teacher);
        $courserule = $this->create_rule((int) $this->coursea->id);
        $children = $this->create_rule_children($courserule, (int) $this->coursea->id);
        $this->setAdminUser();
        $template = $this->create_rule(SITEID, rule::TEMPLATE_TYPE);
        $DB->insert_record('notificationsagent_context', [
            'ruleid' => $template,
            'contextid' => CONTEXT_COURSE,
            'objectid' => $this->coursea->id,
        ]);
        $DB->insert_record('notificationsagent_context', [
            'ruleid' => $template,
            'contextid' => CONTEXT_COURSE,
            'objectid' => $this->courseb->id,
        ]);

        notificationsagent::delete_all_by_course((int) $this->coursea->id);

        $this->assertFalse($DB->record_exists('notificationsagent_rule', ['id' => $courserule]));
        $this->assertSame(array_fill_keys(array_keys($children), 0), $this->count_rule_children($children));
        $this->assertTrue($DB->record_exists('notificationsagent_rule', ['id' => $template]));
        $this->assertFalse($DB->record_exists(
            'notificationsagent_context',
            ['ruleid' => $template, 'contextid' => CONTEXT_COURSE, 'objectid' => $this->coursea->id]
        ));
        $this->assertTrue($DB->record_exists(
            'notificationsagent_context',
            ['ruleid' => $template, 'contextid' => CONTEXT_COURSE, 'objectid' => $this->courseb->id]
        ));
        $this->assertTrue($DB->record_exists(
            'notificationsagent_context',
            ['ruleid' => $template, 'contextid' => CONTEXT_COURSE, 'objectid' => SITEID]
        ));
    }

    /**
     * One row of each table that names a rule, beside its own assignment row.
     *
     * @param int $ruleid Rule id.
     * @param int $courseid Course id.
     * @return array Table name => [field, value] the row is found by.
     */
    private function create_rule_children(int $ruleid, int $courseid): array {
        global $DB;

        $userid = (int) $this->student->id;
        $conditionid = $DB->insert_record('notificationsagent_condition', [
            'ruleid' => $ruleid,
            'courseid' => $courseid,
            'type' => 'condition',
            'pluginname' => 'sessionstart',
            'parameters' => '{"time":86400}',
            'cmid' => 0,
        ]);
        $actionid = $DB->insert_record('notificationsagent_action', [
            'ruleid' => $ruleid,
            'pluginname' => 'messageagent',
            'type' => 'action',
            'parameters' => '{"title":"T","message":"M"}',
        ]);
        $DB->insert_record('notificationsagent_triggers', [
            'ruleid' => $ruleid,
            'conditionid' => $conditionid,
            'courseid' => $courseid,
            'userid' => $userid,
            'startdate' => 1700000000,
        ]);
        $DB->insert_record('notificationsagent_launched', [
            'ruleid' => $ruleid,
            'courseid' => $courseid,
            'userid' => $userid,
            'timesfired' => 1,
            'timecreated' => 1700000000,
            'timemodified' => 1700000000,
        ]);
        $DB->insert_record('notificationsagent_report', [
            'ruleid' => $ruleid,
            'userid' => $userid,
            'courseid' => $courseid,
            'actionid' => $actionid,
            'actiondetail' => '{}',
            'timestamp' => 1700000000,
        ]);
        $DB->insert_record('notificationsagent_cache', [
            'conditionid' => $conditionid,
            'pluginname' => 'sessionstart',
            'courseid' => $courseid,
            'userid' => $userid,
            'startdate' => 1700000000,
        ]);

        return [
            'notificationsagent_condition' => ['ruleid', $ruleid],
            'notificationsagent_action' => ['ruleid', $ruleid],
            'notificationsagent_context' => ['ruleid', $ruleid],
            'notificationsagent_triggers' => ['ruleid', $ruleid],
            'notificationsagent_launched' => ['ruleid', $ruleid],
            'notificationsagent_report' => ['ruleid', $ruleid],
            'notificationsagent_cache' => ['conditionid', $conditionid],
        ];
    }

    /**
     * How many rows of each table still name a rule.
     *
     * @param array $children What {@see self::create_rule_children()} returned.
     * @return array Table name => count.
     */
    private function count_rule_children(array $children): array {
        global $DB;

        $counts = [];
        foreach ($children as $table => [$field, $value]) {
            $counts[$table] = $DB->count_records($table, [$field => $value]);
        }

        return $counts;
    }

    /**
     * The update_rule_status service refuses a student of the course; the owner pauses the rule.
     */
    public function test_update_rule_status_refuses_non_owner(): void {
        global $DB;

        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id);
        $DB->set_field('notificationsagent_rule', 'status', rule::RESUME_RULE, ['id' => $ruleid]);

        $this->setUser($this->student);
        $args = ['ruleid' => $ruleid, 'status' => true];
        $this->assertSame('nopermissions', $this->warning($this->call('update_rule_status', $args)));
        $this->assertEquals(rule::RESUME_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $ruleid]));

        $this->setUser($this->teacher);
        $this->assertNull($this->warning($this->call('update_rule_status', $args)));
        $this->assertEquals(rule::PAUSE_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $ruleid]));
    }

    /**
     * Imports a valid rule into course A as the teacher (a message action and an availability tree on a quiz
     * of course A), pauses it and returns its id.
     *
     * @return int Rule id.
     */
    private function create_paused_valid_rule(): int {
        global $DB;

        $this->setUser($this->teacher);
        $rule = import_form::import_rule($this->import_payload(
            [
                '1_messageagent_title' => 'Hello',
                '1_messageagent_message' => ['text' => 'World', 'format' => FORMAT_HTML],
            ],
            ['1' => ['pluginname' => 'messageagent', 'action' => editrule_form::FORM_JSON_ACTION_INSERT]]
        ), (int) $this->coursea->id);
        $DB->set_field('notificationsagent_rule', 'status', rule::PAUSE_RULE, ['id' => $rule->get_id()]);

        return (int) $rule->get_id();
    }

    /**
     * Resumes a rule through the update_rule_status service and returns the warning code, null when accepted.
     *
     * @param int $ruleid Rule id.
     * @return string|null
     */
    private function resume(int $ruleid): ?string {
        return $this->warning($this->call('update_rule_status', ['ruleid' => $ruleid, 'status' => false]));
    }

    /**
     * Resuming a rule runs the element checks of a save: a disabled subplugin, a subplugin capability the
     * owner lost and an element naming an item of another course (a restore's unresolved rule) are refused,
     * the rule staying paused; pausing it stays free; the same rule made valid again resumes.
     */
    public function test_update_rule_status_refuses_to_resume_a_rule_failing_the_element_checks(): void {
        global $DB;

        $ruleid = $this->create_paused_valid_rule();
        $paused = ['id' => $ruleid, 'status' => rule::PAUSE_RULE];
        $contexta = context_course::instance($this->coursea->id);

        // A subplugin the administrator disabled.
        \local_notificationsagent\plugininfo\notificationsaction::enable_plugin('messageagent', 0);
        $this->assertTrue(has_capability('local/notificationsagent:updaterulestatus', $contexta));
        $this->assertSame('invalidruleelement', $this->resume($ruleid));
        $this->assertTrue($DB->record_exists('notificationsagent_rule', $paused));
        \local_notificationsagent\plugininfo\notificationsaction::enable_plugin('messageagent', 1);

        // A subplugin capability the owner no longer holds.
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('notificationsaction/messageagent:messageagent', CAP_PROHIBIT, $roleid, $contexta->id);
        $this->assertSame('invalidruleelement', $this->resume($ruleid));
        $this->assertTrue($DB->record_exists('notificationsagent_rule', $paused));
        unassign_capability('notificationsaction/messageagent:messageagent', $roleid, $contexta->id);

        // An availability tree naming a quiz of another course, as a restore leaves a rule it could not resolve.
        $ac = $DB->get_record('notificationsagent_condition', ['ruleid' => $ruleid, 'pluginname' => 'ac'], '*', MUST_EXIST);
        $foreign = $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $this->courseb->id,
        ]);
        $own = json_decode($ac->parameters, true)['c'][0]['c'][0]['cm'];
        $DB->set_field('notificationsagent_condition', 'parameters', str_replace(
            '"cm":' . $own,
            '"cm":' . $foreign->cmid,
            $ac->parameters
        ), ['id' => $ac->id]);
        $this->assertSame('invalidruleelement', $this->resume($ruleid));
        $this->assertTrue($DB->record_exists('notificationsagent_rule', $paused));

        // Pausing asks no element check.
        $DB->set_field('notificationsagent_rule', 'status', rule::RESUME_RULE, ['id' => $ruleid]);
        $this->assertNull($this->warning($this->call('update_rule_status', ['ruleid' => $ruleid, 'status' => true])));
        $this->assertTrue($DB->record_exists('notificationsagent_rule', $paused));

        // Control: with its own quiz again, the rule resumes.
        $DB->set_field('notificationsagent_condition', 'parameters', $ac->parameters, ['id' => $ac->id]);
        $this->assertNull($this->resume($ruleid));
        $this->assertTrue($DB->record_exists('notificationsagent_rule', ['id' => $ruleid, 'status' => rule::RESUME_RULE]));
    }

    /**
     * Resuming reads each stored element's type and flag as a save writes them: a condition row typed as an
     * action, or with a flag that is neither condition nor exception, is refused; the rows as written resume.
     */
    public function test_update_rule_status_refuses_to_resume_stored_elements_the_form_never_writes(): void {
        global $DB;

        $ruleid = $this->create_paused_valid_rule();
        $paused = ['id' => $ruleid, 'status' => rule::PAUSE_RULE];
        $ac = $DB->get_record('notificationsagent_condition', ['ruleid' => $ruleid, 'pluginname' => 'ac'], '*', MUST_EXIST);

        $DB->set_field('notificationsagent_condition', 'type', 'action', ['id' => $ac->id]);
        $this->assertSame('invalidruleelement', $this->resume($ruleid));
        $this->assertTrue($DB->record_exists('notificationsagent_rule', $paused));
        $DB->set_field('notificationsagent_condition', 'type', $ac->type, ['id' => $ac->id]);

        $DB->set_field('notificationsagent_condition', 'complementary', 7, ['id' => $ac->id]);
        $this->assertSame('invalidruleelement', $this->resume($ruleid));
        $this->assertTrue($DB->record_exists('notificationsagent_rule', $paused));
        $DB->set_field('notificationsagent_condition', 'complementary', $ac->complementary, ['id' => $ac->id]);

        // Control: the rows as the save wrote them.
        $this->assertNull($this->resume($ruleid));
        $this->assertTrue($DB->record_exists('notificationsagent_rule', ['id' => $ruleid, 'status' => rule::RESUME_RULE]));
    }

    /**
     * The update_rule_share service refuses a teacher of another course, who holds updateruleshare there.
     */
    public function test_update_rule_share_refuses_teacher_of_another_course(): void {
        global $DB;

        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id);
        $DB->set_field('notificationsagent_rule', 'shared', rule::UNSHARED_RULE, ['id' => $ruleid]);

        $this->setUser($this->teacherb);
        $this->assertTrue(has_capability('local/notificationsagent:updateruleshare', context_course::instance($this->courseb->id)));
        $response = $this->call('update_rule_share', ['ruleid' => $ruleid, 'status' => false]);
        $this->assertSame('nopermissions', $this->warning($response));
        $this->assertEquals(rule::UNSHARED_RULE, $DB->get_field('notificationsagent_rule', 'shared', ['id' => $ruleid]));

        $this->setUser($this->teacher);
        $this->assertNull($this->warning($this->call('update_rule_share', ['ruleid' => $ruleid, 'status' => false])));
        $this->assertEquals(rule::SHARED_RULE, $DB->get_field('notificationsagent_rule', 'shared', ['id' => $ruleid]));
    }

    /**
     * The share_rule_all and unshare_rule_all services review only a rule its owner offered, even for the administrator.
     */
    public function test_share_review_refuses_a_rule_not_offered(): void {
        global $DB;

        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id);
        $DB->set_field('notificationsagent_rule', 'shared', rule::UNSHARED_RULE, ['id' => $ruleid]);
        $count = $DB->count_records('notificationsagent_rule');

        $this->setAdminUser();
        $this->assertSame('nopermissions', $this->warning($this->call('share_rule_all', ['ruleid' => $ruleid])));
        $this->assertSame('nopermissions', $this->warning($this->call('unshare_rule_all', ['ruleid' => $ruleid])));
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));
        $this->assertEquals(rule::UNSHARED_RULE, $DB->get_field('notificationsagent_rule', 'shared', ['id' => $ruleid]));

        $DB->set_field('notificationsagent_rule', 'shared', rule::SHARED_RULE, ['id' => $ruleid]);
        $this->assertNull($this->warning($this->call('share_rule_all', ['ruleid' => $ruleid])));
        $this->assertSame($count + 1, $DB->count_records('notificationsagent_rule'));
        $this->assertNull($this->warning($this->call('unshare_rule_all', ['ruleid' => $ruleid])));
        $this->assertEquals(rule::UNSHARED_RULE, $DB->get_field('notificationsagent_rule', 'shared', ['id' => $ruleid]));
    }

    /**
     * The check_rule_context and get_rule_assigned_contexts services refuse a student reading a teacher's rule.
     */
    public function test_read_services_refuse_non_owner(): void {
        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id);

        $this->setUser($this->student);
        $this->assertSame('nopermissions', $this->warning($this->call('check_rule_context', ['ruleid' => $ruleid])));
        $this->assertSame('nopermissions', $this->warning($this->call('get_rule_assigned_contexts', ['ruleid' => $ruleid])));

        $this->setUser($this->teacher);
        $this->assertNull($this->warning($this->call('check_rule_context', ['ruleid' => $ruleid])));
        $this->setAdminUser();
        $this->assertNull($this->warning($this->call('get_rule_assigned_contexts', ['ruleid' => $ruleid])));
    }

    /**
     * With "disable_user_use" on, the owner who cannot manage the course's rules is refused.
     */
    public function test_disable_user_use_refuses_student_owner(): void {
        $this->setUser($this->student);
        $ruleid = $this->create_rule((int) $this->coursea->id);

        set_config('disable_user_use', 1, 'local_notificationsagent');
        $this->assertSame('nopermissions', $this->warning($this->call('check_rule_context', ['ruleid' => $ruleid])));
        $this->assertSame('nopermissions', $this->script_error('exportrule.php', [
            'ruleid' => $ruleid,
            'courseid' => $this->coursea->id,
        ]));

        set_config('disable_user_use', 0, 'local_notificationsagent');
        $this->assertNull($this->warning($this->call('check_rule_context', ['ruleid' => $ruleid])));
    }

    /**
     * Assigning a template asks assignrule in every category added, not only in the rule's course.
     */
    public function test_set_rule_assigned_contexts_asks_each_target(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $categorya = $generator->create_category();
        $categoryb = $generator->create_category();
        $delegate = $generator->create_user();
        $roleid = create_role('Template manager', 'templatemanager', '');
        assign_capability('local/notificationsagent:assignrule', CAP_ALLOW, $roleid, context_system::instance()->id);
        role_assign($roleid, $delegate->id, context_course::instance(SITEID)->id);
        role_assign($roleid, $delegate->id, context_coursecat::instance($categorya->id)->id);

        $this->setUser($delegate);
        $ruleid = $this->create_rule(SITEID, rule::TEMPLATE_TYPE);
        $this->assertTrue(has_capability('local/notificationsagent:assignrule', context_course::instance(SITEID)));

        $args = ['ruleid' => $ruleid, 'categories' => [$categoryb->id], 'courses' => [], 'forced' => 0];
        $this->assertSame('nopermissions', $this->warning($this->call('set_rule_assigned_contexts', $args)));
        $categoryrow = ['ruleid' => $ruleid, 'contextid' => CONTEXT_COURSECAT];
        $this->assertFalse($DB->record_exists('notificationsagent_context', $categoryrow));

        $args['categories'] = [$categorya->id];
        $this->assertNull($this->warning($this->call('set_rule_assigned_contexts', $args)));
        $this->assertTrue($DB->record_exists(
            'notificationsagent_context',
            ['ruleid' => $ruleid, 'contextid' => CONTEXT_COURSECAT, 'objectid' => $categorya->id]
        ));
    }

    /**
     * The manage_sessions service writes only its own preference, and only for a course rule manager.
     */
    public function test_manage_sessions_writes_only_its_preference(): void {
        $this->setUser($this->teacher);

        $response = $this->call('manage_sessions', [
            'sessionname' => 'auth_forcepasswordchange',
            'orderid' => 3,
            'courseid' => $this->coursea->id,
        ]);
        $this->assertTrue($response['error']);
        $this->assertNull(get_user_preferences('auth_forcepasswordchange', null, $this->teacher->id));
        $this->assertNull(get_user_preferences('orderid', null, $this->teacher->id));

        $response = $this->call('manage_sessions', ['sessionname' => 'orderid', 'orderid' => 3, 'courseid' => $this->coursea->id]);
        $this->assertFalse($response['error']);
        $this->assertEquals(3, get_user_preferences('orderid', null, $this->teacher->id));
    }

    /**
     * The exportrule.php page reads a rule in its own course only; a missing rule reads like a forbidden one.
     */
    public function test_exportrule_binds_the_rule_to_the_course(): void {
        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id, rule::RULE_TYPE, 'Exported rule');

        $this->setUser($this->teacherb);
        $this->assertTrue(has_capability('local/notificationsagent:exportrule', context_course::instance($this->courseb->id)));
        $this->assertSame('nopermissions', $this->script_error('exportrule.php', [
            'ruleid' => $ruleid,
            'courseid' => $this->courseb->id,
        ]));
        $this->assertSame('nopermissions', $this->script_error('exportrule.php', [
            'ruleid' => $ruleid + 1000,
            'courseid' => $this->courseb->id,
        ]));

        $this->setUser($this->teacher);
        $output = $this->run_script('exportrule.php', ['ruleid' => $ruleid, 'courseid' => $this->coursea->id]);
        $this->assertStringContainsString('Exported rule', $output);
    }

    /**
     * The editrule.php page refuses "add" with a rule id and an edit by a non-owner; the owner edits.
     */
    public function test_editrule_refuses_add_with_ruleid_and_non_owner_edit(): void {
        global $DB;

        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id, rule::RULE_TYPE, 'Teacher rule');

        $this->setUser($this->student);
        $this->assertTrue(has_capability('local/notificationsagent:editrule', context_course::instance($this->coursea->id)));
        foreach (['add', 'edit'] as $action) {
            $this->assertSame('nopermissions', $this->script_error('editrule.php', [
                'courseid' => $this->coursea->id,
                'action' => $action,
                'ruleid' => $ruleid,
            ]), $action);
        }
        $this->assertSame('Teacher rule', $DB->get_field('notificationsagent_rule', 'name', ['id' => $ruleid]));

        $this->setUser($this->teacher);
        $output = $this->run_script('editrule.php', [
            'courseid' => $this->coursea->id,
            'action' => 'edit',
            'ruleid' => $ruleid,
        ]);
        $this->assertStringContainsString('Teacher rule', $output);
    }

    /**
     * The importrule.php page asks the session key; the import is owned by the importer and is never a template in a course.
     */
    public function test_importrule_asks_sesskey_and_decides_owner_and_type(): void {
        global $DB;

        $this->setUser($this->teacher);
        $payload = $this->import_payload(
            [
                '1_messageagent_title' => 'Hello',
                '1_messageagent_message' => ['text' => 'World', 'format' => FORMAT_HTML],
            ],
            ['1' => ['pluginname' => 'messageagent', 'action' => editrule_form::FORM_JSON_ACTION_INSERT]]
        );
        $payload['type'] = (string) rule::TEMPLATE_TYPE;
        $payload['createdby'] = (string) $this->teacherb->id;
        $file = make_request_directory() . '/rule.json';
        file_put_contents($file, json_encode($payload));
        $_FILES['userfile'] = ['name' => 'rule.json', 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'size' => filesize($file)];
        $count = $DB->count_records('notificationsagent_rule');

        $this->assertSame('invalidsesskey', $this->script_error('importrule.php', [
            'courseid' => $this->coursea->id,
            'sesskey' => 'forged',
        ]));
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));

        $this->setUser($this->student);
        $this->assertSame('nopermissions', $this->script_error('importrule.php', [
            'courseid' => $this->coursea->id,
            'sesskey' => sesskey(),
        ]));
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));

        $this->setUser($this->teacher);
        $this->assertSame('redirecterrordetected', $this->script_error('importrule.php', [
            'courseid' => $this->coursea->id,
            'sesskey' => sesskey(),
        ]));
        unset($_FILES['userfile']);
        $this->assertSame($count + 1, $DB->count_records('notificationsagent_rule'));
        $records = $DB->get_records('notificationsagent_rule', null, 'id DESC', '*', 0, 1);
        $record = reset($records);
        $this->assertSame('Imported', $record->name);
        $this->assertEquals($this->teacher->id, $record->createdby);
        $this->assertEquals(rule::RULE_TYPE, $record->template);
    }

    /**
     * A save may not update an element of another rule through its id.
     */
    public function test_import_refuses_element_of_another_rule(): void {
        global $DB;

        $this->setUser($this->teacherb);
        $otherrule = $this->create_rule((int) $this->courseb->id);
        $otheraction = $DB->insert_record('notificationsagent_action', [
            'ruleid' => $otherrule,
            'pluginname' => 'messageagent',
            'type' => 'action',
            'parameters' => '{"title":"B","message":"Original"}',
        ]);

        $this->setUser($this->teacher);
        $fields = [
            $otheraction . '_messageagent_title' => 'Hijacked',
            $otheraction . '_messageagent_message' => ['text' => 'Hijacked', 'format' => FORMAT_HTML],
        ];
        $count = $DB->count_records('notificationsagent_rule');
        $forged = $this->import_payload(
            $fields,
            [$otheraction => ['pluginname' => 'messageagent', 'action' => editrule_form::FORM_JSON_ACTION_UPDATE]]
        );
        $this->assertSame('invalidruleelement', $this->import_error($forged, (int) $this->coursea->id));
        $this->assertSame(
            '{"title":"B","message":"Original"}',
            $DB->get_field('notificationsagent_action', 'parameters', ['id' => $otheraction])
        );
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));

        $accepted = $this->import_payload(
            $fields,
            [$otheraction => ['pluginname' => 'messageagent', 'action' => editrule_form::FORM_JSON_ACTION_INSERT]]
        );
        $this->assertNull($this->import_error($accepted, (int) $this->coursea->id));
        $this->assertSame($count + 1, $DB->count_records('notificationsagent_rule'));
    }

    /**
     * An import makes the form's runtime check: a rule that fires more than once needs a runtime.
     */
    public function test_import_requires_a_runtime_for_repeated_firing(): void {
        global $DB;

        $this->setUser($this->teacher);
        $payload = $this->import_payload(
            [
                '1_messageagent_title' => 'Hello',
                '1_messageagent_message' => ['text' => 'World', 'format' => FORMAT_HTML],
            ],
            ['1' => ['pluginname' => 'messageagent', 'action' => editrule_form::FORM_JSON_ACTION_INSERT]]
        );
        $payload['timesfired'] = '2';
        $payload['runtime_group'] = ['runtime_days' => '0', 'runtime_hours' => '', 'runtime_minutes' => '0'];
        $count = $DB->count_records('notificationsagent_rule');

        $this->assertSame('import_error', $this->import_error($payload, (int) $this->coursea->id));
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));

        // Control: the same file with a runtime of two hours.
        $payload['runtime_group']['runtime_hours'] = '2';
        $this->assertNull($this->import_error($payload, (int) $this->coursea->id));
        $this->assertSame($count + 1, $DB->count_records('notificationsagent_rule'));
    }

    /**
     * A save refuses element maps the form never posts: a map that is not a list, an entry that is not one or
     * names no subplugin, an availability tree among the conditions, an unknown edit action and a subplugin the
     * administrator disabled. The same file with a well-formed map of an enabled subplugin is saved.
     */
    public function test_import_refuses_element_maps_the_form_never_posts(): void {
        global $DB;

        $this->setUser($this->teacher);
        $fields = [
            '1_messageagent_title' => 'Hello',
            '1_messageagent_message' => ['text' => 'World', 'format' => FORMAT_HTML],
        ];
        $insert = editrule_form::FORM_JSON_ACTION_INSERT;
        $forged = [
            'not a list' => '"messageagent"',
            'entry not a map' => json_encode(['1' => 'messageagent']),
            'no subplugin' => json_encode(['1' => ['action' => $insert]]),
            'unknown edit action' => json_encode(['1' => ['pluginname' => 'messageagent', 'action' => 'replace']]),
        ];
        $count = $DB->count_records('notificationsagent_rule');
        foreach ($forged as $label => $map) {
            $payload = $this->import_payload($fields, []);
            $payload[editrule_form::FORM_JSON_ACTION] = $map;
            $this->assertSame('invalidruleelement', $this->import_error($payload, (int) $this->coursea->id), $label);
        }

        // An availability tree posted as a condition.
        $payload = $this->import_payload($fields, ['1' => ['pluginname' => 'messageagent', 'action' => $insert]]);
        $payload[editrule_form::FORM_JSON_CONDITION] = json_encode(['2' => ['pluginname' => 'ac', 'action' => $insert]]);
        $this->assertSame('invalidruleelement', $this->import_error($payload, (int) $this->coursea->id), 'ac');

        // A subplugin the administrator disabled.
        $accepted = $this->import_payload($fields, ['1' => ['pluginname' => 'messageagent', 'action' => $insert]]);
        \local_notificationsagent\plugininfo\notificationsaction::enable_plugin('messageagent', 0);
        $this->assertSame('invalidruleelement', $this->import_error($accepted, (int) $this->coursea->id), 'disabled');
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));

        // Control: enabled again, the well-formed file is saved.
        \local_notificationsagent\plugininfo\notificationsaction::enable_plugin('messageagent', 1);
        $this->assertNull($this->import_error($accepted, (int) $this->coursea->id));
        $this->assertSame($count + 1, $DB->count_records('notificationsagent_rule'));
    }

    /**
     * A save asks the subplugin's capability: an editing teacher whose role lost the message action's capability
     * imports no rule with that action; with the capability back, the same file is saved.
     *
     * The payload carries an availability tree, which a non-editing teacher may not write, so the actor is the
     * editing teacher, whom every other check of the save admits.
     */
    public function test_import_asks_the_subplugin_capability(): void {
        global $DB;

        $payload = $this->import_payload(
            [
                '1_messageagent_title' => 'Hello',
                '1_messageagent_message' => ['text' => 'World', 'format' => FORMAT_HTML],
            ],
            ['1' => ['pluginname' => 'messageagent', 'action' => editrule_form::FORM_JSON_ACTION_INSERT]]
        );
        $count = $DB->count_records('notificationsagent_rule');
        $contexta = context_course::instance($this->coursea->id);

        $this->setUser($this->teacher);
        $this->prohibit('notificationsaction/messageagent:messageagent', 'editingteacher', true);
        $this->assertTrue(has_capability('local/notificationsagent:importrule', $contexta));
        $this->assertTrue(rule::availability_allowed($contexta));
        $this->assertSame('invalidruleelement', $this->import_error($payload, (int) $this->coursea->id));
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));

        $this->prohibit('notificationsaction/messageagent:messageagent', 'editingteacher', false);
        $this->assertNull($this->import_error($payload, (int) $this->coursea->id));
        $this->assertSame($count + 1, $DB->count_records('notificationsagent_rule'));
    }

    /**
     * A save asks the picker's scope; a forum of another course is refused.
     */
    public function test_import_refuses_forum_of_another_course(): void {
        global $DB;

        $forumgenerator = $this->getDataGenerator()->get_plugin_generator('mod_forum');
        $foreign = $forumgenerator->create_instance(['course' => $this->courseb->id]);
        $own = $forumgenerator->create_instance(['course' => $this->coursea->id]);
        $json = ['1' => ['pluginname' => 'forummessage', 'action' => editrule_form::FORM_JSON_ACTION_INSERT]];
        $fields = [
            '1_forummessage_title' => 'Post',
            '1_forummessage_message' => ['text' => 'Body', 'format' => FORMAT_HTML],
        ];
        $count = $DB->count_records('notificationsagent_rule');

        $this->setUser($this->teacher);
        $forged = $this->import_payload($fields + ['1_forummessage_cmid' => (string) $foreign->cmid], $json);
        $this->assertSame('invalidruleelement', $this->import_error($forged, (int) $this->coursea->id));
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));

        $accepted = $this->import_payload($fields + ['1_forummessage_cmid' => (string) $own->cmid], $json);
        $this->assertNull($this->import_error($accepted, (int) $this->coursea->id));
        $this->assertSame($count + 1, $DB->count_records('notificationsagent_rule'));
    }

    /**
     * An action runs only while the rule's owner holds its capability in the course.
     */
    public function test_forummessage_runs_with_the_owner_capability(): void {
        global $DB;

        $forum = $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_instance([
            'course' => $this->coursea->id,
        ]);
        $params = json_encode(['title' => 'Post', 'message' => 'Body', 'cmid' => $forum->cmid]);
        $coursecontext = context_course::instance($this->coursea->id);
        $this->assertTrue(has_capability('notificationsaction/forummessage:forummessage', $coursecontext, $this->student));

        $results = [];
        foreach (['student' => $this->student, 'teacher' => $this->teacher] as $label => $owner) {
            $this->setUser($owner);
            $rule = rule::create_instance($this->create_rule((int) $this->coursea->id));
            $this->setAdminUser();
            $context = new evaluationcontext();
            $context->set_rule($rule);
            $context->set_courseid($this->coursea->id);
            $context->set_userid($this->student->id);
            $context->set_params($params);
            $context->set_usertimesfired(1);
            $subplugin = new forummessage($rule->to_record());
            $subplugin->set_id(1);
            $results[$label] = $subplugin->execute_action($context, $params);
            $results[$label . 'posts'] = $DB->count_records('forum_discussions', ['forum' => $forum->id]);
        }

        $this->assertFalse($results['student']);
        $this->assertSame(0, $results['studentposts']);
        $this->assertNotEmpty($results['teacher']);
        $this->assertSame(1, $results['teacherposts']);
    }

    /**
     * The report prints a rule title and an owner's name escaped.
     */
    public function test_report_escapes_rule_title_and_user_name(): void {
        global $DB, $PAGE;

        $owner = $this->getDataGenerator()->create_and_enrol($this->coursea, 'student');
        // A name an authentication plugin or an upload wrote without the form's cleaning.
        $DB->set_field('user', 'firstname', '<b>Bold</b>', ['id' => $owner->id]);
        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id, rule::RULE_TYPE, '<script>alert(1)</script> & co');
        $actionid = $DB->insert_record('notificationsagent_action', [
            'ruleid' => $ruleid,
            'pluginname' => 'messageagent',
            'type' => 'action',
            'parameters' => '{}',
        ]);
        $DB->insert_record('notificationsagent_report', [
            'ruleid' => $ruleid,
            'userid' => $owner->id,
            'courseid' => $this->coursea->id,
            'actionid' => $actionid,
            'actiondetail' => '{}',
            'timestamp' => 1700000000,
        ]);

        $this->setAdminUser();
        $report = system_report_factory::create(rules::class, context_system::instance());
        $reportid = $report->get_report_persistent()->get('id');
        user_filter_manager::reset($reportid);
        $PAGE->set_url('/');
        $table = system_report_table::create($reportid, []);
        $table->guess_base_url();
        $table->setup();
        $table->query_db(0, false);
        $printed = '';
        foreach ($table->rawdata as $record) {
            // Only the table's columns are printed; format_row() also returns the row's raw fields.
            $printed .= implode(' ', array_map('strval', array_intersect_key($table->format_row($record), $table->columns)));
        }
        $table->close_recordset();

        $this->assertStringContainsString('alert(1)', $printed);
        $this->assertStringNotContainsString('<script', $printed);
        $this->assertStringContainsString('&lt;b&gt;Bold', $printed);
        $this->assertStringNotContainsString('<b>Bold', $printed);
    }

    /**
     * A placeholder value with quotes keeps the parameters valid JSON and is expanded once.
     */
    public function test_replace_placeholders_keeps_json_valid(): void {
        $name = 'Ana "Q" \\ {Course_FullName}';
        $user = $this->getDataGenerator()->create_and_enrol($this->coursea, 'student', ['firstname' => $name]);
        $this->setUser($this->teacher);
        $rule = rule::create_instance($this->create_rule((int) $this->coursea->id));
        $context = new evaluationcontext();
        $context->set_rule($rule);
        $context->set_courseid($this->coursea->id);
        $context->set_userid($user->id);

        $parameters = json_encode(['title' => 'Hi {User_FirstName}', 'message' => 'In {Course_FullName}']);
        $replaced = $rule->replace_placeholders($context, $parameters);

        // The name keeps its quotes and backslash, and a placeholder inside it is not expanded again.
        $this->assertSame(
            ['title' => 'Hi ' . $name, 'message' => 'In ' . $this->coursea->fullname],
            json_decode($replaced, true)
        );
        $unchanged = json_encode(['title' => 'No placeholder']);
        $this->assertSame($unchanged, $rule->replace_placeholders($context, $unchanged));
    }

    /**
     * A teacher may not manage a rule assigned to their course's category whose creator teaches only a
     * sibling course of it; the course's list does not show it to them either.
     */
    public function test_manage_refuses_a_category_rule_of_a_sibling_course(): void {
        global $DB;

        $this->assertEquals($this->coursea->category, $this->courseb->category);
        $this->setUser($this->teacherb);
        $ruleid = $this->create_rule((int) $this->courseb->id, rule::RULE_TYPE, 'Sibling rule');
        $DB->insert_record('notificationsagent_context', [
            'ruleid' => $ruleid,
            'contextid' => CONTEXT_COURSECAT,
            'objectid' => $this->coursea->category,
        ]);

        $this->setUser($this->teacher);
        $contexta = context_course::instance($this->coursea->id);
        $this->assertTrue(has_capability('local/notificationsagent:managecourserule', $contexta));
        $params = ['courseid' => $this->coursea->id, 'action' => 'edit', 'ruleid' => $ruleid];
        $this->assertSame('nopermissions', $this->script_error('editrule.php', $params));
        $this->assertEquals($this->teacherb->id, $DB->get_field('notificationsagent_rule', 'createdby', ['id' => $ruleid]));

        // Control: assigned to course A alone, where its creator teaches too, it is a rule of the course's list.
        $DB->delete_records('notificationsagent_context', ['ruleid' => $ruleid]);
        $DB->insert_record('notificationsagent_context', [
            'ruleid' => $ruleid,
            'contextid' => CONTEXT_COURSE,
            'objectid' => $this->coursea->id,
        ]);
        $this->getDataGenerator()->enrol_user($this->teacherb->id, $this->coursea->id, 'editingteacher');
        $this->assertStringContainsString('Sibling rule', $this->run_script('editrule.php', $params));
    }

    /**
     * Who assigns a course's rules may not send one elsewhere once its author has left the course, though the rule is assigned
     * to the category too and the author still teaches a sibling course of it: the course's list no longer shows it.
     */
    public function test_assigning_refuses_a_rule_whose_author_left_for_a_sibling_course(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $category = (int) $this->coursea->category;
        $this->assertEquals($category, $this->courseb->category);
        $generator->enrol_user($this->teacherb->id, $this->coursea->id, 'editingteacher', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $this->setUser($this->teacherb);
        $ruleid = $this->create_rule((int) $this->coursea->id);
        $DB->insert_record('notificationsagent_context', [
            'ruleid' => $ruleid,
            'contextid' => CONTEXT_COURSECAT,
            'objectid' => $category,
        ]);

        // Somebody who holds the door's right and the course's rules, and no right over every rule.
        $target = $generator->create_course();
        $assigner = $generator->create_user();
        $roleid = create_role('Rule assigner', 'ruleassigner', '');
        foreach (['assignrule', 'managecourserule'] as $capability) {
            assign_capability('local/notificationsagent:' . $capability, CAP_ALLOW, $roleid, context_system::instance()->id);
        }
        foreach ([$this->coursea, $target] as $course) {
            $generator->enrol_user($assigner->id, $course->id, $roleid);
        }
        $this->setUser($assigner);
        $contexta = context_course::instance($this->coursea->id);
        $this->assertTrue(has_capability('local/notificationsagent:assignrule', $contexta));
        $this->assertTrue(has_capability('local/notificationsagent:managecourserule', $contexta));
        $this->assertFalse(has_capability('local/notificationsagent:manageallrule', $contexta));

        $args = ['ruleid' => $ruleid, 'categories' => [$category], 'courses' => [$target->id], 'forced' => 1];
        $row = ['ruleid' => $ruleid, 'contextid' => CONTEXT_COURSE, 'objectid' => $target->id];
        $this->assertSame('nopermissions', $this->warning($this->call('set_rule_assigned_contexts', $args)));
        $this->assertFalse($DB->record_exists('notificationsagent_context', $row));

        // Control: its author back in the course, it is one of the course's rules.
        $DB->set_field('user_enrolments', 'status', ENROL_USER_ACTIVE, ['userid' => $this->teacherb->id]);
        $this->assertNull($this->warning($this->call('set_rule_assigned_contexts', $args)));
        $this->assertTrue($DB->record_exists('notificationsagent_context', $row));
    }

    /**
     * An action runs for an owner whose role outlives a suspended enrolment only while the enrolment
     * is active; a manager of the category runs it without one.
     */
    public function test_action_needs_the_owner_active_in_the_course(): void {
        global $DB;

        $forum = $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_instance([
            'course' => $this->coursea->id,
        ]);
        $coursecontext = context_course::instance($this->coursea->id);
        $this->setUser($this->teacher);
        $rule = rule::create_instance($this->create_rule((int) $this->coursea->id));
        $this->setAdminUser();

        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $this->teacher->id]);
        $this->assertTrue(has_capability('notificationsaction/forummessage:forummessage', $coursecontext, $this->teacher));
        $this->assertTrue(has_capability('mod/forum:startdiscussion', $coursecontext, $this->teacher));
        $this->assertFalse(is_enrolled($coursecontext, $this->teacher, '', true));
        $this->assertFalse($this->run_forummessage($rule, (int) $forum->cmid));
        $this->assertSame(0, $DB->count_records('forum_discussions', ['forum' => $forum->id]));

        // Control: reactivated, the same owner's action runs.
        $DB->set_field('user_enrolments', 'status', ENROL_USER_ACTIVE, ['userid' => $this->teacher->id]);
        $this->assertNotEmpty($this->run_forummessage($rule, (int) $forum->cmid));
        $this->assertSame(1, $DB->count_records('forum_discussions', ['forum' => $forum->id]));

        // A manager of the category holds the right above the course and is enrolled nowhere. A rule run for another
        // user needs managecourserule, which the manager archetype lacks: the site gives it to the role here.
        $manager = $this->getDataGenerator()->create_user();
        $categorycontext = context_coursecat::instance($this->coursea->category);
        $this->getDataGenerator()->role_assign('manager', $manager->id, $categorycontext);
        $managerroleid = (int) $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        assign_capability('local/notificationsagent:managecourserule', CAP_ALLOW, $managerroleid, $categorycontext->id);
        $this->setUser($manager);
        $managerrule = rule::create_instance($this->create_rule((int) $this->coursea->id));
        $this->setAdminUser();
        $this->assertFalse(is_enrolled($coursecontext, $manager));
        $this->assertNotEmpty($this->run_forummessage($managerrule, (int) $forum->cmid));
        $this->assertSame(2, $DB->count_records('forum_discussions', ['forum' => $forum->id]));
    }

    /**
     * A forum action asks the owner's rights in the forum, where an override may take them away.
     */
    public function test_forum_action_asks_the_forum_overrides(): void {
        global $DB;

        $generator = $this->getDataGenerator()->get_plugin_generator('mod_forum');
        $closed = $generator->create_instance(['course' => $this->coursea->id]);
        $open = $generator->create_instance(['course' => $this->coursea->id]);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('mod/forum:startdiscussion', CAP_PROHIBIT, $roleid, \context_module::instance($closed->cmid));
        $this->setUser($this->teacher);
        $rule = rule::create_instance($this->create_rule((int) $this->coursea->id));
        $this->setAdminUser();

        $contexta = context_course::instance($this->coursea->id);
        $this->assertTrue(has_capability('mod/forum:startdiscussion', $contexta, $this->teacher));
        $this->assertFalse($this->run_forummessage($rule, (int) $closed->cmid));
        $this->assertSame(0, $DB->count_records('forum_discussions', ['forum' => $closed->id]));

        // Control: the same owner posts in a forum without the override.
        $this->assertNotEmpty($this->run_forummessage($rule, (int) $open->cmid));
        $this->assertSame(1, $DB->count_records('forum_discussions', ['forum' => $open->id]));
    }

    /**
     * Runs a forum message action of a rule in course A for the student, as the engine does.
     *
     * @param rule $rule The rule, whose owner the action runs as.
     * @param int $cmid The forum's course module id.
     * @return mixed What execute_action() returns.
     */
    private function run_forummessage(rule $rule, int $cmid) {
        $params = json_encode(['title' => 'Post', 'message' => 'Body', 'cmid' => $cmid]);
        $context = new evaluationcontext();
        $context->set_rule($rule);
        $context->set_courseid($this->coursea->id);
        $context->set_userid($this->student->id);
        $context->set_params($params);
        $context->set_usertimesfired(1);
        $subplugin = new forummessage($rule->to_record());
        $subplugin->set_id(1);

        return $subplugin->execute_action($context, $params);
    }

    /**
     * A save runs the availability tree's validation; one naming a quiz of another course is refused.
     */
    public function test_import_refuses_availability_of_another_course(): void {
        global $DB;

        $payload = $this->import_payload(
            [
                '1_messageagent_title' => 'Hello',
                '1_messageagent_message' => ['text' => 'World', 'format' => FORMAT_HTML],
            ],
            ['1' => ['pluginname' => 'messageagent', 'action' => editrule_form::FORM_JSON_ACTION_INSERT]]
        );
        $count = $DB->count_records('notificationsagent_rule');

        $this->setUser($this->teacherb);
        $this->assertSame('invalidruleelement', $this->import_error($payload, (int) $this->courseb->id));
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));

        // Control: the course whose quiz the tree names accepts the same file.
        $this->setUser($this->teacher);
        $this->assertNull($this->import_error($payload, (int) $this->coursea->id));
        $this->assertSame($count + 1, $DB->count_records('notificationsagent_rule'));
    }

    /**
     * Takes a capability away from a role in course A, or gives it back.
     *
     * @param string $capability The capability.
     * @param string $role Role short name.
     * @param bool $prohibit True to prohibit, false to restore the default.
     */
    private function prohibit(string $capability, string $role, bool $prohibit): void {
        global $DB;

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => $role], MUST_EXIST);
        $contextid = context_course::instance($this->coursea->id)->id;
        if ($prohibit) {
            assign_capability($capability, CAP_PROHIBIT, $roleid, $contextid);
        } else {
            unassign_capability($capability, $roleid, $contextid);
        }
    }

    /**
     * Sharing is the owner's: a non-editing teacher of the rule's own course, who holds updateruleshare and
     * reads the rule, and a second editing teacher, who also manages it, are refused; the owner shares it.
     */
    public function test_update_rule_share_refuses_a_co_teacher_of_the_course(): void {
        global $DB;

        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id);
        $DB->set_field('notificationsagent_rule', 'shared', rule::UNSHARED_RULE, ['id' => $ruleid]);

        $this->setUser($this->assistant);
        $this->assertTrue(has_capability('local/notificationsagent:updateruleshare', context_course::instance($this->coursea->id)));
        $this->assertNull($this->warning($this->call('check_rule_context', ['ruleid' => $ruleid])));
        $response = $this->call('update_rule_share', ['ruleid' => $ruleid, 'status' => false]);
        $this->assertSame('nopermissions', $this->warning($response));
        $this->assertEquals(rule::UNSHARED_RULE, $DB->get_field('notificationsagent_rule', 'shared', ['id' => $ruleid]));

        // A second editing teacher also holds managecourserule, which manages the rule but does not share it.
        $coeditor = $this->getDataGenerator()->create_and_enrol($this->coursea, 'editingteacher');
        $this->setUser($coeditor);
        $coursecontext = context_course::instance($this->coursea->id);
        $this->assertTrue(has_capability('local/notificationsagent:managecourserule', $coursecontext));
        $this->assertTrue(has_capability('local/notificationsagent:updateruleshare', $coursecontext));
        $this->assertFalse(has_capability('local/notificationsagent:manageallrule', $coursecontext));
        $this->assertNull($this->warning($this->call('check_rule_context', ['ruleid' => $ruleid])));
        $response = $this->call('update_rule_share', ['ruleid' => $ruleid, 'status' => false]);
        $this->assertSame('nopermissions', $this->warning($response));
        $this->assertEquals(rule::UNSHARED_RULE, $DB->get_field('notificationsagent_rule', 'shared', ['id' => $ruleid]));

        $this->setUser($this->teacher);
        $this->assertNull($this->warning($this->call('update_rule_share', ['ruleid' => $ruleid, 'status' => false])));
        $this->assertEquals(rule::SHARED_RULE, $DB->get_field('notificationsagent_rule', 'shared', ['id' => $ruleid]));
    }

    /**
     * A manager of another course, who reads every rule of their own course, may not read a rule of course A
     * from it: the rule must belong to the course the door acts in.
     */
    public function test_exportrule_refuses_a_manager_of_another_course(): void {
        global $DB;

        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id, rule::RULE_TYPE, 'Course A rule');
        $manager = $this->getDataGenerator()->create_and_enrol($this->courseb, 'manager');

        $this->setUser($manager);
        $this->assertTrue(has_capability('local/notificationsagent:manageallrule', context_course::instance($this->courseb->id)));
        $params = ['ruleid' => $ruleid, 'courseid' => $this->courseb->id];
        $this->assertSame('nopermissions', $this->script_error('exportrule.php', $params));

        // Control: assigned to course B too, the rule is one of course B's.
        $DB->insert_record('notificationsagent_context', [
            'ruleid' => $ruleid,
            'contextid' => CONTEXT_COURSE,
            'objectid' => $this->courseb->id,
        ]);
        $this->assertStringContainsString('Course A rule', $this->run_script('exportrule.php', $params));
    }

    /**
     * The owner needs the door's own capability: an owner whose role lost updaterulestatus may not pause the rule.
     */
    public function test_update_rule_status_asks_the_door_capability_of_the_owner(): void {
        global $DB;

        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id);
        $DB->set_field('notificationsagent_rule', 'status', rule::RESUME_RULE, ['id' => $ruleid]);
        $args = ['ruleid' => $ruleid, 'status' => true];

        $this->prohibit('local/notificationsagent:updaterulestatus', 'editingteacher', true);
        $this->assertSame('nopermissions', $this->warning($this->call('update_rule_status', $args)));
        $this->assertEquals(rule::RESUME_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $ruleid]));

        $this->prohibit('local/notificationsagent:updaterulestatus', 'editingteacher', false);
        $this->assertNull($this->warning($this->call('update_rule_status', $args)));
        $this->assertEquals(rule::PAUSE_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $ruleid]));
    }

    /**
     * The editor's "add" asks createrule in the course.
     */
    public function test_editrule_add_asks_createrule(): void {
        $this->setUser($this->teacher);
        $params = ['courseid' => $this->coursea->id, 'action' => 'add', 'type' => rule::RULE_TYPE];

        $this->prohibit('local/notificationsagent:createrule', 'editingteacher', true);
        $this->assertSame('nopermissions', $this->script_error('editrule.php', $params));

        $this->prohibit('local/notificationsagent:createrule', 'editingteacher', false);
        $this->assertNull($this->script_error('editrule.php', $params));
    }

    /**
     * A template is created on the site course only: the editor's "add" of a template in a course is refused.
     *
     * The teacher is refused by managesiterule as well (prohibited to the archetype), so the administrator, who
     * holds managesiterule in every course, is the actor only the site-course check refuses.
     */
    public function test_editrule_add_refuses_a_template_in_a_course(): void {
        $this->setUser($this->teacher);
        $params = ['courseid' => $this->coursea->id, 'action' => 'add', 'type' => rule::TEMPLATE_TYPE];
        $this->assertSame('nopermissions', $this->script_error('editrule.php', $params));

        $params['type'] = rule::RULE_TYPE;
        $this->assertNull($this->script_error('editrule.php', $params));

        $this->setAdminUser();
        $this->assertTrue(
            has_capability('local/notificationsagent:managesiterule', context_course::instance($this->coursea->id))
        );
        $params['type'] = rule::TEMPLATE_TYPE;
        $this->assertSame('nopermissions', $this->script_error('editrule.php', $params));

        $params['courseid'] = SITEID;
        $this->assertNull($this->script_error('editrule.php', $params));
    }

    /**
     * With "disable_user_use" on, the editor's "add" refuses a non-editing teacher, who holds createrule and not
     * managecourserule.
     */
    public function test_editrule_add_asks_the_use_setting(): void {
        $this->setUser($this->assistant);
        $params = ['courseid' => $this->coursea->id, 'action' => 'add', 'type' => rule::RULE_TYPE];
        $this->assertTrue(has_capability('local/notificationsagent:createrule', context_course::instance($this->coursea->id)));

        set_config('disable_user_use', 1, 'local_notificationsagent');
        $this->assertSame('nopermissions', $this->script_error('editrule.php', $params));

        set_config('disable_user_use', 0, 'local_notificationsagent');
        $this->assertNull($this->script_error('editrule.php', $params));
    }

    /**
     * An import asks createrule itself: importrule.php asks importrule only, and a teacher whose role lost
     * createrule imports nothing.
     */
    public function test_importrule_asks_createrule(): void {
        global $DB;

        $this->setUser($this->teacher);
        $this->put_import_file();
        $params = ['courseid' => $this->coursea->id, 'sesskey' => sesskey()];
        $count = $DB->count_records('notificationsagent_rule');

        $this->prohibit('local/notificationsagent:createrule', 'editingteacher', true);
        $this->assertTrue(has_capability('local/notificationsagent:importrule', context_course::instance($this->coursea->id)));
        $this->assertSame('nopermissions', $this->script_error('importrule.php', $params));
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));

        $this->prohibit('local/notificationsagent:createrule', 'editingteacher', false);
        $this->assertSame('redirecterrordetected', $this->script_error('importrule.php', $params));
        unset($_FILES['userfile']);
        $this->assertSame($count + 1, $DB->count_records('notificationsagent_rule'));
    }

    /**
     * With "disable_user_use" on, importrule.php refuses a non-editing teacher, who holds importrule and not
     * managecourserule, with an upload and without one: the import repeats the check for an upload.
     */
    public function test_importrule_asks_the_use_setting(): void {
        global $DB;

        $this->setUser($this->assistant);
        $this->put_import_file();
        $params = ['courseid' => $this->coursea->id, 'sesskey' => sesskey()];
        $count = $DB->count_records('notificationsagent_rule');

        set_config('disable_user_use', 1, 'local_notificationsagent');
        $this->assertSame('nopermissions', $this->script_error('importrule.php', $params));
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));

        // The import's own check refuses an upload too, so only a request without a file shows the door's.
        unset($_FILES['userfile']);
        $this->assertSame('nopermissions', $this->script_error('importrule.php', $params));

        // Control: the setting off, the door lets them through to the import, which has its own checks.
        set_config('disable_user_use', 0, 'local_notificationsagent');
        $this->put_import_file();
        $this->assertNotSame('nopermissions', $this->script_error('importrule.php', $params));
        unset($_FILES['userfile']);
    }

    /**
     * Puts an exported rule with a forum-free action (a pop-up) in the request's upload, as importrule.php reads it.
     */
    private function put_import_file(): void {
        $payload = $this->import_payload(
            ['1_bootstrapnotifications_message' => ['text' => 'Hello', 'format' => FORMAT_HTML]],
            ['1' => ['pluginname' => 'bootstrapnotifications', 'action' => editrule_form::FORM_JSON_ACTION_INSERT]]
        );
        $file = make_request_directory() . '/rule.json';
        file_put_contents($file, json_encode($payload));
        $_FILES['userfile'] = ['name' => 'rule.json', 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'size' => filesize($file)];
    }

    /**
     * With "disable_user_use" on, the rule list, the template assignment and the report pages refuse a student.
     */
    public function test_pages_ask_the_use_setting(): void {
        $this->setUser($this->student);
        $pages = [
            'index.php' => ['courseid' => $this->coursea->id],
            'assign.php' => ['courseid' => $this->coursea->id],
            'report.php' => ['courseid' => $this->coursea->id],
        ];

        foreach ($pages as $script => $params) {
            set_config('disable_user_use', 1, 'local_notificationsagent');
            $this->assertSame('nopermissions', $this->script_error($script, $params), $script);

            // Control: the same page with the setting off.
            set_config('disable_user_use', 0, 'local_notificationsagent');
            $this->assertNull($this->script_error($script, $params), $script);
        }
    }

    /**
     * With "disable_user_use" on, manage_sessions refuses a student, who holds managesessions.
     */
    public function test_manage_sessions_asks_the_use_setting(): void {
        $this->setUser($this->student);
        $args = ['sessionname' => 'orderid', 'orderid' => -1, 'courseid' => $this->coursea->id];
        $this->assertTrue(has_capability('local/notificationsagent:managesessions', context_course::instance($this->coursea->id)));

        set_config('disable_user_use', 1, 'local_notificationsagent');
        $response = $this->call('manage_sessions', $args);
        $this->assertTrue($response['error']);
        $this->assertSame('nopermissions', $response['exception']->errorcode);

        set_config('disable_user_use', 0, 'local_notificationsagent');
        $this->assertFalse($this->call('manage_sessions', $args)['error']);
    }

    /**
     * With "disable_user_use" on, set_rule_assigned_contexts refuses a template manager who holds assignrule and not
     * managecourserule.
     */
    public function test_set_rule_assigned_contexts_asks_the_use_setting(): void {
        global $DB;

        $category = $this->getDataGenerator()->create_category();
        $delegate = $this->getDataGenerator()->create_user();
        $roleid = create_role('Template manager', 'templatemanager', '');
        assign_capability('local/notificationsagent:assignrule', CAP_ALLOW, $roleid, context_system::instance()->id);
        role_assign($roleid, $delegate->id, context_system::instance()->id);
        $this->setUser($delegate);
        $ruleid = $this->create_rule(SITEID, rule::TEMPLATE_TYPE);
        $args = ['ruleid' => $ruleid, 'categories' => [$category->id], 'courses' => [], 'forced' => 0];
        $row = ['ruleid' => $ruleid, 'contextid' => CONTEXT_COURSECAT, 'objectid' => $category->id];

        set_config('disable_user_use', 1, 'local_notificationsagent');
        $this->assertSame('nopermissions', $this->warning($this->call('set_rule_assigned_contexts', $args)));
        $this->assertFalse($DB->record_exists('notificationsagent_context', $row));

        set_config('disable_user_use', 0, 'local_notificationsagent');
        $this->assertNull($this->warning($this->call('set_rule_assigned_contexts', $args)));
        $this->assertTrue($DB->record_exists('notificationsagent_context', $row));
    }

    /**
     * The import modal's door: the plugin open to the user, importrule, and an active way into the course.
     */
    public function test_import_form_asks_use_capability_and_enrolment(): void {
        global $DB;

        $submit = function (): array {
            global $OUTPUT, $PAGE;

            // Each call is its own request: a fresh page and renderer, as lib/setup.php gives the web service.
            $PAGE = new \moodle_page();
            $OUTPUT = new \bootstrap_renderer();
            $_POST['sesskey'] = sesskey();

            return external_api::call_external_function('core_form_dynamic_form', [
                'form' => import_form::class,
                'formdata' => http_build_query(['courseid' => $this->coursea->id], '', '&'),
            ]);
        };
        $refusal = static fn(array $response): ?string => $response['error'] ? $response['exception']->errorcode : null;

        // Importrule: a student holds none.
        $this->setUser($this->student);
        $this->assertSame('importrulemissingcapability', $refusal($submit()));

        // The plugin closed by "disable_user_use" to a non-editing teacher, who holds importrule.
        $this->setUser($this->assistant);
        set_config('disable_user_use', 1, 'local_notificationsagent');
        $this->assertSame('nopermissions', $refusal($submit()));
        set_config('disable_user_use', 0, 'local_notificationsagent');
        $this->assertNull($refusal($submit()));

        // A teacher whose enrolment is suspended keeps the role and its capability, and enters a course open to
        // guests without a password, so core's require_login() in validate_context() lets them through.
        $DB->set_field(
            'enrol',
            'status',
            ENROL_INSTANCE_ENABLED,
            ['courseid' => $this->coursea->id, 'enrol' => 'guest']
        );
        $DB->set_field('enrol', 'password', '', ['courseid' => $this->coursea->id, 'enrol' => 'guest']);
        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $this->teacher->id]);
        $this->setUser($this->teacher);
        $contexta = context_course::instance($this->coursea->id);
        $this->assertTrue(has_capability('local/notificationsagent:importrule', $contexta));
        $this->assertTrue(can_access_course(get_course($this->coursea->id), null, '', true));
        $this->assertSame('importrulemissingcapability', $refusal($submit()));

        // Control: reactivated, the same teacher reaches the form's validation.
        $DB->set_field('user_enrolments', 'status', ENROL_USER_ACTIVE, ['userid' => $this->teacher->id]);
        $response = $submit();
        $this->assertNull($refusal($response), json_encode($response['exception'] ?? null));
    }

    /**
     * An import stores the title as plain text: a script tag in the file is stripped and an encoded one stays
     * encoded, so neither is stored as markup ({@see import_form::sanitise_import_data()}, the title's one rule).
     */
    public function test_import_cleans_the_decoded_title(): void {
        global $DB;

        $this->setUser($this->teacher);
        $payload = $this->import_payload(
            [
                '1_messageagent_title' => 'Hello',
                '1_messageagent_message' => ['text' => 'World', 'format' => FORMAT_HTML],
            ],
            ['1' => ['pluginname' => 'messageagent', 'action' => editrule_form::FORM_JSON_ACTION_INSERT]]
        );
        $payload['title'] = 'Plain <script>alert(1)</script> &lt;script&gt;alert(2)&lt;/script&gt;';

        $rule = import_form::import_rule($payload, (int) $this->coursea->id);
        $name = $DB->get_field('notificationsagent_rule', 'name', ['id' => $rule->get_id()]);
        $this->assertStringStartsWith('Plain', $name);
        $this->assertStringContainsString('&lt;script&gt;', $name);
        $this->assertStringNotContainsString('<script', $name);
    }

    /**
     * A file whose root also carries the keys of an editor value ("text" and "format") is cleaned like any other:
     * the title, the runtime parts and the nested editor text are cleaned at the storage door, and the same
     * file without the extra keys stores the same clean values.
     */
    public function test_import_cleans_a_root_that_looks_like_an_editor_value(): void {
        global $DB;

        $this->setUser($this->teacher);
        $build = function (bool $extrakeys): array {
            $payload = $this->import_payload(
                [
                    '1_messageagent_title' => 'Hello',
                    '1_messageagent_message' => ['text' => '<script>alert(2)</script>Body', 'format' => FORMAT_HTML],
                ],
                ['1' => ['pluginname' => 'messageagent', 'action' => editrule_form::FORM_JSON_ACTION_INSERT]]
            );
            $payload['title'] = '<script>x</script>Name';
            $payload['runtime_group'] = ['runtime_days' => '1abc', 'runtime_hours' => '0', 'runtime_minutes' => '0'];
            if ($extrakeys) {
                $payload['text'] = '';
                $payload['format'] = '1';
            }

            return $payload;
        };
        $stored = function (array $payload) use ($DB): array {
            $rule = import_form::import_rule($payload, (int) $this->coursea->id);
            $actions = rule::create_instance($rule->get_id())->get_actions();

            return [
                (string) $DB->get_field('notificationsagent_rule', 'name', ['id' => $rule->get_id()]),
                (string) reset($actions)->get_parameters(),
            ];
        };

        [$name, $parameters] = $stored($build(true));
        $this->assertStringNotContainsString('<script', $name);
        $this->assertStringContainsString('Name', $name);
        $this->assertStringNotContainsString('<script', $parameters);
        $this->assertStringContainsString('Body', $parameters);

        // Control: the same file without the extra keys stores the same clean values.
        [$controlname, $controlparameters] = $stored($build(false));
        $this->assertSame($name, $controlname);
        $this->assertStringNotContainsString('<script', $controlparameters);
        $this->assertStringContainsString('Body', $controlparameters);

        // A plain title round-trips unchanged.
        $plain = $build(true);
        $plain['title'] = 'Plain title';
        $this->assertSame('Plain title', $stored($plain)[0]);
    }

    /**
     * An import file over the size cap is refused before it is read, by the page and by the helper the modal
     * form shares with it, and creates nothing; the same content under the cap imports.
     */
    public function test_import_refuses_a_file_over_the_size_cap(): void {
        global $DB;

        $this->setUser($this->teacher);
        $payload = $this->import_payload(
            [
                '1_messageagent_title' => 'Hello',
                '1_messageagent_message' => ['text' => 'World', 'format' => FORMAT_HTML],
            ],
            ['1' => ['pluginname' => 'messageagent', 'action' => editrule_form::FORM_JSON_ACTION_INSERT]]
        );
        $dir = make_request_directory();
        $small = $dir . '/small.json';
        $big = $dir . '/big.json';
        file_put_contents($small, json_encode($payload));
        file_put_contents($big, json_encode($payload + ['padding' => str_repeat('a', import_form::MAX_BYTES)]));
        $this->assertLessThanOrEqual(import_form::MAX_BYTES, filesize($small));
        $this->assertGreaterThan(import_form::MAX_BYTES, filesize($big));

        // The shared helper: refuses before reading, reads the control.
        try {
            import_form::read_import_file($big);
            $this->fail('An over-size file must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('import_toolarge', $e->errorcode);
        }
        $this->assertSame($payload, import_form::read_import_file($small));

        // The page: the oversized upload creates no rule and says why; the control creates one.
        $count = fn(): int => $DB->count_records('notificationsagent_rule');
        $messages = static fn(): array => array_map(
            static fn($notification): string => $notification->get_message(),
            \core\notification::fetch()
        );
        $params = ['courseid' => $this->coursea->id, 'sesskey' => sesskey()];
        $before = $count();
        $_FILES = [
            'userfile' => [
                'name' => 'a.json',
                'tmp_name' => $big,
                'error' => UPLOAD_ERR_OK,
                'size' => filesize($big),
                'type' => '',
            ],
        ];
        $this->assertSame('redirecterrordetected', $this->script_error('importrule.php', $params));
        $this->assertSame([get_string('import_toolarge', 'local_notificationsagent')], $messages());
        $this->assertSame($before, $count());

        $_FILES = [
            'userfile' => [
                'name' => 'a.json',
                'tmp_name' => $small,
                'error' => UPLOAD_ERR_OK,
                'size' => filesize($small),
                'type' => '',
            ],
        ];
        $this->assertSame('redirecterrordetected', $this->script_error('importrule.php', $params));
        $this->assertSame($before + 1, $count());
        $_FILES = [];
    }

    /**
     * Adminmanageplugins.php is the administrator's: a teacher hides no subplugin, and the administrator's own
     * request needs the session key.
     */
    public function test_adminmanageplugins_asks_admin_and_sesskey(): void {
        $enabled = fn(): bool => isset(
            \core_plugin_manager::instance()->get_enabled_plugins('notificationsaction')['messageagent']
        );
        $params = ['subtype' => 'notificationsaction', 'action' => 'hide', 'plugin' => 'messageagent'];

        $this->setUser($this->teacher);
        $this->assertSame('nopermissions', $this->script_error('adminmanageplugins.php', $params + ['sesskey' => sesskey()]));
        $this->assertTrue($enabled());

        $this->setAdminUser();
        $this->assertSame('invalidsesskey', $this->script_error('adminmanageplugins.php', $params + ['sesskey' => 'forged']));
        $this->assertTrue($enabled());

        // Control: the administrator's request with the session key hides it.
        $this->assertNull($this->script_error('adminmanageplugins.php', $params + ['sesskey' => sesskey()]));
        $this->assertFalse($enabled());
    }

    /**
     * The owner of a rule whose account was deleted is shown as a deleted user, not by name.
     */
    public function test_owner_of_a_deleted_account_is_not_named(): void {
        $owner = $this->getDataGenerator()->create_and_enrol($this->coursea, 'editingteacher', [
            'firstname' => 'Visible',
            'lastname' => 'Owner',
        ]);
        $this->setUser($owner);
        $rule = rule::create_instance($this->create_rule((int) $this->coursea->id));
        $this->setAdminUser();
        $this->assertSame(fullname($owner), $rule->get_owner());

        delete_user($owner);
        $this->assertSame(get_string('deletedowner', 'local_notificationsagent'), $rule->get_owner());
    }

    /**
     * The form data a save of the editor posts for a rule as the editor loaded it.
     *
     * @param rule $rule The rule the editor opened.
     * @param array $overrides Fields to change.
     * @return \stdClass
     */
    private function editor_post(rule $rule, array $overrides): \stdClass {
        $data = $rule->get_dataform();
        $data = array_filter(
            $data,
            static fn($key): bool => !str_starts_with((string) $key, 'runtime_group['),
            ARRAY_FILTER_USE_KEY
        );

        return (object) array_merge($data, [
            'title' => 'Copy',
            'type' => rule::RULE_TYPE,
            'courseid' => (int) $this->coursea->id,
            'timesfired' => 1,
            'runtime_group' => ['runtime_days' => 1, 'runtime_hours' => 0, 'runtime_minutes' => 0],
        ], $overrides);
    }

    /**
     * A clone writes its own availability row: clearing the tree on the copy deletes nothing of the source, and
     * keeping it gives the copy a row of its own while the source keeps its row.
     */
    public function test_clone_leaves_the_source_availability_row_alone(): void {
        global $DB;

        $ruleid = $this->create_paused_valid_rule();
        $source = $DB->get_record('notificationsagent_condition', ['ruleid' => $ruleid, 'pluginname' => 'ac'], '*', MUST_EXIST);
        $contexta = context_course::instance($this->coursea->id);

        // Cleared on the copy.
        $clone = rule::require_editor_allowed($contexta, rule::RULE_CLONE, $ruleid, rule::RULE_TYPE);
        $clone->save_form($this->editor_post($clone, [editrule_form::FORM_JSON_AC => '']));
        $this->assertEquals($source, $DB->get_record('notificationsagent_condition', ['id' => $source->id]));
        $cloneac = ['ruleid' => $clone->get_id(), 'pluginname' => 'ac'];
        $this->assertFalse($DB->record_exists('notificationsagent_condition', $cloneac));

        // Control: kept on the copy, the copy gets its own row with the same tree.
        $clone = rule::require_editor_allowed($contexta, rule::RULE_CLONE, $ruleid, rule::RULE_TYPE);
        $clone->save_form($this->editor_post($clone, [editrule_form::FORM_JSON_AC => $source->parameters]));
        $this->assertEquals($source, $DB->get_record('notificationsagent_condition', ['id' => $source->id]));
        $cloneac = ['ruleid' => $clone->get_id(), 'pluginname' => 'ac'];
        $copy = $DB->get_record('notificationsagent_condition', $cloneac, '*', MUST_EXIST);
        $this->assertNotEquals($source->id, $copy->id);
        $this->assertSame($source->parameters, $copy->parameters);
    }

    /**
     * The copy of a rule offered to the site, or approved for it, is offered to nobody; an edit leaves the offer as it is.
     *
     * @return void
     */
    public function test_a_copy_of_an_offered_rule_is_its_writers(): void {
        global $DB;

        $ruleid = $this->create_paused_valid_rule();
        $offer = ['shared' => rule::SHARED_RULE, 'defaultrule' => 0];
        $DB->update_record('notificationsagent_rule', (object) ($offer + ['id' => $ruleid]));
        $contexta = context_course::instance($this->coursea->id);
        $stored = fn(int $id): array => array_map('intval', (array) $DB->get_record(
            'notificationsagent_rule',
            ['id' => $id],
            'shared, defaultrule',
            MUST_EXIST
        ));

        $clone = rule::require_editor_allowed($contexta, rule::RULE_CLONE, $ruleid, rule::RULE_TYPE);
        $clone->save_form($this->editor_post($clone, []));
        $this->assertNotEquals($ruleid, $clone->get_id());
        $this->assertSame(['shared' => rule::UNSHARED_RULE, 'defaultrule' => 1], $stored((int) $clone->get_id()));

        $edited = rule::require_editor_allowed($contexta, rule::RULE_EDIT, $ruleid, rule::RULE_TYPE);
        $edited->save_form($this->editor_post($edited, []));
        $this->assertSame($offer, $stored($ruleid));
    }

    /**
     * A clone is the cloner's rule: its elements are judged against the cloner, not against the owner of the source.
     * A non-editing teacher who may view and create rules (not manage them) clones an editing teacher's rule and
     * names another user as the recipient of a user message: refused; the editing teacher cloning their own rule
     * with the same recipient is accepted.
     */
    public function test_clone_judges_elements_against_the_cloner(): void {
        global $DB;

        $ruleid = $this->create_paused_valid_rule();
        $contexta = context_course::instance($this->coursea->id);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability('notificationsaction/usermessageagent:usermessageagent', CAP_ALLOW, $roleid, $contexta->id, true);
        $insert = editrule_form::FORM_JSON_ACTION_INSERT;
        $post = static fn(rule $clone, int $recipient): \stdClass => (object) [
            editrule_form::FORM_JSON_AC => '',
            editrule_form::FORM_JSON_ACTION => json_encode(['7' => ['pluginname' => 'usermessageagent', 'action' => $insert]]),
            '7_usermessageagent_title' => 'Hi',
            '7_usermessageagent_message' => ['text' => 'Body', 'format' => FORMAT_HTML],
            '7_usermessageagent_user' => $recipient,
        ];

        // The assistant holds the clone's door and the element's capability, and manages nobody's rules.
        $this->setUser($this->assistant);
        $this->assertTrue(has_capability('local/notificationsagent:viewcourserule', $contexta));
        $this->assertTrue(has_capability('local/notificationsagent:createrule', $contexta));
        $this->assertFalse(has_capability('local/notificationsagent:managecourserule', $contexta));
        $this->assertTrue(has_capability('notificationsaction/usermessageagent:usermessageagent', $contexta));
        $before = $DB->count_records('notificationsagent_rule');
        $clone = rule::require_editor_allowed($contexta, rule::RULE_CLONE, $ruleid, rule::RULE_TYPE);
        $data = $this->editor_post($clone, (array) $post($clone, (int) $this->student->id));
        try {
            $clone->save_form($data);
            $this->fail('The assistant was allowed to name another user as the recipient.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidruleelement', $e->errorcode);
        }
        $this->assertSame($before, $DB->count_records('notificationsagent_rule'));

        // Control: the editing teacher, who manages the course's rules, clones their own rule with the same recipient.
        $this->setUser($this->teacher);
        $clone = rule::require_editor_allowed($contexta, rule::RULE_CLONE, $ruleid, rule::RULE_TYPE);
        $clone->save_form($this->editor_post($clone, (array) $post($clone, (int) $this->student->id)));
        $this->assertSame($before + 1, $DB->count_records('notificationsagent_rule'));
        $this->assertTrue($DB->record_exists('notificationsagent_action', [
            'ruleid' => $clone->get_id(),
            'pluginname' => 'usermessageagent',
        ]));
    }

    /**
     * An element's update or deletion writes only a row of the rule being saved: the availability row of one
     * rule, named by an element of another, is neither rewritten nor deleted; the rule's own element updates it.
     */
    public function test_element_save_refuses_a_row_of_another_rule(): void {
        global $DB;

        $ruleid = $this->create_paused_valid_rule();
        $row = $DB->get_record('notificationsagent_condition', ['ruleid' => $ruleid, 'pluginname' => 'ac'], '*', MUST_EXIST);
        $this->setUser($this->teacher);
        $other = rule::create_instance($this->create_rule((int) $this->coursea->id, rule::RULE_TYPE, 'Other'));
        $tree = str_replace('"e":1', '"e":0', $row->parameters);
        $this->assertNotSame($row->parameters, $tree);
        $save = function (\stdClass $rule, string $json) use ($row): ?string {
            $timer = [];
            $element = notificationplugin::create_instance($row->id, notificationplugin::TYPE_CONDITION, 'ac', $rule);
            try {
                $element->save(
                    editrule_form::FORM_JSON_ACTION_UPDATE,
                    (object) ['courseid' => (int) $this->coursea->id, editrule_form::FORM_JSON_AC => $json],
                    notificationplugin::COMPLEMENTARY_CONDITION,
                    $timer
                );
            } catch (\moodle_exception $e) {
                return $e->errorcode;
            }
            return null;
        };

        // Updated and, with an empty tree, deleted through the other rule.
        $this->assertSame('invalidruleelement', $save($other->to_record(), $tree));
        $this->assertEquals($row, $DB->get_record('notificationsagent_condition', ['id' => $row->id]));
        $this->assertSame('invalidruleelement', $save($other->to_record(), ''));
        $this->assertEquals($row, $DB->get_record('notificationsagent_condition', ['id' => $row->id]));

        // Control: the row's own rule updates it.
        $this->assertNull($save(rule::create_instance($ruleid)->to_record(), $tree));
        $this->assertSame($tree, $DB->get_field('notificationsagent_condition', 'parameters', ['id' => $row->id]));
    }

    /**
     * An import payload of one course-start condition and one pop-up action, the elements a student may add.
     *
     * @param string $availability The availability tree, '' for none.
     * @return array
     */
    private function student_payload(string $availability): array {
        return [
            'title' => 'Imported',
            'type' => (string) rule::RULE_TYPE,
            'timesfired' => '1',
            'runtime_group' => ['runtime_days' => '1', 'runtime_hours' => '0', 'runtime_minutes' => '0'],
            editrule_form::FORM_JSON_AC => $availability,
            editrule_form::FORM_JSON_CONDITION => json_encode([
                '1' => ['pluginname' => 'coursestart', 'action' => editrule_form::FORM_JSON_ACTION_INSERT],
            ]),
            editrule_form::FORM_JSON_EXCEPTION => '[]',
            editrule_form::FORM_JSON_ACTION => json_encode([
                '1' => ['pluginname' => 'bootstrapnotifications', 'action' => editrule_form::FORM_JSON_ACTION_INSERT],
            ]),
            '1_coursestart_days' => '1',
            '1_bootstrapnotifications_message' => 'Pop-up',
        ];
    }

    /**
     * An availability tree is written only by somebody who manages the course's rules, while the site has
     * availability on and the 'ac' condition is enabled: a student, who may import the same rule without the tree,
     * is refused it; so is the editing teacher with availability off or 'ac' disabled; the teacher saves it.
     */
    public function test_availability_tree_needs_a_course_rule_manager(): void {
        global $CFG, $DB;

        $quiz = $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_instance(['course' => $this->coursea->id]);
        // The editor nests each condition in a tree of its own; a flat list reads as empty and is never stored.
        $tree = '{"op":"&","c":[{"op":"&","c":[{"type":"completion","cm":' . $quiz->cmid . ',"e":1}]}],"showc":[true]}';
        $contexta = context_course::instance($this->coursea->id);
        $count = $DB->count_records('notificationsagent_rule');

        $this->setUser($this->student);
        $this->assertTrue(has_capability('local/notificationsagent:createrule', $contexta));
        $this->assertSame('invalidruleelement', $this->import_error($this->student_payload($tree), (int) $this->coursea->id));
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));
        // Control for the student: the same rule without the tree.
        $this->assertNull($this->import_error($this->student_payload(''), (int) $this->coursea->id));
        $this->assertSame(++$count, $DB->count_records('notificationsagent_rule'));

        $this->setUser($this->teacher);
        $CFG->enableavailability = 0;
        $this->assertFalse(rule::availability_allowed($contexta));
        $this->assertSame('invalidruleelement', $this->import_error($this->student_payload($tree), (int) $this->coursea->id));
        $CFG->enableavailability = 1;
        \local_notificationsagent\plugininfo\notificationscondition::enable_plugin('ac', 0);
        $this->assertSame('invalidruleelement', $this->import_error($this->student_payload($tree), (int) $this->coursea->id));
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));
        \local_notificationsagent\plugininfo\notificationscondition::enable_plugin('ac', 1);

        $this->assertNull($this->import_error($this->student_payload($tree), (int) $this->coursea->id));
        $this->assertSame($count + 1, $DB->count_records('notificationsagent_rule'));
    }

    /**
     * The editor offers the availability tree to the course's rule manager only.
     */
    public function test_editor_offers_the_availability_tree_to_a_course_rule_manager_only(): void {
        $params = ['courseid' => $this->coursea->id, 'action' => 'add', 'type' => rule::RULE_TYPE];

        $this->setUser($this->student);
        $this->assertStringNotContainsString(editrule_form::FORM_JSON_AC, $this->run_script('editrule.php', $params));

        $this->setUser($this->teacher);
        $this->assertStringContainsString(editrule_form::FORM_JSON_AC, $this->run_script('editrule.php', $params));
    }

    /**
     * A user who may not write a tree keeps the rule's stored tree when they save the rule: the form leaves it out
     * and the save neither clears nor rewrites it.
     */
    public function test_save_without_the_tree_keeps_the_stored_one(): void {
        global $DB;

        $ruleid = $this->create_paused_valid_rule();
        $row = $DB->get_record('notificationsagent_condition', ['ruleid' => $ruleid, 'pluginname' => 'ac'], '*', MUST_EXIST);
        $contexta = context_course::instance($this->coursea->id);
        $rule = rule::require_editor_allowed($contexta, rule::RULE_EDIT, $ruleid, rule::RULE_TYPE);
        $data = $this->editor_post($rule, ['title' => 'Renamed']);
        unset($data->{editrule_form::FORM_JSON_AC});

        $rule->save_form($data);
        $this->assertSame('Renamed', $DB->get_field('notificationsagent_rule', 'name', ['id' => $ruleid]));
        $this->assertEquals($row, $DB->get_record('notificationsagent_condition', ['id' => $row->id]));

        // Control: the field posted empty clears it.
        $rule = rule::require_editor_allowed($contexta, rule::RULE_EDIT, $ruleid, rule::RULE_TYPE);
        $rule->save_form($this->editor_post($rule, [editrule_form::FORM_JSON_AC => '']));
        $this->assertFalse($DB->record_exists('notificationsagent_condition', ['id' => $row->id]));
    }

    /**
     * Resuming a rule asks the right to the tree of the user resuming it: a student's own rule with a tree is
     * refused, the same rule owned and resumed by the teacher resumes.
     */
    public function test_resume_asks_the_availability_right(): void {
        global $DB;

        $ruleid = $this->create_paused_valid_rule();
        $DB->set_field('notificationsagent_rule', 'createdby', $this->student->id, ['id' => $ruleid]);
        $DB->delete_records('notificationsagent_action', ['ruleid' => $ruleid]);
        $DB->insert_record('notificationsagent_action', [
            'ruleid' => $ruleid,
            'pluginname' => 'bootstrapnotifications',
            'type' => 'action',
            'parameters' => '{"message":"Pop-up"}',
        ]);

        $this->setUser($this->student);
        $this->assertSame('invalidruleelement', $this->resume($ruleid));
        $this->assertEquals(rule::PAUSE_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $ruleid]));

        $DB->set_field('notificationsagent_rule', 'createdby', $this->teacher->id, ['id' => $ruleid]);
        $this->setUser($this->teacher);
        $this->assertNull($this->resume($ruleid));
        $this->assertEquals(rule::RESUME_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $ruleid]));
    }

    /**
     * Resuming refuses stored parameters no form writes: a time that is not a number reaches a condition's SQL.
     */
    public function test_resume_refuses_a_parameter_that_is_not_a_number(): void {
        global $DB;

        $ruleid = $this->create_paused_valid_rule();
        $conditionid = $DB->insert_record('notificationsagent_condition', [
            'ruleid' => $ruleid,
            'pluginname' => 'coursestart',
            'type' => 'condition',
            'parameters' => '{"time":"0 AS INT) OR 1=1 OR CAST(0"}',
            'complementary' => notificationplugin::COMPLEMENTARY_CONDITION,
        ]);

        $this->setUser($this->teacher);
        $this->assertSame('invalidruleelement', $this->resume($ruleid));
        $this->assertEquals(rule::PAUSE_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $ruleid]));

        // Control: the number the form writes.
        $DB->set_field('notificationsagent_condition', 'parameters', '{"time":86400}', ['id' => $conditionid]);
        $this->assertNull($this->resume($ruleid));
        $this->assertEquals(rule::RESUME_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $ruleid]));
    }

    /**
     * A save names only an activity its user sees: a student may not build a rule on a hidden quiz, which the
     * picker does not list to them; the teacher, who sees it, may, and so may the student on a visible quiz.
     */
    public function test_save_refuses_an_activity_the_user_does_not_see(): void {
        global $DB;

        $generator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $hidden = $generator->create_instance(['course' => $this->coursea->id, 'visible' => 0]);
        $visible = $generator->create_instance(['course' => $this->coursea->id]);
        $payload = fn(int $cmid): array => [
            editrule_form::FORM_JSON_CONDITION => json_encode([
                '1' => ['pluginname' => 'activitymodified', 'action' => editrule_form::FORM_JSON_ACTION_INSERT],
            ]),
            '1_activitymodified_cmid' => (string) $cmid,
        ] + $this->student_payload('');
        $count = $DB->count_records('notificationsagent_rule');

        $this->setUser($this->student);
        $contexta = context_course::instance($this->coursea->id);
        $this->assertTrue(has_capability('notificationscondition/activitymodified:activitymodified', $contexta));
        $this->assertArrayHasKey($hidden->cmid, get_fast_modinfo($this->coursea->id)->cms);
        $this->assertSame('invalidruleelement', $this->import_error($payload((int) $hidden->cmid), (int) $this->coursea->id));
        $this->assertSame($count, $DB->count_records('notificationsagent_rule'));
        $this->assertNull($this->import_error($payload((int) $visible->cmid), (int) $this->coursea->id));
        $this->assertSame(++$count, $DB->count_records('notificationsagent_rule'));

        $this->setUser($this->teacher);
        $this->assertNull($this->import_error($payload((int) $hidden->cmid), (int) $this->coursea->id));
        $this->assertSame(++$count, $DB->count_records('notificationsagent_rule'));
    }

    /**
     * The editor renders a stored element only for a user who may add its subplugin and while it is enabled: a
     * student's own rule holding a group action shows no group picker, nor does the teacher's once the action is
     * disabled; the teacher's rule shows it while enabled. An element left out is left out of the post too.
     */
    public function test_editor_renders_only_elements_the_user_may_add(): void {
        global $DB;

        $group = $this->getDataGenerator()->create_group(['courseid' => $this->coursea->id, 'name' => 'Secret group name']);
        $rule = function (\stdClass $owner) use ($DB, $group): int {
            $this->setUser($owner);
            $ruleid = $this->create_rule((int) $this->coursea->id, rule::RULE_TYPE, 'Group rule');
            $DB->insert_record('notificationsagent_action', [
                'ruleid' => $ruleid,
                'pluginname' => 'addusergroup',
                'type' => 'action',
                'parameters' => json_encode(['cmid' => (int) $group->id]),
            ]);
            return $ruleid;
        };
        $edit = fn(int $ruleid): string => $this->run_script('editrule.php', [
            'courseid' => $this->coursea->id,
            'action' => 'edit',
            'ruleid' => $ruleid,
        ]);

        $studentrule = $rule($this->student);
        $contexta = context_course::instance($this->coursea->id);
        $this->assertFalse(has_capability('notificationsaction/addusergroup:addusergroup', $contexta));
        $output = $edit($studentrule);
        $this->assertStringNotContainsString('Secret group name', $output);
        $this->assertStringNotContainsString('addusergroup', $output);

        $teacherrule = $rule($this->teacher);
        $this->assertStringContainsString('Secret group name', $edit($teacherrule));

        \local_notificationsagent\plugininfo\notificationsaction::enable_plugin('addusergroup', 0);
        $this->assertStringNotContainsString('Secret group name', $edit($teacherrule));
    }

    /**
     * Assigning a course rule to a category keeps its own course as its default row, where its owner's pages find
     * it; a template keeps the site course; repeated ids are written once, and the rule's own course posted as a
     * target is not written a second time beside its default row (control: another posted course is written).
     */
    public function test_set_rule_assigned_contexts_keeps_the_default_row(): void {
        global $DB;

        $category = (int) $this->coursea->category;
        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id);
        $this->setAdminUser();
        $templateid = $this->create_rule(SITEID, rule::TEMPLATE_TYPE);

        $args = [
            'ruleid' => $ruleid,
            'categories' => [$category, $category],
            'courses' => [$this->coursea->id],
            'forced' => 1,
        ];
        $this->assertNull($this->warning($this->call('set_rule_assigned_contexts', $args)));
        $this->assertEquals($this->coursea->id, rule::create_instance($ruleid)->get_default_context());
        $this->assertSame(1, $DB->count_records('notificationsagent_context', [
            'ruleid' => $ruleid,
            'contextid' => CONTEXT_COURSE,
            'objectid' => $this->coursea->id,
        ]));
        $this->assertSame(1, $DB->count_records('notificationsagent_context', [
            'ruleid' => $ruleid,
            'contextid' => CONTEXT_COURSECAT,
            'objectid' => $category,
        ]));
        $this->setUser($this->teacher);
        $this->assertNull($this->warning($this->call('check_rule_context', ['ruleid' => $ruleid])));

        $this->setAdminUser();
        $args = [
            'ruleid' => $templateid,
            'categories' => [],
            'courses' => [$this->courseb->id, $this->courseb->id],
            'forced' => 1,
        ];
        $this->assertNull($this->warning($this->call('set_rule_assigned_contexts', $args)));
        $this->assertEquals(SITEID, rule::create_instance($templateid)->get_default_context());
        $this->assertSame(1, $DB->count_records('notificationsagent_context', [
            'ruleid' => $templateid,
            'contextid' => CONTEXT_COURSE,
            'objectid' => $this->courseb->id,
        ]));
    }

    /**
     * A template runs in every course it is assigned to, so creating one needs managesiterule on the site course: a
     * system manager, who holds createrule there, is refused a template and allowed a site rule; the administrator
     * creates the template.
     */
    public function test_template_needs_the_site_rule_manager(): void {
        $manager = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->role_assign('manager', $manager->id, context_system::instance()->id);
        $template = ['courseid' => SITEID, 'action' => 'add', 'type' => rule::TEMPLATE_TYPE];

        $this->setUser($manager);
        $this->assertTrue(has_capability('local/notificationsagent:createrule', context_course::instance(SITEID)));
        $this->assertSame('nopermissions', $this->script_error('editrule.php', $template));
        $payload = ['type' => (string) rule::TEMPLATE_TYPE] + $this->student_payload('');
        $this->assertSame('nopermissions', $this->import_error($payload, (int) SITEID));
        $this->assertNull($this->script_error('editrule.php', ['type' => rule::RULE_TYPE] + $template));

        $this->setAdminUser();
        $this->assertNull($this->script_error('editrule.php', $template));
        $this->assertNull($this->import_error($payload, (int) SITEID));
    }

    /**
     * A save updates an element only of an enabled subplugin; deleting one of a disabled subplugin stays allowed.
     */
    public function test_update_of_a_disabled_subplugin_is_refused(): void {
        global $DB;

        $ruleid = $this->create_paused_valid_rule();
        $action = $DB->get_record('notificationsagent_action', ['ruleid' => $ruleid], '*', MUST_EXIST);
        $contexta = context_course::instance($this->coursea->id);
        $post = function (string $verb) use ($ruleid, $contexta, $action): ?string {
            $rule = rule::require_editor_allowed($contexta, rule::RULE_EDIT, $ruleid, rule::RULE_TYPE);
            $data = $this->editor_post($rule, [
                editrule_form::FORM_JSON_ACTION => json_encode([
                    $action->id => ['pluginname' => 'messageagent', 'action' => $verb],
                ]),
                $action->id . '_messageagent_title' => 'Changed',
                $action->id . '_messageagent_message' => ['text' => 'Changed', 'format' => FORMAT_HTML],
            ]);
            try {
                $rule->save_form($data);
            } catch (\moodle_exception $e) {
                return $e->errorcode;
            }
            return null;
        };

        \local_notificationsagent\plugininfo\notificationsaction::enable_plugin('messageagent', 0);
        $this->assertSame('invalidruleelement', $post(editrule_form::FORM_JSON_ACTION_UPDATE));
        $this->assertEquals($action, $DB->get_record('notificationsagent_action', ['id' => $action->id]));

        \local_notificationsagent\plugininfo\notificationsaction::enable_plugin('messageagent', 1);
        $this->assertNull($post(editrule_form::FORM_JSON_ACTION_UPDATE));
        $parameters = $DB->get_field('notificationsagent_action', 'parameters', ['id' => $action->id]);
        $this->assertStringContainsString('Changed', $parameters);

        \local_notificationsagent\plugininfo\notificationsaction::enable_plugin('messageagent', 0);
        $this->assertNull($post(editrule_form::FORM_JSON_ACTION_DELETE));
        $this->assertFalse($DB->record_exists('notificationsagent_action', ['id' => $action->id]));
    }

    /**
     * The "shared by" label carries the course short name as plain text, through the course's filters.
     */
    public function test_shared_by_label_formats_the_course_short_name(): void {
        global $DB;

        $DB->set_field('course', 'shortname', 'A&B <b>bold</b>', ['id' => $this->coursea->id]);
        $this->setUser($this->teacher);
        $rule = rule::create_instance($this->create_rule((int) $this->coursea->id));

        $label = $rule->get_coursename_and_username_by_rule();
        $this->assertStringContainsString('A&B', $label);
        $this->assertStringNotContainsString('<b>', $label);
        $this->assertStringNotContainsString('&amp;', $label);
    }

    /**
     * Identity placeholders reach a reader only as core shows the field to them: the subject reads their own, a
     * public sink nobody's, another student nothing hidden, the teacher the site's identity fields, and the owner's
     * address by their "maildisplay" choice.
     */
    public function test_identity_placeholders_follow_core_visibility(): void {
        global $DB;

        set_config('showuseridentity', 'email');
        $DB->set_field('user', 'maildisplay', \core_user::MAILDISPLAY_HIDE, ['id' => $this->student->id]);
        $DB->set_field('user', 'maildisplay', \core_user::MAILDISPLAY_HIDE, ['id' => $this->teacher->id]);
        $other = $this->getDataGenerator()->create_and_enrol($this->coursea, 'student');
        $this->setUser($this->teacher);
        $rule = rule::create_instance($this->create_rule((int) $this->coursea->id));
        $this->setAdminUser();
        $context = new evaluationcontext();
        $context->set_rule($rule);
        $context->set_courseid((int) $this->coursea->id);
        $context->set_userid((int) $this->student->id);
        $text = json_encode(['message' => '{User_Email}|{User_Username}|{Teacher_Email}']);
        $read = fn(?int $reader): string => json_decode($rule->replace_placeholders($context, $text, $reader))->message;
        $student = \core_user::get_user($this->student->id);
        $teacher = \core_user::get_user($this->teacher->id);

        $this->assertSame($student->email . '|' . $student->username . '|', $read(null));
        $this->assertSame('||', $read(rule::PUBLIC_READER));
        $this->assertSame('||', $read((int) $other->id));
        $this->assertSame($student->email . '||' . $teacher->email, $read((int) $this->teacher->id));

        // Control of the owner's choice: shown to everybody, the student reads the teacher's address.
        $DB->set_field('user', 'maildisplay', \core_user::MAILDISPLAY_EVERYONE, ['id' => $this->teacher->id]);
        $rule = rule::create_instance($rule->get_id());
        $context->set_rule($rule);
        $this->assertSame($student->email . '|' . $student->username . '|' . $teacher->email, $read(null));
    }

    /**
     * A reader of the student's {User_Email} placeholder in course A, by reader id.
     *
     * @return callable Takes the reader id and returns what the placeholder became.
     */
    private function student_email_reader(): callable {
        $this->setUser($this->teacher);
        $rule = rule::create_instance($this->create_rule((int) $this->coursea->id));
        $this->setAdminUser();
        $context = new evaluationcontext();
        $context->set_rule($rule);
        $context->set_courseid((int) $this->coursea->id);
        $context->set_userid((int) $this->student->id);
        $text = json_encode(['message' => '{User_Email}']);

        return fn(int $reader): string => json_decode($rule->replace_placeholders($context, $text, $reader))->message;
    }

    /**
     * An identity field the site also lists in "hiddenuserfields" reaches a reader who may see identity fields only
     * with moodle/course:viewhiddenuserfields. The student hides their address, so neither "maildisplay" nor any
     * other right shows it: only the hidden-field check refuses (control: the capability given back).
     */
    public function test_identity_placeholders_ask_viewhiddenuserfields(): void {
        global $DB;

        set_config('showuseridentity', 'email');
        set_config('hiddenuserfields', 'email');
        $DB->set_field('user', 'maildisplay', \core_user::MAILDISPLAY_HIDE, ['id' => $this->student->id]);
        $read = $this->student_email_reader();
        $email = \core_user::get_user($this->student->id)->email;
        $contexta = context_course::instance($this->coursea->id);

        $this->prohibit('moodle/course:viewhiddenuserfields', 'editingteacher', true);
        $this->assertTrue(has_capability('moodle/site:viewuseridentity', $contexta, $this->teacher));
        $this->assertFalse(has_capability('moodle/course:viewhiddenuserfields', $contexta, $this->teacher));
        $this->assertSame('', $read((int) $this->teacher->id));

        $this->prohibit('moodle/course:viewhiddenuserfields', 'editingteacher', false);
        $this->assertSame($email, $read((int) $this->teacher->id));
    }

    /**
     * An address its owner hides, and that is not one of the site's identity fields, reaches a reader holding
     * moodle/course:useremail, as core's user details show it (control: the capability prohibited).
     */
    public function test_identity_placeholders_show_a_hidden_address_to_the_useremail_holder(): void {
        global $DB;

        set_config('showuseridentity', '');
        $DB->set_field('user', 'maildisplay', \core_user::MAILDISPLAY_HIDE, ['id' => $this->student->id]);
        $read = $this->student_email_reader();
        $email = \core_user::get_user($this->student->id)->email;
        $contexta = context_course::instance($this->coursea->id);

        $this->assertTrue(has_capability('moodle/course:useremail', $contexta, $this->teacher));
        $this->assertSame($email, $read((int) $this->teacher->id));

        $this->prohibit('moodle/course:useremail', 'editingteacher', true);
        $this->assertSame('', $read((int) $this->teacher->id));
    }

    /**
     * An address shown to course members only reaches a reader who is a participant now: a student whose
     * enrolment is suspended, and who holds no right that shows it otherwise, reads nothing; reactivated, they read
     * it.
     */
    public function test_identity_placeholders_show_a_course_members_address_to_participants_only(): void {
        global $DB;

        set_config('showuseridentity', '');
        $DB->set_field('user', 'maildisplay', \core_user::MAILDISPLAY_COURSE_MEMBERS_ONLY, ['id' => $this->student->id]);
        $other = $this->getDataGenerator()->create_and_enrol($this->coursea, 'student');
        $read = $this->student_email_reader();
        $email = \core_user::get_user($this->student->id)->email;
        $contexta = context_course::instance($this->coursea->id);

        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $other->id]);
        $this->assertFalse(has_capability('moodle/course:useremail', $contexta, $other));
        $this->assertTrue(is_enrolled($contexta, $other));
        $this->assertFalse(is_enrolled($contexta, $other, '', true));
        $this->assertSame('', $read((int) $other->id));

        $DB->set_field('user_enrolments', 'status', ENROL_USER_ACTIVE, ['userid' => $other->id]);
        $this->assertSame($email, $read((int) $other->id));
    }

    /**
     * An address shown to course members only is shown to a reader who shares a course with its owner, as core
     * decides: a reader enrolled in the rule's course while the address owner's enrolment is suspended shares none
     * and reads nothing; with the owner's enrolment active again they read it.
     */
    public function test_identity_placeholders_course_members_address_needs_a_shared_course(): void {
        global $DB;

        set_config('showuseridentity', '');
        $DB->set_field('user', 'maildisplay', \core_user::MAILDISPLAY_COURSE_MEMBERS_ONLY, ['id' => $this->student->id]);
        $other = $this->getDataGenerator()->create_and_enrol($this->coursea, 'student');
        $read = $this->student_email_reader();
        $email = \core_user::get_user($this->student->id)->email;
        $contexta = context_course::instance($this->coursea->id);

        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $this->student->id]);
        $this->assertFalse(has_capability('moodle/course:useremail', $contexta, $other));
        $this->assertTrue(is_enrolled($contexta, $other, '', true));
        $this->assertFalse(enrol_sharing_course($this->student->id, $other->id));
        $this->assertSame('', $read((int) $other->id));

        $DB->set_field('user_enrolments', 'status', ENROL_USER_ACTIVE, ['userid' => $this->student->id]);
        $this->assertTrue(enrol_sharing_course($this->student->id, $other->id));
        $this->assertSame($email, $read((int) $other->id));
    }

    /**
     * A rule a manager made required is not its author's to pause, edit, delete or share; who may require rules may.
     */
    public function test_a_required_rule_is_not_its_authors_to_change(): void {
        global $DB;

        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id);
        $edit = ['courseid' => $this->coursea->id, 'action' => 'edit', 'ruleid' => $ruleid];
        $this->setAdminUser();
        $forced = ['ruleid' => $ruleid, 'categories' => [], 'courses' => []];
        $this->assertNull($this->warning($this->call('set_rule_assigned_contexts', $forced + ['forced' => rule::FORCED_RULE])));
        $before = $DB->get_record('notificationsagent_rule', ['id' => $ruleid], '*', MUST_EXIST);
        $this->assertEquals(rule::FORCED_RULE, $before->forced);

        $this->setUser($this->teacher);
        $doors = [
            ['update_rule_status', ['ruleid' => $ruleid, 'status' => 1]],
            ['update_rule_share', ['ruleid' => $ruleid, 'status' => 0]],
            ['delete_rule', ['ruleid' => $ruleid]],
        ];
        foreach ($doors as [$name, $args]) {
            $this->assertSame('nopermissions', $this->warning($this->call($name, $args)), $name);
        }
        $this->assertSame('nopermissions', $this->script_error('editrule.php', $edit));
        $this->assertEquals($before, $DB->get_record('notificationsagent_rule', ['id' => $ruleid]));

        // They may still read it and copy it, and the copy is theirs.
        $contexta = context_course::instance($this->coursea->id);
        $clone = rule::require_editor_allowed($contexta, rule::RULE_CLONE, $ruleid, rule::RULE_TYPE);
        $clone->save_form($this->editor_post($clone, []));
        $this->assertEquals(rule::NONFORCED_RULE, $DB->get_field('notificationsagent_rule', 'forced', ['id' => $clone->get_id()]));

        // Control: a manager changes it, and its author does once it is no longer required.
        $manager = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->role_assign('manager', $manager->id, \context_system::instance());
        $this->setUser($manager);
        $this->assertNull($this->warning($this->call('update_rule_status', ['ruleid' => $ruleid, 'status' => 1])));
        $this->assertNull($this->warning(
            $this->call('set_rule_assigned_contexts', $forced + ['forced' => rule::NONFORCED_RULE])
        ));
        $this->setUser($this->teacher);
        $this->assertStringContainsString('Rule', $this->run_script('editrule.php', $edit));
        foreach ($doors as [$name, $args]) {
            $this->assertNull($this->warning($this->call($name, $args)), $name);
        }
        $this->assertFalse($DB->record_exists('notificationsagent_rule', ['id' => $ruleid]));
    }

    /**
     * Somebody who may require rules and nothing more changes a required rule of the course as they would any other.
     */
    public function test_a_required_rule_is_changed_by_who_may_require_it(): void {
        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id);
        \local_notificationsagent\helper\rule_assignment::set_forced($ruleid, rule::FORCED_RULE);
        $this->setAdminUser();
        \local_notificationsagent\helper\rule_assignment::set_forced($ruleid, rule::FORCED_RULE);
        $args = ['ruleid' => $ruleid, 'status' => 1];

        $this->setUser($this->teacher);
        $this->assertSame('nopermissions', $this->warning($this->call('update_rule_status', $args)));

        $roleid = create_role('Requires rules', 'requires', '');
        assign_capability('local/notificationsagent:forcerule', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $this->teacher->id, \context_system::instance());
        // The editing teacher role prohibits it in their course, and the right is asked on the site course.
        $this->setUser($this->teacher);
        $this->assertNull($this->warning($this->call('update_rule_status', $args)));
    }

    /**
     * A teacher does not rewrite, and take over, another teacher's rule for a course they do not run.
     */
    public function test_editing_a_shared_rule_asks_every_course_it_is_in(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $generator->enrol_user($this->teacher->id, $this->courseb->id, 'editingteacher');
        $this->setUser($this->teacher);
        $ruleid = $this->create_rule((int) $this->coursea->id, rule::RULE_TYPE, 'Shared rule');
        $assign = static fn(int $level, int $objectid): int => $DB->insert_record('notificationsagent_context', [
            'ruleid' => $ruleid,
            'contextid' => $level,
            'objectid' => $objectid,
        ]);
        $assign(CONTEXT_COURSE, (int) $this->courseb->id);
        $edit = ['courseid' => $this->courseb->id, 'action' => 'edit', 'ruleid' => $ruleid];
        $contextb = context_course::instance($this->courseb->id);

        $this->setUser($this->teacherb);
        $this->assertTrue(has_capability('local/notificationsagent:managecourserule', $contextb));
        $this->assertSame('nopermissions', $this->script_error('editrule.php', $edit));
        $this->assertFalse(rule::create_instance($ruleid)->get_card_options($this->courseb->id)['edit']);
        // A role in the other course is not enough while the enrolment there is suspended.
        $generator->enrol_user($this->teacherb->id, $this->coursea->id, 'editingteacher', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $this->setUser($this->teacherb);
        $contexta = context_course::instance($this->coursea->id);
        $this->assertTrue(has_capability('local/notificationsagent:managecourserule', $contexta));
        $this->assertSame('nopermissions', $this->script_error('editrule.php', $edit));

        // Control: a teacher of both courses edits it, and one of course B does once it is assigned nowhere else.
        $DB->set_field('user_enrolments', 'status', ENROL_USER_ACTIVE, ['userid' => $this->teacherb->id]);
        $this->setUser($this->teacherb);
        $this->assertStringContainsString('Shared rule', $this->run_script('editrule.php', $edit));
        $this->assertTrue((bool) rule::create_instance($ruleid)->get_card_options($this->courseb->id)['edit']);

        // A category stands for courses nobody but a manager of it answers for.
        $assigned = $assign(CONTEXT_COURSECAT, (int) $this->courseb->category);
        $this->assertSame('nopermissions', $this->script_error('editrule.php', $edit));
        $roleid = create_role('Rule manager', 'rulemanager', '');
        $categorycontext = \context_coursecat::instance($this->courseb->category);
        assign_capability('local/notificationsagent:manageallrule', CAP_ALLOW, $roleid, $categorycontext);
        role_assign($roleid, $this->teacherb->id, $categorycontext);
        $this->setUser($this->teacherb);
        $this->assertStringContainsString('Shared rule', $this->run_script('editrule.php', $edit));
        role_unassign($roleid, $this->teacherb->id, $categorycontext->id);

        $DB->delete_records('notificationsagent_context', ['id' => $assigned]);
        $DB->delete_records('notificationsagent_context', ['ruleid' => $ruleid, 'objectid' => $this->coursea->id]);
        $DB->delete_records('user_enrolments', ['userid' => $this->teacherb->id, 'status' => ENROL_USER_SUSPENDED]);
        $this->setUser($this->teacherb);
        $this->assertStringContainsString('Shared rule', $this->run_script('editrule.php', $edit));
        // The owner is asked about no other course.
        $assign(CONTEXT_COURSE, (int) $generator->create_course()->id);
        $this->setUser($this->teacher);
        $this->assertStringContainsString('Shared rule', $this->run_script('editrule.php', $edit));
    }
}
