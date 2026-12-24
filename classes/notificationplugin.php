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

use local_notificationsagent\form\editrule_form;
use moodle_exception;

/**
 * Abstract class for defining notification plugins.
 *
 * This class provides the necessary structure and methods that all notification plugin
 * subclasses should implement to work within the notification agent system.
 */
abstract class notificationplugin {
    /**
     * Type of the notification plugin condition.
     */
    public const TYPE_CONDITION = 'condition';

    /**
     * Type of the notification plugin exception.
     */
    public const TYPE_EXCEPTION = 'exception';

    /**
     * Type of the notification plugin action.
     */
    public const TYPE_ACTION = 'action';

    /**
     * Complementary type representing a condition.
     */
    public const COMPLEMENTARY_CONDITION = 0;

    /**
     * Complementary type representing an exception.
     */
    public const COMPLEMENTARY_EXCEPTION = 1;

    /**
     * User interface constant for activity ID.
     */
    public const UI_ACTIVITY = 'cmid';

    /**
     * User interface constants for jsons.
     */
    public const UI_TITLE = 'title';
    /**
     * User interface constants for jsons.
     */
    public const UI_MESSAGE = 'message';
    /**
     * User interface constants for jsons.
     */
    public const UI_MESSAGE_FORMAT = 'format';
    /**
     * User interface constants for jsons.
     */
    public const UI_MESSAGE_ITEMID = 'itemid';

    /**
     * User interface constant for time.
     */
    public const UI_TIME = 'time';

    /**
     * User interface constant for days.
     */
    public const UI_DAYS = 'days';

    /**
     * User interface constant for hours.
     */
    public const UI_HOURS = 'hours';

    /**
     * User interface constant for minutes.
     */
    public const UI_MINUTES = 'minutes';

    /**
     * User interface constant for user.
     */
    public const UI_USER = 'user';

    /**
     * User interface constant for grade.
     */
    public const UI_GRADE = 'grade';

    /**
     * User interface constant for operator.
     */
    public const UI_OP = 'op';

    /**
     * Default value for days in UI.
     */
    public const UI_DAYS_DEFAULT_VALUE = 0;

    /**
     * Default value for hours in UI.
     */
    public const UI_HOURS_DEFAULT_VALUE = 0;

    /**
     * Default value for minutes in UI.
     */
    public const UI_MINUTES_DEFAULT_VALUE = 0;

    /**
     * Configuration status disabled.
     */
    const CONFIG_DISABLED = 'disabled';

    /**
     * Configuration status enabled.
     */
    const CONFIG_ENABLED = 'enabled';

    /**
     * Conditional operators.
     */
    const OPERATORS
            = [
                    0 => '>',
                    1 => '>=',
                    2 => '=',
                    3 => '<',
                    4 => '<=',
            ];

    /**
     * @var $id int the id of the subplugin instance
     */
    public $id;
    /**
     * The rule ID associated with this plugin instance.
     *
     * @var int
     */
    private $ruleid;
    /**
     * @var stdClass $rule object
     */
    public $rule;
    /**
     * The name of the plugin.
     *
     * @var string
     */
    private $pluginname;

    /**
     * The parameters for the plugin.
     *
     * @var array
     */
    private $parameters;

    /**
     * The type of the plugin.
     *
     * @var string
     */
    private $type;

    /**
     * Whether the last save changed what the rule asks ({@see self::has_changed()}).
     *
     * @var bool
     */
    private $changed = false;

    /**
     * The course module the last {@see self::validation()} found the element naming, or null.
     *
     * @var int|null
     */
    private $validatedcmid = null;

    /**
     * The title element {@see self::get_ui_title()} put in the rule form, rewritten by {@see self::finish_ui()}.
     *
     * @var \HTML_QuickForm_html|null
     */
    private $uititle = null;

    /**
     * The type {@see self::get_ui_title()} rendered the title for: condition, exception or action.
     *
     * @var string
     */
    private $uititletype = '';

    /**
     * A blank of a subplugin title, such as [AAAA] or [TTTT]: the key process_markups() replaces with a value.
     */
    public const TITLE_MARKER_PATTERN = '/\[[A-Z]{1,8}\]/';

