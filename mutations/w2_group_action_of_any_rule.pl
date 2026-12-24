# A deleted group pauses the rules whose action names another.
s~(\$action->parameters, true\);\n\s+if \(is_array\(\$parameters\)) && \(int\) \(\$parameters\[notificationplugin::UI_ACTIVITY\] \?\? 0\) === \$objectid\) \{(\n\s+\$ruleids)~$1) {$2~;
