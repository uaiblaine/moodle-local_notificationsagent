# The upgrade settles the content up to the last trigger handled only.
s~settle_news\(\$news\)~settle_news(\$lastread)~;
