# A save schedules the rule anew, for everybody, in every course it has a trigger in.
s~(\$this->save_form_actions\(\$data\);\n)(\s*\$transaction->allow_commit)~$1foreach (\$DB->get_fieldset_select('notificationsagent_triggers', 'DISTINCT courseid', 'ruleid = ?', [\$this->get_id()]) as \$id) { self::create_instance(\$this->get_id())->rebuild_triggers_for_course((int) \$id, PHP_INT_MAX); }\n$2~;
