# importrule.php reads the temporary file of an upload that did not complete.
s~\$_FILES\['userfile'\]\['error'\] !== UPLOAD_ERR_OK~\$_FILES['userfile']['error'] == UPLOAD_ERR_NO_FILE~;
