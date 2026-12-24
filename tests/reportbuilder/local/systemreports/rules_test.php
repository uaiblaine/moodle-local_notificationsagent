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
 * Tests for the rules system report.
 *
 * @package    local_notificationsagent
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\reportbuilder\local\systemreports;

use context;
use context_course;
use context_system;
use core_reportbuilder\local\filters\select;
use core_reportbuilder\local\helpers\user_filter_manager;
use core_reportbuilder\system_report_factory;
use core_reportbuilder\table\system_report_table;
use core_reportbuilder\exception\report_access_exception;
use stdClass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the rules report can not show rows out of the context course or of other users.
 */
#[CoversClass(\local_notificationsagent\reportbuilder\local\systemreports\rules::class)]
#[CoversClass(\local_notificationsagent\local\entities\rule::class)]
#[Group('notificationsagent')]
final class rules_test extends \advanced_testcase {
    /** @var stdClass[] Courses indexed by label */
    private array $courses = [];

    /** @var stdClass[] Users indexed by label */
    private array $users = [];

    /**
     * Set up the courses, users and report rows shared by the tests.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $this->courses['a'] = $generator->create_course();
        $this->courses['b'] = $generator->create_course();

        $this->users['teacher'] = $generator->create_user();
        $this->users['student1'] = $generator->create_user();
        $this->users['student2'] = $generator->create_user();
        $this->users['studentb'] = $generator->create_user();
        $this->users['manager'] = $generator->create_user();

        $generator->enrol_user($this->users['teacher']->id, $this->courses['a']->id, 'editingteacher');
        $generator->enrol_user($this->users['student1']->id, $this->courses['a']->id, 'student');
        $generator->enrol_user($this->users['student1']->id, $this->courses['b']->id, 'student');
        $generator->enrol_user($this->users['student2']->id, $this->courses['a']->id, 'student');
        $generator->enrol_user($this->users['studentb']->id, $this->courses['b']->id, 'student');

        $managerroleid = $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        $generator->role_assign($managerroleid, $this->users['manager']->id, context_system::instance()->id);

        $ruleid = $DB->insert_record('notificationsagent_rule', [
            'name' => 'Rule',
            'description' => '',
            'status' => 0,
            'createdby' => $this->users['teacher']->id,
            'createdat' => 1700000000,
            'template' => 1,
        ]);
        $actionid = $DB->insert_record('notificationsagent_action', [
            'ruleid' => $ruleid,
            'pluginname' => 'messageagent',
            'type' => 'action',
            'parameters' => '{}',
        ]);

        $rows = [
            'a_student1' => ['a', 'student1'],
            'a_student2' => ['a', 'student2'],
            'b_student1' => ['b', 'student1'],
            'b_studentb' => ['b', 'studentb'],
        ];
        foreach ($rows as $label => [$course, $user]) {
            $DB->insert_record('notificationsagent_report', [
                'ruleid' => $ruleid,
                'userid' => $this->users[$user]->id,
                'courseid' => $this->courses[$course]->id,
                'actionid' => $actionid,
                'actiondetail' => json_encode(['row' => $label]),
                'timestamp' => 1700000000,
            ]);
        }
    }

    /**
     * Test the rows shown to each actor, with reset or manipulated filters.
     *
     * @param string $actor User label
     * @param string $contextlevel Report context: 'course' (course a) or 'system'
     * @param array $filters Filter label => value label, empty to reset the filters
     * @param string[] $expected Expected row labels
     */
    #[DataProvider('report_rows_provider')]
    public function test_report_rows(string $actor, string $contextlevel, array $filters, array $expected): void {
        $this->setUser($this->users[$actor]);

        $filtervalues = [];
        if (isset($filters['course'])) {
            $filtervalues['course:courseselector_operator'] = select::EQUAL_TO;
            $filtervalues['course:courseselector_values'] = [$this->courses[$filters['course']]->id];
        }
        if (isset($filters['user'])) {
            $filtervalues['rule:userfullname_operator'] = select::EQUAL_TO;
            $filtervalues['rule:userfullname_values'] = [$this->users[$filters['user']]->id];
        }

        $rows = $this->get_report_rows($this->get_report_context($contextlevel), $filtervalues);

        $this->assertEquals($expected, $rows);
    }

