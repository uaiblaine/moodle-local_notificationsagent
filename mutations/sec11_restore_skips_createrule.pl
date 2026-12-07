# The restore writes rules for a user without createrule in the course.
s~\s*\|\| !has_capability\('local/notificationsagent:createrule', \$coursecontext, \$restorerid\)~~;
