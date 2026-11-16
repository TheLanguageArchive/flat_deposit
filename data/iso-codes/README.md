# ISO 639-3 autocomplete data

This is the fallback for installations without the [generated SIL and
Glottolog lookup](../language-lookup.md).

`iso_639-3.json` is the unmodified ISO 639-3 JSON from
[Debian iso-codes 4.20.1](https://deb.debian.org/debian/pool/main/i/iso-codes/iso-codes_4.20.1.orig.tar.xz).
The iso-codes project credits SIL International as the ISO 639-3 maintenance agency.
The JSON is copyright 2016 Dr. Tobias Quathamer and distributed under
[LGPL-2.1-or-later](LGPL-2.1-or-later.txt), as recorded in the source release's
`REUSE.toml`.

To update the lookup, replace this file with `data/iso_639-3.json` from the chosen
[iso-codes release](https://salsa.debian.org/iso-codes-team/iso-codes/-/tags)
and update the source version above.
