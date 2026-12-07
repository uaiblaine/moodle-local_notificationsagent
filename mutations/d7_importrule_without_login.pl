# importrule.php no longer requires a login.
s~^require_login\(\$course, false\);\n~~m;
