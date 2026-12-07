# An assignment that cannot have the lock of the rule goes on and writes.
s~throw new \\moodle_exception\('assignlocked', 'local_notificationsagent'\);~\$lock = new class { public function release() {} };~;
