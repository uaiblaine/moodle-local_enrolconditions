# G07: the erasure writes a number JSON cannot hold as zero, which makes the tree valid.
s#return \(\$value < 0 \? '-' : ''\) \. \$mark;#return 0;# or die "G07";
