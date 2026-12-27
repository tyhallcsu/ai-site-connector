Updated only [test-content-trash-restore.php](../../../../../tests/phpunit/test-content-trash-restore.php): guarded both reflection `setAccessible()` calls with `PHP_VERSION_ID < 80100`, matching the existing repo pattern and retaining PHP 7.4/8.0 accessibility.

Passed on PHP 8.4.24:

- Focused `ContentTrashRestoreTest`: 6 tests, 36 assertions.
- File syntax check and repository PHPCS rules.
- `git diff --check`.

No PHP 8.5 binary found; actual 8.5 verification requires CI. Assertions and deprecation handling are unchanged. No production/docs edits, full-suite run, commits, or remote writes.
