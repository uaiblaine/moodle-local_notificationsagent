# delete_user_rows() keeps the report, launched and trigger rows.
s~(foreach \(self::COURSE_ROWS as \$table\) \{\s*)\$DB->delete_records\(\$table, \['userid' => \$userid\]\);~${1}~;
