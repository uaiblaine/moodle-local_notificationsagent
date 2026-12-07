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
 * @package    notificationsaction_usermessageagent
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace notificationsaction_usermessageagent;

use local_notificationsagent\evaluationcontext;
use local_notificationsagent\rule;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\notificationactionplugin;

/**
 * Class representing usermessageagent action plugin.
 */
class usermessageagent extends notificationactionplugin {
    /** @var UI ELEMENTS */
    public const NAME = 'usermessageagent';
    /** @var UI ELEMENTS */
    public const UI_MESSAGE = 'message';
    /** @var UI ELEMENTS */
    public const UI_TITLE = 'title';

    /**
     * Get the elements for the usermessageagent plugin.
     *
     * @param \moodleform $mform
     * @param int $courseid
     * @param int $type
     */
    public function get_ui($mform, $courseid, $type) {
        $this->get_ui_title($mform, $type);
        global $USER;

        // Title.
        $title = $mform->createElement(
            'text',
            $this->get_name_ui(self::UI_TITLE),
            get_string(
                'editrule_action_element_title',
                'notificationsaction_usermessageagent',
                ['typeelement' => '[TTTT]']
            ),
            ['size' => '64']
        );

        $editoroptions = [
                'maxfiles' => EDITOR_UNLIMITED_FILES,
                'trusttext' => true,
        ];

        // Message.
        $message = $mform->createElement(
            'editor',
            $this->get_name_ui(self::UI_MESSAGE),
            get_string(
                'editrule_action_element_message',
                'notificationsaction_usermessageagent',
                ['typeelement' => '[BBBB]']
            ),
            ['class' => 'fitem_id_templatevars_editor'],
            $editoroptions
        );

        // Users.
        $context = \context_course::instance($courseid);

        $listusers = [];
        $enrolledusers = [];

        // Only is template.
        if ($this->rule->template == rule::TEMPLATE_TYPE) {
            $listusers['0'] = 'UUUU';
        } else {
            // The identity the viewer may see, as core shows it, and active participants only.
            $identityfields = \core_user\fields::for_identity($context)->get_required_fields();
            if (has_capability('local/notificationsagent:managecourserule', $context)) {
                foreach (get_enrolled_users($context, '', 0, 'u.*', null, 0, 0, true) as $uservalue) {
                    $listusers[$uservalue->id] = $this->picker_label($uservalue, $identityfields);
                }
            } else if (has_capability('local/notificationsagent:manageownrule', $context)) {
                // User view - restricted to own user.
                $listusers[$USER->id] = $this->picker_label($USER, $identityfields);
            }
        }

        asort($listusers);

        $user = $mform->createElement(
            'select',
            $this->get_name_ui(self::UI_USER),
            get_string(
                'editrule_action_element_user',
                'notificationsaction_addusergroup',
                ['typeelement' => '[UUUU]']
            ),
            $listusers
        );
        $this->placeholders($mform, $type, $this->show_user_placeholders());
        $mform->insertElementBefore($title, 'new' . $type . '_group');
        $mform->insertElementBefore($message, 'new' . $type . '_group');
        $mform->insertElementBefore($user, 'new' . $type . '_group');
        $mform->setType($this->get_name_ui(self::UI_TITLE), PARAM_TEXT);
        $mform->addRule($this->get_name_ui(self::UI_TITLE), ' ', 'required');
        $mform->setType($this->get_name_ui(self::UI_MESSAGE), PARAM_RAW);
        $mform->addRule($this->get_name_ui(self::UI_MESSAGE), ' ', 'required');
        $mform->addRule(
            $this->get_name_ui(self::UI_USER),
            get_string('editrule_required_error', 'local_notificationsagent'),
            'required'
        );
    }

    /**
     * The label of a user in the recipient picker: the name and the identity fields core shows the viewer.
     *
     * @param \stdClass $user The user.
     * @param array $identityfields The identity fields the viewer may see.
     * @return string
     */
    private function picker_label(\stdClass $user, array $identityfields): string {
        $identity = [];
        foreach ($identityfields as $field) {
            if (isset($user->{$field}) && $user->{$field} !== '') {
                $identity[] = $user->{$field};
            }
        }

        return format_string(
            fullname($user) . ($identity ? ' [' . implode(', ', $identity) . ']' : ''),
            true
        );
    }

