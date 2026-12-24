# The upgrade forgets what a rule about each student keeps.
s~\(!local_notificationsagent_upgrade_is_date_rule\(\(int\) \$ruleid\)\) \{(\s*continue;\s*\}\s*\$DB->delete_records_select)~(false) {$1~;
