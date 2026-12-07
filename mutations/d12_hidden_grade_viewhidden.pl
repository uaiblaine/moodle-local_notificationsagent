# A hidden grade is visible to every reader.
s~return has_capability\('moodle/grade:viewhidden', \\context_course::instance\(\$courseid\), \$userid\);~return true;~;
