# The module-deleted observer validates the availability conditions of every course.
s~"pluginname = :acname AND ruleid \{\$insql\}"~"pluginname = :acname AND ruleid {\$insql} OR ruleid > 0"~;
