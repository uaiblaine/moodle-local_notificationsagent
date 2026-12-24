# A rule that is the course's writes again to who had it as often as it goes out.
s~AND \(timesfired >= :timesfired OR timemodified > :since\)~AND (:timesfired < 0 OR timemodified > :since)~;