    /**
     * Constructor for the class.
     *
     * @param int|\stdClass $ruleorid object from DB table 'notificationsagent_rule' or just a rule id
     * @param mixed $id If is numeric => value is already in DB
     *
     */
    public function __construct($ruleorid, $id = null) {
        global $DB;

        if (is_object($ruleorid)) {
            $rule = $ruleorid;
        } else {
            $rule = $DB->get_record('notificationsagent_rule', ['id' => $ruleorid]);
        }
        $this->rule = $rule;
        $this->set_id($id);
    }

    /**
     * Get name for user interface.
     *
     * @param string $name UI name
     *
     * @return string
     */
    protected function get_name_ui($name) {
        return $this->get_id() . '_' . get_called_class()::NAME . '_' . $name;
    }

    /**
     * Gets the type of the notification plugin.
     *
     * @return string The type of the plugin.
     */
    abstract public function get_type();

    /**
     * Gets the title of the notification plugin.
     *
     * @return string The title of the plugin.
     */
    abstract public function get_title();

    /**
     * Gets the elements of the notification plugin configuration.
     *
     * @return array An array of elements for the plugin configuration.
     */
    abstract public function get_elements();

    /** Returns subtype string for building classnames.
     *
     * @return string subplugin type. "messageagent"
     */
    public function get_subtype() {
        return get_called_class()::NAME;
    }

    /**
     * Retrieve the description of the entity.
     *
     * @return array
     */
    public function get_description() {
        return [
                'title' => $this->get_title(),
                'name' => $this->get_subtype(),
        ];
    }

    /**
     * Generates the UI title element for the form and inserts it before a specified group.
     *
     * @param \MoodleQuickForm $mform The form to which the title element will be added.
     * @param string $type The type of the notification plugin, used to build the class attribute.
     */
    protected function get_ui_title($mform, $type) {
        $this->uititle = $mform->createElement('html', $this->render_ui_title($type, []));
        $this->uititletype = $type;
        $mform->insertElementBefore($this->uititle, 'new' . $type . '_group');
    }

    /**
     * Render the title of the subplugin in the rule form, each marker shown as a blank named after its field.
     *
     * @param string $type The type of the notification plugin, used to build the class attribute.
     * @param array $blanks Keyed by marker: 'label', the name of the field that fills it, and 'fields', the names of
     *     the inputs whose values the page shows in the blank. A marker without an entry shows a plain blank.
     * @return string HTML
     */
    private function render_ui_title(string $type, array $blanks): string {
        global $OUTPUT;

        $parts = [];
        // The text before each marker, then the text after the last one.
        $pieces = preg_split(self::TITLE_MARKER_PATTERN, $this->get_title());
        preg_match_all(self::TITLE_MARKER_PATTERN, $this->get_title(), $markers);
        foreach ($pieces as $index => $text) {
            if ($text !== '') {
                $parts[] = ['text' => $text];
            }
            if (isset($markers[0][$index])) {
                $marker = $markers[0][$index];
                $parts[] = [
                    'blank' => true,
                    'label' => $blanks[$marker]['label'] ?? get_string('editrule_blank', 'local_notificationsagent'),
                    'fields' => implode(' ', $blanks[$marker]['fields'] ?? []),
                ];
            }
        }

        return $OUTPUT->render_from_template('local_notificationsagent/editrule/subplugin_title', [
            'id' => $this->get_id(),
            'type' => $type,
            'parts' => $parts,
        ]);
    }

    /**
     * Name the blanks of the title after the fields that fill them, and take the markers out of the field labels.
     *
     * A field tells which blank it fills by carrying the blank's marker in its label ("Activity [AAAA]:"). That
     * label is the only place that knows the pairing, and the same marker means different things in different
     * subplugins ([TTTT] is a time in a condition and a title in an action), so the pairing is read here, after
     * {@see self::get_ui()} built the fields, rather than kept in a list beside the strings. Each blank also carries
     * the names of its inputs, for the page to show the chosen values in it (local_notificationsagent/title_preview).
     *
     * @param \MoodleQuickForm $mform The form get_ui() filled.
     */
    public function finish_ui(\MoodleQuickForm $mform): void {
        $prefix = $this->get_name_ui('');
        $blanks = [];
        foreach ($mform->_elements as $element) {
            $name = (string) $element->getName();
            $label = $element->getLabel();
            if (strpos($name, $prefix) !== 0 || !is_string($label)) {
                continue;
            }
            if (!preg_match(self::TITLE_MARKER_PATTERN, $label, $match)) {
                continue;
            }
            $clean = self::strip_title_markers($label);
            $element->setLabel($clean);
            $blankname = rtrim($clean, ' :');
            if ($blankname !== '' && !isset($blanks[$match[0]])) {
                $blanks[$match[0]] = ['label' => $blankname, 'fields' => self::preview_field_names($element)];
            }
        }

        if ($this->uititle !== null) {
            $this->uititle->setText($this->render_ui_title($this->uititletype, $blanks));
        }
    }

