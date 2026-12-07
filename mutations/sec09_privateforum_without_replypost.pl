# check_capability() no longer asks mod/forum:replypost.
s~\s*&& has_capability\('mod/forum:replypost', \$context, \$userid\)~~;
