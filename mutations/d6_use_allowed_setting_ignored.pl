# use_allowed() answers "open" even with disable_user_use on.
s~(get_config\('local_notificationsagent', 'disable_user_use'\)\) \{\s*return true;\s*\}\s*)return has_capability\('local/notificationsagent:managecourserule', \$context, \$userid\);~${1}return true;~;
