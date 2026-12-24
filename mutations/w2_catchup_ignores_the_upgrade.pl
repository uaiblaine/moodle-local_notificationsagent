# A catch-up announces dates from before the upgrade.
s~\$since = \(int\) get_config\('local_notificationsagent', 'catchupsince'\);~\$since = 0;~;
