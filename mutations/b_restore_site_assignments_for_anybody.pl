# A front page restore keeps the file assignments for a restorer without managesiterule.
s~if \(\$courseid == SITEID && \$managesite\) \{~if (\$courseid == SITEID) {~;
