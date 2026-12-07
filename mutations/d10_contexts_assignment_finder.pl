# get_contexts_for_userid() no longer finds the courses and categories a rule is assigned to.
s~\$contextlist->add_from_sql\(\$sql, \['assignmentlevel' => \$level, 'contextlevel' => \$level, 'userid' => \$userid\]\);~~;
