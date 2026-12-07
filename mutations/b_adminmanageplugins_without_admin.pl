# adminmanageplugins.php asks a login, not the administrator.
s~^require_admin\(\);~require_login();~m;
