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
use local_notificationsagent\notificationsagent;
use local_notificationsagent\notificationplugin;

/**
 * Abstract class representing a notification action plugin.
 *
 * This class provides the necessary structure and methods that all notification action
 * plugins should inherit and implement according to their specific needs.
 */
abstract class notificationactionplugin extends notificationplugin {
    /**
     * Constructor for the class.
     *
     * @param int|stdClass $rule object from DB table 'notificationsagent_rule' or just a rule id
     * @param int $id If is numeric => value is already in DB
     *
     */
    public function __construct($rule, $id = null) {
        parent::__construct($rule, $id);

        if (is_numeric($id)) {
            global $DB;
            if ($subplugin = $DB->get_record('notificationsagent_action', ['id' => $id])) {
                $this->set_id($subplugin->id);
                $this->set_pluginname($subplugin->pluginname);
                $this->set_ruleid($subplugin->ruleid);
                $this->set_type($subplugin->type);
                $this->set_parameters($subplugin->parameters);
            }
        }
    }

    /**
     * Get the title of the notification action plugin.
     *
     * @return string Title of the plugin.
     */
    abstract public function get_title();

    /**
     * Get the elements for the notification action plugin.
     *
     * @return array elements as an associative array.
     */
    abstract public function get_elements();

    /**
     * Returns the main plugin type qualifier.
     *
     * @return string "condition" or "action".
     */
    final public function get_type() {
        return parent::TYPE_ACTION;
    }

    /**
     * Checks whether a user has the capability to use an action within a given context.
     *
     * The rule form lists, {@see rule::save_form()} accepts and {@see self::owner_may_execute()}
     * runs only the actions this allows.
     *
     * @param \context $context The context to check the capability in.
     * @param int|null $userid User to check; null for the current user.
     *
     * @return bool True if the user has the capability, false otherwise.
     */
    abstract public function check_capability($context, $userid = null);

    /**
     * Whether the rule's owner may still have this action run in the rule's course.
     *
     * The save checks the capability of the user who saves; the action runs later in the owner's
     * name, so every execute_action() checks again with the owner's current rights. A refusal makes
     * execute_action() return false (the engine reports the action as failed), never throw: an
     * exception would abort the whole trigger run.
     *
     * The owner must still be able to act at all: an account that is gone, deleted, suspended or set
     * to "nologin" runs nothing. A role held in the course outlives a suspended or ended enrolment, so
     * an owner who holds the capability only in the course must also be an active participant of it;
     * one who holds it above the course (a category manager, the administrator) needs no enrolment.
     * An action aimed at somebody other than the owner (another user, or every user of a generic
     * rule) needs managecourserule in the course, the right that decides whose triggers a rule
     * gets ({@see notificationsagent::generate_cache_triggers()}): stale trigger rows survive a
     * demotion, so the action asks again.
     *
     * @param evaluationcontext $context The evaluation context.
     * @param \context|null $target Where the action acts, inside the course (a forum's module); the course by default.
     * @param int|null $recipient The user the action is aimed at; null for the user the rule is evaluated for.
     * @return bool
     */
    protected function owner_may_execute(evaluationcontext $context, ?\context $target = null, ?int $recipient = null): bool {
        $coursecontext = \context_course::instance((int) $context->get_courseid(), IGNORE_MISSING);
        $ownerid = (int) $context->get_rule()->get_createdby();
        if (!$coursecontext || $ownerid <= 0) {
            return false;
        }
        $owner = \core_user::get_user($ownerid, 'id, deleted, suspended, auth');
        if (!$owner || !empty($owner->deleted) || !empty($owner->suspended) || $owner->auth === 'nologin') {
            return false;
        }
        if (!$this->check_capability($target ?? $coursecontext, $ownerid)) {
            return false;
        }
        $targetid = (int) ($recipient ?? $context->get_userid());
        if (
            $targetid !== $ownerid
            && !has_capability('local/notificationsagent:managecourserule', $coursecontext, $ownerid)
        ) {
            return false;
        }

        return $this->check_capability($coursecontext->get_parent_context(), $ownerid)
            || is_enrolled($coursecontext, $ownerid, '', true);
    }

    /**
     * Who reads the text this action produces, for the identity placeholders.
     *
     * The engine fills {@see rule::replace_placeholders()} for this reader: the user the rule is evaluated
     * for by default (null), rule::PUBLIC_READER for an action that writes where everybody reads, or the
     * user a private message is addressed to.
     *
     * @param string $parameters The action's stored parameters.
     * @return int|null A user id, rule::PUBLIC_READER, or null for the evaluated user.
     */
    public function get_placeholder_reader(string $parameters): ?int {
        return null;
    }

