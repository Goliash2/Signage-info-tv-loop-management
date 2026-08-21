# Themes

`assets/admin.css` carries the layout and a neutral default palette. A theme is
a small file loaded *after* it that overrides custom properties only — it never
restates layout rules.

## Using one

```php
// backend/conf/conf.local.php
'app' => [
    'theme'          => 'cvut',
    'brand_name'     => 'Plasma',
    'brand_subtitle' => 'Informační obrazovka',
    'brand_logo'     => '/assets/brand/logo.svg',
    'operator'       => 'Your department, Your organisation',
],
```

`theme` maps to `assets/themes/<name>.css`. Only `[a-z0-9_-]` is accepted, and
a missing file is ignored, so a typo degrades to the default look rather than
breaking the page.

## Writing one

Copy `cvut.css` and change the values. The properties worth setting:

| Property | Meaning |
|---|---|
| `--brand` | Primary colour: header, buttons, active tab |
| `--brand-dark` | Hover state for the above |
| `--brand-light` | Tinted background for secondary buttons |
| `--page-bg` | Flat colour behind the content cards |
| `--page-bg-image` | Optional `url(...)`, e.g. a tiled texture |
| `--topbar-bg` | Header background if it should differ from `--brand` |
| `--text`, `--text-muted`, `--border` | Typography and rules |

## Brand images

`assets/brand/` is git-ignored on purpose. Logos and background textures
usually belong to an organisation and should not be redistributed with the
source. Put yours there on the installation that needs them; everything stays
functional when the directory is empty.