    /**
     * Data provider for the report rows of each actor.
     *
     * @return array<string, array>
     */
    public static function report_rows_provider(): array {
        return [
            'Teacher, filters reset' => [
                'teacher', 'course', [], ['a_student1', 'a_student2'],
            ],
            'Teacher, hidden course filter set to another course' => [
                'teacher', 'course', ['course' => 'b'], ['a_student1', 'a_student2'],
            ],
            'Teacher, user filter set to a user of another course' => [
                'teacher', 'course', ['user' => 'studentb'], [],
            ],
            'Student, filters reset' => [
                'student1', 'course', [], ['a_student1'],
            ],
            'Student, hidden user filter set to another user' => [
                'student1', 'course', ['user' => 'student2'], ['a_student1'],
            ],
            'Student, hidden course filter set to another course' => [
                'student1', 'course', ['course' => 'b'], ['a_student1'],
            ],
            'Manager in course, filters reset' => [
                'manager', 'course', [], ['a_student1', 'a_student2'],
            ],
            'Manager in system, filters reset' => [
                'manager', 'system', [], ['a_student1', 'a_student2', 'b_student1', 'b_studentb'],
            ],
            'Manager in system, course filter' => [
                'manager', 'system', ['course' => 'b'], ['b_student1', 'b_studentb'],
            ],
        ];
    }

    /**
     * A student does not read what a rule wrote to somebody else about them, nor learns of it from a filter.
     */
    public function test_a_message_to_somebody_else_is_not_the_students_to_read(): void {
        global $DB;

        $record = $DB->get_record('notificationsagent_report', [
            'courseid' => $this->courses['a']->id,
            'userid' => $this->users['student1']->id,
        ]);
        unset($record->id);
        $teacherid = (int) $this->users['teacher']->id;
        $studentid = (int) $this->users['student1']->id;
        // The id as the form stores it, as a restore does, and with an error noted after it.
        $details = [
            'to_teacher' => ['user' => (string) $teacherid],
            'to_teacher_number' => ['user' => $teacherid],
            'to_teacher_failed' => ['user' => (string) $teacherid, 'error' => 'Failed'],
            'to_longer_id' => ['user' => $studentid . '0'],
            'to_student' => ['user' => (string) $studentid],
            'to_student_number' => ['user' => $studentid],
            'to_student_failed' => ['user' => $studentid, 'error' => 'Failed'],
            'quotes_the_key' => ['message' => '"user":"' . $teacherid . '"'],
        ];
        foreach ($details as $label => $detail) {
            $record->actiondetail = json_encode(['row' => $label] + $detail);
            $DB->insert_record('notificationsagent_report', $record);
        }
        $context = $this->get_report_context('course');

        $this->setUser($this->users['student1']);
        $own = ['a_student1', 'quotes_the_key', 'to_student', 'to_student_failed', 'to_student_number'];
        $this->assertSame($own, $this->get_report_rows($context, []));
        $probe = [
            'rule:actiondetail_operator' => \core_reportbuilder\local\filters\text::CONTAINS,
            'rule:actiondetail_value' => 'to_teacher',
        ];
        $this->assertSame([], $this->get_report_rows($context, $probe));

        // Control: whoever sees the course's report reads them.
        $this->setUser($this->users['teacher']);
        $this->assertSame(['to_teacher', 'to_teacher_failed', 'to_teacher_number'], $this->get_report_rows($context, $probe));
    }

    /**
     * Test the filters shown to each actor and the user filter options.
     *
     * @param string $actor User label
     * @param string $contextlevel Report context: 'course' (course a) or 'system'
     * @param bool $hascoursefilter Whether the course filter is shown
     * @param string[]|null $expectedusers Expected user filter labels, null if the user filter is hidden
     */
    #[DataProvider('filter_options_provider')]
    public function test_filter_options(
        string $actor,
        string $contextlevel,
        bool $hascoursefilter,
        ?array $expectedusers
    ): void {
        global $PAGE;

        $this->setUser($this->users[$actor]);
        $context = $this->get_report_context($contextlevel);
        $PAGE->set_context($context);

        $report = system_report_factory::create(rules::class, $context);

        $this->assertNotNull($report->get_filter('rule:rulename'));
        $this->assertSame($hascoursefilter, $report->get_filter('course:courseselector') !== null);

        $userfilter = $report->get_filter('rule:userfullname');
        if ($expectedusers === null) {
            $this->assertNull($userfilter);
        } else {
            $this->assertNotNull($userfilter);
            $this->assertEqualsCanonicalizing(
                $this->get_ids($this->users, $expectedusers),
                array_keys($userfilter->get_options())
            );
        }
    }

