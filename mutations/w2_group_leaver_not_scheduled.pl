# Leaving a group schedules nothing.
s~(function group_member_removed\([^)]*\) \{\n)        self::membership_changed\(\$event\);\n~$1~;
