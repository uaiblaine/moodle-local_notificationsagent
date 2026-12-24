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
// Funded by the European Union - Next GenerationEU\".
//
// Produced by the UNIMOODLE University Group: Universities of
// Valladolid, Complutense de Madrid, UPV/EHU, León, Salamanca,
// Illes Balears, Valencia, Rey Juan Carlos, La Laguna, Zaragoza, Málaga,
// Córdoba, Extremadura, Vigo, Las Palmas de Gran Canaria y Burgos.

/**
 * Version details
 *
 * @package    local_notificationsagent
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\engine;

defined('MOODLE_INTERNAL') || die();
global $CFG;

use local_notificationsagent\helper\helper;
use local_notificationsagent\rule;
use local_notificationsagent\evaluationcontext;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\notificationactionplugin;
use local_notificationsagent\notificationplugin;

/**
 * Engine class to evaluate notifications agent rules.
 */
class notificationsagent_engine {
    /**
     * Evaluates a set of rules for notifications agent and performs the corresponding actions.
     *
     * @param array $ruleids An array of rule ids to be evaluated
     * @param int $timeaccess The time access for evaluation
     * @param int $userid The user id for whom the rules are being evaluated
     * @param int $courseid The course id for which the rules are being evaluated
     * @param int $triggercondition The trigger condition for rule evaluation
     * @param int $startdate The trigger start date
     *
     */
    public static function notificationsagent_engine_evaluate_rule(
        $ruleids,
        $timeaccess,
        $userid,
        $courseid,
        $triggercondition,
        $startdate
    ) {
        $coursecontext = \context_course::instance($courseid);
        foreach ($ruleids as $ruleid) {
            $rule = rule::create_instance($ruleid);
            // Whoever wrote the trigger, and however long ago: a template, or a rule taken off the course, runs nothing here
            // and leaves nothing scheduled.
            if (!$rule->runs_in_course((int) $courseid)) {
                $rule->forget_course((int) $courseid);
                continue;
            }
            // Asked once per rule, before any user is evaluated: the rule is skipped whole, writing no trigger,
            // never run without the element.
            if ($rule->uses_disabled_subplugin()) {
                continue;
            }
            // Skipped whole too: without the exception that names another course's activity it would reach more people.
            if ($rule->names_activity_of_another_course((int) $courseid)) {
                continue;
            }
            // Whoever the trigger is for: a user, or everybody at once in a rule that fires for the whole course.
            $subjects = [(int) $userid];
            if ($userid == notificationsagent::GENERIC_USERID && !$rule->get_isgeneric()) {
                $subjects = array_keys(notificationsagent::get_usersbycourse($coursecontext));
            }
            foreach ($subjects as $subjectid) {
                $context = new evaluationcontext();
                $context->set_timeaccess($timeaccess);
                $context->set_courseid($courseid);
                $context->set_userid($subjectid);
                $context->set_rule($rule);
                $context->set_triggercondition($triggercondition);
                $context->set_startdate($startdate);
                self::run_rule($rule, $context, $coursecontext);
            }
        }
    }

