# Changelog

## 1.5.0

### Added

- Report element queries on the left side of Twig's Elvis operator `?:`, such
  as `review.mobileImage.eagerly().one() ?: review.image.one()`. Twig compiles
  `a ?: b` to `a ? a : b`, so the query runs a second time whenever it finds
  something. The errors use their own identifier, `craftcms.twigElvisQuery`,
  so a project can ignore them separately from `craftcms.twigNullCoalesceQuery`.
  They use the same check for what runs a query as the `??` errors, and give
  the exact rewrite: in a `{% set %}`, set the query result first and apply
  `?:` to the variable; elsewhere, set it in a variable before the tag, under
  the conditions the expression runs under. A `?: null` after `one()` or
  `?: []` after `all()` is dropped, as the query returns that anyway. See
  [docs/rules/twig-elvis-query.md](docs/rules/twig-elvis-query.md).
- The regression suite in `tests/twig-null-coalesce` covers the `?:` errors,
  and cases can check the identifiers of the errors.

### Changed

- When a tag has both `??` and `?:` errors, the message counts both, so that
  one fix is applied per run.

## 1.4.0 and earlier

See the Git history.
