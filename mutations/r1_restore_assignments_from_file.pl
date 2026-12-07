# A restore writes the assignment level the file names, not the target course.
s~if \(\(int\) \$data\['contextid'\] !== CONTEXT_COURSE \|\| \$mapped !== \$courseid\) \{~if (false) {~;
s~\$record->contextid = CONTEXT_COURSE;~\$record->contextid = \$data['contextid'];~;
