# delete_user_rows() keeps the subplugin tables' rows.
s~(if \(\$dbman->table_exists\(\$table\)\) \{\s*)\$DB->delete_records\(\$table, \['userid' => \$userid\]\);~${1}~;
