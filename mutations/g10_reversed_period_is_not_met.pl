# G10: a period that ends before it starts is not met.
s#\(!\$from && !\$to\) \|\| \(\$from && \$to && \$to <= \$from\)#(!\$from && !\$to)# or die "G10";
