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

namespace local_notificationsagent;

use local_notificationsagent\notificationplugin;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\evaluationcontext;
use local_notificationsagent\form\editrule_form;

/**
 * Abstract class representing a notification condition plugin.
 *
 * This class should be extended to implement the necessary logic
 * for evaluating conditions specific to notification plugins.
 *
 */
abstract class notificationconditionplugin extends notificationplugin {
    /**
     * Indicates if the plugin is complementary.
     *
     * @var int
     */
    private $iscomplementary = 0;

    /**
     * cmid of course moduule in conditions if any.
     *
     * @var int
     */
    private $cmid;

    /**
     * Constructor for the class.
     *
     * @param int|stdClass $ruleorid object from DB table 'notificationsagent_rule' or just a rule id
     * @param mixed|null $id If is numeric => value is already in DB
     *
     */
    public function __construct($ruleorid, $id = null) {
        parent::__construct($ruleorid, $id);

        if (is_numeric($id)) {
            global $DB;
            if ($subplugin = $DB->get_record('notificationsagent_condition', ['id' => $id])) {
                $this->set_id($subplugin->id);
                $this->set_pluginname($subplugin->pluginname);
                $this->set_ruleid($subplugin->ruleid);
                $this->set_type($subplugin->type);
                $this->set_parameters($subplugin->parameters);
                $this->set_cmid($subplugin->cmid);
                $this->set_iscomplementary($subplugin->complementary);
            }
        }
    }

    /**
     * Get the value of iscomplementary
     *
     * @return int
     */
    public function get_iscomplementary(): int {
        return $this->iscomplementary;
    }

    /**
     * Set the value of iscomplementary.
     *
     * @param int $iscomplementary The new value for iscomplementary
     */
    public function set_iscomplementary(int $iscomplementary): void {
        $this->iscomplementary = $iscomplementary;
    }

    /**
     * Get id of course module
     *
     * @return int
     */
    public function get_cmid(): ?int {
        return $this->cmid;
    }

    /**
     * Set the cmid.
     *
     * @param int|null $cmid
     */
    public function set_cmid($cmid): void {
        $this->cmid = $cmid;
    }

    /**
     * Get the type of the function.
     *
     * @return string
     */
    public function get_type() {
        return parent::TYPE_CONDITION;
    }

    /**
     * Get the title of the condition.
     *
     * @return string The title of the condition.
     */
    abstract public function get_title();

    /**
     * Get the elements of the condition.
     *
     * @return array The elements of the condition.
     */
    abstract public function get_elements();

    /**
     * Checks whether the user has the capability to use the condition within a given context.
     *
     * @param \context $context The context to check the capability in.
     *
     * @return bool True if the user has the capability, false otherwise.
     */
    abstract public function check_capability($context);

    /** Evaluates this condition using the context variables or the system's state and the complementary flag.
     *
     * @param evaluationcontext $context |null collection of variables to evaluate the condition.
     *                                    If null the system's state is used.
     *
     * @return bool true if the condition is true, false otherwise.
     */
    abstract public function evaluate(evaluationcontext $context): bool;

    /**
     * Estimate the next time the condition will be true.
     *
     * @param evaluationcontext $context Context for the condition evaluation.
     *
     * @return mixed Estimated time as a Unix timestamp or null if cannot be estimated.
     */
    abstract public function estimate_next_time(evaluationcontext $context);

    /**
     * The one moment the condition becomes true, for a condition about a date; null for any other.
     *
     * {@see self::estimate_next_time()} answers "now" once it passed; this says when that was.
     *
     * @param evaluationcontext $context Context with the course and the parameters set
     *
     * @return int|null
     */
    public function get_moment(evaluationcontext $context): ?int {
        return null;
    }

    /**
     * Whether a condition about a date stops being true at a later date of its own.
     *
     * @return bool
     */
    public function has_deadline(): bool {
        return false;
    }

    /**
     * Whether a condition about a date is about one of the calendar, the same in every course, and so tells nothing of
     * whether a course is under way.
     *
     * @return bool
     */
    public function is_same_in_every_course(): bool {
        return false;
    }

    /**
     * Whether neither an event nor a task of its own wakes a condition about each student.
     *
     * @return bool
     */
    public function is_woken_by_nothing(): bool {
        return false;
    }

