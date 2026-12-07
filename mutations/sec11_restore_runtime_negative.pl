# The restore takes a negative runtime from the file.
s~max\(0, \(int\) \$data\['runtime'\]\)~(int) \$data['runtime']~;
