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

namespace local_notificationsagent\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Testing privacy provider class
 */
#[CoversClass(\local_notificationsagent\privacy\provider::class)]
#[CoversClass(\local_notificationsagent\local\rule_eraser::class)]
#[Group('notificationsagent')]
final class provider_test extends \advanced_testcase {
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
     *  Random id for activity
     */
    public const CMID = 246000;
    /**
     * Component name
     */
    public const COMPONENT = 'local_notificationsagent';

    /**
     * Settin up test context
     *
     * @return void
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        global $DB;
        $rule = new rule();
        self::$rule = $rule;
        self::$user = self::getDataGenerator()->create_user();
        self::$course = self::getDataGenerator()->create_course();
        self::getDataGenerator()->enrol_user(self::$user->id, self::$course->id);

        $report = new \stdClass();
        $report->ruleid = 1;
        $report->userid = self::$user->id;
        $report->courseid = self::$course->id;
        $report->actionid = self::CMID;
        $report->actiondetail = '{"title":"Tïtulo","message":"mensaje"}';
        $report->timestamp = time();

        $result = $DB->insert_record('notificationsagent_report', $report);
        $this->assertIsInt($result);

        $rule = new \stdClass();
        $rule->ruleid = 1;
        $rule->createdby = self::$user->id;
        $rule->createdat = time();
        $result = $ruleid = $DB->insert_record('notificationsagent_rule', $rule);
        $this->assertIsInt($result);

        $launched = new \stdClass();
        $launched->ruleid = $ruleid;
        $launched->courseid = self::$course->id;
        $launched->userid = self::$user->id;
        $launched->timesfired = 3;
        $launched->timecreated = time();
        $launched->timemodified = time();
        $result = $DB->insert_record('notificationsagent_launched', $launched);
        $this->assertIsInt($result);

        $cache = new \stdClass();
        $cache->userid = self::$user->id;
        $cache->courseid = self::$course->id;
        $cache->conditionid = 2;
        $result = $DB->insert_record('notificationsagent_cache', $cache);
        $this->assertIsInt($result);

        $triggers = new \stdClass();
        $triggers->userid = self::$user->id;
        $triggers->ruleid = $ruleid;
        $triggers->conditionid = 2;
        $triggers->courseid = self::$course->id;
        $result = $DB->insert_record('notificationsagent_triggers', $triggers);
        $this->assertIsInt($result);

        $context = new \stdClass();
        $context->ruleid = $ruleid;
        $context->contextid = CONTEXT_COURSE;
        $context->objectid = self::$course->id;
        $result = $DB->insert_record('notificationsagent_context', $context);
        $this->assertIsInt($result);
    }

    /**
     * Test provider metadata
     *
     * @return void
     */
    public function test_get_metadata(): void {
        $collection = new collection(self::COMPONENT);
        $result = provider::get_metadata($collection);
        $this->assertNotEmpty($collection);
        $this->assertSame($collection, $result);
        $this->assertInstanceOf(collection::class, $result);
    }

    /**
     * Test get context for user id
     *
     * @return void
     */
    public function test_get_contexts_for_userid(): void {
        $context = \context_course::instance(self::$course->id);
        $contextlist = provider::get_contexts_for_userid(self::$user->id);
        // Expect one item.
        $this->assertCount(1, $contextlist);
        // We should have the user context of our test user.
        $this->assertSame($context, $contextlist->current());
    }

    /**
     * Test get users in context
     *
     * @return void
     */
    public function test_get_users_in_context(): void {
        $context = \context_course::instance(self::$course->id);
        $userlist = new userlist($context, self::COMPONENT);
        provider::get_users_in_context($userlist);
        $this->assertEquals(self::$user->id, $userlist->get_userids()[0]);

        $context = \context_user::instance(self::$user->id);
        $userlist = new userlist($context, self::COMPONENT);
        provider::get_users_in_context($userlist);
        $this->assertEmpty($userlist->get_userids());
    }