    /**
     * Whether only the event that writes the condition's rows knows what it is about, so nothing can estimate them again.
     *
     * @return bool
     */
    public function is_known_by_event_only(): bool {
        return false;
    }

    /**
     * Whether nothing but its task sees the element change: no event tells it, and it cannot name the day.
     *
     * @return bool
     */
    public function is_seen_by_task_only(): bool {
        return false;
    }

    /**
     * When what a task found for the evaluated student became news, for a condition that can tell.
     *
     * It brings back a rule that had stopped for the student ({@see notificationsagent::is_ruleoff()}). An exception, which
     * holds a rule back, is not asked.
     *
     * @param evaluationcontext $context The evaluation context
     *
     * @return int|null
     */
    public function get_news_moment(evaluationcontext $context): ?int {
        return null;
    }

    /**
     * When the latest event the condition recorded for the evaluated user happened.
     *
     * An edit may make a rule of the whole course one about each student, or the reverse: what it holds was recorded
     * before under the other.
     *
     * @param evaluationcontext $context The evaluation context
     *
     * @return int 0 for none
     */
    protected function get_recorded(evaluationcontext $context): int {
        global $DB;

        $params = ['conditionid' => $this->get_id(), 'courseid' => $context->get_courseid()];
        $usersql = '';
        if ((int) $context->get_userid() !== notificationsagent::GENERIC_USERID) {
            $usersql = ' AND userid IN (:userid, :generic)';
            $params += ['userid' => (int) $context->get_userid(), 'generic' => notificationsagent::GENERIC_USERID];
        }

        return (int) $DB->get_field_select(
            'notificationsagent_cache',
            'MAX(startdate)',
            'conditionid = :conditionid AND courseid = :courseid' . $usersql,
            $params
        );
    }

    /**
     * Whether something that happened at a moment came after the rule last fired for the evaluated user.
     *
     * For a condition whose fact is an event and leaves nothing to read again: what the rule has told once is not
     * news when it repeats.
     *
     * @param int $happened When it happened
     * @param evaluationcontext $context The evaluation context
     *
     * @return bool
     */
    protected static function is_untold($happened, evaluationcontext $context): bool {
        return $happened > (int) $context->get_rule()?->get_last_fired($context);
    }

