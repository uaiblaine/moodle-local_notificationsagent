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
 * Steps of the plugin's upgrade that move data.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Give the course the firings a date rule had counted for the one person it writes to.
 *
 * A rule of dates fires for the whole course. When one of its actions wrote to a person who does not manage the
 * course's rules, its count and the row that marks its interval were that person's: read as the course's, the rule
 * would look as if it had never fired, and write to them again.
 *
 * @return void
 */
function local_notificationsagent_upgrade_named_recipients(): void {
    global $DB;

    // The conditions about a date or the course, not about each student, when this step was written.
    $dates = [
        'activityend', 'activitymodified', 'activitynewcontent', 'activityopen', 'calendareventto', 'calendarstart',
        'courseend', 'coursestart', 'ondates', 'weekdays', 'weekend',
    ];
    $genericuserid = -1;

    $recipients = [];
    $actions = $DB->get_recordset_sql(
        "SELECT a.id, a.ruleid, a.parameters, r.createdby
           FROM {notificationsagent_action} a
           JOIN {notificationsagent_rule} r ON r.id = a.ruleid
          WHERE a.pluginname = 'usermessageagent'"
    );
    foreach ($actions as $action) {
        $userid = (int) (json_decode((string) $action->parameters)->user ?? 0);
        // Somebody's own rule, which writes to them, is counted for them still.
        if ($userid > 0 && $userid !== (int) $action->createdby) {
            $recipients[(int) $action->ruleid][$userid] = $userid;
        }
    }
    $actions->close();

    foreach ($recipients as $ruleid => $userids) {
        $conditions = $DB->get_fieldset_select(
            'notificationsagent_condition',
            'pluginname',
            "ruleid = ? AND pluginname <> 'ac'",
            [$ruleid]
        );
        if (!$conditions || array_diff($conditions, $dates)) {
            continue;
        }
        [$usersql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params['ruleid'] = $ruleid;
        $counts = $DB->get_records_select(
            'notificationsagent_launched',
            "ruleid = :ruleid AND userid {$usersql}",
            $params,
            'timesfired DESC, timemodified DESC'
        );
        $done = [];
        foreach ($counts as $count) {
            $course = ['ruleid' => $ruleid, 'courseid' => $count->courseid, 'userid' => $genericuserid];
            if (isset($done[$count->courseid]) || $DB->record_exists('notificationsagent_launched', $course)) {
                continue;
            }
            $done[$count->courseid] = true;
            $DB->insert_record('notificationsagent_launched', (object) ($course + [
                'timesfired' => $count->timesfired,
                'timecreated' => $count->timecreated,
                'timemodified' => $count->timemodified,
            ]));

            $waiting = $DB->get_records_select(
                'notificationsagent_triggers',
                "ruleid = :ruleid AND courseid = :courseid AND ruleoff IS NOT NULL AND userid {$usersql}",
                $params + ['courseid' => $count->courseid],
                'startdate DESC',
                '*',
                0,
                1
            );
            if ($waiting = reset($waiting)) {
                $DB->delete_records('notificationsagent_triggers', $course);
                $DB->set_field('notificationsagent_triggers', 'userid', $genericuserid, ['id' => $waiting->id]);
            }
        }
    }
}

/**
 * Settle the triggers the trigger task had already passed by.
 *
 * It used to read only what fell due after the last trigger it had handled, so everything older was never read again.
 * It now reads everything that is due: left as they are, years of old triggers would all go out in its first run. A
 * trigger is deleted, as good as it was; the row that marks the interval between two firings loses its date and keeps
 * its mark, so a rule that had stopped for somebody stays stopped until it is saved again.
 *
 * @param int $lastread Date of the last trigger handled
 * @return void
 */
function local_notificationsagent_upgrade_settle_triggers(int $lastread): void {
    global $DB;

    $DB->delete_records_select('notificationsagent_triggers', 'startdate < ? AND ruleoff IS NULL', [$lastread]);
    $DB->set_field_select(
        'notificationsagent_triggers',
        'startdate',
        null,
        'startdate < ? AND ruleoff IS NOT NULL',
        [$lastread]
    );
}
