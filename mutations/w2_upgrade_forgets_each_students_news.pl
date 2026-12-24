# The upgrade forgets what a rule about each student keeps.
s~\(!local_notificationsagent_upgrade_is_date_rule\(\(int\) \$ruleid, false\)\) \{(\s*continue;\s*\}\s*\$courses)~(false) {$1~;
