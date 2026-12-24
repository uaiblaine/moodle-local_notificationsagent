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
 * Tests for course backup and restore of notification rules.
 *
 * @package    local_notificationsagent
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\backup;

use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Student rules are copied only when the backup includes users.
 */
#[CoversClass(\backup_local_notificationsagent_plugin::class)]
#[CoversClass(\restore_local_notificationsagent_plugin::class)]
#[Group('notificationsagent')]
final class backup_restore_test extends \advanced_testcase {
    /** @var \stdClass Teacher who creates the teacher rule */
    private \stdClass $teacher;

    /** @var \stdClass Student who creates the student rule */
    private \stdClass $student;

    /** @var string Name of the teacher rule */
    private const TEACHER_RULE = 'Teacher rule';

    /** @var string Name of the student rule */
    private const STUDENT_RULE = 'Student rule';

    /** @var string Text of a message the teacher rule sent to the student */
    private const SENT_TEXT = 'Sent to the student with a grade of 42';

    /**
     * Rules restored depend on the users setting and on whether the backup has the student flag.
     *
     * @param bool $backupusers Include users in the backup
     * @param bool $restoreusers Include users in the restore
     * @param bool $stripstudentflag Remove isstudentrule, as in a backup from before the field existed
     * @param string[] $expected Rule names expected in the new course
     */
    #[DataProvider('restore_provider')]
    public function test_backup_and_restore(
        bool $backupusers,
        bool $restoreusers,
        bool $stripstudentflag,
        array $expected
    ): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->create_course_with_rules();
        $newcourseid = $this->backup_and_restore($course, $backupusers, $restoreusers, $stripstudentflag);

