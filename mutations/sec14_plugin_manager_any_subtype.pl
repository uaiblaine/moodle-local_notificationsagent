# adminmanageplugins.php flips the state of a plugin of any subtype.
s~if \(!in_array\(\$subtype, \['notificationscondition', 'notificationsaction'\], true\)\) \{\s*throw new \\moodle_exception\('invalidparameter', 'debug'\);\s*\}~~;
