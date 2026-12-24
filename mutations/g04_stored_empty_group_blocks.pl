# G04: validate() refuses a stored empty group sent back unchanged.
s#if \(\$emptygroup && \$previous\?->to_array\(\) != \$this->root\) \{#if (\$emptygroup) {# or die "G04";
