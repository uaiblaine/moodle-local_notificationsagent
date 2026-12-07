# A restore keeps the file's owner whoever restores.
s~\$record->createdby = \$manageall && \$originalid \? \$originalid : \$restorerid;~\$record->createdby = \$originalid ?: \$restorerid;~;
