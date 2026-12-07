# removeusergroup removes from a group of another course at run time (the course check and the owner scope both go).
s~ \|\| \(int\) \$group->courseid !== \(int\) \$context->get_courseid\(\)~~;
s~if \(!isset\(self::groups_offered_to~if (false \&\& !isset(self::groups_offered_to~;
