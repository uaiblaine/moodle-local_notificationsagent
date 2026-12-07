# import_rule() no longer asks for a runtime when the rule fires more than once.
s~\s*\|\| rule::runtime_missing\(\$timesfired, \$data\[.runtime_group.\] \?\? \[\]\)~~;