    /**
     * Test delete users in context
     *
     * @return void
     */
    public function test_delete_data_for_all_users_in_context(): void {
        global $DB;
        $report = $DB->get_records('notificationsagent_report', ['courseid' => self::$course->id]);
        $launched = $DB->get_records('notificationsagent_launched', ['userid' => self::$user->id]);
        $triggers = $DB->get_records('notificationsagent_triggers', ['userid' => self::$user->id]);
        $params = ['objectid' => self::$course->id, 'contextid' => CONTEXT_COURSE];
        $contexts = $DB->get_records('notificationsagent_context', $params, '', 'ruleid');

        foreach ($contexts as $context) {
            $getrule = $DB->get_records('notificationsagent_rule', ['id' => $context->ruleid, 'createdby' => self::$user->id]);
            $this->assertNotEmpty($getrule);
        }

        $this->assertNotEmpty($report);
        $this->assertNotEmpty($launched);
        $this->assertNotEmpty($triggers);
        $context = \context_course::instance(self::$course->id);
        provider::delete_data_for_all_users_in_context($context);

        $deletereport = $DB->get_records('notificationsagent_report', ['courseid' => self::$course->id]);
        $deletelaunched = $DB->get_records('notificationsagent_launched', ['userid' => self::$user->id]);
        $deletetriggers = $DB->get_records('notificationsagent_triggers', ['userid' => self::$user->id]);
        $rulestodelete = $DB->get_records('notificationsagent_context', $params, '', 'id');

        foreach ($rulestodelete as $ruletodelete) {
            $deleterule = $DB->get_records('notificationsagent_rule', ['id' => $ruletodelete->id]);
            $this->assertEmpty($deleterule);
        }

        $this->assertEmpty($deletereport);
        $this->assertEmpty($deletelaunched);
        $this->assertEmpty($deletetriggers);
    }

    /**
     * Test for deleting data of user
     *
     * @return void
     */
    public function test_delete_data_for_user(): void {
        global $DB;
        $contextlist = provider::get_contexts_for_userid(self::$user->id);
        $emptyapprvlist = new approved_contextlist(self::$user, 'mod_quiz', [$contextlist->get_contexts()[0]->id]);
        provider::delete_data_for_user($emptyapprvlist);
        $report = $DB->get_records('notificationsagent_report', ['courseid' => self::$course->id]);
        $launched = $DB->get_records('notificationsagent_launched', ['userid' => self::$user->id]);
        $triggers = $DB->get_records('notificationsagent_triggers', ['userid' => self::$user->id]);
        $params = ['objectid' => self::$course->id, 'contextid' => CONTEXT_COURSE];
        $contexts = $DB->get_records('notificationsagent_context', $params, '', 'ruleid');
        foreach ($contexts as $context) {
            $getrule = $DB->get_records('notificationsagent_rule', ['id' => $context->ruleid, 'createdby' => self::$user->id]);
            $this->assertNotEmpty($getrule);
        }

        $this->assertNotEmpty($report);
        $this->assertNotEmpty($report);
        $this->assertNotEmpty($launched);
        $this->assertNotEmpty($triggers);
        $this->assertNotEmpty($contextlist);
        $apprvlist = new approved_contextlist(self::$user, self::COMPONENT, [$contextlist->get_contexts()[0]->id]);
        $this->assertNotEmpty($apprvlist);
        provider::delete_data_for_user($apprvlist);
        $deletereport = $DB->get_records('notificationsagent_report', ['courseid' => self::$course->id]);
        $deletedlaunched = $DB->get_records('notificationsagent_launched', ['userid' => self::$user->id]);
        $deletedtriggers = $DB->get_records('notificationsagent_triggers', ['userid' => self::$user->id]);
        foreach ($contexts as $context) {
            $deletedrule = $DB->get_records('notificationsagent_rule', ['id' => $context->ruleid, 'createdby' => self::$user->id]);
            $this->assertEmpty($deletedrule);
        }
        $this->assertEmpty($deletereport);
        $this->assertEmpty($deletedtriggers);
        $this->assertEmpty($deletedlaunched);
    }

