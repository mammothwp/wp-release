# Changelog

## [1.2.0] - 2026-11-26

### Fixed

- Freemius calls (`deploy-freemius` upload and free-zip download) follow redirects (`curl -L --max-redirs 5`). Freemius answers the zip
  download with a 302 to signed storage; the job used to fail with "Freemius answered HTTP 302". The Authorization header is never
  forwarded to the redirect host (no `--location-trusted`; covered by a test). The download must end in HTTP 200, anything else fails with
  the body. The generic HTTP client (wordpress.org) also gets `--max-redirs 5`.

### Added

- `mmwp-release lint-headers`: validates the source tree's main file headers and readme.txt without building (for ci-templates
  `lint:headers`). Header checks, also run by `build` on the built tree: Plugin URI must differ from Author URI (scheme, `www.`, trailing
  slash and case ignored; wordpress.org rejects equal values), the main file must not carry the core `Tested up to:` header (Plugin Check
  `plugin_header_tested_up_to_not_allowed`; `WC tested up to:` is fine), and Version must equal the readme Stable tag.

### Removed

- `status` no longer prints `on_github` and `release_github_would`.
- `release-github` is gone (it was unused by ci-templates).
- GitHub Releases support, entirely (GitHub is a push mirror only: no GitHub Releases, no GitHub API, no `GITHUB_TOKEN`): the
  `release-github` command, `Github\GithubReleaser` / `GithubClient`, the release step and `release_github` result key of `all`, exit
  code 40, `GITHUB_TOKEN` secret masking, `MMWP_GITHUB_OWNER` / `MMWP_GITHUB_REPO`, the `github_repo` key of `mmwp-release.json`,
  `Config::repoName()`, their tests and docs. Breaking for jobs that call `release-github` (the command no longer exists).

## [1.1.0] - 2026-11-14

### Added

- Free build for plugins with a Pro/Freemius side. `MMWP_FREE_BUILD` = `ours` (default) | `freemius`. With `ours`, `build` writes the
  wordpress.org free zip as `<slug>.zip`: `@fs_premium_only` paths, `*__premium_only` files/functions/`if` blocks and readme
  `<fs_premium_only>` blocks are stripped, the `// @mmwp-sdk-begin` / `// @mmwp-sdk-end` region is replaced, `freemius/wordpress-sdk` is
  removed with `composer remove --update-no-dev`, and the result is leak-checked (exit 11 on any finding). With `freemius` the build is
  the full tree as before. Plugins without a Pro side are built byte-for-byte as before.
- `mmwp-release build --full`: always build the full tree (the Freemius upload).
- `mmwp-release check-free <zip|dir>`: leak check of a free build; plugin rules and allow-list in `mmwp-free.json` or composer.json
  `extra.mmwp-release.free`.
- `mmwp-release deploy-wporg --zip=<path>`: deploy that zip instead of `dist/<slug>/`; validates the top folder (the slug) and that the
  header Version equals the readme Stable tag; same idempotency.
- Requires `mammothwp/ci-templates` to default `MMWP_FREE_BUILD=ours` and to call `build --full` in the Freemius upload job (separate MR).
- `mmwp-release deploy-freemius` (`--dry-run`, `--upload-only`): generic port of Share Checkout's `bin/deploy-freemius.sh`,
  `parse-freemius-tag.php`, `write-freemius-env.sh` and `check-upload-zip.sh`. Uploads the full build plus a generated config file as a
  pending Freemius version (never releases it), writes `freemius.env` only after a successful upload, then checks Freemius's free zip with
  strict Plugin Check. The constant names and config file name come from `freemius` in `mmwp-free.json`; the secret key goes to curl via a
  0600 header file and is masked everywhere. New exit code 50. Env: `MMWP_FREEMIUS_PRODUCT_ID`, `_PUBLIC_KEY`, `_SECRET_KEY`, `_API`,
  `_UPLOAD_VERSION`, `_UPLOAD_ONLY`.
- Free build (`ours`) no longer ships `composer.lock` (it lists dev packages that are not shipped; `composer.json` + `vendor/` stay). The full
  build is unchanged. `mmwp-free.json` is excluded from every build.

## [1.0.1] - 2026-10-30

### Changed

- Docs cleanup: CI wording made provider-neutral in README and docs.
- Tests: `VendorValidatorTest` builds the fixture plugins' `vendor/` stubs at runtime in a temp dir instead of relying on committed (ignored) `vendor/` trees.

## [1.0.0] - 2026-10-30

- First tagged release (`v1.0.0`); `composer require --dev mammothwp/wp-release` works without `@dev`. Adds `LICENSE` (GPL-2.0) and `authors` metadata; scrubbed internal references for the public mirror.
- CI: the `integration` job only installs PHP extensions that are not already loaded, fixing the `pdo_sqlite` build failure on images that bundle it.
- `build` now validates that the zip ships the plugin's runtime Composer dependencies and fails with exit 11 and a clear message when
  `vendor/autoload.php`, `vendor/composer/autoload_*.php` or the `vendor/<package>/` directory of any package in `composer.lock`
  (non-dev) is missing (e.g. a bare `vendor` line in `.distignore`). It also warns about unanchored `.distignore` entries
  (`tests`, `docs`, `bin`, `README.md`, `composer.lock`, `vendor`) that strip files inside vendor packages, and fails on them with
  `--strict`. Adds `VendorValidator`, fixture plugins (good, vendor-stripping, one missing package) and tests.

- `check` can now test plugins with a `Requires Plugins:` header: dependencies from `MMWP_BROWSER_DEPS` (space/comma separated
  wordpress.org slugs) or `--deps=<slugs>` (overrides the variable) are installed and activated before the plugin under test.
  Without deps, a plugin declaring `Requires Plugins:` fails early with a message naming `MMWP_BROWSER_DEPS`. Plugin Check still
  checks only the plugin under test.

- Add a narrow Plugin Check allow-list for strict mode: `--allow=<regex>` (repeatable), `MMWP_PCP_ALLOW` and `allow` in
  `mmwp-release.json` for `check`, `all` and `deploy-wporg`. Only WARNINGs matching `<code>: <message>` can be allowed (ERRORs never),
  nothing is allowed by default. Allowed findings are reported as `ALLOWED: ...` and counted (`N error(s), M warning(s), K allowed`)
  and ignored by the exit-20 decision and the deploy gate. README documents a recommended `trademarked_term` regex for "MammothWP".

- Initial implementation of `mammothwp/wp-release`: `build`, `check`, `deploy-wporg`, `release-github`, `status` and `all`
  commands, idempotent release model derived from the plugin version (no git tags), fixtures, unit and integration tests,
  CI configuration and documentation.
- Add Mammoth WP package graphics (`docs/assets/banner-*.svg`, `diagram-*.svg`, light and dark, split-panel layout) and the README
  header, badges and "How it works" diagram, following the sibling packages; add `.gitattributes` to keep dev files out of Composer dists.
- Fix `build` shipping CI leftovers (`.cache/composer`, `wp-cli.phar`, tools dir) that made Plugin Check fail with `phar_files`,
  `application_detected` and `hidden_files`: in a git work tree only tracked files are staged (then `.distignore`, then fresh
  no-dev `vendor/`); without git, dot-files/dirs, `*.phar`, `.cache/` and `MMWP_TOOLS_DIR` are excluded. `build` now fails with
  exit 11 and lists the paths when the zip contains hidden files or `*.phar`. Adds `StageFiles`, unit tests and an integration
  test with simulated CI junk.
