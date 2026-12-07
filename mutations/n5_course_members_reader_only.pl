# "Course members only" reads the reader alone again.
s~enrol_sharing_course\(\$person, \$readerid\)~is_enrolled(\$context, \$readerid, '', true)~;
