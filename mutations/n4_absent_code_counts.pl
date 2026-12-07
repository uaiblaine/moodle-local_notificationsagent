# An element whose subplugin has no code counts as usable (the loader drops it: the rule widens).
s~ \|\| !isset\(\$present\[\$name\]\)~~;
