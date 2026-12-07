# check_capability() no longer asks mod/forum:postprivatereply.
s~\s*&& has_capability\('mod/forum:postprivatereply', \$context, \$userid\)~~;
