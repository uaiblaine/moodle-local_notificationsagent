# Deleting a course pauses a rule that runs in another.
s~if \(\$DB->get_field\('course', 'deletioninprogress', \['id' => \$courseid\]\)\) \{~if (false) {~;
