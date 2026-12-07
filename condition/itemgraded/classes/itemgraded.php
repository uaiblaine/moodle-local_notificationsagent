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

        try {
            $cm = get_coursemodule_from_id('', $params->{self::UI_ACTIVITY}, 0, false, MUST_EXIST);

            $usergrade = grade_get_grades($courseid, 'mod', $cm->modname, $cm->instance, $userid);
        } catch (\coding_exception $e) {
            debugging($e->getMessage(), DEBUG_DEVELOPER);
            return false;
        }

        if (
            isset($usergrade->items[0]->grades[$userid]->grade)
            && self::is_grade_visible_to($usergrade->items[0], $usergrade->items[0]->grades[$userid], $courseid, $userid)
        ) {
            $gradeisachieved = notificationsagent::evaluate_expression(
                $params->{self::UI_OP},
                $usergrade->items[0]->grades[$userid]->grade,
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
     * @param \stdClass $item Item entry of grade_get_grades()
     * @param \stdClass $grade The user's entry of that item
     * @param int $courseid Course id
     * @param int $userid User the grade is about
     * @return bool
     */
    private static function is_grade_visible_to(\stdClass $item, \stdClass $grade, int $courseid, int $userid): bool {
        // Core folds the item's hidden state into the grade's (grade_grade::is_hidden()), so the item test is a floor.
        if (empty($item->hidden) && empty($grade->hidden)) {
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
            return notificationsagent::now();
        }

        if (!$isachieved && $context->is_complementary()) {
            return notificationsagent::now();
        }

        return $estimate;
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
        $listactivities = self::activities_offered_to((int) $courseid, (int) $USER->id);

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
     * The graded activities of a course the picker offers a user, names keyed by course module id.
     *
     * An activity the user does not see is not offered, nor one whose grade item the gradebook hides unless the user
     * holds moodle/grade:viewhidden. The picker lists these for the session's user, {@see self::actor_may_choose()}
     * for the user writing the condition.
     *
     * @param int $courseid Course id.
     * @param int $userid The user the picker is for.
     * @return string[] Activity names keyed by course module id.
     */
    private static function activities_offered_to(int $courseid, int $userid): array {
        $offered = [];
        $items = \grade_item::fetch_all(['courseid' => $courseid, 'itemtype' => 'mod']);
        $items = $items ? $items : [];
        $modinfo = get_fast_modinfo($courseid, $userid);
        $canviewhidden = has_capability('moodle/grade:viewhidden', \context_course::instance($courseid), $userid);
        foreach ($items as $item) {
            // A hidden item is listed only to somebody who may see hidden grades.
            if (!$canviewhidden && $item->is_hidden()) {
                continue;
            }
            $cm = get_coursemodule_from_instance(
                $item->itemmodule,
                $item->iteminstance,
                $courseid
            );
            // A grade item can outlive its module (a deletion in progress, a broken course): nothing to pick.
            if (!$cm || !isset($modinfo->cms[$cm->id]) || !$modinfo->cms[$cm->id]->uservisible) {
                continue;
            }
            $offered[$cm->id] = format_string($item->get_name(true));
        }

        return $offered;
    }

    /**
     * Whether the activity this condition names is one the picker offers the user writing it.
     *
     * @param int $courseid The rule's course.
     * @param int $userid The user writing the condition.
     * @return bool
     */
    public function actor_may_choose(int $courseid, int $userid): bool {
        $parameters = json_decode($this->get_parameters() ?? '', true);
        $cmid = is_array($parameters) ? (int) ($parameters[self::UI_ACTIVITY] ?? 0) : 0;

        return isset(self::activities_offered_to($courseid, $userid)[$cmid]);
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
        $activity = $params[$this->get_name_ui(self::UI_ACTIVITY)] ?? 0;
        $op = self::OPERATORS[$params[$this->get_name_ui(self::UI_OP)]] ?? '';
        $grade = $params[$this->get_name_ui(self::UI_GRADE)] ?? 0;
        $this->set_parameters(json_encode([
                self::UI_ACTIVITY => (int) $activity,
                self::UI_OP => (string) $op,
                self::UI_GRADE => (float) $grade,
        ]));
        $this->set_cmid((int) $activity);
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
        $cmid = $jsonparams->{self::UI_ACTIVITY};
        $fastmodinfo = get_fast_modinfo($courseid);
        $activityname = isset($fastmodinfo->cms[$cmid]) ? $fastmodinfo->cms[$cmid]->name : $activityname;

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
}
