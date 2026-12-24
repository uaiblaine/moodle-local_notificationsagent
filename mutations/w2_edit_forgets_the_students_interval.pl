# A rule made the course's starts its interval again.
s~\$select \.= 'timesfired > :timesfired';~\$select .= 'timesfired < 0 AND timesfired > :timesfired';~;
