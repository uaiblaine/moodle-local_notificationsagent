# evaluate() no longer asks is_grade_visible_to() for a condition stored with its activity only.
s~\s*\|\| !self::is_grade_visible_to\(\$usergrade->items\[0\], \$usergrade->items\[0\]->grades\[\$userid\], \$courseid, \$userid\)~~;
