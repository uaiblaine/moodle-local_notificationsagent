# itemgraded accepts an activity-only condition whose activity's items its picker hides.
s~return in_array\(\(int\) \(\$parameters\[self::UI_ACTIVITY\] \?\? 0\), array_column\(\$offered, 'cmid'\), true\);~return true;~;
