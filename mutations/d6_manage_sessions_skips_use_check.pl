# manage_sessions no longer asks require_use_allowed().
s~^[ \t]*rule::require_use_allowed\(\$context\);\n~~m;
