# The upgrade keeps what was scheduled for old dates.
s~delete_records_list\('notificationsagent_triggers', 'id', \$ids\)~count_records('notificationsagent_triggers')~;
