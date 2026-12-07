# content::get_plugin_ui() renders an element whose subplugin capability the user lacks.
s~if \(!\$subplugin \|\| !\$subplugin->check_capability\(\\context_course::instance\(\(int\) \$idcourse\)\)\) \{~if (!\$subplugin) {~;