    /**
     * Evaluate a rule for one subject and, when it holds, run its actions and count one firing.
     *
     * The subject, the user of the trigger, is who the rule is evaluated and counted for from the first condition to
     * the count; whom each action writes to is decided action by action ({@see self::recipients()}) and changes
     * nothing of that.
     *
     * @param rule $rule The rule
     * @param evaluationcontext $context The context, its user the subject
     * @param \context_course $coursecontext The course
     * @return void
     */
    private static function run_rule(rule $rule, evaluationcontext $context, \context_course $coursecontext): void {
        global $DB;

        $ruleid = (int) $rule->get_id();
        $courseid = (int) $context->get_courseid();
        $subjectid = (int) $context->get_userid();
        $ownermanages = has_capability('local/notificationsagent:managecourserule', $coursecontext, $rule->get_createdby());
        if ($subjectid > 0) {
            // A course's rule is for its active students, a student's own rule for that student. The trigger may have been
            // written for somebody who was one, or by an event of somebody who never was.
            $allowed = $ownermanages
                ? notificationsagent::is_course_student($subjectid, $coursecontext)
                : $subjectid === (int) $rule->get_createdby();
            if (!$allowed) {
                notificationsagent::forget_user($ruleid, $courseid, $subjectid);
                return;
            }
        }
        $late = false;
        $once = false;
        if ($subjectid > 0 && $ownermanages && $rule->is_broadcast()) {
            // A student's own trigger of a rule that goes out for the whole course.
            [$times] = $rule->get_history($courseid, $subjectid);
            [$wentout] = $rule->get_history($courseid, notificationsagent::GENERIC_USERID);
            $late = $rule->owes($courseid, $subjectid);
            if ($wentout && !$late) {
                // The next firing reaches them with everybody.
                return;
            }
            // An edit made the rule the course's while it was waiting for each student: it goes on for whom it had begun for,
            // and has not gone out yet for the others.
            $once = $late && ($wentout || !$times);
            $late = $late || $times;
            $subjectid = $late ? $subjectid : notificationsagent::GENERIC_USERID;
            $context->set_userid($subjectid);
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            $admitted = gate::admits($rule, $context);
            $fires = $admitted && !$rule->waits_for_interval($context) && $rule->evaluate($context);
            $class = $fires && $subjectid === notificationsagent::GENERIC_USERID ? $rule->get_audience($context) : [];
            $reached = $rule->filter_reachable($courseid, $class);
            if ($class && !$reached) {
                // Nobody may be written to now: it had gone out student by student, and goes on with them.
                $rule->join_class($context, $class);
            } else if ($fires) {
                [$times] = $rule->get_history($courseid, $subjectid);
                $context->set_usertimesfired($times + 1);
                $context->set_audience($reached);
                foreach ($rule->get_actions() as $action) {
                    foreach (self::recipients($rule, $context, $action, $subjectid, $late, $coursecontext) as $recipientid) {
                        $context->set_userid($recipientid);
                        self::run_action($rule, $context, $action);
                    }
                    $context->set_userid($subjectid);
                }
                $rule->set_launched($context, array_keys($reached));
                $rule->schedule_held($courseid, array_diff_key($class, $reached));
                if ($once) {
                    // Told once of what they missed. What is still to come reaches them with everybody.
                    notificationsagent::forget_user($ruleid, $courseid, $subjectid);
                }
            } else if (!$admitted && $late) {
                $rule->wait_for_course($context);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
    }

    /**
     * The users an action runs for when the rule fires for a subject.
     *
     * @param rule $rule The rule
     * @param evaluationcontext $context The context, its user the subject
     * @param notificationactionplugin $action The action
     * @param int $subjectid The subject: a user, or everybody at once
     * @param bool $late Whether the rule is the whole course's and this is one student's part of it
     * @param \context_course $coursecontext The course
     * @return int[]
     */
    private static function recipients(
        rule $rule,
        evaluationcontext $context,
        notificationactionplugin $action,
        int $subjectid,
        bool $late,
        \context_course $coursecontext
    ): array {
        $actionparams = json_decode($action->get_parameters(), true);
        $hasuser = (int) ($actionparams[notificationplugin::UI_USER] ?? 0);
        $personal = $hasuser && !has_capability('local/notificationsagent:managecourserule', $coursecontext, $hasuser);

        if ($subjectid !== notificationsagent::GENERIC_USERID) {
            // A student is told about themselves only. Anybody else the rule names, a tutor or a manager, is told about
            // each student.
            $another = $personal && $hasuser !== $subjectid && notificationsagent::has_student_role($hasuser, $coursecontext);
            // What the course's firing did once for everybody is not done again for somebody who came later.
            $skipped = $another || ($late && !rule::is_action_for($action, $subjectid));

            return $skipped ? [] : [$subjectid];
        }
        if ($personal) {
            $audience = $rule->get_audience($context);
            $reached = isset($audience[$hasuser])
                || ($audience && !notificationsagent::is_course_student($hasuser, $coursecontext));

            return $reached ? [$hasuser] : [];
        }

        return $action->is_send_once($subjectid) ? [$subjectid] : array_keys($rule->get_audience($context));
    }

    /**
     * Run an action for the context's user and record it.
     *
     * @param rule $rule The rule
     * @param evaluationcontext $context The context, its user the recipient, or everybody at once
     * @param notificationactionplugin $action The action
     * @return void
     */
    private static function run_action(rule $rule, evaluationcontext $context, notificationactionplugin $action): void {
        [$parameters, $reportparameters] = self::replace_placeholders_for($rule, $context, $action);
        $result = $action->execute_action($context, $parameters);
        if (!$result) {
            $reportparameters = helper::set_error($reportparameters);
        }
        $rule->record_report(
            $rule->get_id(),
            $context->get_userid() == notificationsagent::GENERIC_USERID ? get_admin()->id : $context->get_userid(),
            $context->get_courseid(),
            $action->get_id(),
            $reportparameters,
            $context->get_timeaccess()
        );
    }

    /**
     * The action's text for the user it is sent to and the text kept in the report.
     *
     * The report row is read by whoever may open the report, so it is filled for no reader at all.
     *
     * @param rule $rule The rule.
     * @param evaluationcontext $context The evaluation context.
     * @param notificationactionplugin $action The action about to run.
     * @return array The text to send and the text to record.
     */
    private static function replace_placeholders_for(rule $rule, evaluationcontext $context, $action): array {
        $stored = $action->get_parameters_placeholders();

        return [
            $rule->replace_placeholders($context, $stored, $action->get_placeholder_reader((string) $action->get_parameters())),
            $rule->replace_placeholders($context, $stored, rule::PUBLIC_READER),
        ];
    }
}
