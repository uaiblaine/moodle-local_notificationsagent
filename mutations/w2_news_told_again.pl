# What the rule told once is news again when it repeats.
s~return !\$DB->record_exists_select\(\s*'notificationsagent_launched'~return true || !\$DB->record_exists_select('notificationsagent_launched'~;