    /**
     * Data provider for the filters of each actor.
     *
     * @return array<string, array>
     */
    public static function filter_options_provider(): array {
        return [
            'Teacher in course' => [
                'teacher', 'course', false, ['student1', 'student2'],
            ],
            'Student in course' => [
                'student1', 'course', false, null,
            ],
            'Manager in course' => [
                'manager', 'course', false, ['student1', 'student2'],
            ],
            'Manager in system' => [
                'manager', 'system', true, ['student1', 'student2', 'studentb'],
            ],
        ];
    }

    /**
     * Core builds the report in whatever context the client names: only the system and the course contexts
     * read rows. A category manager, a course manager and a student reach the report through a module or a
     * category context they hold the capabilities in, and are refused, beside the same actors on the course.
     *
     * @param string $actor User label
     * @param string $levelname Context of the attempt: 'category' or 'module'
     */
    #[DataProvider('foreign_context_provider')]
    public function test_report_refuses_contexts_other_than_system_and_course(string $actor, string $levelname): void {
        $generator = $this->getDataGenerator();
        $module = $generator->create_module('page', ['course' => $this->courses['a']->id]);
        $context = $levelname === 'category'
            ? \context_coursecat::instance($this->courses['a']->category)
            : \context_module::instance($module->cmid);

        // A role assignable at the attempted level that holds the report's capabilities there.
        $roleid = create_role('Reporter', 'reporter', '', '');
        set_role_contextlevels($roleid, [$context->contextlevel]);
        foreach (['viewassistantreport', 'manageallrule', 'viewcourserule'] as $capability) {
            assign_capability('local/notificationsagent:' . $capability, CAP_ALLOW, $roleid, $context->id, true);
        }
        $generator->role_assign($roleid, $this->users['teacher']->id, $context->id);
        $generator->role_assign($roleid, $this->users['student1']->id, $context->id);
        $this->setUser($this->users[$actor]);

        $this->assertTrue(has_capability('local/notificationsagent:viewassistantreport', $context));
        try {
            system_report_factory::create(rules::class, $context);
            $this->fail('A report in a ' . $levelname . ' context must be refused.');
        } catch (report_access_exception $e) {
            $this->assertInstanceOf(report_access_exception::class, $e);
        }

        // Control: the same actor reads the legitimate rows of the course context.
        $rows = $this->get_report_rows(context_course::instance($this->courses['a']->id), []);
        $this->assertNotEmpty($rows);
    }

    /**
     * Data provider for the contexts a client can name.
     *
     * @return array<string, array>
     */
    public static function foreign_context_provider(): array {
        return [
            'Teacher, category' => ['teacher', 'category'],
            'Teacher, module' => ['teacher', 'module'],
            'Student, module' => ['student1', 'module'],
        ];
    }

    /**
     * The rows query alone fails closed outside the two levels: with the access check opened, a report in
     * a module context still reads nothing, and the same opened report on the course reads its rows.
     */
    public function test_report_rows_are_empty_outside_system_and_course_without_the_access_check(): void {
        require_once(__DIR__ . '/../../../fixtures/rules_unchecked.php');
        $module = $this->getDataGenerator()->create_module('page', ['course' => $this->courses['a']->id]);
        $this->setAdminUser();

        $this->assertSame([], $this->get_report_rows(\context_module::instance($module->cmid), [], rules_unchecked::class));
    }

    /**
     * Control of the test above: the same opened report on the course context reads the course's rows.
     */
    public function test_opened_report_reads_the_course_rows(): void {
        require_once(__DIR__ . '/../../../fixtures/rules_unchecked.php');
        $this->setAdminUser();

        $this->assertSame(
            ['a_student1', 'a_student2'],
            $this->get_report_rows(context_course::instance($this->courses['a']->id), [], rules_unchecked::class)
        );
    }

