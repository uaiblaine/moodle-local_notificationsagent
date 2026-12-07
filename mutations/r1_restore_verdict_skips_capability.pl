# restore_verdict() no longer asks the deciding user's subplugin capability.
s~ \|\| !\$plugin->check_capability\(\$context, \$userid\)\)\)~))~;