    /**
     * Test for deleting data of users
     *
     * @return void
     */
    public function test_delete_data_for_users(): void {
        global $DB;
        $context = \context_course::instance(self::$course->id);
        $apprvlist = new approved_userlist($context, self::COMPONENT, [self::$user->id]);
        $report = $DB->get_records('notificationsagent_report', ['courseid' => self::$course->id]);
        $launched = $DB->get_records('notificationsagent_launched', ['userid' => self::$user->id]);
        $triggers = $DB->get_records('notificationsagent_triggers', ['userid' => self::$user->id]);
        $params = ['objectid' => self::$course->id, 'contextid' => CONTEXT_COURSE];
        $contexts = $DB->get_records('notificationsagent_context', $params, '', 'ruleid');
        foreach ($contexts as $context) {
            $getrule = $DB->get_records('notificationsagent_rule', ['id' => $context->ruleid, 'createdby' => self::$user->id]);
            $this->assertNotEmpty($getrule);
        }

        $this->assertNotEmpty($report);
        $this->assertNotEmpty($report);
        $this->assertNotEmpty($launched);
        $this->assertNotEmpty($triggers);

        provider::delete_data_for_users($apprvlist);
        $deletereport = $DB->get_records('notificationsagent_report', ['courseid' => self::$course->id]);
        $deletedlaunched = $DB->get_records('notificationsagent_launched', ['userid' => self::$user->id]);
        $deletedtriggers = $DB->get_records('notificationsagent_triggers', ['userid' => self::$user->id]);
        $contexts = $DB->get_records('notificationsagent_context', $params, '', 'ruleid');
        foreach ($contexts as $context) {
            $deletedrule = $DB->get_records('notificationsagent_rule', ['id' => $context->ruleid, 'createdby' => self::$user->id]);
            $this->assertEmpty($deletedrule);
        }
        $this->assertEmpty($deletereport);
        $this->assertEmpty($deletedtriggers);
        $this->assertEmpty($deletedlaunched);
    }

    /**
     * Test for exporting data of user
     *
     * @return void
     */
    public function test_export_user_data(): void {
        $contextlist = provider::get_contexts_for_userid(self::$user->id);
        $apprvlist = new approved_contextlist(self::$user, self::COMPONENT, [$contextlist->get_contexts()[0]->id]);
        $this->assertNotEmpty($apprvlist);
        $this->assertEquals(self::COMPONENT, $apprvlist->get_component());

        provider::export_user_data($apprvlist);

        $tables = [
            'notificationsagent_rule',
            'notificationsagent_launched',
            'notificationsagent_cache',
            'notificationsagent_triggers',
            'notificationsagent_report',
        ];
        foreach ($tables as $table) {
            foreach ($contextlist as $context) {
                $data = writer::with_context($context)->get_data(
                    [$table]
                );
                $this->assertNotEmpty($data);
            }
        }

        $delapprvlist = new approved_contextlist(self::$user, 'mod_quiz', [$contextlist->get_contexts()[0]->id]);
        provider::export_user_data($delapprvlist);
        $this->assertEquals('mod_quiz', $delapprvlist->get_component());
        $this->assertNotEmpty($delapprvlist);
    }

