# The import modal no longer asks an active enrolment.
s~ && !is_enrolled\(\$context, null, .., true\) && !is_viewing\(\$context\)~ \&\& false~;
