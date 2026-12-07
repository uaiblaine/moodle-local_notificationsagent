# require_create_allowed() lets a createrule holder make a site template without managesiterule.
s~\n\s*\|\| !has_capability\('local/notificationsagent:managesiterule', \$context\)~~;
