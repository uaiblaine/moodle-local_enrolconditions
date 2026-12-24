# T14h: the conditions of an "all" group inside an "any" group are listed as if one of them were enough.
s#if \(\$alternatives && count\(\$missing\) > 1\)#if (false)# or die "T14h";
