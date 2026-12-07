# The addusergroup action accepts a group of another course (the course check and the picker scope, which lists only the course's groups, both go).
s~if \(!\$group \|\| \(int\) \$group->courseid !== \(int\) \$courseid\) \{~if (!\$group) {~;
s~return \$this->chosen_group_offered_to\(\$courseid, \$userid\);~return true;~;
