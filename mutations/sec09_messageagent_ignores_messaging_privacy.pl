# messageagent sends a private message to a user who blocked the owner or does not take messages.
s~if \(!\\core_message\\api::can_send_message\(\(int\) \$userto, \(int\) \$userfrom\)\) \{\s*return false;\s*\}~~;
