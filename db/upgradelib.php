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
 * Give the course the firings a rule of dates had counted for the one person it writes to.
 *
 * Such a rule goes out for the whole course. When one of its actions wrote to a person who does not manage the course's
 * rules, its count and the row that marks its interval were that person's: a repetition would stop there.
 *
 * @return void
 */
function local_notificationsagent_upgrade_named_recipients(): void {
    global $DB;

    // Every condition and exception is about a date or the course, not about each student, when this step was written.
    $actions = $DB->get_recordset_sql(
        "SELECT a.id, a.ruleid, a.parameters, r.createdby
           FROM {notificationsagent_action} a
           JOIN {notificationsagent_rule} r ON r.id = a.ruleid
          WHERE a.pluginname = 'usermessageagent'
                AND EXISTS (SELECT 1 FROM {notificationsagent_condition} c WHERE c.ruleid = r.id)
                AND NOT EXISTS (
                    SELECT 1
                      FROM {notificationsagent_condition} c
                     WHERE c.ruleid = r.id AND c.pluginname NOT IN (
                        'activityend', 'activitymodified', 'activitynewcontent', 'activityopen', 'calendareventto',
                        'calendarstart', 'courseend', 'coursestart', 'ondates', 'weekdays', 'weekend'))"
    );
    foreach ($actions as $action) {
        $userid = (int) (json_decode((string) $action->parameters)->user ?? 0);
        // Somebody's own rule, which writes to them, is counted for them still.
        if ($userid <= 0 || $userid === (int) $action->createdby) {
            continue;
        }
        $theirs = ['ruleid' => $action->ruleid, 'userid' => $userid];
        foreach ($DB->get_records('notificationsagent_launched', $theirs) as $count) {
            $course = ['ruleid' => $action->ruleid, 'courseid' => $count->courseid, 'userid' => -1];
            if ($DB->record_exists('notificationsagent_launched', $course)) {
                continue;
            }
            unset($count->id);
            $count->userid = -1;
            $DB->insert_record('notificationsagent_launched', $count);
            $DB->delete_records('notificationsagent_triggers', $course);
            $DB->set_field('notificationsagent_triggers', 'userid', -1, ['courseid' => $count->courseid] + $theirs);
        }
    }
    $actions->close();
}

/**
 * Count for each student what a rule sent them when it went out for the whole course.
 *
 * Only the course's count told of it. The report has a row for each student and action, and the actions of one firing have
 * its time.
 *
 * @return void
 */
function local_notificationsagent_upgrade_count_students(): void {
    global $DB;

    $sent = 'SELECT r.ruleid, r.courseid, r.userid, COUNT(DISTINCT r.timestamp) AS times,
                    MIN(r.timestamp) AS firsttime, MAX(r.timestamp) AS lasttime
               FROM {notificationsagent_report} r
              WHERE r.userid > 0
           GROUP BY r.ruleid, r.courseid, r.userid';
    $join = '{notificationsagent_launched} l ON l.ruleid = s.ruleid AND l.courseid = s.courseid AND l.userid = s.userid';

    // Somebody with a count of their own, for what they were sent alone.
    $low = $DB->get_recordset_sql("SELECT l.id, s.times, s.lasttime FROM ({$sent}) s JOIN {$join} WHERE s.times > l.timesfired");
    foreach ($low as $count) {
        $DB->update_record('notificationsagent_launched', (object) [
            'id' => $count->id,
            'timesfired' => $count->times,
            'timemodified' => $count->lasttime,
        ]);
    }
    $low->close();

    $DB->execute(
        "INSERT INTO {notificationsagent_launched} (ruleid, courseid, userid, timesfired, timecreated, timemodified)
         SELECT s.ruleid, s.courseid, s.userid, s.times, s.firsttime, s.lasttime
           FROM ({$sent}) s
      LEFT JOIN {$join}
          WHERE l.id IS NULL"
    );

    // The report has the time a run of the task began, the course's count the moment it went out in that run. Whom it reached
    // then has the same moment, or it would seem to have gone out again without them ({@see rule::owes()}).
    $runs = $DB->get_recordset_sql(
        'SELECT l.id, l.ruleid, l.courseid, l.timemodified, MAX(r.timestamp) AS began
           FROM {notificationsagent_launched} l
           JOIN {notificationsagent_report} r ON r.ruleid = l.ruleid AND r.courseid = l.courseid AND r.timestamp <= l.timemodified
          WHERE l.userid = -1
       GROUP BY l.id, l.ruleid, l.courseid, l.timemodified'
    );
    foreach ($runs as $run) {
        $DB->set_field_select(
            'notificationsagent_launched',
            'timemodified',
            $run->timemodified,
            'ruleid = :ruleid AND courseid = :courseid AND userid > 0 AND timemodified = :began',
            ['ruleid' => $run->ruleid, 'courseid' => $run->courseid, 'began' => $run->began]
        );
    }
    $runs->close();
}

/**
 * Remember when each rule was written in its course: until now only a save after the upgrade would be known.
 *
 * @return void
 */
function local_notificationsagent_upgrade_record_saves(): void {
    global $DB;

    $DB->execute(
        'INSERT INTO {notificationsagent_launched} (ruleid, courseid, userid, timesfired, timecreated, timemodified)
         SELECT r.id, c.objectid, 0, 0, r.createdat, r.createdat
           FROM {notificationsagent_rule} r
           JOIN {notificationsagent_context} c ON c.ruleid = r.id AND c.contextid = :course AND c.objectid <> :siteid
          WHERE r.createdat > 0
                AND NOT EXISTS (
                    SELECT 1
                      FROM {notificationsagent_context} f
                     WHERE f.ruleid = c.ruleid AND f.contextid = c.contextid AND f.id < c.id)
                AND NOT EXISTS (
                    SELECT 1
                      FROM {notificationsagent_launched} l
                     WHERE l.ruleid = r.id AND l.courseid = c.objectid AND l.userid = 0)',
        ['course' => CONTEXT_COURSE, 'siteid' => SITEID]
    );
}

/**
 * Drop the triggers the scheduled task had passed by.
 *
 * It read only what fell due after the last trigger it had handled, and left the rest for good; it now reads all that is due.
 * None of these would go out ({@see \local_notificationsagent\engine\gate}), but years of them would hold the queue. What
 * waits for the next firing of a rule that has some left stays: the course says whether it goes on.
 *
 * @param int $now When the site is upgraded
 * @return void
 */
function local_notificationsagent_upgrade_drop_old_triggers(int $now): void {
    global $DB;

    $DB->delete_records_select(
        'notificationsagent_triggers',
        'startdate < :old AND (ruleoff IS NULL OR NOT EXISTS (
            SELECT 1
              FROM {notificationsagent_launched} l
              JOIN {notificationsagent_rule} r ON r.id = l.ruleid
             WHERE l.ruleid = {notificationsagent_triggers}.ruleid AND l.courseid = {notificationsagent_triggers}.courseid
                   AND l.userid = {notificationsagent_triggers}.userid AND l.timesfired < r.timesfired))',
        ['old' => $now - WEEKSECS]
    );
}
