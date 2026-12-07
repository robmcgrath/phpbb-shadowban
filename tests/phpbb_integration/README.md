# phpBB 3.3.19 database tests

These tests use phpBB's own `phpbb_database_test_case` and require its PHPUnit
development dependencies, a working PHP SQLite3 extension, and the phpBB
3.3.19 source checkout used as the test harness.

1. Check out the `release-3.3.19` phpBB source and install its development
   dependencies as described in `tests/RUNNING_TESTS.md`.
2. Make this extension available at
   `phpBB/ext/robmcgrath/shadowban` in that checkout so the test harness can
   discover its migration.
3. From the phpBB checkout root, run:

   ```sh
   phpBB/vendor/bin/phpunit --bootstrap tests/bootstrap.php /path/to/phpbb-shadowban/tests/phpbb_integration
   ```

The test creates data only in phpBB's disposable unit-test database. It covers
database-backed visibility predicates and counters, last-post selection,
notification suppression, sender-only PM recipient storage, and service-level
shadowban transitions/permissions. It does not cover live HTTP/CSRF requests,
attachments, feeds, or concurrency.

The repository's small standalone checks can be run with:

```sh
php tests/visibility_predicate_test.php
php tests/pm_suppression_test.php
```
