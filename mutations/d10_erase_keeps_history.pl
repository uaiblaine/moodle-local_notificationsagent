# erase_rules() keeps the report, launched and trigger rows.
s~(self::delete_cache_rows\(\$ruleids, null\);\s*)foreach \(self::COURSE_ROWS as \$table\) \{\s*\$DB->delete_records_select\(\$table, "ruleid \{\$rulesql\}", \$ruleparams\);\s*\}~${1}~;
