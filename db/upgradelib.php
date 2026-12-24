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

use local_notificationsagent\evaluationcontext;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;

/**
 * Whether a rule fires for the whole course: every condition and exception beside its restriction is about a date.
 *
 * @param int $ruleid Rule id
 * @param bool $exceptions Whether the exceptions are asked too; without them, whether a date or the course is its news
 * @return bool
 */
function local_notificationsagent_upgrade_is_date_rule(int $ruleid, bool $exceptions = true): bool {
    global $DB;

    // The conditions about a date or the course, not about each student, when this step was written.
    $dates = [
        'activityend', 'activitymodified', 'activitynewcontent', 'activityopen', 'calendareventto', 'calendarstart',
        'courseend', 'coursestart', 'ondates', 'weekdays', 'weekend',
    ];
    $conditions = $DB->get_fieldset_select(
        'notificationsagent_condition',
        'pluginname',
        "ruleid = ? AND pluginname <> 'ac'" . ($exceptions ? '' : ' AND complementary = 0'),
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
 * Whether the dates a rule announces in a course are long past.
 *
 * As a catch-up judges them, by the latest one and with a week's grace, but for a date with a deadline, which is news
 * until then. A rule about content is not asked: what it tells is settled by itself. A rule that cannot be read, of a
 * course that is gone for one, announces nothing, and does not stop the upgrade.
 *
 * @param int $ruleid Rule id, of a rule whose conditions are about dates or the course
 * @param int $courseid Course id
 * @return bool
 */
function local_notificationsagent_upgrade_is_long_past(int $ruleid, int $courseid): bool {
    $moments = [];
    try {
        $rule = new rule($ruleid);
        $context = new evaluationcontext();
        $context->set_rule($rule);
        $context->set_courseid($courseid);
        foreach ($rule->get_conditions() as $condition) {
            if ($condition->has_deadline() || in_array($condition::NAME, ['activitymodified', 'activitynewcontent'])) {
                return false;
            }
            $context->set_params($condition->get_parameters());
            $moments[] = $condition->get_moment($context);
        }
    } catch (\Throwable $e) {
        return true;
    }
    $moments = array_filter($moments);

    return $moments && max($moments) < notificationsagent::now() - WEEKSECS;
}

/**
 * Drop what was scheduled for old dates that the old engine never let go out.
 *
 * It asked a restriction of nobody in particular, and took an exception about a student for true from the first date it
 * recorded on; both are now read live. The nightly tasks went on scheduling such rules for the next of their days, so what
 * is still to come does not tell that the rule was waiting: left there, 'two days after the course start, on Mondays' would
 * go out in courses that began years ago. A student whom the restriction let through when the rule was saved has a trigger
 * of their own, which stays. It runs before {@see local_notificationsagent_upgrade_restricted_rules()} gives that one to
 * the course.
 *
 * Where the trigger task had stopped, by itself or by an administrator, every rule was held: a trigger it could have read
 * and had not in a week tells. The date of the last one it handled does not, for a quiet site has an old one too.
 *
 * @param int $lastread Date of the last trigger handled
 * @return void
 */
function local_notificationsagent_upgrade_held_dates(int $lastread): void {
    global $DB;

    $stopped = $DB->record_exists_sql(
        'SELECT 1
           FROM {notificationsagent_triggers} t
           JOIN {notificationsagent_rule} r ON r.id = t.ruleid AND r.status = 0
           JOIN {course} c ON c.id = t.courseid AND c.visible = 1
          WHERE t.startdate > ? AND t.startdate < ?',
        [$lastread, notificationsagent::now() - WEEKSECS]
    );
    $triggers = $DB->get_recordset_sql(
        "SELECT t.id, t.ruleid, t.courseid
           FROM {notificationsagent_triggers} t
          WHERE t.startdate >= :lastread
                AND NOT EXISTS (
                    SELECT 1
                      FROM {notificationsagent_launched} l
                     WHERE l.ruleid = t.ruleid AND l.courseid = t.courseid
                           AND (l.userid = t.userid OR l.userid = -1 OR t.userid = -1))
                AND (1 = :stopped OR (t.userid = -1 AND EXISTS (
                    SELECT 1
                      FROM {notificationsagent_condition} ac
                     WHERE ac.ruleid = t.ruleid AND ac.pluginname = 'ac'))
                 OR EXISTS (
                    SELECT 1
                      FROM {notificationsagent_condition} e
                      JOIN {notificationsagent_cache} c ON c.conditionid = e.id
                     WHERE e.ruleid = t.ruleid AND e.complementary = 1
                           AND e.pluginname IN ('activitycompleted', 'activitylastsend', 'activitysinceend',
                                                'activitystudentend', 'forumnoreply', 'sessionend', 'sessionstart',
                                                'usergroupadd')
                           AND c.courseid = t.courseid AND c.userid = t.userid AND c.startdate <= t.startdate))",
        ['lastread' => $lastread, 'stopped' => (int) $stopped]
    );
    $asked = [];
    $old = [];
    foreach ($triggers as $trigger) {
        $asked[$trigger->ruleid][$trigger->courseid] ??=
            local_notificationsagent_upgrade_is_date_rule((int) $trigger->ruleid, false)
            && local_notificationsagent_upgrade_is_long_past((int) $trigger->ruleid, (int) $trigger->courseid);
        if ($asked[$trigger->ruleid][$trigger->courseid]) {
            $old[] = $trigger->id;
        }
    }
    $triggers->close();

    foreach (array_chunk($old, 1000) as $ids) {
        $DB->delete_records_list('notificationsagent_triggers', 'id', $ids);
    }
}

/**
 * The last moment up to a date when the dates of a rule would have let it go out in a course.
 *
 * Each day is asked at its end, from the last one back. The content of the rule, its restriction and its exceptions about
 * each student are not asked: they choose what is told and to whom, not when. A rule that cannot be read, of a course that
 * is gone for one, has nothing left to wait for, and does not stop the upgrade.
 *
 * @param int $ruleid Rule id, of a rule whose conditions are about dates or the course
 * @param int $courseid Course id
 * @param int $from The first moment that matters
 * @param int $until The last one
 * @return int|null
 */
function local_notificationsagent_upgrade_last_day(int $ruleid, int $courseid, int $from, int $until): ?int {
    try {
        $rule = new rule($ruleid);
        $context = new evaluationcontext();
        $context->set_rule($rule);
        $context->set_courseid($courseid);
        $dates = array_filter(
            [...$rule->get_conditions(), ...$rule->get_exceptions()],
            fn($element) => $element->is_generic() && !in_array($element::NAME, ['activitymodified', 'activitynewcontent'])
        );
        for ($time = $until; $time >= $from; $time = strtotime('today', $time) - 1) {
            $context->set_timeaccess($time);
            foreach ($dates as $date) {
                $context->set_params($date->get_parameters());
                $context->set_complementary($date->get_iscomplementary());
                if ($date->evaluate($context) === (bool) $date->get_iscomplementary()) {
                    continue 2;
                }
            }
            return $time;
        }
    } catch (\Throwable $e) {
        return $until;
    }

    return null;
}

/**
 * Forget the content that date rules had been asked about and told nobody.
 *
 * What was added or changed is kept until the rule tells it. A restriction was asked of nobody in particular, and an
 * exception about a student was true for good once it had been, so such a rule was false and kept the news of years; both
 * are now read live, and the next daily task would tell them. What goes is what had its day: a trigger with a date does
 * not tell, since the nightly tasks wrote one for the next of the rule's days whatever the age of the news. What an
 * exception recorded stays, for it holds its rule back. So does what a rule with a condition about each student keeps,
 * which was asked of each before too.
 *
 * @param int $until Date of the latest content that is settled
 * @return void
 */
function local_notificationsagent_upgrade_settle_news(int $until): void {
    global $DB;

    $conditions = $DB->get_records_select_menu(
        'notificationsagent_condition',
        "pluginname IN ('activitymodified', 'activitynewcontent') AND complementary = 0",
        null,
        '',
        'id, ruleid'
    );
    foreach ($conditions as $conditionid => $ruleid) {
        if (!local_notificationsagent_upgrade_is_date_rule((int) $ruleid, false)) {
            continue;
        }
        $courses = $DB->get_records_sql_menu(
            'SELECT courseid, MIN(startdate)
               FROM {notificationsagent_cache}
              WHERE conditionid = ? AND startdate <= ?
           GROUP BY courseid',
            [$conditionid, $until]
        );
        foreach ($courses as $courseid => $oldest) {
            // The days of a rule come round in a year at most: one that had none in the last year has not had its day.
            $from = max((int) $oldest, $until - YEARSECS);
            $lastday = local_notificationsagent_upgrade_last_day((int) $ruleid, (int) $courseid, $from, $until);
            $DB->delete_records_select(
                'notificationsagent_cache',
                'conditionid = ? AND courseid = ? AND startdate <= ?',
                [$conditionid, $courseid, $lastday ?? 0]
            );
        }
    }
}

/**
 * Settle the triggers the trigger task had already passed by.
 *
 * It used to read only what fell due after the last trigger it had handled, so everything older was never read again.
 * It now reads everything that is due: left as they are, years of old triggers would all go out in its first run. A
 * trigger is deleted, as good as it was; the row that marks the interval between two firings loses its date and keeps
 * its mark, so a rule that had stopped for somebody stays stopped until it is saved in its course or they do something it is
 * about. The content those rules were about goes with them ({@see local_notificationsagent_upgrade_settle_news()}).
 *
 * The last trigger handled may be months old, where the task had stopped: what was due more than a week ago is as old
 * then as what was passed by. A repetition is not news but goes on, so its row is asked about the last trigger alone.
 *
 * @param int $lastread Date of the last trigger handled
 * @return void
 */
function local_notificationsagent_upgrade_settle_triggers(int $lastread): void {
    global $DB;

    $news = max($lastread, notificationsagent::now() - WEEKSECS);
    $DB->delete_records_select('notificationsagent_triggers', 'startdate < ? AND ruleoff IS NULL', [$news]);
    $DB->set_field_select(
        'notificationsagent_triggers',
        'startdate',
        null,
        'startdate < ? AND ruleoff IS NOT NULL',
        [$lastread]
    );

    local_notificationsagent_upgrade_settle_news($news);
}
