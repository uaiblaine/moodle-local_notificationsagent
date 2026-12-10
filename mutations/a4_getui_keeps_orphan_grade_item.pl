# itemgraded get_ui() lists a grade item whose module is missing: both lookups of the module admit it.
s~if \(\$cm\) \{\s*\$available\[\] = \$item;\s*\}~\$available[] = \$item;~;
s~\$cm = \$modinfo->instances\[\$item->itemmodule\]\[\$item->iteminstance\] \?\? null;~\$cm = \$modinfo->instances[\$item->itemmodule][\$item->iteminstance] ?? (object) ['id' => -1, 'uservisible' => true];~;
