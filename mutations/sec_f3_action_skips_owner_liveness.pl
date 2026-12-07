# An action does not ask the shared owner rule.
s~rule::owner_is_live_in_course\(\$ownerid, \$coursecontext, fn\(\$above\) => \$this->check_capability\(\$above, \$ownerid\)\)~true~;