    /**
     * The plugin and every subplugin found in the tree answer core's compliance check.
     *
     * Core's own compliance test sweeps every component but is not in this plugin's suite, which is all
     * moodle-plugin-ci runs ({@see \core_privacy\manager::component_is_compliant()}). The subplugins are
     * listed from the tree, so a new one is checked without editing this test.
     *
     * @return void
     */
    public function test_every_component_is_compliant(): void {
        $manager = new \core_privacy\manager();
        $components = [self::COMPONENT];
        foreach (['notificationscondition', 'notificationsaction'] as $type) {
            foreach (array_keys(\core_component::get_plugin_list($type)) as $name) {
                $components[] = $type . '_' . $name;
            }
        }
        $this->assertGreaterThan(25, count($components));

        foreach ($components as $component) {
            $this->assertTrue($manager->component_is_compliant($component), $component);
        }
    }

    /**
     * Purging one course keeps a rule assigned to another course, and erases a rule assigned to it alone.
     *
     * @return void
     */
    public function test_course_purge_detaches_shared_rules_and_erases_the_rest(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $coursea = $generator->create_course();
        $courseb = $generator->create_course();
        $teacher = $generator->create_user();
        $student = $generator->create_user();
        $shared = $this->create_rule_rows($teacher->id, [$coursea->id, $courseb->id], [$student->id]);
        $only = $this->create_rule_rows($teacher->id, [$coursea->id], [$student->id]);

        (new \core_privacy\manager())->delete_data_for_all_users_in_context(\context_course::instance($coursea->id));

        // The rule assigned to course A alone is gone with everything that names it.
        $this->assertFalse($DB->record_exists('notificationsagent_rule', ['id' => $only->ruleid]));
        foreach (['condition', 'action', 'context', 'triggers', 'launched', 'report'] as $table) {
            $this->assertFalse($DB->record_exists('notificationsagent_' . $table, ['ruleid' => $only->ruleid]), $table);
        }
        $this->assertFalse($DB->record_exists('notificationsagent_cache', ['conditionid' => $only->conditionid]));

        // Control: the shared rule stays whole for course B and loses only course A.
        $this->assertTrue($DB->record_exists('notificationsagent_rule', ['id' => $shared->ruleid]));
        $this->assertTrue($DB->record_exists('notificationsagent_condition', ['ruleid' => $shared->ruleid]));
        $this->assertTrue($DB->record_exists('notificationsagent_action', ['ruleid' => $shared->ruleid]));
        $this->assertEquals(
            [$courseb->id],
            array_values($DB->get_fieldset_select('notificationsagent_context', 'objectid', 'ruleid = ?', [$shared->ruleid]))
        );
        foreach (['triggers', 'launched', 'report', 'cache'] as $table) {
            $this->assertTrue($DB->record_exists('notificationsagent_' . $table, ['courseid' => $courseb->id]), $table);
            $this->assertFalse($DB->record_exists('notificationsagent_' . $table, ['courseid' => $coursea->id]), $table);
        }
    }

    /**
     * A user with only launched, trigger and cache rows is found, and erasing them leaves other users' rows.
     *
     * @return void
     */
    public function test_rows_without_a_report_are_found_and_erased(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_user();
        $subject = $generator->create_user();
        $other = $generator->create_user();
        $rule = $this->create_rule_rows($teacher->id, [$course->id], [$subject->id, $other->id], false);
        $context = \context_course::instance($course->id);
        $this->assertFalse($DB->record_exists('notificationsagent_report', ['userid' => $subject->id]));

        $contextlist = $this->get_contexts_for_userid((int) $subject->id, self::COMPONENT);
        $this->assertEquals([$context->id], $contextlist->get_contextids());
        $userlist = new userlist($context, self::COMPONENT);
        provider::get_users_in_context($userlist);
        $this->assertContains((int) $subject->id, $userlist->get_userids());

        $approved = new approved_contextlist($subject, self::COMPONENT, $contextlist->get_contextids());
        provider::delete_data_for_user($approved);

        foreach (['launched', 'triggers', 'cache'] as $table) {
            $this->assertFalse($DB->record_exists('notificationsagent_' . $table, ['userid' => $subject->id]), $table);
            // Control: the same rows of another user of the course stay.
            $this->assertTrue($DB->record_exists('notificationsagent_' . $table, ['userid' => $other->id]), $table);
        }
        $this->assertTrue($DB->record_exists('notificationsagent_rule', ['id' => $rule->ruleid]));
    }

