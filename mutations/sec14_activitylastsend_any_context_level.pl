# get_cmidfiles() counts the files of any context whose instance id equals the module id.
s~AND ctx\.contextlevel = :contextlevel~AND ctx.contextlevel > :contextlevel - 100~;
