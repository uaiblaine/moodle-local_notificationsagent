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
 * @package    notificationscondition_itemgraded
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace notificationscondition_itemgraded;

use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;
use local_notificationsagent\notificationconditionplugin;
use local_notificationsagent\evaluationcontext;

defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->libdir . '/gradelib.php');

/**
 * itemgraded subplugin class
 */
class itemgraded extends notificationconditionplugin {
    /**
     * @var string Subplugin name
     */
    public const NAME = 'itemgraded';

    /**
     * Grade item id stored next to the course-module id.
     *
     * The cmid key stays a course module id: restore and the parent observer look it up that way.
     */
    public const UI_GRADEITEM = 'gradeitemid';

    /**
     * Subplugin title
     *
     * @return \lang_string|string
     */
    public function get_title() {
        return get_string('conditiontext', 'notificationscondition_itemgraded');
    }

    /**
     *  Subplugins elements
     *
     * @return string[]
     */
    public function get_elements() {
        return ['[OOOP]', '[GGGG]', '[AAAA]'];
    }

    /** Evaluates this condition using the context variables or the system's state and the complementary flag.
     *
     * @param evaluationcontext $context |null collection of variables to evaluate the condition.
     *                                    If null the system's state is used.
     *
     * @return bool true if the condition is true, false otherwise.
     */
    public function evaluate(evaluationcontext $context): bool {
        $meetcondition = false;
        $gradeisachieved = false;
        $courseid = $context->get_courseid();
        $userid = $context->get_userid();
        $params = json_decode($context->get_params());
        $uservalue = $this->user_grade_value($params, $courseid, $userid);
        if ($uservalue !== null) {
            $gradeisachieved = notificationsagent::evaluate_expression(
                $params->{self::UI_OP},
                $uservalue,
                $params->{self::UI_GRADE}
            );
        }

        if ($gradeisachieved) {
            $meetcondition = true;
        }

        return $meetcondition;
    }

    /**
     * Whether the person the grade is about may see it, by core's rule for hidden grades.
     *
     * The grade of a hidden item, a hidden grade or one hidden until a later date counts as not graded
     * unless that person holds moodle/grade:viewhidden, as in core's user report. The rule's actions can
     * message that person whoever wrote the rule, so a rule must not reveal what the gradebook hides from them.
     *
     * @param object $item Item entry of grade_get_grades(), or the grade_item
     * @param object $grade The user's entry of that item, or their grade_grade
     * @param int $courseid Course id
     * @param int $userid User the grade is about
     * @return bool
     */
    private static function is_grade_visible_to(object $item, object $grade, int $courseid, int $userid): bool {
        // Core folds the item's hidden state into the grade's (grade_grade::is_hidden()), so the item test is a floor. The
        // grade itself keeps the date it is hidden until, which only is_hidden() compares with today.
        $hidden = $grade instanceof \grade_grade ? $grade->is_hidden() : !empty($item->hidden) || !empty($grade->hidden);
        if (!$hidden) {
            return true;
        }

        return has_capability('moodle/grade:viewhidden', \context_course::instance($courseid), $userid);
    }

    /**
     * Estimate next time when this condition will be true
     *
     * @param evaluationcontext $context
     *
     * @return int|null
     */
    public function estimate_next_time(evaluationcontext $context) {
        $estimate = null;

        $isachieved = $this->evaluate($context);

        if ($isachieved && !$context->is_complementary()) {
            // The event says when the student got the grade, and nothing else does: whoever schedules later keeps it.
            return ($context->get_observer() ? null : $this->get_moment($context)) ?: notificationsagent::now();
        }

        if (!$isachieved && $context->is_complementary()) {
            return notificationsagent::now();
        }

        // Nothing happens on the day a hidden grade is shown, so the grade that will meet the condition then names it.
        if (!$isachieved) {
            $until = (int) $this->get_met_grade(
                json_decode($context->get_params()),
                (int) $context->get_courseid(),
                (int) $context->get_userid()
            )?->get_hidden();
            $estimate = $until > notificationsagent::now() ? $until : null;
        }

        return $estimate;
    }

