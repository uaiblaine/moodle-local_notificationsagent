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
 * Whether a rule fires for the whole course: every condition and exception beside its restriction is about a date.
 *
 * @param int $ruleid Rule id
 * @return bool
 */
function local_notificationsagent_upgrade_is_date_rule(int $ruleid): bool {
    global $DB;

    // The conditions about a date or the course, not about each student, when this step was written.
    $dates = [
        'activityend', 'activitymodified', 'activitynewcontent', 'activityopen', 'calendareventto', 'calendarstart',
        'courseend', 'coursestart', 'ondates', 'weekdays', 'weekend',
    ];
    $conditions = $DB->get_fieldset_select(
        'notificationsagent_condition',
        'pluginname',
        "ruleid = ? AND pluginname <> 'ac'",
        [$ruleid]
    );

    return $conditions && !array_diff($conditions, $dates);
}

/**
 * Give the course the highest count a date rule has for some users in it, and the row that marks its interval.
 *
 * @param int $ruleid Rule id
 * @param int $courseid Course id
 * @param string $usersql Condition on userid that chooses the users
 * @param array $params Its named parameters
 * @return bool Whether the course has a count, this one or one of its own
 */
function local_notificationsagent_upgrade_count_for_course(int $ruleid, int $courseid, string $usersql, array $params): bool {
    global $DB;

    $course = ['ruleid' => $ruleid, 'courseid' => $courseid, 'userid' => -1];
    if ($DB->record_exists('notificationsagent_launched', $course)) {
        return true;
    }
    $params = ['ruleid' => $ruleid, 'courseid' => $courseid] + $params;
    $counts = $DB->get_records_select(
        'notificationsagent_launched',
        "ruleid = :ruleid AND courseid = :courseid AND {$usersql}",
        $params,
        'timesfired DESC, timemodified DESC',
        '*',
        0,
        1
    );
    if (!$count = reset($counts)) {
        return false;
    }
    $DB->insert_record('notificationsagent_launched', (object) ($course + [
        'timesfired' => $count->timesfired,
        'timecreated' => $count->timecreated,
        'timemodified' => $count->timemodified,
    ]));

    // The next firing reaches everybody at once: one of the waiting rows is left, the course's.
    $select = "ruleid = :ruleid AND courseid = :courseid AND ruleoff IS NOT NULL AND {$usersql}";
    $waiting = $DB->get_records_select('notificationsagent_triggers', $select, $params, 'startdate DESC', '*', 0, 1);
    if ($waiting = reset($waiting)) {
        $DB->delete_records('notificationsagent_triggers', $course);
        $DB->set_field('notificationsagent_triggers', 'userid', $course['userid'], ['id' => $waiting->id]);
        $DB->delete_records_select('notificationsagent_triggers', $select, $params);
    }

    return true;
}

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
        if (!local_notificationsagent_upgrade_is_date_rule($ruleid)) {
            continue;
        }
        [$usersql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $courseids = $DB->get_fieldset_select(
            'notificationsagent_launched',
            'DISTINCT courseid',
            "ruleid = :ruleid AND userid {$usersql}",
            ['ruleid' => $ruleid] + $params
        );
        foreach ($courseids as $courseid) {
            local_notificationsagent_upgrade_count_for_course($ruleid, (int) $courseid, "userid {$usersql}", $params);
        }
    }
}

/**
 * Give the course what a date rule with an availability restriction had counted and scheduled student by student.
 *
 * A save of such a rule scheduled each student the restriction let through, and each was sent the message and counted
 * alone. The rule now fires once for the course and its restriction chooses whom it reaches: with no count of the
 * course's it would write to all of them again. Where it had not gone out yet, the course gets the students' trigger.
 * It runs before {@see local_notificationsagent_upgrade_named_recipients()}, whose person may have the lower count.
 *
 * @return void
 */
