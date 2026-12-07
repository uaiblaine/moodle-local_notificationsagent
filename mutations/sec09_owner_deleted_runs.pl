# owner_is_live_in_course() lets a deleted owner run (anchored on the liveness line: get_owner() has its own deleted check).
s~ \|\| !empty\(\$owner->deleted\)( \|\| !empty\(\$owner->suspended\))~$1~;