    /**
     * The names of the inputs whose values a blank of the title can show.
     *
     * An editor is left out: its text lives in the editor's own frame until the form is posted, and a message does
     * not fit in a heading.
     *
     * @param \HTML_QuickForm_element $element The field a blank names, or a group of them.
     * @return string[] Input names.
     */
    private static function preview_field_names(\HTML_QuickForm_element $element): array {
        $members = $element->getType() === 'group' ? $element->getElements() : [$element];
        $names = [];
        foreach ($members as $member) {
            if (in_array($member->getType(), ['select', 'autocomplete', 'text', 'float'], true)) {
                $names[] = (string) $member->getName();
            }
        }
        return $names;
    }

    /**
     * Take the markers out of a field label.
     *
     * @param string $label Label such as "Activity [AAAA]:".
     * @return string The label without them, such as "Activity:".
     */
    public static function strip_title_markers(string $label): string {
        $label = preg_replace(self::TITLE_MARKER_PATTERN, '', $label);
        $label = preg_replace('/\s+(?=[:.,]|$)/u', '', $label);
        return trim(preg_replace('/\s{2,}/u', ' ', $label));
    }

    /**
     * Show the markers of a title as blanks, for the list a subplugin is picked from.
     *
     * @param string $title Title such as "[TTTT] has passed since the beginning of the activity [AAAA]."
     * @return string The title with a blank for each marker.
     */
    public static function blank_title_markers(string $title): string {
        return trim(preg_replace(self::TITLE_MARKER_PATTERN, get_string('editrule_blank', 'local_notificationsagent'), $title));
    }

    /**
     * Builds select elements for date selection in the form.
     *
     * @param \MoodleQuickForm $mform The form to which the date elements will be added.
     * @param string $type The type of the notification plugin, used to determine condition or action.
     */
    protected function get_ui_select_date($mform, $type) {
        $conditionoraction = ($type == self::TYPE_ACTION ? self::TYPE_ACTION : self::TYPE_CONDITION);

        // Days.
        $timegroup[] = $mform->createElement(
            'static',
            'labeldays',
            '',
            get_string('condition_days', 'local_notificationsagent')
        );
        $timegroup[] = $mform->createElement(
            'float',
            $this->get_name_ui(self::UI_DAYS),
            get_string('condition_days', 'local_notificationsagent'),
            [
                        'class' => 'me-2', 'size' => '7', 'maxlength' => '3',
                        'placeholder' => get_string('condition_days', 'local_notificationsagent'),
                        'oninput' => 'this.value = this.value.replace(/[^0-9]/g, "").replace(/(\..*)\./g, "$1")',
                ]
        );

        // Hours.
        $timegroup[] = $mform->createElement(
            'static',
            'labelhours',
            '',
            get_string('condition_hours', 'local_notificationsagent'),
        );
        $timegroup[] = $mform->createElement(
            'float',
            $this->get_name_ui(self::UI_HOURS),
            '',
            [
                        'class' => 'me-2', 'size' => '7', 'maxlength' => '3',
                        'placeholder' => get_string('condition_hours', 'local_notificationsagent'),
                        'oninput' => 'this.value = this.value.replace(/[^0-9]/g, "").replace(/(\..*)\./g, "$1")',
                ]
        );

        // Minutes.
        $timegroup[] = $mform->createElement(
            'static',
            'labelminutes',
            '',
            get_string('condition_minutes', 'local_notificationsagent'),
        );
        $timegroup[] = $mform->createElement(
            'float',
            $this->get_name_ui(self::UI_MINUTES),
            '',
            [
                        'class' => 'me-2', 'size' => '7', 'maxlength' => '2',
                        'placeholder' => get_string('condition_minutes', 'local_notificationsagent'),
                        'oninput' => 'this.value = this.value.replace(/[^0-9]/g, "").replace(/(\..*)\./g, "$1")',
                ]
        );

        // GroupTime.
        $group = $mform->createElement(
            'group',
            $this->get_name_ui($this->get_subtype()),
            get_string(
                'editrule_condition_element_time',
                'notifications' . $conditionoraction . '_' . get_called_class()::NAME,
                ['typeelement' => '[TTTT]']
            ),
            $timegroup,
            null,
            false
        );

        $mform->insertElementBefore($group, 'new' . $type . '_group');
    }

