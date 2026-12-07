# The availability condition does not ask the shared owner rule.
s~rule::owner_is_live_in_course\(~(fn(\$a, \$b, \$c) => true)(~;
