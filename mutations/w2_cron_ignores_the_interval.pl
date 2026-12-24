# A repeating rule fires before its interval ends.
s~if \(\$trigger->lastfired && \$resumes - HOURSECS >= \$timestarted\) \{~if (false) {~;