    /**
     * A rule's creator is found in the course the rule is assigned to, not in a context whose instance id is the rule id.
     *
     * @return void
     */
    public function test_rule_creator_is_found_where_the_rule_is_assigned(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_user();
        $colleague = $generator->create_user();
        $own = $this->create_rule_rows($teacher->id, [$course->id], [], false);
        $kept = $this->create_rule_rows($colleague->id, [$course->id], [], false);
        $context = \context_course::instance($course->id);

        $this->assertEquals([$context->id], $this->get_contexts_for_userid((int) $teacher->id, self::COMPONENT)->get_contextids());
        $userlist = new userlist($context, self::COMPONENT);
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([(int) $teacher->id, (int) $colleague->id], $userlist->get_userids());

        provider::delete_data_for_users(new approved_userlist($context, self::COMPONENT, [$teacher->id]));

        $this->assertFalse($DB->record_exists('notificationsagent_rule', ['id' => $own->ruleid]));
        $this->assertFalse($DB->record_exists('notificationsagent_action', ['ruleid' => $own->ruleid]));
        // Control: the colleague's rule in the same course stays.
        $this->assertTrue($DB->record_exists('notificationsagent_rule', ['id' => $kept->ruleid]));
        $this->assertTrue($DB->record_exists('notificationsagent_action', ['ruleid' => $kept->ruleid]));
    }

    /**
     * Each course's export carries that course's rows only.
     *
     * @return void
     */
    public function test_export_keeps_each_course_to_its_own_rows(): void {
        $generator = $this->getDataGenerator();
        $course1 = $generator->create_course();
        $course2 = $generator->create_course();
        $teacher = $generator->create_user();
        $subject = $generator->create_user();
        $this->create_rule_rows($teacher->id, [$course1->id, $course2->id], [$subject->id]);
        $context1 = \context_course::instance($course1->id);
        $context2 = \context_course::instance($course2->id);

        provider::export_user_data(new approved_contextlist($subject, self::COMPONENT, [$context1->id, $context2->id]));

        foreach ([[$context1, $course1->id], [$context2, $course2->id]] as [$context, $courseid]) {
            $records = writer::with_context($context)->get_data(['notificationsagent_report'])->records;
            $this->assertCount(1, $records);
            $this->assertEquals($courseid, reset($records)->courseid);
        }
    }

    /**
     * A rule assigned nowhere is its creator's data in the system context.
     *
     * @return void
     */
    public function test_unassigned_rule_is_found_and_erased_in_the_system_context(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_user();
        $orphan = $this->create_rule_rows($teacher->id, [], [], false);
        $assigned = $this->create_rule_rows($teacher->id, [$course->id], [], false);

        $contextids = $this->get_contexts_for_userid((int) $teacher->id, self::COMPONENT)->get_contextids();
        $this->assertEqualsCanonicalizing(
            [\context_system::instance()->id, \context_course::instance($course->id)->id],
            $contextids
        );

        provider::delete_data_for_user(
            new approved_contextlist($teacher, self::COMPONENT, [\context_system::instance()->id])
        );

        $this->assertFalse($DB->record_exists('notificationsagent_rule', ['id' => $orphan->ruleid]));
        $this->assertFalse($DB->record_exists('notificationsagent_action', ['ruleid' => $orphan->ruleid]));
        // Control: the rule still assigned to a course belongs to that course's context and stays.
        $this->assertTrue($DB->record_exists('notificationsagent_rule', ['id' => $assigned->ruleid]));
    }

