# G01: a nested group without conditions is evaluated, and met.
s#return \$this->evaluatedroot \?\?= self::without_empty_groups\(\$this->root\);#return \$this->root;# or die "G01";