    /**
     * Convert select date value to unix
     *
     * @param array $params The parameters of the form
     *
     * @return array
     */
    protected function select_date_to_unix($params) {
        $timevalues = [
                'days' => !empty($params[$this->get_name_ui(self::UI_DAYS)]) ? $params[$this->get_name_ui(self::UI_DAYS)] : 0,
                'hours' => !empty($params[$this->get_name_ui(self::UI_HOURS)]) ? $params[$this->get_name_ui(self::UI_HOURS)] : 0,
                'minutes' => !empty($params[$this->get_name_ui(self::UI_MINUTES)]) ? $params[$this->get_name_ui(self::UI_MINUTES)] :
                        0,
        ];
        return ($timevalues['days'] * 24 * 60 * 60) + ($timevalues['hours'] * 60 * 60)
                + ($timevalues['minutes'] * 60);
    }

    /**
     * Set the default select date values for the given ID.
     *
     * @return array
     */
    protected function set_default_select_date() {
        $params[$this->get_name_ui(self::UI_DAYS)] = self::UI_DAYS_DEFAULT_VALUE;
        $params[$this->get_name_ui(self::UI_HOURS)] = self::UI_HOURS_DEFAULT_VALUE;
        $params[$this->get_name_ui(self::UI_MINUTES)] = self::UI_MINUTES_DEFAULT_VALUE;
        return $params;
    }

    /**
     * Set the UI for the given array by adding the plugin name and subtype.
     *
     * @param array $array The array to be modified by reference
     */
    public function set_ui(&$array) {
        $array[$this->get_id()] = [
                "pluginname" => $this->get_subtype(),
                "action" => editrule_form::FORM_JSON_ACTION_UPDATE,
        ];
    }

    /**
     * Validation subplugin
     * If this method overrides, call to parent::validation
     *
     * @param int $courseid Course id
     * @param array $array The array to be modified by reference. If is null, validation is not being called from the form
     *                                  and return directly
     * @param bool $onlyverifysiteid Default false. If true, only SITEID is verified
     *
     * @return bool
     */
    public function validation($courseid, &$array = null, $onlyverifysiteid = false) {
        $validation = true;
        $this->validatedcmid = null;
        if ($courseid == SITEID) {
            return 'break';
        }

        if ($onlyverifysiteid) {
            return $validation;
        }

        // All parameters.
        $data = json_decode($this->get_parameters() ?? '', true);

        // Check cmid exists.
        if ($cmid = $this->get_activity_cmid($data, $courseid) ?? null) {
            $fastmodinfo = get_fast_modinfo($courseid);
            if (!$validation = isset($fastmodinfo->cms[$cmid]) ? true : false) {
                if (is_null($array)) {
                    return $validation;
                }
                $array[$this->get_name_ui(self::UI_ACTIVITY)] = get_string(
                    'validation_editrule_form_supported_cm',
                    'notificationscondition_activityend'
                );
            }
            if ($validation) {
                $this->validatedcmid = (int) $cmid;
            }
        }

        return $validation;
    }

    /**
     * The course module the last validation checked as the element's activity, or null when it checked none.
     *
     * Validation runs in the cron and the observers too, with nobody's view of the course in play, so it asks
     * only that the module exists; a door that writes the element as a user asks, with this id, whether that
     * user sees it ({@see rule::require_elements_allowed()}). A subplugin whose id names a group or an event
     * skips the module check, and so returns null here.
     *
     * @return int|null
     */
    public function get_validated_cmid(): ?int {
        return $this->validatedcmid;
    }

