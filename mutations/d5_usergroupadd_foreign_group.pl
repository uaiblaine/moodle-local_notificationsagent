# The usergroupadd condition accepts a group of another course.
s~if \(!\$group \|\| \(int\) \$group->courseid !== \(int\) \$courseid\) \{~if (!\$group) {~;
