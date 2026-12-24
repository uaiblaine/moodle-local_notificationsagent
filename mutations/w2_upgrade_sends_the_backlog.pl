# The upgrade leaves the triggers passed by in the queue.
s~\$DB->delete_records_select\('notificationsagent_triggers', 'startdate < \? AND ruleoff IS NULL', \[\$lastread\]\);~~;