    /**
     * Whether a user may write this element's stored choice in a course, as its picker offers choices to that user.
     *
     * {@see self::validation()} runs in the cron and the observers too, with nobody's view of the course in play, so
     * it asks only that the choice belongs to the course; a door that writes the element as a user (a save, a resume,
     * a restore, {@see rule::element_valid()}) asks this too. A subplugin whose picker lists a subset of the course
     * to its user overrides it, through the one helper its picker calls, so the two cannot drift.
     *
     * @param int $courseid The rule's course, never the site course.
     * @param int $userid The user writing the element, who may not be the session's user.
     * @return bool
     */
    public function actor_may_choose(int $courseid, int $userid): bool {
        return true;
    }

    /**
     * The groups of a course the group pickers offer a user, keyed by id, each with its id and name.
     *
     * Somebody who sees every group (moodle/site:accessallgroups) or manages the course's rules is offered every
     * group, anybody else their own groups; both through core's group visibility for that user. This mirrors
     * groups_get_all_groups() in lib/grouplib.php, which applies that visibility for the session's user only:
     * without moodle/course:viewhiddengroups a group is listed when its visibility is "all", or "members" or "own"
     * with the user a member. The pickers list these for the session's user, {@see self::chosen_group_offered_to()}
     * for the user writing the element.
     *
     * @param int $courseid Course id.
     * @param int $userid The user the picker is for.
     * @return \stdClass[] Groups with id and name, keyed by id.
     */
    protected static function groups_offered_to(int $courseid, int $userid): array {
        global $DB;

        $context = \context_course::instance($courseid);
        $seeall = has_capability('moodle/site:accessallgroups', $context, $userid)
            || has_capability('local/notificationsagent:managecourserule', $context, $userid);
        $viewhidden = has_capability('moodle/course:viewhiddengroups', $context, $userid);
        $sql = "SELECT g.id, g.name, g.visibility, gm.id AS membershipid
                  FROM {groups} g
             LEFT JOIN {groups_members} gm ON gm.groupid = g.id AND gm.userid = :userid
                 WHERE g.courseid = :courseid";
        $offered = [];
        foreach ($DB->get_records_sql($sql, ['userid' => $userid, 'courseid' => $courseid]) as $group) {
            $member = $group->membershipid !== null;
            $visible = (int) $group->visibility === GROUPS_VISIBILITY_ALL
                || ($member && in_array((int) $group->visibility, [GROUPS_VISIBILITY_MEMBERS, GROUPS_VISIBILITY_OWN], true));
            if ((!$seeall && !$member) || (!$viewhidden && !$visible)) {
                continue;
            }
            $offered[(int) $group->id] = (object) ['id' => (int) $group->id, 'name' => $group->name];
        }

        return $offered;
    }

    /**
     * Whether the group this element names is one {@see self::groups_offered_to()} offers a user.
     *
     * @param int $courseid Course id.
     * @param int $userid The user writing the element.
     * @return bool
     */
    protected function chosen_group_offered_to(int $courseid, int $userid): bool {
        $parameters = json_decode($this->get_parameters() ?? '', true);
        $groupid = is_array($parameters) ? (int) ($parameters[self::UI_ACTIVITY] ?? 0) : 0;

        return isset(self::groups_offered_to($courseid, $userid)[$groupid]);
    }

    /**
     * Get the activity id.
     *
     * @param array $data Data parameters.
     * @param int $courseid The course identifier.
     *
     * @return int $cmid The course module identifier.
     */
    public function get_activity_cmid($data, $courseid) {
        return ((object)$data)->{self::UI_ACTIVITY} ?? null;
    }

    /**
     * Whether the element names an activity that is not one of the course's.
     *
     * A rule assigned to several courses, or to a category, names an activity of one of them.
     *
     * @param int $courseid Course id
     * @return bool False for an element that names no activity
     */
    public function names_activity_of_another_course(int $courseid): bool {
        global $DB;

        $cmid = (int) ($this->get_activity_cmid(json_decode($this->get_parameters() ?? '', true), $courseid) ?? 0);

        return $cmid > 0 && !$DB->record_exists('course_modules', ['id' => $cmid, 'course' => $courseid]);
    }

