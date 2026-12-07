# accessallgroups is read for the session user, not the writer.
s~\$seeall = has_capability\(.moodle/site:accessallgroups., \$context, \$userid\)~\$seeall = has_capability('moodle/site:accessallgroups', \$context)~;
