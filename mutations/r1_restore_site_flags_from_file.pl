# A restore takes template, share and forced flags from the file for every restorer.
s~=> \$managesite && \(int\) \$value === \$set \? \$set : \$unset;~=> (int) \$value === \$set ? \$set : \$unset;~;
