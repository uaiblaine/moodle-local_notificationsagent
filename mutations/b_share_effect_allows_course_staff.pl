# The share effect admits the course staff, not only the owner and manageallrule.
s~(case self::EFFECT_SHARE:\s*return \$isowner \|\| \$manageall)~${1} || \$managecourse~;
