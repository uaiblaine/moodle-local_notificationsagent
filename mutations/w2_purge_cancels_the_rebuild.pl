# A rebuild whose token the cache lost is dropped.
s~return self::get_rebuild_token\(\$ruleid, \$courseid\) > \$token;~return self::get_rebuild_token(\$ruleid, \$courseid) !== \$token;~;
