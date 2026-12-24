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

namespace local_notificationsagent\task;

use core\task\scheduled_task;
use local_notificationsagent\engine\notificationsagent_engine;
use local_notificationsagent\helper\helper;
use local_notificationsagent\local\broken_rule;
use local_notificationsagent\notificationsagent;

/**
 * Class to define the task to trigger notifications agent.
 */
class notificationsagent_trigger_cron extends scheduled_task {
    /**
     * Get the name using the get_string function from the local_notificationsagent plugin.
     *
     * @return string the retrieved name
     */
    public function get_name() {
        return get_string('tasktriggers', 'local_notificationsagent');
    }

    /**
     * Execute the cron.
     */
    public function execute() {
        global $DB;

        $timestarted = $this->get_timestarted();
        \local_notificationsagent\helper\helper::custom_mtrace("Task started-> " . $timestarted);
        $triggers = notificationsagent::get_triggersbytimeinterval($timestarted);

        // Rules contained earlier in this run: the batch was read before, so their later rows are still in it.
        $contained = [];
        // Rule, course and user already evaluated in this run. A rule is evaluated whole whichever condition's trigger
        // is due and at this run's time, so a second row can only fire it again: the first one's success deletes its
        // siblings from the table, not from this batch.
        $evaluated = [];
        // Evalutate rules.
        foreach ($triggers as $trigger) {
            $key = $trigger->ruleid . '/' . $trigger->courseid . '/' . $trigger->userid;
            if (isset($contained[$trigger->ruleid])) {
                // Paused: its triggers wait with it.
                continue;
            }
            if (isset($contained[$trigger->ruleid . '/' . $trigger->courseid]) || isset($evaluated[$key])) {
                $this->leave_queue($trigger);
                continue;
            }
            $evaluated[$key] = true;
            // A save of the rule drops the row that marks the interval since it last fired; the count remembers it.
            // The interval is met within this task's own hour.
            $resumes = (int) $trigger->lastfired + (int) $trigger->runtime;
            if ($trigger->lastfired && $resumes - HOURSECS >= $timestarted) {
                $DB->update_record('notificationsagent_triggers', (object) [
                    'id' => $trigger->id,
                    'startdate' => $resumes,
                    'ruleoff' => $trigger->lastfired,
                ]);
                continue;
            }
            try {
                notificationsagent_engine::notificationsagent_engine_evaluate_rule(
                    [$trigger->ruleid],
                    $timestarted,
                    $trigger->userid,
                    $trigger->courseid,
                    $trigger->conditionid,
                    $trigger->startdate
                );
            } catch (\Throwable $e) {
                if ($DB->is_transaction_started()) {
                    // Run inside a caller's transaction, nothing can be undone for this trigger alone.
                    throw $e;
                }
                $contained[$this->contain_failure($trigger, $e)] = true;
                continue;
            }
            $this->leave_queue($trigger);
        }
        \local_notificationsagent\helper\helper::custom_mtrace(
            "Task finished-> " . \local_notificationsagent\notificationsagent::now()
        );
    }

    /**
     * Take a trigger that was read out of the queue.
     *
     * The evaluation has written the rule's next trigger for the user, if there is one, as another row. A trigger
     * that stayed due without a reason (the rule used up, false with no next date, or skipped for a disabled
     * subplugin) would be read again every hour, ahead of the ones behind it.
     *
     * @param \stdClass $trigger Trigger row
     * @return void
     */
    private function leave_queue(\stdClass $trigger): void {
        global $DB;

        $DB->delete_records('notificationsagent_triggers', ['id' => $trigger->id]);
    }

    /**
     * Keep one failing trigger from stopping the run for every course.
     *
     * The engine has already rolled its transaction back. A rule assigned to this course alone is paused,
     * which takes its triggers out of {@see notificationsagent::get_triggersbytimeinterval()}. A template or a
     * rule assigned elsewhere too keeps running in the other courses: only the failing trigger is dropped, so
     * one course's or one user's data cannot stop it everywhere. The owner is told either way, and the run
     * goes on past it. A failure of the write itself (the database is gone) ends the run, so an outage
     * pauses nothing.
     *
     * The batch {@see self::execute()} runs was read before the first failure, so it still holds the rule's later
     * rows; the key returned names what they are skipped by for the rest of the run, so the rule fails and its owner
     * is told once. Those of a rule that keeps running leave the queue too, or they would hold it.
     *
     * @param \stdClass $trigger Trigger row that failed
     * @param \Throwable $e What the engine threw
     * @return string The rule id for a paused rule, else rule id and course id
     */
    private function contain_failure(\stdClass $trigger, \Throwable $e): string {
        if (broken_rule::is_single_course_rule((int) $trigger->ruleid, (int) $trigger->courseid)) {
            mtrace('Rule ' . $trigger->ruleid . ' failed in course ' . $trigger->courseid . ': ' . $e->getMessage()
                . '; the rule was paused.');
            broken_rule::pause((int) $trigger->ruleid);
            $key = (string) $trigger->ruleid;
        } else {
            mtrace('Rule ' . $trigger->ruleid . ' failed in course ' . $trigger->courseid . ': ' . $e->getMessage()
                . '; its trigger was dropped and the rule keeps running in its other courses.');
            $this->leave_queue($trigger);
            $key = $trigger->ruleid . '/' . $trigger->courseid;
        }
        try {
            helper::broken_rule_notify((int) $trigger->courseid, (int) $trigger->ruleid);
        } catch (\Throwable $notifyerror) {
            mtrace('Rule ' . $trigger->ruleid . ': the owner could not be notified: ' . $notifyerror->getMessage());
        }

        return $key;
    }
}
