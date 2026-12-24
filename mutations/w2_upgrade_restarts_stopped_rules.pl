# The upgrade makes repeats that had stopped due again.
s~        'startdate',\n        null,~        'startdate',\n        \$lastread,~;
