# adminmanageplugins.php acts on a plugin without the session key.
s~^    require_sesskey\(\);\n~~m;
