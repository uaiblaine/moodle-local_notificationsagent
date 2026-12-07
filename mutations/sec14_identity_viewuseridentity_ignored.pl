# identity_value() shows a "showuseridentity" field to a reader without moodle/site:viewuseridentity.
s~\n\s*&& has_capability\('moodle/site:viewuseridentity', \$context, \$readerid\)~~;