        $this->assertEqualsCanonicalizing($expected, $this->get_rule_names($newcourseid));
        $this->assert_teacher_rule_has_parts($newcourseid);
        $this->assert_no_orphan_children();
    }

    /**
     * Data provider for backup and restore of teacher and student rules.
     *
     * @return array<string, array>
     */
    public static function restore_provider(): array {
        return [
            'Without users' => [
                false, false, false, [self::TEACHER_RULE],
            ],
            'With users' => [
                true, true, false, [self::TEACHER_RULE, self::STUDENT_RULE],
            ],
            'Backup with users, restore without users' => [
                true, false, false, [self::TEACHER_RULE],
            ],
            'Old backup without the student flag' => [
                true, false, true, [self::TEACHER_RULE, self::STUDENT_RULE],
            ],
        ];
    }

    /**
     * With user data, restored rules keep the mapped creator ids.
     */
    public function test_restored_createdby_with_users(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->create_course_with_rules();
        $newcourseid = $this->backup_and_restore($course, true, true, false);

        $this->assert_rule_createdby($newcourseid, self::TEACHER_RULE, (int) $this->teacher->id);
        $this->assert_rule_createdby($newcourseid, self::STUDENT_RULE, (int) $this->student->id);
    }

    /**
     * On another site without user data, the teacher rule is owned by the user who runs the restore.
     */
    public function test_restored_createdby_foreign_site_without_users(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $admin = $generator->create_user();
        $generator->role_assign('manager', $admin->id, \context_system::instance());

        $course = $this->create_course_with_rules();
        $this->setAdminUser();
        $newcourseid = $this->backup_and_restore($course, false, false, false, true, (int) $admin->id);

        $this->assert_rule_createdby($newcourseid, self::TEACHER_RULE, (int) $admin->id);
    }

    /**
     * Course copy without user data does not copy the student rule.
     */
    public function test_course_copy_without_userdata(): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->create_course_with_rules();

        $formdata = new \stdClass();
        $formdata->courseid = $course->id;
        $formdata->fullname = 'Copied course';
        $formdata->shortname = 'copied' . $course->id;
        $formdata->category = $course->category;
        $formdata->visible = 1;
        $formdata->startdate = $course->startdate;
        $formdata->enddate = $course->enddate;
        $formdata->idnumber = 'copied' . $course->id;
        $formdata->userdata = 0;

        $copydata = \copy_helper::process_formdata($formdata);
        $copyids = \copy_helper::create_copy($copydata);

        // Run the copy task by its class: a site may queue other adhoc tasks first (a number custom field's recalculation).
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(\core\task\asynchronous_copy_task::class));
        $this->expectOutputRegex('/Course copy:/');
        $this->runAdhocTasks(\core\task\asynchronous_copy_task::class);

        $restored = $DB->get_record('backup_controllers', ['backupid' => $copyids['restoreid']], '*', MUST_EXIST);

        $this->assertEqualsCanonicalizing([self::TEACHER_RULE], $this->get_rule_names($restored->itemid));
        $this->assert_teacher_rule_has_parts($restored->itemid);
        $this->assert_no_orphan_children();
    }

    /**
     * A backup without users carries no firing counts or sent messages; an anonymised one no message text.
     *
     * The backup with users is the control: the same fixture writes both kinds of row there, so the
     * absence in the other two is the setting's doing, not an empty fixture.
     *
     * @return void
     */
    public function test_backup_carries_history_only_with_users(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->create_course_with_rules();
        $this->add_history($course->id);

        $withusers = $this->backup_course_xml($course, true, false);
        $this->assertStringContainsString('<launched id=', $withusers);
        $this->assertStringContainsString(self::SENT_TEXT, $withusers);

        $withoutusers = $this->backup_course_xml($course, false, false);
        $this->assertStringContainsString(self::TEACHER_RULE, $withoutusers);
        $this->assertStringNotContainsString('<launched id=', $withoutusers);
        $this->assertStringNotContainsString('<report id=', $withoutusers);
        $this->assertStringNotContainsString(self::SENT_TEXT, $withoutusers);

        $anonymised = $this->backup_course_xml($course, true, true);
        $this->assertStringContainsString('<launched id=', $anonymised);
        $this->assertStringNotContainsString(self::SENT_TEXT, $anonymised);
    }

    /**
     * Restoring into the same course without users brings back no history rows; with users it does.
     *
     * @return void
     */
    public function test_restore_brings_history_only_with_users(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->create_course_with_rules();
        $this->add_history($course->id);
        $reports = $DB->count_records('notificationsagent_report', ['courseid' => $course->id]);
        $launched = $DB->count_records('notificationsagent_launched', ['courseid' => $course->id]);

        $this->restore_into_same_course($course, false);
        $this->assertEquals($reports, $DB->count_records('notificationsagent_report', ['courseid' => $course->id]));
        $this->assertEquals($launched, $DB->count_records('notificationsagent_launched', ['courseid' => $course->id]));

        // Control: the same restore with users brings the rows back.
        $this->restore_into_same_course($course, true);
        $this->assertEquals(2 * $reports, $DB->count_records('notificationsagent_report', ['courseid' => $course->id]));
        $this->assertEquals(2 * $launched, $DB->count_records('notificationsagent_launched', ['courseid' => $course->id]));
    }

    /**
     * Whom a backup says the course's own count belongs to: nobody, as it is written now and as it was.
     *
     * @return array
     */
    public static function course_count_provider(): array {
        return ['Now' => [notificationsagent::GENERIC_USERID], 'In an older backup' => [0]];
    }

    /**
     * When a rule was saved in a course is of that course and that rule: a backup leaves it out, and keeps the counts.
     *
     * @return void
     */
    public function test_a_backup_leaves_out_when_a_rule_was_saved(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course_with_rules();
        $ruleids = [$this->get_rule_id(self::TEACHER_RULE), $this->get_rule_id(self::STUDENT_RULE)];
        // A restore keeps one row for nobody in particular, the first it reads, and databases order them differently: the rule
        // that was only saved shows a row that got through whichever comes first.
        $counts = [[$ruleids[0], rule::SAVED_USERID, 0], [$ruleids[0], notificationsagent::GENERIC_USERID, 3]];
        $counts[] = [$ruleids[1], rule::SAVED_USERID, 0];
        foreach ($counts as [$ruleid, $userid, $times]) {
            $DB->delete_records('notificationsagent_launched', ['ruleid' => $ruleid, 'userid' => $userid]);
            $DB->insert_record('notificationsagent_launched', (object) [
                'ruleid' => $ruleid, 'courseid' => $course->id, 'userid' => $userid, 'timesfired' => $times,
                'timecreated' => 1, 'timemodified' => 2,
            ]);
        }
        $this->restore_into_same_course($course, true);
        [$insql, $params] = $DB->get_in_or_equal($ruleids, SQL_PARAMS_QM, 'param', false);
        $this->assertSame(2, $DB->count_records_select('notificationsagent_rule', "id {$insql}", $params), 'both are restored');
        $restored = $DB->get_records_select('notificationsagent_launched', "ruleid {$insql}", $params);
        $this->assertEquals(
            [[notificationsagent::GENERIC_USERID, 3]],
            array_values(array_map(fn($count) => [(int) $count->userid, (int) $count->timesfired], $restored))
        );
    }

    /**
     * Restoring a course over itself remembers that a rule already went out to the whole course, within the bounds.
     *
     * @param int $nobody The user id the count is backed up under
     * @return void
     */
    #[DataProvider('course_count_provider')]
    public function test_restore_keeps_the_count_of_the_whole_course(int $nobody): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course_with_rules();
        $ruleid = $this->get_rule_id(self::TEACHER_RULE);
        $count = ['courseid' => $course->id, 'userid' => $nobody];
        $DB->insert_record('notificationsagent_launched', (object) ($count + [
            'ruleid' => $ruleid,
            'timesfired' => rule::MAXIMUM_EXECUTION + 5,
            'timecreated' => 1,
            'timemodified' => 2,
        ]));
        $restored = static fn(): array => $DB->get_records_select(
            'notificationsagent_launched',
            'courseid = ? AND ruleid <> ?',
            [$course->id, $ruleid]
        );

        $this->restore_into_same_course($course, false);
        $this->assertSame([], $restored(), 'no history without users');

        $this->restore_into_same_course($course, true);
        $rows = array_values($restored());
        $this->assertCount(1, $rows);
        $this->assertEquals(notificationsagent::GENERIC_USERID, $rows[0]->userid);
        $this->assertEquals(rule::MAXIMUM_EXECUTION, $rows[0]->timesfired);
        $this->assertEquals(2, $rows[0]->timemodified);
    }

    /**
     * A rule name with markup is cleaned on restore as the rule form cleans it.
     *
     * @return void
     */
    public function test_restored_name_is_cleaned(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('formatstringstriptags', 1);

        $course = $this->create_course_with_rules();
        $DB->set_field_select(
            'notificationsagent_rule',
            'name',
            'Plain<script>alert(1)</script>',
            $DB->sql_compare_text('name') . ' = ' . $DB->sql_compare_text(':name'),
            ['name' => self::TEACHER_RULE]
        );
        $newcourseid = $this->backup_and_restore($course, false, false, false);

        $names = $this->get_rule_names($newcourseid);
        $this->assertCount(1, $names);
        $this->assertStringNotContainsString('<script>', reset($names));
        $this->assertStringStartsWith('Plain', reset($names));
    }

    /**
     * A teacher who restores owns the rules and gets course rules: the owner, the template, share and
     * forced flags of the file are kept only for a restorer who may write them.
     *
     * The original owner exists on this site, so the restore maps them; the rules go to the restorer only because
     * the restorer lacks manageallrule. The administrator's restore of the same backup is the control that keeps
     * owner and flags.
     *
     * @return void
     */
    public function test_restore_by_a_teacher_owns_the_rules_and_drops_site_flags(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course_with_rules();
        $flags = [
            'template' => rule::TEMPLATE_TYPE,
            'shared' => rule::SHARED_RULE,
            'forced' => rule::FORCED_RULE,
            'defaultrule' => 0,
        ];
        foreach ($flags as $field => $value) {
            $DB->set_field('notificationsagent_rule', $field, $value, ['id' => $this->get_rule_id(self::TEACHER_RULE)]);
        }
        $restorer = $this->getDataGenerator()->create_user();

        $newcourseid = $this->restore_as($restorer, $course);
        $this->assertTrue($DB->record_exists('user', ['id' => $this->teacher->id, 'deleted' => 0]));
        $this->assertFalse(has_capability(
            'local/notificationsagent:manageallrule',
            \context_course::instance($newcourseid),
            $restorer
        ));
        $restored = $this->get_rule_record($newcourseid, self::TEACHER_RULE);
        $this->assertEquals($restorer->id, $restored->createdby);
        $this->assertEquals(rule::RULE_TYPE, $restored->template);
        $this->assertEquals(rule::UNSHARED_RULE, $restored->shared);
        $this->assertEquals(rule::NONFORCED_RULE, $restored->forced);
        $this->assertEquals(1, $restored->defaultrule);

        // Control: the administrator holds manageallrule and managesiterule, and keeps all of it.
        $admincourseid = $this->restore_as(get_admin(), $course);
        $kept = $this->get_rule_record($admincourseid, self::TEACHER_RULE);
        $this->assertEquals($this->teacher->id, $kept->createdby);
        foreach ($flags as $field => $value) {
            $this->assertEquals($value, $kept->{$field}, $field);
        }
    }

    /**
     * A rule whose action the restorer may not add is not restored, as a save of the form refuses it.
     *
     * The editing teacher holds the restore capabilities; the site took the message action from the role.
     *
     * @return void
     */
    public function test_restore_refuses_a_rule_with_an_element_the_restorer_may_not_add(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course_with_rules();
        $restorer = $this->getDataGenerator()->create_user();
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $categorycontext = \context_coursecat::instance($course->category);
        assign_capability('notificationsaction/messageagent:messageagent', CAP_PROHIBIT, $roleid, $categorycontext);

        $newcourseid = $this->restore_as($restorer, $course);
        $context = \context_course::instance($newcourseid);
        $this->assertTrue(has_capability('moodle/restore:restorecourse', $context, $restorer));
        $this->assertFalse(has_capability('notificationsaction/messageagent:messageagent', $context, $restorer));
        $this->assertSame([], $this->get_rule_names($newcourseid));
        $this->assert_no_orphan_children();
        $this->assertSame(0, $this->count_unassigned_rows());

        // Control: with the capability back, the same restore brings the rule with its parts.
        unassign_capability('notificationsaction/messageagent:messageagent', $roleid, $categorycontext);
        $newcourseid = $this->restore_as($restorer, $course);
        $this->assertSame([self::TEACHER_RULE], $this->get_rule_names($newcourseid));
        $this->assert_teacher_rule_has_parts($newcourseid);
    }

    /**
     * A restored group or recipient is mapped through the restore; one the restore did not bring is
     * unresolved and its rule paused, even where the site resumes restored rules.
     *
     * @return void
     */
    public function test_restore_maps_picked_ids_or_pauses_the_rule(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('pauseafterrestore', 0, 'local_notificationsagent');
        $generator = $this->getDataGenerator();
        $course = $this->create_course_with_rules();
        $other = $generator->create_course();
        $owngroup = $generator->create_group(['courseid' => $course->id]);
        $foreigngroup = $generator->create_group(['courseid' => $other->id]);
        $rules = [
            'Own group' => ['addusergroup', ['cmid' => (int) $owngroup->id]],
            'Foreign group' => ['addusergroup', ['cmid' => (int) $foreigngroup->id]],
            'Recipient' => ['usermessageagent', [
                'title' => 'T',
                'message' => ['text' => 'M', 'format' => FORMAT_HTML],
                'user' => (int) $this->student->id,
            ]],
        ];
        foreach ($rules as $name => [$pluginname, $parameters]) {
            $this->setUser($this->teacher);
            $ruleid = $this->create_rule((int) $course->id, $name);
            $DB->set_field('notificationsagent_rule', 'status', rule::RESUME_RULE, ['id' => $ruleid]);
            $this->add_parts($ruleid, $pluginname, json_encode($parameters));
        }
        $this->setAdminUser();

        $newcourseid = $this->restore_as(get_admin(), $course);
        $newgroupid = (int) $DB->get_field('groups', 'id', ['courseid' => $newcourseid, 'name' => $owngroup->name], MUST_EXIST);
        $own = $this->get_rule_record($newcourseid, 'Own group');
        $this->assertEquals(rule::RESUME_RULE, $own->status);
        $this->assertSame($newgroupid, (int) $this->get_action_parameters((int) $own->id)['cmid']);
        $this->assertEquals(rule::PAUSE_RULE, $this->get_rule_record($newcourseid, 'Foreign group')->status);
        // Without the users, the recipient is not mapped and does not stay the old id.
        $recipient = $this->get_rule_record($newcourseid, 'Recipient');
        $this->assertEquals(rule::PAUSE_RULE, $recipient->status);
        $this->assertSame(0, (int) ($this->get_action_parameters((int) $recipient->id)['user'] ?? -1));

        // Control: restored with the users into the course where the student is enrolled, the recipient is
        // mapped and the copy stays resumed.
        $this->restore_into_same_course($course, true);
        $copies = $DB->get_records_select(
            'notificationsagent_rule',
            $DB->sql_compare_text('name') . ' = ' . $DB->sql_compare_text(':name'),
            ['name' => 'Recipient'],
            'id DESC',
            '*',
            0,
            1
        );
        $copy = reset($copies);
        $this->assertEquals(rule::RESUME_RULE, $copy->status);
        $this->assertSame((int) $this->student->id, (int) $this->get_action_parameters((int) $copy->id)['user']);
    }

    /**
     * A rule the restore resumes is scheduled in the course it came to, and one left paused is not.
     *
     * @return void
     */
    public function test_a_rule_a_restore_resumes_is_scheduled(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course_with_rules();
        foreach ([[1, 0], [0, 1]] as [$pause, $triggers]) {
            set_config('pauseafterrestore', $pause, 'local_notificationsagent');
            $newcourseid = $this->restore_as(get_admin(), $course);
            // The dates are those of the course when the task runs.
            $DB->set_field('course', 'startdate', time() + DAYSECS, ['id' => $newcourseid]);
            $this->runAdhocTasks(\local_notificationsagent\task\schedule_rules_task::class);
            $this->assertSame($triggers, $DB->count_records('notificationsagent_triggers', ['courseid' => $newcourseid]));
        }
    }

    /**
     * A course restore assigns a restored rule to the target course only, whatever contexts the file names.
     *
     * @return void
     */
    public function test_restore_assigns_rules_to_the_target_course_only(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course_with_rules();
        $category = $this->getDataGenerator()->create_category();
        $restorer = $this->getDataGenerator()->create_user();
        $teacherrule = $this->get_rule_id(self::TEACHER_RULE);

        $newcourseid = $this->restore_as($restorer, $course, function (string $xml) use ($teacherrule, $category): string {
            $forged = '<context id="999999"><ruleid>' . $teacherrule . '</ruleid><contextid>' . CONTEXT_COURSECAT
                . '</contextid><objectid>' . $category->id . '</objectid></context></contexts>';
            return preg_replace('/<\/contexts>/', $forged, $xml, 1);
        });

        $restored = $this->get_rule_record($newcourseid, self::TEACHER_RULE);
        $this->assertFalse($DB->record_exists('notificationsagent_context', [
            'ruleid' => $restored->id,
            'contextid' => CONTEXT_COURSECAT,
        ]));
        // Control: the rule is there, assigned to the target course.
        $this->assertSame(1, $DB->count_records('notificationsagent_context', ['ruleid' => $restored->id]));
    }

    /**
     * A restored rule the file assigns to no course this restore may write is not kept: it would be a rule
     * of no course, which no list shows and only the privacy API finds.
     *
     * @return void
     */
    public function test_restore_drops_a_rule_assigned_to_no_course(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course_with_rules();
        $restorer = $this->getDataGenerator()->create_user();

        $newcourseid = $this->restore_as($restorer, $course, function (string $xml): string {
            return preg_replace('/<contexts>.*?<\/contexts>/s', '<contexts></contexts>', $xml, 1);
        });
        $this->assertSame([], $this->get_rule_names($newcourseid));
        $this->assertSame(0, $this->count_unassigned_rows());
        $this->assert_no_orphan_children();

        // Control: the file as written brings the rule, assigned to the target course.
        $newcourseid = $this->restore_as($restorer, $course);
        $this->assertSame([self::TEACHER_RULE], $this->get_rule_names($newcourseid));
        $this->assertSame(0, $this->count_unassigned_rows());
    }

    /**
     * A restore that deletes the course's contents detaches the rules it replaces from that course only:
     * a site template and a rule of another course keep their other assignments.
     *
     * The course's own rule, which has no other assignment, is erased: the control that the detach ran.
     *
     * @return void
     */
    public function test_restore_deleting_detaches_shared_rules_from_the_course_only(): void {
        global $CFG, $DB, $USER;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->backup_file_logger_level = \backup::LOG_NONE;
        $course = $this->create_course_with_rules();
        $owned = $this->get_rule_id(self::TEACHER_RULE);
        $template = $this->create_rule(SITEID, 'Site template', rule::TEMPLATE_TYPE);
        $otherteacher = $this->getDataGenerator()->create_user();
        $othercourse = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($otherteacher->id, $othercourse->id, 'editingteacher');
        // A teacher of both courses, so the backup carries the rule as a course rule, not a student's.
        $this->getDataGenerator()->enrol_user($otherteacher->id, $course->id, 'editingteacher');
        $this->setUser($otherteacher);
        $foreign = $this->create_rule((int) $othercourse->id, 'Other course rule');
        $this->setAdminUser();
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $this->add_parts($owned, 'addusergroup', json_encode(['cmid' => $group->id]));
        foreach ([$template, $foreign] as $ruleid) {
            $DB->insert_record('notificationsagent_context', [
                'ruleid' => $ruleid,
                'contextid' => CONTEXT_COURSE,
                'objectid' => $course->id,
            ]);
            $this->add_parts($ruleid, 'messageagent', '{}');
        }
        // The template's firing counts in the restored course and in another one.
        foreach ([$course->id, $othercourse->id] as $courseid) {
            $DB->insert_record('notificationsagent_launched', [
                'ruleid' => $template,
                'courseid' => $courseid,
                'userid' => $otherteacher->id,
                'timesfired' => 1,
                'timecreated' => 1,
                'timemodified' => 1,
            ]);
        }

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        $rc = new \restore_controller(
            $backupid,
            $course->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_EXISTING_DELETING
        );
        $rc->get_plan()->get_setting('overwrite_conf')->set_value(true);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        $this->assertTrue($DB->record_exists('notificationsagent_rule', ['id' => $template]));
        $this->assertTrue($DB->record_exists('notificationsagent_context', ['ruleid' => $template, 'objectid' => SITEID]));
        $this->assertTrue($DB->record_exists('notificationsagent_action', ['ruleid' => $template]));
        $this->assertTrue($DB->record_exists('notificationsagent_rule', ['id' => $foreign]));
        $this->assertTrue($DB->record_exists('notificationsagent_context', ['ruleid' => $foreign, 'objectid' => $othercourse->id]));
        foreach ([$template, $foreign] as $ruleid) {
            $this->assertFalse($DB->record_exists('notificationsagent_context', ['ruleid' => $ruleid, 'objectid' => $course->id]));
        }
        // The detached template's rows of this course go with the assignment; its rows of another course stay.
        $launched = ['ruleid' => $template, 'courseid' => $course->id];
        $this->assertFalse($DB->record_exists('notificationsagent_launched', $launched));
        $launched['courseid'] = $othercourse->id;
        $this->assertTrue($DB->record_exists('notificationsagent_launched', $launched));
        // The restore deleted the group its own rule named, and then the rule: its owner has nothing to mend.
        $notices = \core\task\manager::get_adhoc_tasks(\local_notificationsagent\task\notify_broken_rule_task::class);
        $this->assertSame([$owned], array_values(array_map(static fn($task) => $task->get_custom_data()->ruleid, $notices)));
        $sink = $this->redirectMessages();
        reset($notices)->execute();
        $this->assertSame([], $sink->get_messages());
        // Control: the course's own rule had no other assignment and is gone; the restored copies are in the course.
        $this->assertFalse($DB->record_exists('notificationsagent_rule', ['id' => $owned]));
        $this->assertEqualsCanonicalizing(
            [self::TEACHER_RULE, 'Site template', 'Other course rule'],
            $this->get_rule_names((int) $course->id)
        );
    }

    /**
     * A student's rule is the student's: a restorer without manageallrule, restoring with users, does not get it
     * as a rule of their own; the administrator's restore of the same backup keeps it with its owner.
     *
     * The editing teacher is given the right to restore user data, so the users setting, which drops student
     * rules on its own, is on.
     *
     * @return void
     */
    public function test_restore_with_users_skips_a_student_rule_for_a_restorer_without_manageallrule(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course_with_rules();
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/restore:userinfo', CAP_ALLOW, $roleid, \context_system::instance()->id);
        $restorer = $this->getDataGenerator()->create_user();

        $newcourseid = $this->restore_as($restorer, $course, null, true);
        $this->assertFalse(has_capability(
            'local/notificationsagent:manageallrule',
            \context_course::instance($newcourseid),
            $restorer
        ));
        $this->assertEqualsCanonicalizing([self::TEACHER_RULE], $this->get_rule_names($newcourseid));

        // Control: the administrator's restore with users keeps the student's rule, owned by the student.
        $admincourseid = $this->restore_as(get_admin(), $course, null, true);
        $this->assertEqualsCanonicalizing([self::TEACHER_RULE, self::STUDENT_RULE], $this->get_rule_names($admincourseid));
        $this->assert_rule_createdby($admincourseid, self::STUDENT_RULE, (int) $this->student->id);
    }

    /**
     * A restore with users into another course brings no firing counts or sent messages: they are the source
     * course's history. The same backup restored into its own course brings them back.
     *
     * @return void
     */
    public function test_restore_into_another_course_brings_no_history(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course_with_rules();
        $this->add_history($course->id);
        $reports = $DB->count_records('notificationsagent_report', ['courseid' => $course->id]);
        $launched = $DB->count_records('notificationsagent_launched', ['courseid' => $course->id]);
        $this->assertGreaterThan(0, $reports);
        $this->assertGreaterThan(0, $launched);

        $newcourseid = $this->backup_and_restore($course, true, true, false);
        $restored = $DB->get_fieldset_select(
            'notificationsagent_context',
            'ruleid',
            'contextid = :level AND objectid = :courseid',
            ['level' => CONTEXT_COURSE, 'courseid' => $newcourseid]
        );
        $this->assertNotEmpty($restored);
        [$insql, $params] = $DB->get_in_or_equal($restored);
        $this->assertSame(0, $DB->count_records_select('notificationsagent_report', "ruleid $insql", $params));
        $this->assertSame(0, $DB->count_records_select('notificationsagent_launched', "ruleid $insql", $params));

        // Control: into its own course the same kind of restore brings the rows back.
        $this->restore_into_same_course($course, true);
        $this->assertEquals(2 * $reports, $DB->count_records('notificationsagent_report', ['courseid' => $course->id]));
        $this->assertEquals(2 * $launched, $DB->count_records('notificationsagent_launched', ['courseid' => $course->id]));
    }

    /**
     * Restoring the front page as an administrator keeps a template's assignments to categories; the same backup
     * restored by a front-page restorer without managesiterule gets a site rule with its front-page row only.
     *
     * @return void
     */
    public function test_frontpage_restore_keeps_assignments_for_a_site_rule_manager_only(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $category = $this->getDataGenerator()->create_category();
        // No conditions or actions: what is decided here is the assignments, which no element check refuses.
        $template = $this->create_rule(SITEID, 'Site template', rule::TEMPLATE_TYPE);
        $DB->insert_record('notificationsagent_context', [
            'ruleid' => $template,
            'contextid' => CONTEXT_COURSECAT,
            'objectid' => $category->id,
        ]);
        $restorer = $this->getDataGenerator()->create_user();
        $roleid = create_role('Front page restorer', 'frontpagerestorer', '');
        // Course:update unlocks "overwrite course configuration", without which core restores no course-level plugin
        // data into an existing course.
        // Createrule: a restorer who may not create rules restores none, and this test is about the assignments.
        $capabilities = [
            'moodle/restore:restorecourse',
            'moodle/restore:configure',
            'moodle/course:update',
            'local/notificationsagent:createrule',
        ];
        foreach ($capabilities as $capability) {
            assign_capability($capability, CAP_ALLOW, $roleid, \context_system::instance()->id);
        }
        role_assign($roleid, $restorer->id, \context_course::instance(SITEID)->id);

        $categoryrows = function () use ($DB, $template, $category): int {
            return $DB->count_records_select(
                'notificationsagent_context',
                'ruleid <> :template AND contextid = :level AND objectid = :category',
                ['template' => $template, 'level' => CONTEXT_COURSECAT, 'category' => $category->id]
            );
        };

        $this->restore_frontpage((int) $restorer->id);
        $this->assertFalse(has_capability('local/notificationsagent:managesiterule', \context_course::instance(SITEID), $restorer));
        $this->assertSame(0, $categoryrows());
        // The restorer's copy was restored, with its front page row: only the category row was dropped.
        $this->assertSame(2, $DB->count_records('notificationsagent_rule'));
        $frontpagerows = ['contextid' => CONTEXT_COURSE, 'objectid' => SITEID];
        $this->assertSame(2, $DB->count_records('notificationsagent_context', $frontpagerows));

        // Control: the administrator's restore of the front page keeps the category assignment.
        $this->restore_frontpage((int) get_admin()->id);
        $this->assertSame(1, $categoryrows());
    }

    /**
     * Back up the front page and restore it into itself, adding to it, as a user.
     *
     * @param int $userid User who runs the restore
     * @return void
     */
    private function restore_frontpage(int $userid): void {
        global $CFG;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $CFG->backup_file_logger_level = \backup::LOG_NONE;

        $this->setAdminUser();
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            SITEID,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            get_admin()->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $this->setUser($userid);
        $rc = new \restore_controller(
            $backupid,
            SITEID,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $userid,
            \backup::TARGET_CURRENT_ADDING
        );
        $rc->get_plan()->get_setting('overwrite_conf')->set_value(true);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        $this->setAdminUser();
    }

    /**
     * A restored parameter that no form writes is refused with its rule: a time that is not a number would reach a
     * condition's SQL. The number the form writes restores and resumes.
     *
     * @return void
     */
    public function test_restore_refuses_a_parameter_that_is_not_a_number(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('pauseafterrestore', 0, 'local_notificationsagent');
        $course = $this->create_course_with_rules();
        $restorer = $this->getDataGenerator()->create_user();
        $payload = '0 AS INT) OR 1=1 OR CAST(0';

        $newcourseid = $this->restore_as($restorer, $course, function (string $xml) use ($payload): string {
            return preg_replace('/(&quot;|")time\1:0/', '${1}time${1}:${1}' . $payload . '${1}', $xml);
        });
        $this->assertSame([], $this->get_rule_names($newcourseid));
        $this->assert_no_orphan_children();

        // Control: the file as written.
        $newcourseid = $this->restore_as($restorer, $course);
        $this->assertSame([self::TEACHER_RULE], $this->get_rule_names($newcourseid));
        $this->assertEquals(rule::RESUME_RULE, $this->get_rule_record($newcourseid, self::TEACHER_RULE)->status);
    }

    /**
     * A restored condition whose cmid column names another item than its parameters is not kept: the observers of a
     * deleted group find a condition by the column, so a rule could be paused, and its owner told a course name,
     * for a group of another course. The rule that names a group of the course in both places is restored and
     * remapped (control), and the unforged file keeps the foreign-group rule too, paused.
     *
     * @return void
     */
    public function test_restore_refuses_a_condition_whose_column_differs_from_its_parameters(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('pauseafterrestore', 0, 'local_notificationsagent');
        $generator = $this->getDataGenerator();
        $course = $this->create_course_with_rules();
        $other = $generator->create_course();
        $owngroup = $generator->create_group(['courseid' => $course->id]);
        $foreigngroup = $generator->create_group(['courseid' => $other->id]);
        $anotherforeign = $generator->create_group(['courseid' => $other->id]);
        foreach (['Own group' => $owngroup, 'Foreign group' => $foreigngroup] as $name => $group) {
            $this->setUser($this->teacher);
            $ruleid = $this->create_rule((int) $course->id, $name);
            $this->setAdminUser();
            $DB->insert_record('notificationsagent_condition', [
                'ruleid' => $ruleid,
                'pluginname' => 'usergroupadd',
                'type' => 'condition',
                'parameters' => json_encode(['cmid' => (int) $group->id]),
                'cmid' => (int) $group->id,
                'complementary' => 0,
            ]);
            $DB->insert_record('notificationsagent_action', [
                'ruleid' => $ruleid,
                'pluginname' => 'messageagent',
                'type' => 'action',
                'parameters' => '{}',
            ]);
        }

        $newcourseid = $this->restore_as(get_admin(), $course, function (string $xml) use ($foreigngroup, $anotherforeign): string {
            return str_replace(
                '<cmid>' . $foreigngroup->id . '</cmid>',
                '<cmid>' . $anotherforeign->id . '</cmid>',
                $xml
            );
        });
        $names = $this->get_rule_names($newcourseid);
        $this->assertContains('Own group', $names);
        $this->assertNotContains('Foreign group', $names);
        $newgroupid = (int) $DB->get_field('groups', 'id', ['courseid' => $newcourseid, 'name' => $owngroup->name], MUST_EXIST);
        $own = $this->get_rule_record($newcourseid, 'Own group');
        $column = (int) $DB->get_field('notificationsagent_condition', 'cmid', ['ruleid' => $own->id], MUST_EXIST);
        $this->assertSame($newgroupid, $column);
        $this->assert_no_orphan_children();

        // Control: the file as written keeps the rule that names a group the restore did not bring, paused.
        $newcourseid = $this->restore_as(get_admin(), $course);
        $names = $this->get_rule_names($newcourseid);
        $this->assertContains('Foreign group', $names);
        $this->assertEquals(rule::PAUSE_RULE, $this->get_rule_record($newcourseid, 'Foreign group')->status);
    }

    /**
     * Gives the teacher rule of a course an availability tree on a quiz of the course.
     *
     * @param \stdClass $course
     * @return void
     */
    private function add_availability(\stdClass $course): void {
        global $DB;

        $quiz = $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_instance(['course' => $course->id]);
        $DB->insert_record('notificationsagent_condition', [
            'ruleid' => $this->get_rule_id(self::TEACHER_RULE),
            'pluginname' => 'ac',
            'type' => 'condition',
            'parameters' => '{"op":"&","c":[{"op":"&","c":[{"type":"completion","cm":' . $quiz->cmid . ',"e":1}]}],"showc":[true]}',
            'complementary' => 0,
        ]);
    }

    /**
     * An availability tree is restored only by a user who may write one in the course: an editing teacher who no
     * longer manages the course's rules restores no rule carrying one; with the right back, the rule comes.
     *
     * The right is taken in the new course only: taken in the category, it also made the backup mark the teacher's
     * rule as a student's and leave it out, so no rule reached the restore's decision.
     *
     * @return void
     */
    public function test_restore_refuses_an_availability_tree_the_restorer_may_not_write(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course_with_rules();
        $this->add_availability($course);
        $restorer = $this->getDataGenerator()->create_user();
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $prohibit = static function (\context_course $context) use ($roleid): void {
            assign_capability('local/notificationsagent:managecourserule', CAP_PROHIBIT, $roleid, $context);
        };

        $newcourseid = $this->restore_as($restorer, $course, null, false, $prohibit);
        $context = \context_course::instance($newcourseid);
        $this->assertTrue(has_capability('moodle/restore:restorecourse', $context, $restorer));
        $this->assertTrue(has_capability('local/notificationsagent:createrule', $context, $restorer));
        $this->assertFalse(has_capability('local/notificationsagent:managecourserule', $context, $restorer));
        $this->assertSame([], $this->get_rule_names($newcourseid));
        $this->assert_no_orphan_children();

        // Control: the same restorer with the right restores the rule.
        $newcourseid = $this->restore_as($restorer, $course);
        $this->assertSame([self::TEACHER_RULE], $this->get_rule_names($newcourseid));
    }

    /**
     * A restorer who may not create rules in the course restores none; with createrule back, the rule comes.
     *
     * @return void
     */
    public function test_restore_asks_the_restorer_createrule(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course_with_rules();
        $restorer = $this->getDataGenerator()->create_user();
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $categorycontext = \context_coursecat::instance($course->category);
        assign_capability('local/notificationsagent:createrule', CAP_PROHIBIT, $roleid, $categorycontext);

        $newcourseid = $this->restore_as($restorer, $course);
        $this->assertTrue(has_capability('moodle/restore:restorecourse', \context_course::instance($newcourseid), $restorer));
        $this->assertSame([], $this->get_rule_names($newcourseid));
        $this->assert_no_orphan_children();

        unassign_capability('local/notificationsagent:createrule', $roleid, $categorycontext);
        $newcourseid = $this->restore_as($restorer, $course);
        $this->assertSame([self::TEACHER_RULE], $this->get_rule_names($newcourseid));
    }

    /**
     * With "disable_user_use" on, a restorer who holds createrule and not managecourserule restores no rule; with the
     * setting off, the same restorer restores it.
     *
     * @return void
     */
    public function test_restore_asks_the_use_setting(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course_with_rules();
        $restorer = $this->getDataGenerator()->create_user();
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        // Taken in the new course only, so that the backup still carries the teacher's rule.
        $prohibit = static function (\context_course $context) use ($roleid): void {
            assign_capability('local/notificationsagent:managecourserule', CAP_PROHIBIT, $roleid, $context);
        };

        set_config('disable_user_use', 1, 'local_notificationsagent');
        $newcourseid = $this->restore_as($restorer, $course, null, false, $prohibit);
        $newcontext = \context_course::instance($newcourseid);
        $this->assertTrue(has_capability('local/notificationsagent:createrule', $newcontext, $restorer));
        $this->assertFalse(has_capability('local/notificationsagent:managecourserule', $newcontext, $restorer));
        $this->assertSame([], $this->get_rule_names($newcourseid));
        $this->assert_no_orphan_children();

        // Control: with the setting off, the same restorer, without managecourserule, restores the rule.
        set_config('disable_user_use', 0, 'local_notificationsagent');
        $newcourseid = $this->restore_as($restorer, $course, null, false, $prohibit);
        $this->assertSame([self::TEACHER_RULE], $this->get_rule_names($newcourseid));
    }

    /**
     * The firing count is held to the form's bounds, and a rule firing more than once with no time between firings
     * is restored paused where the site resumes restored rules; the same rule with a time between resumes. A negative
     * runtime is stored as 0: the pause alone holds without the bound, so the stored value is what is asserted.
     *
     * @return void
     */
    public function test_restore_bounds_the_firing_count_and_pauses_a_rule_without_runtime(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('pauseafterrestore', 0, 'local_notificationsagent');
        $course = $this->create_course_with_rules();
        $restorer = $this->getDataGenerator()->create_user();
        $forge = static fn(string $timesfired, string $runtime): callable => static function (string $xml) use (
            $timesfired,
            $runtime
        ): string {
            $xml = preg_replace('/<timesfired>[^<]*<\/timesfired>/', '<timesfired>' . $timesfired . '</timesfired>', $xml);
            return preg_replace('/<runtime>[^<]*<\/runtime>/', '<runtime>' . $runtime . '</runtime>', $xml);
        };

        $newcourseid = $this->restore_as($restorer, $course, $forge('999999999999999', '86400'));
        $record = $this->get_rule_record($newcourseid, self::TEACHER_RULE);
        $this->assertEquals(rule::MAXIMUM_EXECUTION, $record->timesfired);
        $this->assertEquals(rule::RESUME_RULE, $record->status);

        $newcourseid = $this->restore_as($restorer, $course, $forge('5', '0'));
        $record = $this->get_rule_record($newcourseid, self::TEACHER_RULE);
        $this->assertEquals(5, $record->timesfired);
        $this->assertEquals(rule::PAUSE_RULE, $record->status);

        $newcourseid = $this->restore_as($restorer, $course, $forge('5', '-3600'));
        $record = $this->get_rule_record($newcourseid, self::TEACHER_RULE);
        $this->assertEquals(rule::PAUSE_RULE, $record->status);
        $this->assertEquals(0, $record->runtime);

        // Control: a time between firings.
        $newcourseid = $this->restore_as($restorer, $course, $forge('5', '3600'));
        $record = $this->get_rule_record($newcourseid, self::TEACHER_RULE);
        $this->assertEquals(rule::RESUME_RULE, $record->status);
        $this->assertEquals(3600, $record->runtime);
    }

    /**
     * The elements are decided as the user the restore belongs to, not as whoever runs it: a restore of a teacher
     * who may not add the message action, run while the administrator's session is current (as the cron runs a
     * course copy), restores no rule; the teacher with the action restores it. The message action is asked with
     * the restorer's id; the course start condition's check_capability() takes no user and asks the session's, so
     * only its case holds the switch of the session to the restorer.
     *
     * @return void
     */
    public function test_restore_decides_as_the_restore_user(): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $CFG->backup_file_logger_level = \backup::LOG_NONE;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->create_course_with_rules();
        $restorer = $this->getDataGenerator()->create_user();
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $categorycontext = \context_coursecat::instance($course->category);
        $restore = function () use ($course, $restorer): int {
            $bc = new \backup_controller(
                \backup::TYPE_1COURSE,
                $course->id,
                \backup::FORMAT_MOODLE,
                \backup::INTERACTIVE_NO,
                \backup::MODE_IMPORT,
                get_admin()->id
            );
            $backupid = $bc->get_backupid();
            $bc->execute_plan();
            $bc->destroy();
            $newcourseid = (int) $this->getDataGenerator()->create_course(['category' => $course->category])->id;
            $this->getDataGenerator()->enrol_user($restorer->id, $newcourseid, 'editingteacher');
            // The administrator's session runs the restore that belongs to the teacher.
            $this->setAdminUser();
            $rc = new \restore_controller(
                $backupid,
                $newcourseid,
                \backup::INTERACTIVE_NO,
                \backup::MODE_GENERAL,
                $restorer->id,
                \backup::TARGET_NEW_COURSE
            );
            $this->assertTrue($rc->execute_precheck());
            $rc->execute_plan();
            $rc->destroy();
            return $newcourseid;
        };

        assign_capability('notificationsaction/messageagent:messageagent', CAP_PROHIBIT, $roleid, $categorycontext);
        $newcourseid = $restore();
        $this->assertTrue(is_siteadmin());
        $this->assertSame([], $this->get_rule_names($newcourseid));

        unassign_capability('notificationsaction/messageagent:messageagent', $roleid, $categorycontext);
        assign_capability('notificationscondition/coursestart:coursestart', CAP_PROHIBIT, $roleid, $categorycontext);
        $newcourseid = $restore();
        $this->assertTrue(is_siteadmin());
        $this->assertSame([], $this->get_rule_names($newcourseid));

        unassign_capability('notificationscondition/coursestart:coursestart', $roleid, $categorycontext);
        $newcourseid = $restore();
        $this->assertSame([self::TEACHER_RULE], $this->get_rule_names($newcourseid));
    }

    /**
     * Back up a course without users and restore it into a new course as a user enrolled there as editing teacher.
     *
     * @param \stdClass $restorer User who runs the restore; the administrator is not enrolled
     * @param \stdClass $course Course to back up
     * @param callable|null $forge Rewrites the course.xml of the backup, as a hand-edited file would
     * @param bool $users Back up and restore the users too
     * @param callable|null $prepare Called with the new course's context before the restore runs: a right taken away
     *        there reaches the restorer only, while one taken in the category also changes what the backup of the
     *        source course writes (it marks a rule whose creator lacks managecourserule as a student's)
     * @return int New course id
     */
    private function restore_as(
        \stdClass $restorer,
        \stdClass $course,
        ?callable $forge = null,
        bool $users = false,
        ?callable $prepare = null
    ): int {
        global $CFG;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $CFG->backup_file_logger_level = \backup::LOG_NONE;

        $this->setAdminUser();
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            get_admin()->id
        );
        if ($users) {
            $bc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
            $bc->get_plan()->get_setting('users')->set_value(true);
        }
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        if ($forge) {
            $file = make_backup_temp_directory($backupid) . '/course/course.xml';
            $xml = file_get_contents($file);
            $forged = $forge($xml);
            $this->assertNotSame($xml, $forged);
            file_put_contents($file, $forged);
        }

        $newcourseid = (int) $this->getDataGenerator()->create_course(['category' => $course->category])->id;
        if (!is_siteadmin($restorer)) {
            $this->getDataGenerator()->enrol_user($restorer->id, $newcourseid, 'editingteacher');
        }
        if ($prepare) {
            $prepare(\context_course::instance($newcourseid));
        }
        $this->setUser($restorer);
        $rc = new \restore_controller(
            $backupid,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $restorer->id,
            \backup::TARGET_NEW_COURSE
        );
        if ($users) {
            $this->assertTrue((bool) $rc->get_plan()->get_setting('users')->get_value());
        }
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        $this->setAdminUser();

        return $newcourseid;
    }

    /**
     * Give a rule one course-start condition and one action of a subplugin.
     *
     * @param int $ruleid
     * @param string $pluginname Action subplugin
     * @param string $parameters Action parameters, JSON
     * @return void
     */
    private function add_parts(int $ruleid, string $pluginname, string $parameters): void {
        global $DB;

        $DB->insert_record('notificationsagent_condition', [
            'ruleid' => $ruleid,
            'pluginname' => 'coursestart',
            'type' => 'condition',
            'parameters' => '{"time":0}',
            'complementary' => 0,
        ]);
        $DB->insert_record('notificationsagent_action', [
            'ruleid' => $ruleid,
            'pluginname' => $pluginname,
            'type' => 'action',
            'parameters' => $parameters,
        ]);
    }

    /**
     * Id of the source rule with a name.
     *
     * @param string $name
     * @return int
     */
    private function get_rule_id(string $name): int {
        global $DB;

        return (int) $DB->get_field_select(
            'notificationsagent_rule',
            'id',
            $DB->sql_compare_text('name') . ' = ' . $DB->sql_compare_text(':name'),
            ['name' => $name],
            MUST_EXIST
        );
    }

    /**
     * The rule row of a rule with a name in a course.
     *
     * @param int $courseid
     * @param string $name
     * @return \stdClass
     */
    private function get_rule_record(int $courseid, string $name): \stdClass {
        global $DB;

        return $DB->get_record_sql(
            "SELECT nr.*
               FROM {notificationsagent_rule} nr
               JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id
              WHERE nctx.contextid = :contextid
                AND nctx.objectid = :courseid
                AND " . $DB->sql_compare_text('nr.name') . ' = ' . $DB->sql_compare_text(':name'),
            ['contextid' => CONTEXT_COURSE, 'courseid' => $courseid, 'name' => $name],
            MUST_EXIST
        );
    }

    /**
     * The decoded parameters of the one action of a rule.
     *
     * @param int $ruleid
     * @return array
     */
    private function get_action_parameters(int $ruleid): array {
        global $DB;

        return json_decode($DB->get_field('notificationsagent_action', 'parameters', ['ruleid' => $ruleid], MUST_EXIST), true);
    }

    /**
     * Rule rows no course or category is assigned to.
     *
     * @return int
     */
    private function count_unassigned_rows(): int {
        global $DB;

        return $DB->count_records_sql(
            'SELECT COUNT(1)
               FROM {notificationsagent_rule} nr
          LEFT JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id
              WHERE nctx.id IS NULL'
        );
    }

    /**
     * Give the teacher rule a firing count and a sent message for the student in the course.
     *
     * @param int $courseid
     * @return void
     */
    private function add_history(int $courseid): void {
        global $DB;

        $ruleid = $DB->get_field_select(
            'notificationsagent_rule',
            'id',
            $DB->sql_compare_text('name') . ' = ' . $DB->sql_compare_text(':name'),
            ['name' => self::TEACHER_RULE],
            MUST_EXIST
        );
        $actionid = $DB->get_field('notificationsagent_action', 'id', ['ruleid' => $ruleid], MUST_EXIST);
        $DB->insert_record('notificationsagent_launched', (object) [
            'ruleid' => $ruleid,
            'courseid' => $courseid,
            'userid' => $this->student->id,
            'timesfired' => 1,
            'timecreated' => 1,
            'timemodified' => 1,
        ]);
        $DB->insert_record('notificationsagent_report', (object) [
            'ruleid' => $ruleid,
            'courseid' => $courseid,
            'userid' => $this->student->id,
            'actionid' => $actionid,
            'actiondetail' => self::SENT_TEXT,
            'timestamp' => 1,
        ]);
    }

    /**
     * Back up the course and return the course.xml the plugin writes into.
     *
     * @param \stdClass $course
     * @param bool $users Include users
     * @param bool $anonymize Anonymise user information
     * @return string
     */
    private function backup_course_xml(\stdClass $course, bool $users, bool $anonymize): string {
        global $CFG, $USER;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        $CFG->backup_file_logger_level = \backup::LOG_NONE;

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value($users);
        $bc->get_plan()->get_setting('anonymize')->set_status(\backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('anonymize')->set_value($anonymize);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        return file_get_contents(make_backup_temp_directory($backupid) . '/course/course.xml');
    }

    /**
     * Back up the course with users and restore it into itself, adding to it.
     *
     * @param \stdClass $course
     * @param bool $restoreusers Include users in the restore
     * @return void
     */
    private function restore_into_same_course(\stdClass $course, bool $restoreusers): void {
        global $CFG, $USER;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $CFG->backup_file_logger_level = \backup::LOG_NONE;

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value(true);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $rc = new \restore_controller(
            $backupid,
            $course->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_CURRENT_ADDING
        );
        $rc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $rc->get_plan()->get_setting('users')->set_value($restoreusers);
        // The course step, which carries the rules, runs into an existing course only over its configuration.
        $rc->get_plan()->get_setting('overwrite_conf')->set_value(true);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
    }

    /**
     * Create a course with one teacher rule and one student rule.
     *
     * @return \stdClass
     */
    private function create_course_with_rules(): \stdClass {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $this->teacher = $generator->create_user();
        $this->student = $generator->create_user();
        $generator->enrol_user($this->teacher->id, $course->id, 'editingteacher');
        $generator->enrol_user($this->student->id, $course->id, 'student');

        $this->setUser($this->teacher);
        $teacheruleid = $this->create_rule($course->id, self::TEACHER_RULE);
        $this->setUser($this->student);
        $studentruleid = $this->create_rule($course->id, self::STUDENT_RULE);
        $this->setAdminUser();

        foreach ([$teacheruleid, $studentruleid] as $ruleid) {
            $DB->insert_record('notificationsagent_condition', [
                'ruleid' => $ruleid,
                'pluginname' => 'coursestart',
                'type' => 'condition',
                'parameters' => '{"time":0}',
                'complementary' => 0,
            ]);
            $DB->insert_record('notificationsagent_action', [
                'ruleid' => $ruleid,
                'pluginname' => 'messageagent',
                'type' => 'action',
                'parameters' => '{}',
            ]);
        }

        return $course;
    }

    /**
     * Create a rule in the course as the current user.
     *
     * @param int $courseid
     * @param string $name
     * @param int $type rule::RULE_TYPE or rule::TEMPLATE_TYPE
     * @return int Rule id
     */
    private function create_rule(int $courseid, string $name, int $type = rule::RULE_TYPE): int {
        $dataform = new \stdClass();
        $dataform->title = $name;
        $dataform->type = $type;
        $dataform->courseid = $courseid;
        $dataform->timesfired = 1;
        $dataform->runtime_group = ['runtime_days' => 1, 'runtime_hours' => 0, 'runtime_minutes' => 0];

        return (new rule())->create($dataform);
    }

    /**
     * Back up the course and restore it into a new course.
     *
     * @param \stdClass $course
     * @param bool $backupusers
     * @param bool $restoreusers
     * @param bool $stripstudentflag
     * @param bool $foreignsite Simulate a backup from another Moodle site
     * @param int|null $restoreuserid User id for restore_controller (defaults to current user)
     * @return int New course id
     */
    private function backup_and_restore(
        \stdClass $course,
        bool $backupusers,
        bool $restoreusers,
        bool $stripstudentflag,
        bool $foreignsite = false,
        ?int $restoreuserid = null
    ): int {
        global $CFG, $USER;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $CFG->backup_file_logger_level = \backup::LOG_NONE;

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value($backupusers);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        if ($stripstudentflag) {
            $file = make_backup_temp_directory($backupid) . '/course/course.xml';
            $xml = file_get_contents($file);
            $this->assertStringContainsString('<isstudentrule>', $xml);
            $stripped = preg_replace('/<isstudentrule>.*?<\/isstudentrule>/s', '', $xml);
            $this->assertNotSame($xml, $stripped);
            file_put_contents($file, $stripped);
        }
        if ($foreignsite) {
            $this->mark_backup_as_foreign_site($backupid);
        }

        $newcourseid = \restore_dbops::create_new_course(
            $course->fullname,
            $course->shortname . '_r',
            $course->category
        );
        $restoreuser = $restoreuserid ?? (int) $USER->id;
        $rc = new \restore_controller(
            $backupid,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $restoreuser,
            \backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $rc->get_plan()->get_setting('users')->set_value($restoreusers);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        return $newcourseid;
    }

    /**
     * Change the backup metadata so the restore treats it as coming from another site.
     *
     * @param string $backupid
     */
    private function mark_backup_as_foreign_site(string $backupid): void {
        global $CFG;

        $file = make_backup_temp_directory($backupid) . '/moodle_backup.xml';
        $xml = file_get_contents($file);
        $this->assertStringContainsString($CFG->wwwroot, $xml);
        $xml = str_replace($CFG->wwwroot, 'https://foreign.example.invalid', $xml);

        // Backups from Moodle 2.0+ compare original_site_identifier_hash, not only wwwroot.
        $foreignhash = md5('local_notificationsagent_foreign_site_test');
        $xml = preg_replace(
            '/<original_site_identifier_hash>[^<]*<\/original_site_identifier_hash>/',
            '<original_site_identifier_hash>' . $foreignhash . '</original_site_identifier_hash>',
            $xml,
            1,
            $count
        );
        $this->assertGreaterThan(0, $count, 'Backup metadata must include original_site_identifier_hash');

        file_put_contents($file, $xml);
    }

    /**
     * Rule names assigned to the course.
     *
     * @param int $courseid
     * @return string[]
     */
    private function get_rule_names(int $courseid): array {
        global $DB;

        $names = $DB->get_fieldset_sql(
            "SELECT nr.name
               FROM {notificationsagent_rule} nr
               JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id
              WHERE nctx.contextid = :contextid
                AND nctx.objectid = :courseid
                AND nr.deleted = 0",
            [
                'contextid' => CONTEXT_COURSE,
                'courseid' => $courseid,
            ]
        );

        return array_values($names);
    }

    /**
     * The restored teacher rule keeps its condition and its action.
     *
     * @param int $courseid
     */
    private function assert_teacher_rule_has_parts(int $courseid): void {
        global $DB;

        $ruleid = $DB->get_field_sql(
            "SELECT nr.id
               FROM {notificationsagent_rule} nr
               JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id
              WHERE nctx.contextid = :contextid
                AND nctx.objectid = :courseid
                AND nr.name = :name
                AND nr.deleted = 0",
            [
                'contextid' => CONTEXT_COURSE,
                'courseid' => $courseid,
                'name' => self::TEACHER_RULE,
            ]
        );

        $this->assertNotFalse($ruleid);
        $this->assertTrue($DB->record_exists('notificationsagent_condition', ['ruleid' => $ruleid]));
        $this->assertTrue($DB->record_exists('notificationsagent_action', ['ruleid' => $ruleid]));
    }

    /**
     * Assert the createdby value of a restored rule in the course.
     *
     * @param int $courseid
     * @param string $name
     * @param int $expecteduserid
     */
    private function assert_rule_createdby(int $courseid, string $name, int $expecteduserid): void {
        global $DB;

        $createdby = $DB->get_field_sql(
            "SELECT nr.createdby
               FROM {notificationsagent_rule} nr
               JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id
              WHERE nctx.contextid = :contextid
                AND nctx.objectid = :courseid
                AND nr.name = :name
                AND nr.deleted = 0",
            [
                'contextid' => CONTEXT_COURSE,
                'courseid' => $courseid,
                'name' => $name,
            ]
        );

        $this->assertEquals($expecteduserid, (int) $createdby);
    }

    /**
     * Skipped rules must not leave child rows pointing at rule id 0.
     */
    private function assert_no_orphan_children(): void {
        global $DB;

        $this->assertFalse($DB->record_exists('notificationsagent_condition', ['ruleid' => 0]));
        $this->assertFalse($DB->record_exists('notificationsagent_action', ['ruleid' => 0]));
        $this->assertFalse($DB->record_exists('notificationsagent_context', ['ruleid' => 0]));
    }
}
