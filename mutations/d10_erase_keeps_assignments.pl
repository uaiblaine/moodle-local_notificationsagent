# erase_rules() keeps the assignment rows.
s~\$DB->delete_records_select\('notificationsagent_context', "ruleid \{\$rulesql\}", \$ruleparams\);~~;
