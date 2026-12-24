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
 * Tests of the deletion observers.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent;

use local_notificationsagent\local\broken_rule;
use local_notificationsagent\local\rule_eraser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * What the deletion of an activity, a user or a category does to the rules and rows that name it.
 *
 * Each test reaches the observer through core's own deletion function, so the event is the real one.
 */
#[CoversClass(\local_notificationsagent_observer::class)]
#[CoversClass(broken_rule::class)]
#[CoversClass(rule_eraser::class)]
#[Group('notificationsagent')]
final class observer_lifecycle_test extends \advanced_testcase {
    /**
     * Deleting a forum pauses the rule whose action posts to it, and tells its owner.
     *
     * @return void
     */
    public function test_deleting_an_activity_pauses_the_rule_whose_action_targets_it(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_user();
        $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
        $deleted = $generator->create_module('forum', ['course' => $course->id]);
        $kept = $generator->create_module('forum', ['course' => $course->id]);
        $broken = $this->create_rule($course->id, $teacher->id, 'Posts to the deleted forum', [], [
            'forummessage' => '{"title":"T","message":{"text":"M"},"cmid":' . $deleted->cmid . '}',
        ]);
        $healthy = $this->create_rule($course->id, $teacher->id, 'Posts to the other forum', [], [
            'forummessage' => '{"title":"T","message":{"text":"M"},"cmid":' . $kept->cmid . '}',
        ]);

        $sink = $this->redirectMessages();
        \core_courseformat\formatactions::cm($course->id)->delete((int) $deleted->cmid);
        $subjects = array_column($sink->get_messages(), 'subject');
        $sink->close();

        $this->assertEquals(rule::PAUSE_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $broken]));
        $this->assertContains(
            'Posts to the deleted forum ' . get_string('status_broken', 'local_notificationsagent'),
            $subjects
        );
        // Control: the rule whose forum is still there keeps running.
        $this->assertEquals(rule::RESUME_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $healthy]));
    }

    /**
     * Deleting an activity validates the availability conditions of its own course's rules only.
     *
     * The rule of the other course names one of its own activities, which the deleted activity's course
     * does not have: validated against that course, it would be paused for nothing.
     *
     * @return void
     */
    public function test_deleting_an_activity_leaves_availability_rules_of_other_courses(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1]);
        $othercourse = $generator->create_course(['enablecompletion' => 1]);
        $teacher = $generator->create_user();
        $deleted = $generator->create_module('assign', ['course' => $course->id, 'completion' => 1]);
        $othercm = $generator->create_module('assign', ['course' => $othercourse->id, 'completion' => 1]);
        $samecourse = $this->create_rule($course->id, $teacher->id, 'Same course', [
            'ac' => $this->completion_json((int) $deleted->cmid),
        ], []);
        $elsewhere = $this->create_rule($othercourse->id, $teacher->id, 'Other course', [
            'ac' => $this->completion_json((int) $othercm->cmid),
        ], []);

        $sink = $this->redirectMessages();
        \core_courseformat\formatactions::cm($course->id)->delete((int) $deleted->cmid);
        $sink->close();

        $this->assertEquals(rule::RESUME_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $elsewhere]));
        // Control: the rule of the deleted activity's own course, which named it, is paused.
        $this->assertEquals(rule::PAUSE_RULE, $DB->get_field('notificationsagent_rule', 'status', ['id' => $samecourse]));
    }

    /**
     * Deleting an activity pauses and tells only the owners of the active rules of its course that name it. A rule of
     * another course whose column and parameters name the module (a rule saved before conditions were bound to their
     * course), one whose column names it while its parameters name something else (a crafted restore), an action of
     * another course that names it, and a rule of the course whose parameters name something else stay active and
     * mail nobody; the rule of the course naming the module is the control.
     *
     * @return void
     */
    public function test_deleting_an_activity_pauses_only_the_rules_of_its_course_that_name_it(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $other = $generator->create_course();
        $deleted = $generator->create_module('assign', ['course' => $course->id]);
        $othercm = $generator->create_module('assign', ['course' => $other->id]);
        $cmid = (int) $deleted->cmid;
        $owners = [];
        foreach (['own', 'naming', 'crafted', 'action', 'stale'] as $name) {
            $owners[$name] = (int) $generator->create_user()->id;
        }
        $addcondition = function (int $ruleid, int $column, int $named) use ($DB): void {
            $DB->insert_record('notificationsagent_condition', (object) [
                'ruleid' => $ruleid,
                'pluginname' => 'activityavailable',
                'type' => 'condition',
                'parameters' => json_encode(['cmid' => $named]),
                'cmid' => $column,
                'complementary' => 0,
            ]);
        };
        $rules = [
            'own' => $this->create_rule($course->id, $owners['own'], 'Own', [], []),
            'naming' => $this->create_rule($other->id, $owners['naming'], 'Naming', [], []),
            'crafted' => $this->create_rule($other->id, $owners['crafted'], 'Crafted', [], []),
            'action' => $this->create_rule($other->id, $owners['action'], 'Action', [], [
                'forummessage' => '{"title":"T","message":{"text":"M"},"cmid":' . $cmid . '}',
            ]),
            'stale' => $this->create_rule($course->id, $owners['stale'], 'Stale', [], []),
        ];
        $addcondition($rules['own'], $cmid, $cmid);
        $addcondition($rules['naming'], $cmid, $cmid);
        $addcondition($rules['crafted'], $cmid, (int) $othercm->cmid);
        $addcondition($rules['stale'], $cmid, 99999990);
        notificationsagent::invalidate_conditions_cache();

        $sink = $this->redirectMessages();
        \core_courseformat\formatactions::cm($course->id)->delete($cmid);
        $messages = $sink->get_messages();
        $sink->close();

        $status = fn(int $ruleid): int => (int) $DB->get_field('notificationsagent_rule', 'status', ['id' => $ruleid]);
        $this->assertEquals(rule::PAUSE_RULE, $status($rules['own']));
        foreach (['naming', 'crafted', 'action', 'stale'] as $name) {
            $this->assertEquals(rule::RESUME_RULE, $status($rules[$name]), $name);
        }
        $this->assertSame([$owners['own']], array_map(fn($message) => (int) $message->useridto, $messages));
    }

    /**
     * Deleting a user removes that user's history, counts, triggers and caches, and nobody else's.
     *
     * @return void
     */
    public function test_deleting_a_user_removes_their_rows(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_user();
        $leaving = $generator->create_user();
        $staying = $generator->create_user();
        $ruleid = $this->create_rule($course->id, $teacher->id, 'Rule', ['coursestart' => '{"time":0}'], []);
        $conditionid = $DB->get_field('notificationsagent_condition', 'id', ['ruleid' => $ruleid]);
        foreach ([$leaving->id, $staying->id] as $userid) {
            $row = ['ruleid' => $ruleid, 'courseid' => $course->id, 'userid' => $userid];
            $DB->insert_record('notificationsagent_report', (object) ($row + ['actionid' => 0, 'timestamp' => 1]));
            $DB->insert_record('notificationsagent_launched', (object) ($row + [
                'timesfired' => 1,
                'timecreated' => 1,
                'timemodified' => 1,
            ]));
            $DB->insert_record('notificationsagent_triggers', (object) ($row + ['conditionid' => $conditionid, 'startdate' => 1]));
            $DB->insert_record('notificationsagent_cache', (object) [
                'conditionid' => $conditionid,
                'pluginname' => 'coursestart',
                'courseid' => $course->id,
                'userid' => $userid,
            ]);
            $DB->insert_record('notificationsagent_crseview', (object) [
                'userid' => $userid,
                'courseid' => $course->id,
                'firstaccess' => 1,
                'usermodified' => $userid,
                'timecreated' => 1,
                'timemodified' => 1,
            ]);
        }

        $named = [];
        foreach ([$leaving->id, $staying->id] as $userid) {
            $message = json_encode(['title' => 'T', 'message' => ['text' => 'M'], 'user' => $userid]);
            $named[$userid] = $this->create_rule($course->id, $teacher->id, 'To one', [], ['usermessageagent' => $message]);
        }

        delete_user($leaving);

        // The rule that wrote to the user has nobody to write to, and waits for its owner.
        $recipient = static fn(int $ruleid): int => (int) json_decode(
            $DB->get_field('notificationsagent_action', 'parameters', ['ruleid' => $ruleid])
        )->user;
        $this->assertSame(0, $recipient($named[$leaving->id]));
        $this->assertSame((int) $staying->id, $recipient($named[$staying->id]));
        foreach ([$leaving->id => rule::PAUSE_RULE, $staying->id => rule::RESUME_RULE] as $userid => $status) {
            $this->assertEquals($status, $DB->get_field('notificationsagent_rule', 'status', ['id' => $named[$userid]]));
        }

        foreach (['report', 'launched', 'triggers', 'cache', 'crseview'] as $table) {
            $this->assertFalse($DB->record_exists('notificationsagent_' . $table, ['userid' => $leaving->id]), $table);
            // Control: another user's rows of the same rule and course stay.
            $this->assertTrue($DB->record_exists('notificationsagent_' . $table, ['userid' => $staying->id]), $table);
        }
        $this->assertTrue($DB->record_exists('notificationsagent_rule', ['id' => $ruleid]));
    }

    /**
     * Deleting a category drops the assignments to it; a rule still assigned elsewhere stays.
     *
     * @return void
     */
    public function test_deleting_a_category_drops_its_assignments(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $category = $generator->create_category();
        $othercategory = $generator->create_category();
        $teacher = $generator->create_user();
        $ruleid = $this->create_rule(SITEID, $teacher->id, 'Template', ['coursestart' => '{"time":0}'], []);
        foreach ([$category->id, $othercategory->id] as $categoryid) {
            $DB->insert_record('notificationsagent_context', (object) [
                'ruleid' => $ruleid,
                'contextid' => CONTEXT_COURSECAT,
                'objectid' => $categoryid,
            ]);
        }

        \core_course_category::get($category->id)->delete_full(false);

        $this->assertFalse($DB->record_exists(
            'notificationsagent_context',
            ['ruleid' => $ruleid, 'contextid' => CONTEXT_COURSECAT, 'objectid' => $category->id]
        ));
        // Control: the assignment to the other category and the rule itself stay.
        $this->assertTrue($DB->record_exists(
            'notificationsagent_context',
            ['ruleid' => $ruleid, 'contextid' => CONTEXT_COURSECAT, 'objectid' => $othercategory->id]
        ));
        $this->assertTrue($DB->record_exists('notificationsagent_condition', ['ruleid' => $ruleid]));
    }

    /**
     * Insert an active rule assigned to a course, with the given conditions and actions.
     *
     * @param int $courseid Course the rule is assigned to
     * @param int $creatorid Rule owner
     * @param string $name Rule name
     * @param array $conditions Parameters by condition plugin name
     * @param array $actions Parameters by action plugin name
     * @return int Rule id
     */
    private function create_rule(int $courseid, int $creatorid, string $name, array $conditions, array $actions): int {
        global $DB;

        $ruleid = $DB->insert_record('notificationsagent_rule', (object) [
            'name' => $name,
            'createdby' => $creatorid,
            'createdat' => 1,
            'status' => rule::RESUME_RULE,
            'template' => 1,
        ]);
        $DB->insert_record('notificationsagent_context', (object) [
            'ruleid' => $ruleid,
            'contextid' => CONTEXT_COURSE,
            'objectid' => $courseid,
        ]);
        foreach ($conditions as $pluginname => $parameters) {
            $DB->insert_record('notificationsagent_condition', (object) [
                'ruleid' => $ruleid,
                'pluginname' => $pluginname,
                'type' => 'condition',
                'parameters' => $parameters,
                'complementary' => 0,
            ]);
        }
        foreach ($actions as $pluginname => $parameters) {
            $DB->insert_record('notificationsagent_action', (object) [
                'ruleid' => $ruleid,
                'pluginname' => $pluginname,
                'type' => 'action',
                'parameters' => $parameters,
            ]);
        }
        notificationsagent::invalidate_conditions_cache();

        return (int) $ruleid;
    }

    /**
     * Availability structure requiring the completion of one activity.
     *
     * @param int $cmid Course module id
     * @return string
     */
    private function completion_json(int $cmid): string {
        return '{"op":"&","c":[{"op":"&","c":[{"type":"completion","cm":' . $cmid
            . ',"e":1}]},{"op":"!|","c":[]}],"showc":[true,true]}';
    }
}
