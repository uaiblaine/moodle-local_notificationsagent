# content::get_plugin_ui() renders an element of a disabled subplugin.
s~if \(!is_string\(\$pluginname\) \|\| !isset\(\$enabled\[\$pluginname\]\)\) \{~if (!is_string(\$pluginname)) {~;
