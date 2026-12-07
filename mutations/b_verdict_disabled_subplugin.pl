# restore_verdict() accepts a disabled subplugin.
s~\(!isset\(\$enabled\[\$row->pluginname\]\) \|\| !\$plugin->check_capability\(\$context\)\)~!\$plugin->check_capability(\$context)~;
