# The course navigation shows the report node to everybody who reaches the course.
s~ && has_capability\('local/notificationsagent:viewassistantreport', \$context\)~~;