    /**
     * Save data and set notifications for students.
     *
     * @param string $action
     * @param \stdClass $data
     * @param int $complementary
     * @param array $arraytimer to save triggers
     * @param array $students
     *
     * @return void
     */
    public function save($action, $data, $complementary, &$arraytimer, $students = []) {
        global $DB;

        $courseid = $data->courseid;

        $dataplugin = new \stdClass();
        $dataplugin->ruleid = $this->rule->id;
        $dataplugin->pluginname = get_called_class()::NAME;
        $dataplugin->type = $this->get_type();
        $dataplugin->complementary = $complementary;
        if ($action == editrule_form::FORM_JSON_ACTION_INSERT || $action == editrule_form::FORM_JSON_ACTION_UPDATE) {
            $dataplugin->parameters = $this->convert_parameters($data);
            $dataplugin->cmid = $this->get_cmid();
        }

        if (parent::insert_update_delete($action, $dataplugin)) {
            rule::reset_isgeneric_cache((int) $this->rule->id);

            if ($courseid == SITEID) {
                return;
            }

            // Delete cache for this condition, but for the events it recorded: nothing would bring them back.
            $recorded = null;
            if ($this->is_known_by_event_only()) {
                $recorded = $DB->get_field(
                    'notificationsagent_cache',
                    'MAX(startdate)',
                    ['courseid' => $courseid, 'conditionid' => $dataplugin->id]
                );
            } else {
                notificationsagent::set_timer_cache(
                    ["(courseid = :courseid AND conditionid = :conditionid)"],
                    [],
                    [
                        'courseid'    => $courseid,
                        'conditionid' => $dataplugin->id,
                    ]
                );
            }

            if (!notificationsagent::is_course_visible_for_rules($courseid)) {
                return;
            }

            if (!rule::is_rule_generic($this->rule->id)) {
                return;
            }

            $contextevaluation = new evaluationcontext();
            // The availability condition is evaluated only for a rule whose owner may still use it, and reads the
            // owner from the rule: $this->rule is a record, so the rule is loaded as the engine does.
            if ($rule = rule::create_instance((int) $this->rule->id)) {
                $contextevaluation->set_rule($rule);
            }
            $contextevaluation->set_courseid($courseid);
            $contextevaluation->set_params($this->get_parameters());
            $contextevaluation->set_timeaccess(notificationsagent::now());
            $contextevaluation->set_complementary($complementary);

            // Array to save cache.
            $insertdata = [];
            $isgeneric = $this->is_generic() && rule::is_rule_generic($this->rule->id);
            if (!$isgeneric) {
                foreach ($students as $student) {
                    $contextevaluation->set_userid($student->id);
                    $cache = $this->estimate_next_time($contextevaluation);

                    if (empty($cache)) {
                        continue;
                    }
                    $insertdata[] = [
                            'userid' => $student->id,
                            'courseid' => $courseid,
                            'startdate' => $cache,
                            'pluginname' => $this->get_subtype(),
                            'conditionid' => $dataplugin->id,
                            'ruleid' => $dataplugin->ruleid,
                    ];

                    if (isset($arraytimer[$student->id])) {
                        if ($arraytimer[$student->id]['timer'] < $cache) {
                            $arraytimer[$student->id]['timer'] = $cache;
                            $arraytimer[$student->id]['conditionid'] = $dataplugin->id;
                        }
                        continue;
                    }
                    $arraytimer[$student->id]['timer'] = $cache;
                    $arraytimer[$student->id]['conditionid'] = $dataplugin->id;
                }
            } else {
                $cache = $recorded ?: $this->estimate_next_time($contextevaluation);
                $studentid = notificationsagent::GENERIC_USERID;
                if (!empty($cache) && !$recorded) {
                    $insertdata[] = [
                            'userid' => $studentid,
                            'courseid' => $courseid,
                            'startdate' => $cache,
                            'pluginname' => $this->get_subtype(),
                            'conditionid' => $dataplugin->id,
                            'ruleid' => $dataplugin->ruleid,
                    ];
                }

                if (isset($arraytimer[notificationsagent::GENERIC_USERID])) {
                    if ($arraytimer[notificationsagent::GENERIC_USERID]['timer'] < $cache) {
                        $arraytimer[notificationsagent::GENERIC_USERID]['timer'] = $cache;
                        $arraytimer[notificationsagent::GENERIC_USERID]['conditionid'] = $dataplugin->id;
                    }
                } else {
                    $arraytimer[notificationsagent::GENERIC_USERID]['timer'] = $cache;
                    $arraytimer[notificationsagent::GENERIC_USERID]['conditionid'] = $dataplugin->id;
                }
            }

            notificationsagent::set_timer_cache(
                [],
                $insertdata
            );
        }
    }

    /**
     * Update any necessary ids and json parameters in the database.
     * It is called near the completion of course restoration.
     *
     * @param string $restoreid Restore identifier
     * @param integer $courseid Course identifier
     * @param \base_logger $logger Logger if any warnings
     *
     * @return bool|void False if restore is not required
     */
    public function update_after_restore($restoreid, $courseid, \base_logger $logger) {
        global $DB;

        $oldcmid = json_decode($this->get_parameters())->{self::UI_ACTIVITY};
        $rec = \restore_dbops::get_backup_ids_record($restoreid, 'course_module', $oldcmid);

        if (!$rec || !$rec->newitemid) {
            // If we are on the same course (e.g. duplicate) then we can just
            // use the existing one.
            if ($DB->record_exists('course_modules', ['id' => $oldcmid, 'course' => $courseid])) {
                return false;
            }
            // Otherwise it's a warning.
            $logger->process(
                'Subplugin (' . $this->get_pluginname() . ')
                has an item on condition that was not restored',
                \backup::LOG_WARNING
            );
        } else {
            $newparameters = json_decode($this->get_parameters());
            $newparameters->{self::UI_ACTIVITY} = $rec->newitemid;
            $newparameters = json_encode($newparameters);

            $record = new \stdClass();
            $record->id = $this->get_id();
            if (!is_null($this->get_cmid())) {
                $record->cmid = $rec->newitemid;
            }
            $record->parameters = $newparameters;

            $DB->update_record('notificationsagent_condition', $record);
            notificationsagent::invalidate_conditions_cache();
        }
    }
}
