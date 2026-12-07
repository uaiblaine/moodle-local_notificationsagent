# The group and grouping observers act with the 'ac' condition disabled.
s~if \(!local_notificationsagent\\plugininfo\\notificationscondition::is_plugin_enabled\(ac::NAME\)\) \{\s*return;\s*\}~~;
