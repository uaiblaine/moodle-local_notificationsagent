# A restored count is believed whole.
s~min\(rule::MAXIMUM_EXECUTION, max\(0, \(int\) \$data\['timesfired'\]\)\)~(int) \$data['timesfired']~;
