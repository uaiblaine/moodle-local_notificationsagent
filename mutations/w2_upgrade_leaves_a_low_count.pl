# The upgrade leaves the count of who was sent it alone as it is.
s~WHERE s\.times > l\.timesfired~WHERE 1 = 0~;