    /**
     * Whether the last save inserted or deleted the element, or gave it other parameters.
     *
     * @return bool
     */
    public function has_changed(): bool {
        return $this->changed;
    }

    /**
     * Save data (insert/update/delete)
     *
     * An update or a delete writes only a row of the rule being saved: the element's id comes from
     * the post or from another rule (a clone carries its source's ids), so a row of another rule is
     * refused before anything is written.
     *
     * @param string $action
     * @param \stdClass $dataplugin
     *
     * @return bool
     * @throws moodle_exception
     */
    protected function insert_update_delete($action, &$dataplugin) {
        global $DB;

        $id = $this->get_id();
        $table = $this->get_type() == self::TYPE_ACTION ? 'notificationsagent_action' : 'notificationsagent_condition';
        if (
            ($action == editrule_form::FORM_JSON_ACTION_UPDATE || $action == editrule_form::FORM_JSON_ACTION_DELETE)
            && (empty($id) || !$DB->record_exists($table, ['id' => $id, 'ruleid' => (int) $dataplugin->ruleid]))
        ) {
            throw new moodle_exception('invalidruleelement', 'local_notificationsagent');
        }
        // Insert plugin.
        if ($action == editrule_form::FORM_JSON_ACTION_INSERT) {
            if (!$dataplugin->id = $DB->insert_record($table, $dataplugin)) {
                throw new moodle_exception('errorinserting', 'notificationplugin');
            }
            $this->set_id($dataplugin->id);
            $this->changed = true;
            return true;

            // Update plugin.
        } else if ($action == editrule_form::FORM_JSON_ACTION_UPDATE) {
            $dataplugin->id = $id;
            $stored = $DB->get_field($table, 'parameters', ['id' => $id]);
            if (!$DB->update_record($table, $dataplugin)) {
                throw new moodle_exception('errorupdating', 'notificationplugin');
            }
            // The dates worked out from the old parameters, and the events recorded for them, say nothing about the new ones.
            $this->changed = $stored !== $dataplugin->parameters;
            if ($this->get_type() != self::TYPE_ACTION && $this->changed) {
                $DB->delete_records('notificationsagent_cache', ['conditionid' => $id]);
            }
            return true;

            // Delete plugin.
        } else if ($action == editrule_form::FORM_JSON_ACTION_DELETE) {
            if (!$DB->delete_records($table, ['id' => $id])) {
                throw new moodle_exception('errordeleting', 'notificationplugin');
            }
            $this->changed = true;

            if ($this->get_type() != self::TYPE_ACTION) {
                if (!$DB->delete_records('notificationsagent_cache', ['conditionid' => $id])) {
                    throw new moodle_exception('errordeletingcache', 'notificationplugin');
                }
            }

            rule::reset_isgeneric_cache((int) $this->rule->id);

            return false; // If delete, do not call to estimate_next_time method.
        } else {
            throw new moodle_exception('errorinsertupdatedelete', 'notificationplugin');
        }
    }

    /**
     * Process and replace markups in the supplied content.
     *
     * This function should handle any markup logic specific to a notification plugin,
     * such as replacing placeholders with dynamic data, formatting content, etc.
     *
     * @param string $content The content to be processed, passed by reference.
     * @param int $courseid The ID of the course related to the content.
     * @param mixed $options Additional options if any, null by default.
     *
     * @return void Processed content with markups handled.
     */
    abstract public function process_markups(&$content, $courseid, $options = null);

    /**
     * Create subplugins from the given records.
     *
     * @param array $records The array of records to create subplugins from.
     * @param int|stdClass $ruleorid Object from DB table 'notificationsagent_rule' or just a rule id
     *
     * @return array The array of created subplugins.
     */
    public static function create_subplugins($records, $ruleorid) {
        global $DB;

        $subplugins = [];

        if (is_object($ruleorid)) {
            $rule = $ruleorid;
        } else {
            $rule = $DB->get_record('notificationsagent_rule', ['id' => $ruleorid]);
        }

        foreach ($records as $record) {
            if ($subplugin = self::create_instance($record->id, $record->type, $record->pluginname, $rule)) {
                $subplugins[$record->id] = $subplugin;
            }
        }

        return $subplugins;
    }