    /**
     * The users of the system context are the creators of rules assigned nowhere, as core's manager asks them;
     * the creator of an assigned rule is a user of its course instead.
     *
     * @return void
     */
    public function test_users_in_the_system_context_are_creators_of_unassigned_rules(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $orphanowner = $generator->create_user();
        $assignedowner = $generator->create_user();
        $this->create_rule_rows($orphanowner->id, [], [], false);
        $this->create_rule_rows($assignedowner->id, [$course->id], [], false);
        $manager = new \core_privacy\manager();

        // The collection holds no list for a component that names nobody: read that as an empty list, not an error.
        $system = $manager->get_users_in_context(\context_system::instance())->get_userlist_for_component(self::COMPONENT);
        $this->assertEquals([(int) $orphanowner->id], $system ? $system->get_userids() : []);

        // Control: the course lists the creator of the rule assigned to it.
        $incourse = $manager->get_users_in_context(\context_course::instance($course->id))
            ->get_userlist_for_component(self::COMPONENT);
        $this->assertEquals([(int) $assignedowner->id], $incourse ? $incourse->get_userids() : []);
    }

    /**
     * A row of a generic trigger, run for every user of the course, carries -1 and names nobody.
     *
     * @return void
     */
    public function test_generic_rows_name_nobody_in_the_course(): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_user();
        $subject = $generator->create_user();
        $this->create_rule_rows($teacher->id, [$course->id], [notificationsagent::GENERIC_USERID, $subject->id]);

