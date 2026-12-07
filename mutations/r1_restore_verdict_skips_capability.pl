# restore_verdict() no longer asks the restorer's subplugin capability.
s~!isset\(\$enabled\[\$row->pluginname\]\) \|\| !\$plugin->check_capability\(\$context\)~!isset(\$enabled[\$row->pluginname])~;