    /**
     * Create a subplugin
     *
     * @param int|\stdClass $id If is numeric => value is already in DB
     * @param string $type The type of the subplugin
     * @param string $pluginname The name of the subplugin
     * @param int|\stdClass $ruleorid Object from DB table 'notificationsagent_rule' or just a rule id
     *
     * @return \stdClass
     */
    public static function create_instance($id, $type, $pluginname, $ruleorid = 0) {
        global $DB;

        if (is_object($ruleorid)) {
            $rule = $ruleorid;
        } else {
            $rule = $DB->get_record('notificationsagent_rule', ['id' => $ruleorid]);
        }

        // The name may come from a post or a file: only an installed subplugin of the type is built.
        if (
            !in_array($type, [self::TYPE_CONDITION, self::TYPE_ACTION], true)
            || !is_string($pluginname)
            || !array_key_exists($pluginname, \core_component::get_plugin_list('notifications' . $type))
        ) {
            return null;
        }
        $pluginclass = '\notifications' . $type . '_' . $pluginname . '\\' . $pluginname;
        if (class_exists($pluginclass)) {
            $plugin = new $pluginclass($rule, $id);
            return $plugin;
        }
    }

    /**
     * Determines if the plugin is generic or specific to a certain type.
     *
     * @return bool True if the plugin is generic, false otherwise.
     */
    abstract public function is_generic();

    /**
     * Set the rule ID.
     *
     * @param int $ruleid The rule ID to be set
     */
    public function set_ruleid($ruleid) {
        $this->ruleid = $ruleid;
    }

    /**
     * Get the rule ID.
     *
     * @return int
     */
    public function get_ruleid() {
        return $this->ruleid;
    }

    /**
     * Check if the object is new.
     *
     * @return bool
     */
    protected function is_new() {
        return is_null($this->id);
    }

    /**
     * Get the id of the object.
     *
     * @return mixed
     */
    public function get_id() {
        return $this->id;
    }

    /**
     * Set the ID of the object.
     *
     * @param mixed|null $id The ID to set
     *
     * @return void
     */
    public function set_id($id): void {
        $this->id = $id;
    }

    /**
     * Get the plugin name.
     *
     * @return mixed
     */
    public function get_pluginname() {
        return $this->pluginname;
    }

    /**
     * Set the plugin name.
     *
     * @param string $pluginname The new plugin name
     */
    public function set_pluginname($pluginname): void {
        $this->pluginname = $pluginname;
    }

    /**
     * Get the parameters of the subplugin.
     *
     * @return mixed
     */
    public function get_parameters() {
        return $this->parameters;
    }

    /**
     * Convert parameters for the notification plugin.
     *
     * This method should take an identifier and parameters for a notification
     * and convert them into a format suitable for use by the plugin.
     *
     * @param array $params The parameters associated with the notification.
     *
     * @return mixed The converted parameters.
     */
    abstract public function convert_parameters($params);

    /**
     * Set the parameters for the PHP function.
     *
     * @param array $parameters
     */
    public function set_parameters($parameters): void {
        $this->parameters = $parameters;
    }

    /**
     * Set the type of the object.
     *
     * @param string $type The type to set
     */
    public function set_type($type) {
        $this->type = $type;
    }

    /**
     * Data for $form->set_data()
     *
     * @return mixed
     */
    public function load_dataform() {
        $return = [];
        $parameters = $this->get_parameters();
        if (!empty($parameters)) {
            $array = json_decode($parameters, true);
            if (!empty($array)) {
                foreach ($array as $key => $value) {
                    if ($key == self::UI_TIME) {
                        $format = \local_notificationsagent\helper\helper::to_human_format($value);
                        $return[$this->get_name_ui(self::UI_DAYS)] = $format["days"];
                        $return[$this->get_name_ui(self::UI_HOURS)] = $format["hours"];
                        $return[$this->get_name_ui(self::UI_MINUTES)] = $format["minutes"];
                        continue;
                    }
                    $return[$this->get_name_ui($key)] = $value;
                }
            }
        }
        return $return;
    }

    /**
     * Set the defalut values
     *
     * @param editrule_form $form
     *
     * @return void
     */
    public function set_default($form) {
    }
}
