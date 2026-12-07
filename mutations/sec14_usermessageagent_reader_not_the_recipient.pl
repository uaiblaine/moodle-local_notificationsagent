# get_placeholder_reader() names the evaluated user as the reader of a message addressed to somebody else.
s~return \$recipient > 0 \? \$recipient : rule::PUBLIC_READER;~return null;~;
