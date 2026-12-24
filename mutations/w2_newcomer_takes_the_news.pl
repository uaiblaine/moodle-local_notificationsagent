# What one student was told is no news for the class.
s~return \$told && !array_diff_key\(.*?, \$told\);~return (bool) \$told;~;
