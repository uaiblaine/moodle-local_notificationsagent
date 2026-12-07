# require_elements_allowed() takes an entry that is not a map naming a subplugin.
s~if \(!is_array\(\$entry\) \|\| !is_string\(\$entry\[.pluginname.\] \?\? null\)\) \{\s*throw \$invalid;\s*\}~if (!is_array(\$entry)) {\n                    continue;\n                }~;
