# The picker lists a hidden grade item to somebody who may not see hidden grades.
s~if \(!\$canviewhidden && \$item->is_hidden\(\)\) \{~if (false) {~;
