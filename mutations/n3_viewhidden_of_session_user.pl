# itemgraded reads grade:viewhidden of the session user, not of the writer.
s~\$canviewhidden = has_capability\(.moodle/grade:viewhidden., \\context_course::instance\(\$courseid\), \$userid\);~\$canviewhidden = has_capability('moodle/grade:viewhidden', \\context_course::instance(\$courseid));~;
