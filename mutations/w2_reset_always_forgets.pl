# Any reset of a course sends its rules again.
s~if \(!\$newdates && empty\(\$options\['unenrol_users'\]\)\) \{~if (false) {~;
s~if \(!\$newdates\) \{~if (false) {~;
