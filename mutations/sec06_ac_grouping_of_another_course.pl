# validation() accepts a grouping of another course.
s~\$DB->record_exists\('groupings', \['id' => \$groupingid, 'courseid' => \$courseid\]\)~\$DB->record_exists('groupings', ['id' => \$groupingid])~;