    /**
     * Get the title of the notification action plugin.
     *
     * @return string Title of the plugin.
     */
    public function get_title() {
        return get_string('usermessageagent_action', 'notificationsaction_usermessageagent');
    }

    /**
     * Get the elements for the notification action plugin.
     *
     * @return array elements as an associative array.
     */
    public function get_elements() {
        return ['[TTTT]', '[BBBB]', '[UUUU]'];
    }

    /**
     * Sublugin capability
     *
     * @param \context $context
     * @param int|null $userid User to check; null for the current user.
     *
     * @return bool
     */
    public function check_capability($context, $userid = null) {
        return has_capability('notificationsaction/usermessageagent:usermessageagent', $context, $userid)
                && has_capability('moodle/site:sendmessage', $context, $userid);
    }

    /**
     * Validation subplugin: the recipient is one the user picker offers the rule's owner (any user
     * enrolled in the course for a holder of managecourserule, else the owner alone, who needs
     * manageownrule); a rule without an owner yet is judged as the saver.
     *
     * @param int $courseid Course id
     * @param array $array The array to be modified by reference. If is null, validation is not being called from the form
     *                                  and return directly
     * @param bool $onlyverifysiteid Default false. If true, only SITEID is verified
     *
     * @return bool|string
     */
    public function validation($courseid, &$array = null, $onlyverifysiteid = false) {
        global $USER;

        $validation = parent::validation($courseid, $array, $onlyverifysiteid);
        if ($validation === 'break' || !$validation || $onlyverifysiteid || is_null($array)) {
            return $validation;
        }

        $data = json_decode($this->get_parameters() ?? '', true);
        $userid = (int) ($data[self::UI_USER] ?? 0);
        $context = \context_course::instance($courseid);
        // The message goes out in the rule owner's name, so the owner's rights decide, not those of whoever saves or restores.
        $ownerid = (int) ($this->rule->createdby ?? 0) ?: (int) $USER->id;
        if (has_capability('local/notificationsagent:managecourserule', $context, $ownerid)) {
            $allowed = $userid > 0 && is_enrolled($context, $userid);
        } else {
            $allowed = $userid === $ownerid && has_capability('local/notificationsagent:manageownrule', $context, $ownerid);
        }
        if (!$allowed) {
            $array[$this->get_name_ui(self::UI_USER)] = get_string('editrule_required_error', 'local_notificationsagent');
            return false;
        }

        return $validation;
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
        $title = $params[$this->get_name_ui(self::UI_TITLE)] ?? 0;
        $message = $params[$this->get_name_ui(self::UI_MESSAGE)] ?? 0;
        $user = $params[$this->get_name_ui(self::UI_USER)] ?? 0;

        $this->set_parameters(json_encode([self::UI_TITLE => $title, self::UI_MESSAGE => $message, self::UI_USER => $user]));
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
        global $DB;

        $jsonparams = json_decode($this->get_parameters());

        $name = "[UUUU]";
        if ($user = $DB->get_record('user', ['id' => $jsonparams->{self::UI_USER}], 'firstname, lastname')) {
            $name = $user->firstname . " " . $user->lastname;
        }

        $message = format_text($jsonparams->{self::UI_MESSAGE}->text ?? '');
        $paramstoteplace = [
                shorten_text(str_replace('{' . rule::SEPARATOR . '}', ' ', strip_tags(format_text($jsonparams->{self::UI_TITLE})))),
                shorten_text(format_string(str_replace('{' . rule::SEPARATOR . '}', ' ', $message))),
                shorten_text($name),
        ];

        $humanvalue = str_replace($this->get_elements(), $paramstoteplace, $this->get_title());

        $content[] = $humanvalue;
    }

    /**
     * The message is read by its recipient, whoever the rule is evaluated for.
     *
     * @param string $parameters The action's stored parameters.
     * @return int|null The recipient, or rule::PUBLIC_READER when the parameters name none.
     */
    public function get_placeholder_reader(string $parameters): ?int {
        $recipient = (int) (json_decode($parameters)->{self::UI_USER} ?? 0);

        return $recipient > 0 ? $recipient : rule::PUBLIC_READER;
    }