    /**
     * The user's grade that meets the condition, hidden or not.
     *
     * @param \stdClass $params Condition parameters
     * @param int $courseid Course id
     * @param int $userid User id
     * @return \grade_grade|null
     */
    private function get_met_grade(\stdClass $params, int $courseid, int $userid): ?\grade_grade {
        $itemid = (int) ($params->{self::UI_GRADEITEM} ?? 0)
            ?: $this->first_grade_item_id((int) ($params->{self::UI_ACTIVITY} ?? 0));
        $item = $itemid ? \grade_item::fetch(['id' => $itemid, 'courseid' => $courseid, 'itemtype' => 'mod']) : false;
        $grade = $item ? $item->get_grade($userid, false) : false;
        if (!$grade || $grade->finalgrade === null) {
            return null;
        }

        return notificationsagent::evaluate_expression($params->{self::UI_OP}, $grade->finalgrade, $params->{self::UI_GRADE})
            ? $grade : null;
    }

    /**
     * Get the UI elements for the subplugin.
     *
     * @param \MoodleQuickForm $mform The form to which the elements will be added.
     * @param int $courseid The course identifier.
     * @param string $type The type of the notification plugin.
     */
    public function get_ui($mform, $courseid, $type) {
        global $USER;

        $this->get_ui_title($mform, $type);

        $gradegroup[] = $mform->createElement(
            'select',
            $this->get_name_ui(self::UI_OP),
            [],
            self::OPERATORS
        );
        $gradegroup[] = $mform->createElement(
            'float',
            $this->get_name_ui(self::UI_GRADE),
            '',
            [
                        'class' => 'me-2', 'size' => '7',
                        'placeholder' => get_string('condition_grade', 'local_notificationsagent'),
                ]
        );
        $group = $mform->createElement(
            'group',
            $this->get_name_ui($this->get_subtype()),
            get_string('editrule_condition_grade', 'notificationscondition_itemgraded', ['typeelement' => '[GGGG]']),
            $gradegroup,
            null,
            false
        );
        $mform->insertElementBefore($group, 'new' . $type . '_group');

        $mform->addGroupRule(
            $this->get_name_ui($this->get_subtype()),
            get_string('editrule_required_error', 'local_notificationsagent'),
            'required'
        );

        // A save asks the same list for its writer ({@see self::actor_may_choose()}).
        $listactivities = array_column($this->activities_offered_to((int) $courseid, (int) $USER->id), 'name', 'gradeitemid');

        if ($this->rule->template == rule::TEMPLATE_TYPE) {
            $listactivities['0'] = 'AAAA';
        }

        \core_collator::asort($listactivities);

        $element = $mform->createElement(
            'select',
            $this->get_name_ui(self::UI_ACTIVITY),
            get_string(
                'editrule_condition_activity',
                'notificationscondition_itemgraded',
                ['typeelement' => '[AAAA]']
            ),
            $listactivities
        );

        $mform->insertElementBefore($element, 'new' . $type . '_group');
        $mform->addRule(
            $this->get_name_ui(self::UI_ACTIVITY),
            get_string('editrule_required_error', 'local_notificationsagent'),
            'required'
        );
    }

    /**
     * Sublugin capability
     *
     * @param \context $context
     *
     * @return bool
     */
    public function check_capability($context) {
        return has_capability('notificationscondition/itemgraded:itemgraded', $context);
    }

    /**
     * The grade items of a course the picker offers a user, keyed by grade item id.
     *
     * An item whose activity the user does not see is not offered, nor one the gradebook hides unless the user
     * holds moodle/grade:viewhidden. The picker lists these for the session's user, {@see self::actor_may_choose()}
     * for the user writing the condition.
     *
     * @param int $courseid Course id.
     * @param int $userid The user the picker is for.
     * @return array Entries keyed by grade item id, each with gradeitemid, cmid and name (format_string() applied).
     */
    private function activities_offered_to(int $courseid, int $userid): array {
        $offered = [];
        $modinfo = get_fast_modinfo($courseid, $userid);
        $canviewhidden = has_capability('moodle/grade:viewhidden', \context_course::instance($courseid), $userid);
        foreach ($this->mod_grade_items($courseid) as $item) {
            // A hidden item is listed only to somebody who may see hidden grades.
            if (!$canviewhidden && $item->is_hidden()) {
                continue;
            }
            $cm = $modinfo->instances[$item->itemmodule][$item->iteminstance] ?? null;
            if (!$cm || !$cm->uservisible) {
                continue;
            }
            $offered[(int) $item->id] = [
                'gradeitemid' => (int) $item->id,
                'cmid' => (int) $cm->id,
                'name' => format_string($item->get_name(true)),
            ];
        }

        return $offered;
    }

