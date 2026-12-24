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
 * Adhoc task that tells a rule's owner that the rule was paused.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\task;

use core\task\adhoc_task;
use core\task\manager;
use local_notificationsagent\helper\helper;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;

/**
 * Tells the owner of a rule paused for a deleted group, unless the rule went with the group.
 *
 * Core deletes the groups one by one while it empties a course, for a restore that replaces the contents as for a
 * deletion, and says nothing of why. The rules of the course go right after, so the notice waits and asks again.
 */
class notify_broken_rule_task extends adhoc_task {
    /**
     * Human-readable name for the task.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('tasknotifybrokenrule', 'local_notificationsagent');
    }

    /**
     * Queue the notice.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course where the rule was found broken
     * @return void
     */
    public static function queue(int $ruleid, int $courseid): void {
        $task = new self();
        $task->set_custom_data((object) ['ruleid' => $ruleid, 'courseid' => $courseid]);
        $task->set_next_run_time(notificationsagent::now() + HOURSECS);
        manager::queue_adhoc_task($task, true);
    }

    /**
     * Tell the owner, if the rule is still there and still paused.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        $data = $this->get_custom_data();
        $ruleid = (int) ($data->ruleid ?? 0);
        $courseid = (int) ($data->courseid ?? 0);
        $owned = $DB->record_exists_sql(
            'SELECT 1
               FROM {notificationsagent_rule} nr
               JOIN {user} u ON u.id = nr.createdby AND u.deleted = 0
              WHERE nr.id = :ruleid AND nr.deleted = 0 AND nr.status = :paused',
            ['ruleid' => $ruleid, 'paused' => rule::PAUSE_RULE]
        );
        if ($owned && $DB->record_exists('course', ['id' => $courseid])) {
            helper::broken_rule_notify($courseid, $ruleid);
        }
    }
}
