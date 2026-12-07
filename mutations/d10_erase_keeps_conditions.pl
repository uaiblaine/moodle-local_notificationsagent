# erase_rules() keeps the conditions.
s~\$DB->delete_records_select\('notificationsagent_condition', "ruleid \{\$rulesql\}", \$ruleparams\);~~;
