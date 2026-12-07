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
 * Pausing a rule that can no longer run.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\local;

use local_notificationsagent\helper\helper;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;

/**
 * Pauses a broken rule for the system, not for a user.
 *
 * The cron and the event observers find a rule broken with nobody's permission in play, so the pause
 * is a plain write; {@see \local_notificationsagent\external\update_rule_status} is the user's door,
 * and its capability check would make the outcome depend on who deleted the activity or ran the cron.
 */
final class broken_rule {
    /**
     * Pause the rule on every course it applies to.
     *
     * @param int $ruleid Rule id
     * @return void
     */
    public static function pause(int $ruleid): void {
        global $DB;

        $DB->set_field('notificationsagent_rule', 'status', rule::PAUSE_RULE, ['id' => $ruleid]);
        notificationsagent::invalidate_conditions_cache();
    }

    /**
     * Whether the rule is assigned to this one course and nothing else, so pausing it stops it nowhere else.
     *
     * A site template keeps its row on the site course and a category rule its category row, so neither is.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course id
     * @return bool
     */
    public static function is_single_course_rule(int $ruleid, int $courseid): bool {
        global $DB;

        $rows = $DB->get_records('notificationsagent_context', ['ruleid' => $ruleid], '', 'id, contextid, objectid');
        $row = reset($rows);

        return count($rows) === 1 && (int) $row->contextid === CONTEXT_COURSE && (int) $row->objectid === $courseid;
    }

    /**
     * Pause the rule and tell its owner, as the observers that find a missing activity or group do.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course where the rule was found broken
     * @return void
     */
    public static function pause_and_notify(int $ruleid, int $courseid): void {
        self::pause($ruleid);
        helper::broken_rule_notify($courseid, $ruleid);
    }
}
