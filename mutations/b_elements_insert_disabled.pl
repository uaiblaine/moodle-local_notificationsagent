# require_elements_allowed() lets a disabled subplugin be added.
s~if \(!isset\(\$enabled\[\$pluginname\]\)\) \{\s*throw \$invalid;\s*\}~~;
