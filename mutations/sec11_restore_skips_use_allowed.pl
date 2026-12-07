# The restore writes rules for a user to whom the plugin is closed in the course.
s~!rule::use_allowed\(\$coursecontext, \$restorerid\)\s*\|\| ~~;