    /**
     * Generate placeholders for the given form and insert them before a specific group.
     *
     * @param \moodleform $mform the moodle form object
     * @param string $type the type of the form
     * @param bool $showuserplaceholders
     */
    public function placeholders($mform, $type, $showuserplaceholders) {
        global $OUTPUT;

        $id = $this->get_id();
        $placeholders = [];
        foreach (rule::get_placeholders($showuserplaceholders) as $option) {
            $placeholders[] = [
                'targetid' => "notificationvars_" . $id . "_" . $type . "_" . $option,
                'name' => get_string(
                    $option == rule::SEPARATOR ? 'placeholder_Separator' : 'placeholder_' . $option,
                    'local_notificationsagent'
                ),
                'code' => '{' . $option . '}',
            ];
        }

        $html = $OUTPUT->render_from_template('local_notificationsagent/editrule/placeholders', [
            'id' => $id,
            'subtype' => $this->get_subtype(),
            'type' => $type,
            'placeholders' => $placeholders,
        ]);

        $group = $mform->createElement('html', $html);

        $mform->insertElementBefore($group, 'new' . $type . '_group');
    }

    /**
     * Execute an action with the given parameters in the specified context.
     *
     * @param evaluationcontext $context The context in which the action is executed.
     * @param string $params An associative array of parameters for the action.
     *
     * @return mixed The result of the action execution.
     */
    abstract public function execute_action($context, $params);

    /**
     * Check if the action will be sent once or not
     *
     * @param integer $userid User id
     *
     * @return bool $sendonce Will the action be sent once?
     */
    public function is_send_once($userid) {
        return $userid == notificationsagent::GENERIC_USERID ? false : true;
    }

    /**
     * Gets the message to send depending on the timesfired of the rule and the user
     *
     * @param evaluationcontext $context Evaluation Context
     * @param string $message Message
     *
     * @return string $result Message to sent
     */
    public static function get_message_by_timesfired($context, $message) {
        $delimiter = '/{' . rule::SEPARATOR . '}|&lt;!-- pagebreak --&gt;/';

        $messagesplit = preg_split($delimiter, $message);
        $timesfired = $context->get_rule()->get_timesfired();
        $usertimesfired = $context->get_usertimesfired();
        $countmessagesplit = count($messagesplit);

        if (($timesfired == rule::MINIMUM_EXECUTION) || ($usertimesfired > $countmessagesplit)) {
            $messageindex = rand(0, count($messagesplit) - 1);
        } else {
            $messageindex = $usertimesfired - 1;
        }

        $result = $messagesplit[$messageindex];

        return $result;
    }

    /**
     * Save data to the database.
     *
     * @param string $action
     * @param mixed $data The data to be saved.
     *
     * @return void
     */
    public function save($action, $data) {
        $dataplugin = new \stdClass();
        $dataplugin->ruleid = $this->rule->id;
        $dataplugin->pluginname = get_called_class()::NAME;
        $dataplugin->type = $this->get_type();
        if ($action == editrule_form::FORM_JSON_ACTION_INSERT || $action == editrule_form::FORM_JSON_ACTION_UPDATE) {
            $dataplugin->parameters = $this->convert_parameters($data);
        }

        parent::insert_update_delete($action, $dataplugin);
    }

    /**
     * Returns the parameters to be replaced in the placeholders
     *
     * @return string $json Parameters
     */
    public function get_parameters_placeholders() {
        return $this->get_parameters();
    }

    /**
     * Get the news forum for a given course.
     *
     * @param int $course The course ID.
     *
     * @return int  The forum ID.
     */
    public static function get_news_forum($course) {
        global $CFG;

        require_once($CFG->dirroot . '/mod/forum/lib.php');

        return (forum_get_course_forum($course, 'news'))->id;
    }

    /**
     * Check event observer
     *
     * @param array $params
     *
     * @return bool
     */
    public function check_event_observer($params) {
        return false;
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
                has an item on action that was not restored',
                \backup::LOG_WARNING
            );
        } else {
            $newparameters = json_decode($this->get_parameters());
            $newparameters->{self::UI_ACTIVITY} = $rec->newitemid;
            $newparameters = json_encode($newparameters);

            $record = new \stdClass();
            $record->id = $this->get_id();
            $record->parameters = $newparameters;

            $DB->update_record('notificationsagent_action', $record);
        }
    }

    /**
     *  Show placeholders relatives to user fields.
     *
     * @return bool
     */
    public function show_user_placeholders() {
        return true;
    }
}
