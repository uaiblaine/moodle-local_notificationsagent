# A rule that is the course's writes to who had it a moment ago.
s~AND \(timesfired >= :timesfired OR timemodified > :since\)~AND (timesfired >= :timesfired OR timemodified < -:since)~;