    /**
     * Whether the grade item this condition names is one the picker offers the user writing it.
     *
     * A condition stored before the grade item was recorded names its activity only: one of that activity's
     * offered items must exist. That the item belongs to the activity is {@see self::validation()}'s rule.
     *
     * @param int $courseid The rule's course.
     * @param int $userid The user writing the condition.
     * @return bool
     */
    public function actor_may_choose(int $courseid, int $userid): bool {
        $parameters = json_decode($this->get_parameters() ?? '', true);
        if (!is_array($parameters)) {
            return false;
        }
        $offered = $this->activities_offered_to($courseid, $userid);
        $gradeitemid = (int) ($parameters[self::UI_GRADEITEM] ?? 0);
        if ($gradeitemid) {
            return isset($offered[$gradeitemid]);
        }

        return in_array((int) ($parameters[self::UI_ACTIVITY] ?? 0), array_column($offered, 'cmid'), true);
    }

    /**
     * Convert parameters for the notification plugin.
     *
     * This method should take an identifier and parameters for a notification
     * and convert them into a format suitable for use by the plugin.
     *
     * @param mixed $params The parameters associated with the notification.
     *
     * @return mixed The converted parameters.
     */
    public function convert_parameters($params) {
        $params = (array) $params;
        $gradeitemid = (int) ($params[$this->get_name_ui(self::UI_ACTIVITY)] ?? 0);
        $op = self::OPERATORS[$params[$this->get_name_ui(self::UI_OP)]] ?? '';
        $grade = $params[$this->get_name_ui(self::UI_GRADE)] ?? 0;

        $cmid = 0;
        $item = $gradeitemid ? \grade_item::fetch(['id' => $gradeitemid, 'itemtype' => 'mod']) : false;
        if ($item) {
            $cm = get_coursemodule_from_instance($item->itemmodule, $item->iteminstance, $item->courseid);
            if ($cm) {
                $cmid = (int) $cm->id;
            }
        }

        $this->set_parameters(json_encode([
                self::UI_ACTIVITY => $cmid,
                self::UI_GRADEITEM => $gradeitemid,
                self::UI_OP => (string) $op,
                self::UI_GRADE => (float) $grade,
        ]));
        $this->set_cmid($cmid);
        return $this->get_parameters();
    }

    /**
     * Process and replace markups in the supplied content.
     *
     * This function should handle any markup logic specific to a notification plugin,
     * such as replacing placeholders with dynamic data, formatting content, etc.
     *
     * @param array $content The content to be processed, passed by reference.
     * @param int $courseid The ID of the course related to the content.
     * @param mixed $options Additional options if any, null by default.
     *
     * @return void Processed content with markups handled.
     */
    public function process_markups(&$content, $courseid, $options = null) {
        $jsonparams = json_decode($this->get_parameters());

        $activityname = '[AAAA]';
        if (!empty($jsonparams->{self::UI_GRADEITEM})) {
            $item = \grade_item::fetch(['id' => (int) $jsonparams->{self::UI_GRADEITEM}, 'courseid' => $courseid]);
            if ($item) {
                $activityname = $item->get_name(true);
            }
        } else if (!empty($jsonparams->{self::UI_ACTIVITY})) {
            $fastmodinfo = get_fast_modinfo($courseid);
            $cmid = $jsonparams->{self::UI_ACTIVITY};
            $activityname = isset($fastmodinfo->cms[$cmid]) ? $fastmodinfo->cms[$cmid]->name : $activityname;
        }

        $paramstoreplace = [$jsonparams->{self::UI_OP}, $jsonparams->{self::UI_GRADE}, $activityname];
        $humanvalue = str_replace($this->get_elements(), $paramstoreplace, $this->get_title());

        $content[] = $humanvalue;
    }

