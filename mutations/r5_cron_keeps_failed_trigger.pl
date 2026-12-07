# A failing trigger of a shared rule is not dropped.
s~\$DB->delete_records\('notificationsagent_triggers', \['id' => \$trigger->id\]\);~~;
