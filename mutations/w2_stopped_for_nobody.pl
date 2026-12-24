# A catch-up starts a stopped rule again.
s~\(\$theirs \? ' AND startdate IS NOT NULL' : ''\)~' AND startdate IS NOT NULL'~;