function local_notificationsagent_upgrade_restricted_rules(): void {
    global $DB;

    $rules = $DB->get_records_sql_menu(
        "SELECT r.id, r.createdby
           FROM {notificationsagent_rule} r
          WHERE EXISTS (SELECT 1 FROM {notificationsagent_condition} c WHERE c.ruleid = r.id AND c.pluginname = 'ac')"
    );
    foreach ($rules as $ruleid => $ownerid) {
        if (!local_notificationsagent_upgrade_is_date_rule((int) $ruleid)) {
            continue;
        }
        $courseids = $DB->get_fieldset_sql(
            'SELECT courseid FROM {notificationsagent_launched} WHERE ruleid = ? AND userid > 0
              UNION
             SELECT courseid FROM {notificationsagent_triggers} WHERE ruleid = ? AND userid > 0',
            [$ruleid, $ruleid]
        );
        foreach ($courseids as $courseid) {
            $context = context_course::instance((int) $courseid, IGNORE_MISSING);
            // The rule of somebody who does not manage the course's rules is theirs alone, and counted for them still.
            if (!$context || !has_capability('local/notificationsagent:managecourserule', $context, (int) $ownerid)) {
                continue;
            }
            if (local_notificationsagent_upgrade_count_for_course((int) $ruleid, (int) $courseid, 'userid > 0', [])) {
                // What is scheduled for a student is now that of somebody who came late: it pays only what they missed.
                continue;
            }
            $params = ['ruleid' => $ruleid, 'courseid' => $courseid];
            $select = 'ruleid = :ruleid AND courseid = :courseid AND startdate IS NOT NULL';
            $due = $DB->get_records_select('notificationsagent_triggers', $select, $params, 'startdate DESC, userid', '*', 0, 1);
            if (!$due = reset($due)) {
                continue;
            }
            $DB->delete_records_select(
                'notificationsagent_triggers',
                'ruleid = :ruleid AND courseid = :courseid AND id <> :id',
                $params + ['id' => $due->id]
            );
            $DB->set_field('notificationsagent_triggers', 'userid', -1, ['id' => $due->id]);
        }
    }
}

/**
 * Forget the content that date rules had been asked about and told nobody.
 *
 * What was added or changed is kept until the rule tells it. A restriction was asked of nobody in particular, so such a
 * rule was false and kept the news of years; it is now asked of each student, and the next daily task would tell them.
 * What still waits for its day has a trigger with a date, and stays. So does what an exception recorded, which holds
 * its rule back, and what a rule about each student keeps, which was asked of each before too.
 *
 * @param int $lastread Date of the last trigger handled
 * @return void
 */
function local_notificationsagent_upgrade_settle_news(int $lastread): void {
    global $DB;

    $conditions = $DB->get_records_select_menu(
        'notificationsagent_condition',
        "pluginname IN ('activitymodified', 'activitynewcontent') AND complementary = 0",
        null,
        '',
        'id, ruleid'
    );
    foreach ($conditions as $conditionid => $ruleid) {
        if (!local_notificationsagent_upgrade_is_date_rule((int) $ruleid)) {
            continue;
        }
        $DB->delete_records_select(
            'notificationsagent_cache',
            'conditionid = :conditionid AND startdate <= :lastread AND NOT EXISTS (
                SELECT 1
                  FROM {notificationsagent_triggers} t
                 WHERE t.ruleid = :ruleid AND t.startdate IS NOT NULL
                       AND t.courseid = {notificationsagent_cache}.courseid
                       AND t.userid = {notificationsagent_cache}.userid)',
            ['conditionid' => $conditionid, 'lastread' => $lastread, 'ruleid' => $ruleid]
        );
    }
}

/**
 * Settle the triggers the trigger task had already passed by.
 *
 * It used to read only what fell due after the last trigger it had handled, so everything older was never read again.
 * It now reads everything that is due: left as they are, years of old triggers would all go out in its first run. A
 * trigger is deleted, as good as it was; the row that marks the interval between two firings loses its date and keeps
 * its mark, so a rule that had stopped for somebody stays stopped until it is saved again. The content those rules
 * were about goes with them ({@see local_notificationsagent_upgrade_settle_news()}).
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

    local_notificationsagent_upgrade_settle_news($lastread);
}
