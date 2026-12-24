# Who may require a rule may not change it once required.
s~&& !has_capability\('local/notificationsagent:forcerule', context_course::instance\(SITEID\)\)~~;
