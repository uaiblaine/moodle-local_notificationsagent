# A trigger due a while ago is not read.
s~WHERE nt\.startdate <= :timestarted~WHERE nt.startdate > 1704099600 AND nt.startdate <= :timestarted~;
