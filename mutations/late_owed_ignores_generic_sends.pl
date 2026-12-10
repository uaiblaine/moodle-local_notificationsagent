# The late scheduler owes a student every firing, the generic notifications still due included.
s~\$owed = min\(\(int\) \$sentout, \(int\) \$subplugin->rule->timesfired\);~\$owed = (int) \$subplugin->rule->timesfired;~;
