# The upgrade keeps the old content of a rule with an exception about each student.
s~is_date_rule\(\(int\) \$ruleid, false\)\) \{(\s*continue;\s*\}\s*\$courses)~is_date_rule((int) \$ruleid)) {$1~;
