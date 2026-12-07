# The restore takes the firing count from the file without the form's upper bound.
s~min\(rule::MAXIMUM_EXECUTION, (max\(rule::MINIMUM_EXECUTION, \(int\) \$data\['timesfired'\]\))\)~${1}~;
