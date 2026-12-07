# A rule naming items the restore did not bring is not left paused.
s~if \(\$verdict === rule::RESTORE_UNRESOLVED\) \{~if (false) {~;
