# decide_restored_rules() does not switch the session to the restorer (the cron's user decides).
s~\\core\\session\\manager::set_user\(\$restorer\);~~;
