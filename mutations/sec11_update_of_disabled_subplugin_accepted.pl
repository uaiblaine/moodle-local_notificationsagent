# require_elements_allowed() asks the enabled state of a subplugin only for an insert.
s~if \(!isset\(\$enabled\[\$pluginname\]\)\) \{\s*throw \$invalid;~if (\$action === editrule_form::FORM_JSON_ACTION_INSERT \&\& !isset(\$enabled[\$pluginname])) {\n                    throw \$invalid;~;
