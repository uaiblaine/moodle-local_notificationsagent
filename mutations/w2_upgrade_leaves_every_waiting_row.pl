# The upgrade leaves each student the row that waits for the next firing.
s~\$DB->delete_records_select\('notificationsagent_triggers', \$select, \$params\);~~;
