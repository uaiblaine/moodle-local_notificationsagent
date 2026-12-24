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
 * Adhoc task that schedules rules that began to apply to a course without being saved there.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\task;

use core\task\adhoc_task;
use core\task\manager;
use local_notificationsagent\local\broken_rule;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;

/**
 * Schedules rules after a resume, a restore, an assignment, a reset, or a course or category that is shown.
 *
 * It only adds what is missing: what a rule has scheduled stays.
 */
class schedule_rules_task extends adhoc_task {
    /**
     * Human-readable name for the task.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('taskschedulerules', 'local_notificationsagent');
    }

    /**
     * Queue the scheduling of a rule in courses, or of every rule for whom it has nothing scheduled there yet.
     *
     * @param int $ruleid The rule; 0 for every active rule that applies to each course, for whom nothing waits in it
     * @param int[] $courseids Courses
     * @param int[] $categoryids Categories, for the courses at any depth in them
     * @return void
     */
    public static function queue(int $ruleid, array $courseids, array $categoryids = []): void {
        $courseids = array_values(array_diff(array_map('intval', $courseids), [(int) SITEID]));
        $categoryids = array_values(array_map('intval', $categoryids));
        if (!$courseids && !$categoryids) {
            return;
        }
        $task = new self();
        $task->set_custom_data((object) ['ruleid' => $ruleid, 'courseids' => $courseids, 'categoryids' => $categoryids]);
        manager::queue_adhoc_task($task, true);
    }

    /**
     * Schedule the rules.
     *
     * @return void
     */
    public function execute(): void {
        $data = $this->get_custom_data();
        $ruleid = (int) ($data->ruleid ?? 0);
        notificationsagent::reset_course_visibility_cache();

        foreach ($data->courseids ?? [] as $courseid) {
            $this->schedule((int) $courseid, $ruleid, $ruleid === 0);
        }
        foreach ($data->categoryids ?? [] as $categoryid) {
            foreach (notificationsagent::get_course_ids_in_category((int) $categoryid) as $courseid) {
                $this->schedule($courseid, $ruleid, $ruleid === 0);
            }
        }
    }

    /**
     * Schedule a rule, or every rule that applies, in one course.
     *
     * @param int $courseid Course id
     * @param int $ruleid Rule id, or 0 for every rule
     * @param bool $onlynew Leave alone whom the rule has something scheduled for in the course, a student or everybody at
     *                      once: what happened to the others while it was hidden scheduled nothing
     * @return void
     */
    private function schedule(int $courseid, int $ruleid, bool $onlynew): void {
        global $DB;

        if (!notificationsagent::is_course_visible_for_rules($courseid)) {
            return;
        }
        $applying = broken_rule::rules_applying_to_course($courseid);
        foreach (array_keys($ruleid ? array_intersect_key($applying, [$ruleid => true]) : $applying) as $id) {
            $rule = rule::create_instance($id);
            if (!$rule?->runs_in_course($courseid)) {
                continue;
            }
            $waiting = $onlynew
                ? $DB->get_fieldset('notificationsagent_triggers', 'userid', ['ruleid' => $id, 'courseid' => $courseid]) : [];
            $rule->rebuild_triggers_for_course(
                $courseid,
                notificationsagent::get_rebuild_token($id, $courseid),
                true,
                $waiting
            );
        }
    }
}
