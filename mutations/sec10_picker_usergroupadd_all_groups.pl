# The picker lists every group of the course, whatever the user may see.
s~self::groups_offered_to\(\(int\) \$courseid, \(int\) \$USER->id\)~groups_get_all_groups((int) \$courseid)~;
