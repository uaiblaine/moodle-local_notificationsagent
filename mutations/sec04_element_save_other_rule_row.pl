# insert_update_delete() writes an update or a delete to a row of another rule.
s~ && \(empty\(\$id\) \|\| !\$DB->record_exists\(\$table, \['id' => \$id, 'ruleid' => \(int\) \$dataplugin->ruleid\]\)\)~ \&\& false~;