        $userlist = (new \core_privacy\manager())->get_users_in_context(\context_course::instance($course->id))
            ->get_userlist_for_component(self::COMPONENT);
        $this->assertEqualsCanonicalizing([(int) $teacher->id, (int) $subject->id], $userlist->get_userids());
    }

    /**
     * Deleting a course through core drops its assignment of every rule, the rows of the course and the rules
     * assigned to it alone; a rule also assigned to another course keeps that course's rows.
     *
     * @return void
     */
    public function test_course_deletion_through_core_detaches_its_rules(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $coursea = $generator->create_course();
        $courseb = $generator->create_course();
        $teacher = $generator->create_user();
        $student = $generator->create_user();
        $shared = $this->create_rule_rows($teacher->id, [$coursea->id, $courseb->id], [$student->id]);
        $only = $this->create_rule_rows($teacher->id, [$coursea->id], [$student->id]);

        delete_course($coursea, false);

        $this->assertFalse($DB->record_exists('notificationsagent_rule', ['id' => $only->ruleid]));
        $this->assertFalse($DB->record_exists('notificationsagent_context', ['objectid' => $coursea->id]));
        foreach (['triggers', 'launched', 'report', 'cache'] as $table) {
            $this->assertFalse($DB->record_exists('notificationsagent_' . $table, ['courseid' => $coursea->id]), $table);
            // Control: course B's rows of the shared rule stay.
            $this->assertTrue($DB->record_exists('notificationsagent_' . $table, ['courseid' => $courseb->id]), $table);
        }
        $this->assertTrue($DB->record_exists('notificationsagent_rule', ['id' => $shared->ruleid]));
    }

    /**
     * Get the contexts of a user through core's privacy manager, as a data request does.
     *
     * @param int $userid User id
     * @param string $component Component
     * @return \core_privacy\local\request\contextlist
     */
    private function get_contexts_for_userid(int $userid, string $component): \core_privacy\local\request\contextlist {
        $collection = (new \core_privacy\manager())->get_contexts_for_userid($userid);
        $contextlist = $collection->get_contextlist_for_component($component);

        return $contextlist ?? new \core_privacy\local\request\contextlist();
    }

    /**
     * Insert a rule with a condition and an action, assigned to courses, with rows for users in each course.
     *
     * @param int $creatorid Rule creator
     * @param int[] $courseids Courses the rule is assigned to; none for an unassigned rule
     * @param int[] $userids Users with trigger, launched and cache rows in each course
     * @param bool $withreport Also give each user a report row
     * @return \stdClass ruleid, conditionid, actionid
     */
    private function create_rule_rows(int $creatorid, array $courseids, array $userids, bool $withreport = true): \stdClass {
        global $DB;

        $ruleid = $DB->insert_record('notificationsagent_rule', (object) [
            'name' => 'Rule of ' . $creatorid,
            'createdby' => $creatorid,
            'createdat' => time(),
            'deleted' => $courseids ? 0 : 1,
        ]);
        $conditionid = $DB->insert_record('notificationsagent_condition', (object) [
            'ruleid' => $ruleid,
            'pluginname' => 'coursestart',
            'type' => 'condition',
            'parameters' => '{"time":0}',
        ]);
        $actionid = $DB->insert_record('notificationsagent_action', (object) [
            'ruleid' => $ruleid,
            'pluginname' => 'messageagent',
            'type' => 'action',
            'parameters' => '{"title":"T","message":{"text":"Authored text"}}',
        ]);
        foreach ($courseids as $courseid) {
            $DB->insert_record('notificationsagent_context', (object) [
                'ruleid' => $ruleid,
                'contextid' => CONTEXT_COURSE,
                'objectid' => $courseid,
            ]);
            foreach ($userids as $userid) {
                $row = ['ruleid' => $ruleid, 'courseid' => $courseid, 'userid' => $userid];
                $DB->insert_record('notificationsagent_triggers', (object) ($row + [
                    'conditionid' => $conditionid,
                    'startdate' => 1,
                ]));
                $DB->insert_record('notificationsagent_launched', (object) ($row + [
                    'timesfired' => 1,
                    'timecreated' => 1,
                    'timemodified' => 1,
                ]));
                $DB->insert_record('notificationsagent_cache', (object) [
                    'conditionid' => $conditionid,
                    'pluginname' => 'coursestart',
                    'courseid' => $courseid,
                    'userid' => $userid,
                    'startdate' => 1,
                ]);
                if ($withreport) {
                    $DB->insert_record('notificationsagent_report', (object) ($row + [
                        'actionid' => $actionid,
                        'actiondetail' => 'Sent text',
                        'timestamp' => 1,
                    ]));
                }
            }
        }

        return (object) ['ruleid' => (int) $ruleid, 'conditionid' => (int) $conditionid, 'actionid' => (int) $actionid];
    }

    /**
     * A person a rule writes to is found, exported and erased wherever the rule lives, as whoever wrote it is.
     */
    public function test_the_recipient_a_rule_names(): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $othercourse = $generator->create_course();
        [$teacher, $tutor, $kept] = [$generator->create_user(), $generator->create_user(), $generator->create_user()];
        $rows = [
            'course' => $this->create_rule_rows($teacher->id, [$course->id], []),
            'shared' => $this->create_rule_rows($teacher->id, [$course->id, $othercourse->id], []),
            'category' => $this->create_rule_rows($teacher->id, [SITEID], []),
            'unassigned' => $this->create_rule_rows($teacher->id, [], []),
        ];
        $DB->insert_record('notificationsagent_context', (object) [
            'ruleid' => $rows['category']->ruleid,
            'contextid' => CONTEXT_COURSECAT,
            'objectid' => $course->category,
        ]);
        $write = static function (int $actionid, \stdClass $user, string $text) use ($DB): void {
            $DB->update_record('notificationsagent_action', (object) [
                'id' => $actionid,
                'pluginname' => 'usermessageagent',
                'parameters' => json_encode(['title' => 'T', 'message' => ['text' => $text], 'user' => (string) $user->id]),
            ]);
        };
        foreach ($rows as $name => $row) {
            $DB->set_field('notificationsagent_rule', 'status', 0, ['id' => $row->ruleid]);
            $write($row->actionid, $tutor, 'About ' . $name);
        }
        $others = $this->create_rule_rows($teacher->id, [$course->id], []);
        $write($others->actionid, $kept, 'To somebody else');

        $contexts = [
            'course' => \context_course::instance($course->id),
            'other' => \context_course::instance($othercourse->id),
            'site' => \context_course::instance(SITEID),
            'category' => \context_coursecat::instance($course->category),
            'system' => \context_system::instance(),
        ];
        $contextids = array_column($contexts, 'id');
        $found = provider::get_contexts_for_userid((int) $tutor->id)->get_contextids();
        $this->assertEqualsCanonicalizing($contextids, $found);
        foreach ($contexts as $name => $context) {
            $userlist = new userlist($context, self::COMPONENT);
            provider::get_users_in_context($userlist);
            $this->assertContains((int) $tutor->id, $userlist->get_userids(), $name);
        }

        provider::export_user_data(new approved_contextlist($tutor, self::COMPONENT, $contextids));
        $actions = writer::with_context($contexts['course'])->get_data(['notificationsagent_action'])->actions;
        $this->assertCount(2, $actions);
        $this->assertStringContainsString('About course', $actions[0]->parameters);
        $this->assertStringContainsString('About shared', $actions[1]->parameters);

        $recipient = static fn(\stdClass $row): int => (int) json_decode(
            $DB->get_field('notificationsagent_action', 'parameters', ['id' => $row->actionid], MUST_EXIST)
        )->user;
        $status = static fn(\stdClass $row): int => (int) $DB->get_field(
            'notificationsagent_rule',
            'status',
            ['id' => $row->ruleid],
            MUST_EXIST
        );
        // Erasing one context leaves the person in the others.
        provider::delete_data_for_user(new approved_contextlist($tutor, self::COMPONENT, [$contexts['course']->id]));
        $this->assertSame(0, $recipient($rows['course']));
        $this->assertSame(1, $status($rows['course']), 'the rule of one course is paused');
        $this->assertSame(0, $recipient($rows['shared']));
        $this->assertSame(0, $status($rows['shared']), 'the rule of two courses goes on');
        $this->assertSame((int) $tutor->id, $recipient($rows['category']));
        $this->assertSame((int) $tutor->id, $recipient($rows['unassigned']));

        foreach (['category', 'system'] as $name) {
            provider::delete_data_for_users(new approved_userlist($contexts[$name], self::COMPONENT, [(int) $tutor->id]));
        }
        $this->assertSame(0, $recipient($rows['category']));
        $this->assertSame(0, $recipient($rows['unassigned']));
        $this->assertSame([], provider::get_contexts_for_userid((int) $tutor->id)->get_contextids());
        // Control: the rule that writes to somebody else is as it was.
        $this->assertSame((int) $kept->id, $recipient($others));
        $this->assertSame(0, $status($others));
    }

    /**
     * The export of a student has the date of a message a rule sent to somebody else about them, and not its text.
     */
    public function test_export_withholds_a_message_to_somebody_else(): void {
        global $DB;

        $context = \context_course::instance(self::$course->id);
        $teacher = $this->getDataGenerator()->create_user();
        $rowid = $DB->get_field('notificationsagent_report', 'id', ['userid' => self::$user->id]);
        $export = function (\stdClass $to) use ($DB, $context, $rowid): \stdClass {
            $detail = json_encode(['title' => 'T', 'message' => 'At risk', 'user' => (string) $to->id]);
            $DB->set_field('notificationsagent_report', 'actiondetail', $detail, ['id' => $rowid]);
            writer::reset();
            provider::export_user_data(new approved_contextlist(self::$user, self::COMPONENT, [$context->id]));

            return writer::with_context($context)->get_data(['notificationsagent_report'])->records[0];
        };

        $record = $export($teacher);
        $this->assertNull($record->actiondetail);
        $this->assertNotEmpty($record->timestamp);
        // Control: a message sent to the student is exported whole.
        $this->assertStringContainsString('At risk', $export(self::$user)->actiondetail);
    }
}
