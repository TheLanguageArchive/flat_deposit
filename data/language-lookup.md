# Building the CMDI language lookup

The autocomplete uses `data/language-lookup.php` when it is installed. It
contains the active ISO 639-3 codes and reference names from
[SIL International](https://iso639-3.sil.org/), plus alternate names from SIL's
name index and the ISO-mapped entries in [Glottolog 5.3](https://glottolog.org/meta/downloads)
(Hammarström, Forkel, Haspelmath and Bank, 2026, CC BY 4.0). Glottolog names
are search aliases and do not add codes or change the saved reference name.

Download the [SIL code table](https://iso639-3.sil.org/sites/iso639-3/files/downloads/iso-639-3.tab),
the [SIL name index](https://iso639-3.sil.org/sites/iso639-3/files/downloads/iso-639-3_Name_Index.tab),
and the [Glottolog 5.3 Turtle export](https://zenodo.org/records/21681980/files/glottolog_language.ttl.gz?download=1).
From the module directory, run:

```sh
php scripts/build-language-lookup.php /path/to/iso-639-3.tab \
  /path/to/iso-639-3_Name_Index.tab /path/to/glottolog_language.ttl.gz
```

When running from a source checkout outside Drupal, add the path to Drupal's
`vendor/autoload.php` as the fourth argument. The builder uses Drupal's
existing EasyRdf dependency and writes the file atomically.

Generate or install the output on the target installation. The output is
ignored by Git because [SIL's terms](https://iso639-3.sil.org/code_tables/download_tables#termsofuse)
permit use in software and restrict redistribution of the code set. Source-only
installations use the [Debian lookup](iso-codes/README.md) until the local
file is generated. Autocomplete makes no requests to either data provider.
