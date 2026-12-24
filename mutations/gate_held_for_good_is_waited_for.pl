# A rule an exception holds for good had to wait, and is scheduled every hour for nothing.
s~(if \(!\$until\) \{\s*)return false;~$1return true;~;
