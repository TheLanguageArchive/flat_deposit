# FLAT Deposit icon editing copies

These SVG files are **editing/reference copies only**.

The active icons rendered by the module are defined inline in
`flat_deposit.module`:

- `flat_deposit_svg_icon()` contains the small 24×24 button icons.
- `flat_deposit_bundle_status_icon()` contains the larger 64×64 bundle status
  illustrations.

Changing an SVG in this folder will not change the UI by itself. After editing
one of these files, copy the relevant inner SVG markup back into
`flat_deposit.module`, then clear Drupal caches.

The files are kept here so icons can be edited with an SVG editor instead of
inside PHP strings.