    /**
     * Whether a subluplugin is generic
     *
     * @return bool
     */
    public function is_generic() {
        return false;
    }

    /**
     * Validate the stored grade item as well as the course module.
     *
     * @param int $courseid Course id
     * @param array|null $array Form errors, or null outside the form
     * @param bool $onlyverifysiteid Only check the site id
     * @return bool|string
     */
    public function validation($courseid, &$array = null, $onlyverifysiteid = false) {
        $validation = parent::validation($courseid, $array, $onlyverifysiteid);
        if ($validation === 'break' || $onlyverifysiteid) {
            return $validation === 'break' ? true : $validation;
        }
        if (is_null($array) && !$validation) {
            return $validation;
        }

        $data = json_decode($this->get_parameters() ?? '', true);
        $gradeitemid = $data[self::UI_GRADEITEM] ?? 0;
        if (empty($gradeitemid)) {
            return $validation;
        }

        // A restored value reaches the query below: it must read as an id.
        $isid = is_int($gradeitemid) || (is_string($gradeitemid) && ctype_digit($gradeitemid));
        $item = $isid ? \grade_item::fetch(['id' => (int) $gradeitemid, 'courseid' => $courseid, 'itemtype' => 'mod']) : false;
        // The grade item must be one of the activity the condition names: the observers find it by that activity.
        if (!$item || empty($data[self::UI_ACTIVITY]) || self::item_cmid($item) !== (int) $data[self::UI_ACTIVITY]) {
            if (is_array($array)) {
                $array[$this->get_name_ui(self::UI_ACTIVITY)] = get_string(
                    'validation_gradeitem',
                    'notificationscondition_itemgraded'
                );
            }
            return false;
        }

        return $validation;
    }

    /**
     * Select the grade item in the form. Legacy rows only stored the course module id.
     *
     * @return array
     */
    public function load_dataform() {
        $data = parent::load_dataform();
        $params = json_decode($this->get_parameters() ?? '');
        if (empty($params)) {
            return $data;
        }

        $gradeitemid = $params->{self::UI_GRADEITEM} ?? 0;
        if (empty($gradeitemid) && !empty($params->{self::UI_ACTIVITY})) {
            $gradeitemid = $this->first_grade_item_id((int) $params->{self::UI_ACTIVITY});
        }
        if (!empty($gradeitemid)) {
            $data[$this->get_name_ui(self::UI_ACTIVITY)] = $gradeitemid;
        }
        return $data;
    }

    /**
     * Remap the grade item id after the parent has remapped the course module.
     *
     * @param string $restoreid Restore identifier
     * @param int $courseid Course identifier
     * @param \base_logger $logger Logger
     * @return bool|void
     */
    public function update_after_restore($restoreid, $courseid, \base_logger $logger) {
        global $DB;

        $params = json_decode($this->get_parameters());
        $oldgradeitemid = (int) ($params->{self::UI_GRADEITEM} ?? 0);
        $result = parent::update_after_restore($restoreid, $courseid, $logger);
        if (empty($oldgradeitemid)) {
            return $result;
        }

        $rec = \restore_dbops::get_backup_ids_record($restoreid, 'grade_item', $oldgradeitemid);
        if (!$rec || !$rec->newitemid || (int) $rec->newitemid === (int) $oldgradeitemid) {
            return $result;
        }

        $record = $DB->get_record('notificationsagent_condition', ['id' => $this->get_id()], '*', MUST_EXIST);
        $newparameters = json_decode($record->parameters);
        $newparameters->{self::UI_GRADEITEM} = (int) $rec->newitemid;
        $record->parameters = json_encode($newparameters);
        $DB->update_record('notificationsagent_condition', $record);
        notificationsagent::invalidate_conditions_cache();
        return $result;
    }

