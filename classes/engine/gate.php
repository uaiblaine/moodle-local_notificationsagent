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
 * Whether what a rule has to say in a course is still to be said.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\engine;

use local_notificationsagent\evaluationcontext;
use local_notificationsagent\helper\helper;
use local_notificationsagent\notificationconditionplugin;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;

/**
 * The one place that asks whether a rule comes too late, whoever scheduled it.
 *
 * The engine asks just before a rule is evaluated. Whoever writes triggers for a whole class asks the same, only to write
 * none that would be dropped: nothing depends on their having asked. The answer is read from facts, never from a trigger:
 * the course's dates, when each condition became true, what the rule has sent and when it was saved in this very course.
 */
final class gate {
    /**
     * Whether a rule may still go out for the context's user, or for the course as a whole.
     *
     * Its conditions, exceptions and restriction are not evaluated here: it may be too early yet, never too late.
     *
     * @param rule $rule The rule
     * @param evaluationcontext $context The context: its course and its user, or everybody at once
     * @return bool
     */
    public static function admits(rule $rule, evaluationcontext $context): bool {
        $courseid = (int) $context->get_courseid();
        $userid = (int) $context->get_userid();
        $now = notificationsagent::now();
        [$times, $last] = $rule->get_history($courseid, $userid);
        if ($times >= (int) $rule->get_timesfired()) {
            return false;
        }

        // When the rule fell due: at the latest of what its conditions are about.
        $due = 0;
        $unknown = true;
        $act = 0;
        $others = 0;
        foreach ($rule->get_conditions() as $condition) {
            $asked = clone $context;
            $asked->set_params($condition->get_parameters());
            $asked->set_complementary(false);
            $moment = $condition->get_moment($asked);
            if ($moment === null) {
                return false;
            }
            $about = $condition->tells();
            if ($about === notificationconditionplugin::TELLS_NOTHING) {
                continue;
            }
            if (!$moment) {
                // Nobody knows since when: only the course can tell whether it is news.
                [$due, $act] = [0, 0];
                break;
            }
            $unknown = false;
            $due = max($due, $moment);
            if ($about === notificationconditionplugin::TELLS_ACT) {
                $wait = json_decode($condition->get_parameters())->{notificationconditionplugin::UI_TIME} ?? 0;
                $act = max($act, $moment - (int) $wait);
            } else if ($about !== notificationconditionplugin::TELLS_DATE) {
                $others = max($others, $moment);
            }
        }
        $unknown = $unknown || !$due;
        if ($times) {
            // It has begun, and goes on at its interval.
            $due = max($due, $last + (int) $rule->get_runtime());
            $unknown = false;
        } else if ($userid > 0 && !$rule->is_about_each_student()) {
            // Somebody who joins late is told then.
            $joined = self::joined($courseid, $userid);
            $others = max($others, $joined > $due ? $joined : 0);
            $due = max($due, $joined);
        }

        $recent = $now - WEEKSECS;
        $dates = helper::get_course_dates($courseid);
        $end = (int) $dates->enddate;
        $saved = $rule->get_time_saved($courseid);
        $over = $end && $end < $now;
        if ($over) {
            $bystudent = $act && ($act > $end || $due <= $end);
            $bysave = $saved > $end && $others <= $saved;
            if (!$bystudent && !$bysave) {
                return false;
            }
        }
        if (max($unknown ? 0 : $due, $saved) >= $recent) {
            return true;
        }

        // Too late, or with nothing that tells since when.
        if ($dates->startdate > $now) {
            return false;
        }
        if ($saved && (!$over || $bysave) && self::waited_for_its_days($rule, $context, $saved)) {
            return true;
        }
        if ($over) {
            return false;
        }

        // The course has to be under way: by its end date or, with none, for as long as a course of the site lasts, and for
        // whoever was there lately.
        $lasts = (int) get_config('moodlecourse', 'courseduration') ?: YEARSECS;
        $underway = $end || $dates->startdate + $lasts > $now;

        return ($times && $end) || ($unknown && $underway)
            || (($times || $unknown) && self::seen($courseid, $userid) >= $recent)
            || (!$unknown && $underway && self::waited_for_its_days($rule, $context, $due));
    }

    /**
     * Whether, from a moment until a week ago, no day was one of the rule's: it has not been late, it had to wait.
     *
     * Its days are what its other elements let through: days of the calendar, a number of times since it last went out, and
     * whatever date an exception is about. A restriction, or an exception about a student, leaves nothing to tell since when.
     *
     * Days of the calendar are asked one by one. The others read the database, so whoever holds the rule back is asked until
     * when, and the days before are passed over: a task asks this of each student every hour. One that holds it for good has
     * no day to wait for.
     *
     * @param rule $rule The rule
     * @param evaluationcontext $context The context
     * @param int $from The moment
     * @return bool
     */
    private static function waited_for_its_days(rule $rule, evaluationcontext $context, int $from): bool {
        $asked = clone $context;
        $days = array_filter(
            [...$rule->get_conditions(), ...$rule->get_exceptions()],
            fn($element) => $element->tells() === notificationconditionplugin::TELLS_NOTHING
                || ($element->get_iscomplementary() && $element->tells() === notificationconditionplugin::TELLS_DATE)
        );
        $now = notificationsagent::now();
        // Whatever days it asks for, they come round in a year.
        for ($time = max($from, $now - YEARSECS); $time < $now - WEEKSECS; $time = $next) {
            $next = strtotime('tomorrow', $time);
            $asked->set_timeaccess($time);
            foreach ($days as $element) {
                $asked->set_params($element->get_parameters());
                $asked->set_complementary((bool) $element->get_iscomplementary());
                if ($element->evaluate($asked) !== (bool) $element->get_iscomplementary()) {
                    continue;
                }
                if (!$element->is_generic() || $element->tells() === notificationconditionplugin::TELLS_DATE) {
                    $until = (int) $element->estimate_next_time($asked);
                    if (!$until) {
                        return false;
                    }
                    // An element answers "now" for what is over by now, so nothing is passed over then.
                    $next = $until === $now ? $next : max($next, strtotime('tomorrow', $until - 1));
                }
                continue 2;
            }
            return false;
        }

        return true;
    }

    /**
     * When a user was last seen in a course: the last time they opened it, or when they joined it.
     *
     * @param int $courseid Course id
     * @param int $userid The user, or everybody at once
     * @return int 0 for never, and for everybody: one who comes back is no class
     */
    private static function seen(int $courseid, int $userid): int {
        global $DB;

        return $userid <= 0 ? 0 : max(
            self::joined($courseid, $userid),
            (int) $DB->get_field('user_lastaccess', 'timeaccess', ['courseid' => $courseid, 'userid' => $userid])
        );
    }

    /**
     * When a user joined a course: the first of the enrolments they have there.
     *
     * @param int $courseid Course id
     * @param int $userid User id
     * @return int 0 for somebody with none
     */
    private static function joined(int $courseid, int $userid): int {
        global $DB;

        return (int) $DB->get_field_sql(
            'SELECT MIN(CASE WHEN ue.timestart > ue.timecreated THEN ue.timestart ELSE ue.timecreated END)
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE e.courseid = :courseid AND ue.userid = :userid AND ue.status = :active AND e.status = :enabled',
            [
                'courseid' => $courseid,
                'userid' => $userid,
                'active' => ENROL_USER_ACTIVE,
                'enabled' => ENROL_INSTANCE_ENABLED,
            ]
        );
    }
}
