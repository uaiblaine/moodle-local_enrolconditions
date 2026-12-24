# W11: the site course is "not enrolled" instead of unknown.
s#if \(in_array\(\(int\) SITEID, \$courseids, true\)\) \{#if (false) {# or die "W11";
