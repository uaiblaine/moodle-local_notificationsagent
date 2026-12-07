# A backup without users still writes launched and report rows.
s~if \(!\$includeusers\) \{\s*return \$plugin;\s*\}~~;
