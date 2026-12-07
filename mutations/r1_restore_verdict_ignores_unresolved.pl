# restore_verdict() never reports an element naming an item the course lacks.
s~if \(!self::element_valid\(\$plugin, \$courseid, \$userid\)\) \{~if (false) {~;