    /**
     * A teacher whose enrolment is suspended keeps the capability and is refused by the report's own door.
     */
    public function test_report_refuses_a_teacher_with_a_suspended_enrolment(): void {
        global $DB;

        $context = context_course::instance($this->courses['a']->id);
        $teacher = $this->users['teacher'];
        $this->setUser($teacher);
        $this->assertNotNull($this->open_report($context));

        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $teacher->id]);
        accesslib_clear_all_caches_for_unit_testing();
        $this->setUser($teacher);
        // The convenient fact is true; the right one refuses.
        $this->assertTrue(has_capability('local/notificationsagent:viewassistantreport', $context));
        try {
            $this->open_report($context);
            $this->fail('A lapsed teacher must be refused.');
        } catch (report_access_exception $e) {
            $this->assertInstanceOf(report_access_exception::class, $e);
        }

        // Control: the same call after the enrolment is active again.
        $DB->set_field('user_enrolments', 'status', ENROL_USER_ACTIVE, ['userid' => $teacher->id]);
        $this->assertNotNull($this->open_report($context));
    }

    /**
     * A participant of a hidden course is refused, and allowed again once the course is visible.
     */
    public function test_report_refuses_a_student_of_a_hidden_course(): void {
        global $DB;

        $context = context_course::instance($this->courses['a']->id);
        $student = $this->users['student1'];
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('local/notificationsagent:viewassistantreport', CAP_ALLOW, $roleid, $context->id, true);
        $this->setUser($student);
        $this->assertTrue(has_capability('local/notificationsagent:viewassistantreport', $context));
        $this->assertNotNull($this->open_report($context));

        course_change_visibility($context->instanceid, false);
        $this->assertFalse(has_capability('moodle/course:viewhiddencourses', $context));
        try {
            $this->open_report($context);
            $this->fail('A student of a hidden course must be refused.');
        } catch (report_access_exception $e) {
            $this->assertInstanceOf(report_access_exception::class, $e);
        }

        course_change_visibility($context->instanceid, true);
        $this->assertNotNull($this->open_report($context));
    }

    /**
     * Somebody with a role in the course and no enrolment is refused even where a guest method has no password,
     * and the administrator, who only views, is admitted.
     */
    public function test_report_refuses_a_role_without_enrolment_and_admits_the_administrator(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $this->courses['a'];
        $context = context_course::instance($course->id);
        $guestplugin = enrol_get_plugin('guest');
        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'guest'], '*', MUST_EXIST);
        $guestplugin->update_status($instance, ENROL_INSTANCE_ENABLED);
        $DB->set_field('enrol', 'password', '', ['id' => $instance->id]);

        $outsider = $generator->create_user();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $generator->role_assign($roleid, $outsider->id, $context->id);
        $this->setUser($outsider);
        $this->assertTrue(has_capability('local/notificationsagent:viewassistantreport', $context));
        $this->assertTrue(can_access_course($course, null, '', true));
        try {
            $this->open_report($context);
            $this->fail('A role without enrolment must be refused.');
        } catch (report_access_exception $e) {
            $this->assertInstanceOf(report_access_exception::class, $e);
        }

        // Control: enrolled actively, the same call is accepted; the administrator is admitted without enrolment.
        $generator->enrol_user($outsider->id, $course->id, 'editingteacher');
        $this->assertNotNull($this->open_report($context));
        $this->setAdminUser();
        $this->assertNotNull($this->open_report($context));
    }

    /**
     * Open the rules report as the current user through the door core's download script uses.
     *
     * The manager caches an instance per report and user, so the cache is dropped to see the current facts.
     *
     * @param context_course $context The report's course.
     * @return \core_reportbuilder\system_report
     */
    private function open_report(context_course $context): \core_reportbuilder\system_report {
        \core_reportbuilder\manager::reset_caches();
        $report = system_report_factory::create(rules::class, $context);
        $report->require_can_view();
        return $report;
    }

    /**
     * Get the report context for the given level.
     *
     * @param string $contextlevel 'course' (course a) or 'system'
     * @return context
     */
    private function get_report_context(string $contextlevel): context {
        if ($contextlevel === 'course') {
            return context_course::instance($this->courses['a']->id);
        }
        return context_system::instance();
    }

    /**
     * Get the ids of the given labels.
     *
     * @param stdClass[] $records Records indexed by label
     * @param string[] $labels
     * @return int[]
     */
    private function get_ids(array $records, array $labels): array {
        return array_map(static fn(string $label): int => (int) $records[$label]->id, $labels);
    }

    /**
     * Get the row labels returned by the report for the current user.
     *
     * @param context $context Report context
     * @param array $filtervalues Filter values, empty to reset the filters
     * @param string $class Report class
     * @return string[] Sorted row labels
     */
    private function get_report_rows(context $context, array $filtervalues, string $class = rules::class): array {
        global $PAGE;

        $report = system_report_factory::create($class, $context);
        $reportid = $report->get_report_persistent()->get('id');

        if ($filtervalues) {
            user_filter_manager::set($reportid, $filtervalues);
        } else {
            user_filter_manager::reset($reportid);
        }

        $PAGE->set_url('/');
        $table = system_report_table::create($reportid, []);
        $table->guess_base_url();
        $table->setup();
        $table->query_db(0, false);

        $rows = [];
        foreach ($table->rawdata as $record) {
            foreach ((array) $record as $alias => $value) {
                if (str_ends_with($alias, '_actiondetail')) {
                    $rows[] = json_decode($value)->row;
                }
            }
        }
        $table->close_recordset();
        sort($rows);

        return $rows;
    }
}
