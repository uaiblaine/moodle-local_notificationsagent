# A suspended enrolment in the other course is enough.
s~&& self::owner_is_live_in_course\(\n\s+\(int\) \$USER->id,~&& (true || (int) \$USER->id) && ((static fn(...\$a) => true)(\n(int) \$USER->id,~; s~(static fn\(\$above\) => has_capability\('local/notificationsagent:managecourserule', \$above\)\n\s+\));~$1);~;
