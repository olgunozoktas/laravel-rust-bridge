# Dev packages: Pest 5 and PHPUnit 13

Date: 2026-12-06 03:37 +0200. Agent: claude.

- **What changed:** `require-dev` now allows `pestphp/pest` `^3.0|^4.0|^5.0` and `phpunit/phpunit` `^11.0|^12.0|^13.0`.
  The lock file moves Pest from v4.7.8 to v5.3.7 and PHPUnit from 12.5.33 to 13.4.7. PHPUnit cannot reach 13.5.1:
  `pestphp/pest` v5.3.7 conflicts with `>13.4.7`, and `orchestra/testbench-core` v11.6.2 conflicts with `>=13.5.0`.
  The older majors stay allowed, because Pest 5 needs PHP 8.4 and the package supports PHP 8.2.
- **The command:** `php -d extension=./target/release/liblaravel_rust_image_variants.dylib vendor/bin/pest --list-tests`
  loads every test file without a run.
- **When to run it:** after each Pest or PHPUnit update, before the first test run.
- **What it must never do:** never remove the older majors from the constraints while `composer.json` allows PHP 8.2.
