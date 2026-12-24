# An event that schedules nothing takes away the mark of a stopped rule.
s~if \(!isset\(\$insertdata\[\$userid\]\)\) \{\s*return 0;\s*\}~~;
