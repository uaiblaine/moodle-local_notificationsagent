# The upgrade leaves with the students what the course is now due.
s~\$DB->set_field\('notificationsagent_triggers', 'userid', -1, \['id' => \$due->id\]\);~~;
