# set_forced() writes without the forcerule capability.
s~if \(has_capability\('local/notificationsagent:forcerule', \$context\)\) \{~if (true) {~;
