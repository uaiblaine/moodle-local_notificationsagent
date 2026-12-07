# check_capability() no longer asks moodle/course:managegroups.
s~\s*&& has_capability\('moodle/course:managegroups', \$context, \$userid\)~~;
