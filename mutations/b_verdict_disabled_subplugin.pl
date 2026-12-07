# restore_verdict() accepts a disabled subplugin.
s~\(!\$isac && \(!isset\(\$enabled\[\$row->pluginname\]\) \|\| (!\$plugin->check_capability\(\$context, \$userid\))\)\)~(!\$isac && ${1})~;
