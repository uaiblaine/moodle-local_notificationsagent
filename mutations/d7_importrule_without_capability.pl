# importrule.php no longer asks the import capability.
s~^require_capability\('local/notificationsagent:importrule', \$context\);\n~~m;
