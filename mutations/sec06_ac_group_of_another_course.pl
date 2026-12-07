# validation() accepts a group of another course.
s~\$DB->record_exists\('groups', \['id' => \$groupid, 'courseid' => \$courseid\]\)~groups_group_exists(\$groupid)~;