    /**
     * Grade value used by the condition.
     *
     * A stored grade item id selects that item. Older rows only have a course module id
     * and keep the previous behaviour: the first grade item of the module.
     *
     * @param \stdClass $params Condition parameters
     * @param int $courseid Course id
     * @param int $userid User id
     * @return float|null
     */
    private function user_grade_value($params, $courseid, $userid): ?float {
        if (!empty($params->{self::UI_GRADEITEM})) {
            $item = \grade_item::fetch([
                'id' => (int) $params->{self::UI_GRADEITEM},
                'courseid' => $courseid,
                'itemtype' => 'mod',
            ]);
            if (!$item) {
                return null;
            }
            $grade = $item->get_grade($userid, false);
            if (!$grade || $grade->finalgrade === null || !self::is_grade_visible_to($item, $grade, $courseid, $userid)) {
                return null;
            }
            return (float) $grade->finalgrade;
        }

        try {
            $cm = get_coursemodule_from_id('', $params->{self::UI_ACTIVITY}, 0, false, MUST_EXIST);
            $usergrade = grade_get_grades($courseid, 'mod', $cm->modname, $cm->instance, $userid);
        } catch (\coding_exception $e) {
            debugging($e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }

        if (
            !isset($usergrade->items[0]->grades[$userid]->grade)
            || !self::is_grade_visible_to($usergrade->items[0], $usergrade->items[0]->grades[$userid], $courseid, $userid)
        ) {
            return null;
        }
        return (float) $usergrade->items[0]->grades[$userid]->grade;
    }

    /**
     * Module grade items of a course that still have a course module.
     *
     * @param int $courseid Course id
     * @return \grade_item[]
     */
    private function mod_grade_items($courseid): array {
        $items = \grade_item::fetch_all(['courseid' => $courseid, 'itemtype' => 'mod']);
        if (!$items) {
            return [];
        }

        $available = [];
        foreach ($items as $item) {
            if (!empty($item->outcomeid)) {
                continue;
            }
            $cm = get_coursemodule_from_instance($item->itemmodule, $item->iteminstance, $courseid);
            if ($cm) {
                $available[] = $item;
            }
        }
        return $available;
    }

    /**
     * The course module a module grade item belongs to.
     *
     * @param \grade_item $item Grade item of type mod
     * @return int Course module id, 0 when the module is gone
     */
    private static function item_cmid(\grade_item $item): int {
        $cm = get_coursemodule_from_instance($item->itemmodule, $item->iteminstance, $item->courseid);
        return $cm ? (int) $cm->id : 0;
    }

    /**
     * First grade item of a course module, matching the legacy evaluation.
     *
     * @param int $cmid Course module id
     * @return int
     */
    private function first_grade_item_id(int $cmid): int {
        $cm = get_coursemodule_from_id('', $cmid);
        if (!$cm) {
            return 0;
        }
        $items = \grade_item::fetch_all([
            'courseid' => $cm->course,
            'itemtype' => 'mod',
            'itemmodule' => $cm->modname,
            'iteminstance' => $cm->instance,
        ]);
        if (!$items) {
            return 0;
        }
        foreach ($items as $item) {
            if (empty($item->outcomeid)) {
                return (int) $item->id;
            }
        }
        return 0;
    }

    /**
     * What the condition has to tell ({@see self::get_moment()})
     *
     * @return string
     */
    public function tells(): string {
        return self::TELLS_FACT;
    }

    /**
     * When the student got the grade, or will see it
     *
     * The gradebook keeps when it was given: the grades of a blind-marked assignment are given long before it has them.
     *
     * @param evaluationcontext $context Context with the course, the user and the parameters set
     *
     * @return int|null
     */
    public function get_moment(evaluationcontext $context): ?int {
        $grade = $this->get_met_grade(
            json_decode($context->get_params()),
            (int) $context->get_courseid(),
            (int) $context->get_userid()
        );

        return $grade
            ? max((int) ($grade->timemodified ?? 0), (int) $grade->get_hidden(), $this->get_recorded($context, true))
            : null;
    }
}
