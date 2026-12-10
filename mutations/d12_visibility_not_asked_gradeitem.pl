# evaluate() no longer asks is_grade_visible_to() for a condition stored with its grade item.
s~ \|\| !self::is_grade_visible_to\(\$item, \$grade, \$courseid, \$userid\)~~;
