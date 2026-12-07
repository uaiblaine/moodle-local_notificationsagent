# importrule.php no longer checks the session key.
s~^require_sesskey\(\);\n~~m;