    /**
     * Execute an action with the given parameters in the specified context.
     *
     * @param evaluationcontext $context The context in which the action is executed.
     * @param string $params An associative array of parameters for the action.
     *
     * @return mixed The result of the action execution.
     */
    public function execute_action($context, $params) {
        // Send notification to a particular user enrolled on the received course in the event.
        $placeholdershuman = json_decode($params);
        $userto = (int) ($placeholdershuman->{self::UI_USER} ?? 0);
        $coursecontext = \context_course::instance((int) $context->get_courseid(), IGNORE_MISSING);
        if (
            !$this->owner_may_execute($context, null, $userto)
            || !$coursecontext
            || !is_enrolled($coursecontext, $userto, '', true)
        ) {
            return false;
        }
        $sendmessage = notificationactionplugin::get_message_by_timesfired($context, $placeholdershuman->{self::UI_MESSAGE});
        $userfrom = $context->get_rule()->get_createdby();
        $message = new \core\message\message();
        $message->component = 'notificationsaction_usermessageagent'; // Your plugin's name.
        $message->name = 'particular_message'; // Your notification name from message.php.
        $message->userfrom = $userfrom == $userto ? \core_user::get_noreply_user() : $userfrom;
        $message->subject = format_string($placeholdershuman->{self::UI_TITLE});
        $message->fullmessage = format_text($sendmessage);
        $message->fullmessageformat = FORMAT_MOODLE;
        $message->fullmessagehtml = format_text('<p>' . $sendmessage . '</p>');
        $message->smallmessage = shorten_text(format_text($sendmessage));
        $message->notification = $userfrom == $userto ? 1 : 0;
        if ($message->notification === 0) {
            // It's a private conversation between users: core's messaging privacy (blocks, site-wide messaging) applies.
            if (!\core_message\api::can_send_message($userto, (int) $userfrom)) {
                return false;
            }
            $conversation = \core_message\api::create_conversation(
                \core_message\api::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL,
                [
                            is_object($message->userfrom) ? $message->userfrom->id : $message->userfrom,
                            $userto,
                    ]
            );
            // We creat one conversation.
            $message->convid = $conversation->id;
            $message->courseid = $context->get_courseid();
        } else {
            $message->userto = $userto;
        }
        $message->contexturl = (new \moodle_url('/course/view.php?id=' . $context->get_courseid()))->out(
            false
        ); // A relevant URL for the notification.
        $message->contexturlname = get_string('course'); // Link title explaining where users get to for the contexturl.
        // The integer ID of the new message or false if there was a problem (with submitted data or sending the message to
        // the message processor).
        return message_send($message);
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
     * Returns the parameters to be replaced in the placeholders
     *
     * @return string $json Parameters
     */
    public function get_parameters_placeholders() {
        $parameters = json_decode($this->get_parameters());

        return json_encode([
                self::UI_TITLE => $parameters->{self::UI_TITLE},
                self::UI_MESSAGE => $parameters->{self::UI_MESSAGE}->text,
                self::UI_USER => $parameters->{self::UI_USER},
        ]);
    }

    /**
     * Check if the action will be sent once or not
     *
     * @param int $userid User id
     *
     * @return bool $sendonce Will the action be sent once?
     */
    public function is_send_once($userid) {
        return true;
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

        // The recipient is the restore's mapping of the old user, or nobody (0): an old id kept as it is would
        // name whoever has that id on this site. With nobody, validation() fails and the rule stays paused.
        $parameters = json_decode($this->get_parameters() ?? '');
        if (!is_object($parameters)) {
            return false;
        }
        $rec = \restore_dbops::get_backup_ids_record($restoreid, 'user', (int) ($parameters->{self::UI_USER} ?? 0));
        $parameters->{self::UI_USER} = $rec && $rec->newitemid ? (int) $rec->newitemid : 0;
        $DB->set_field('notificationsagent_action', 'parameters', json_encode($parameters), ['id' => $this->get_id()]);
        $this->set_parameters(json_encode($parameters));

        return true;
    }
}
