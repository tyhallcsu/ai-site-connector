Changed only:

- [includes/class-export-bundle.php](https://github.com/tyhallcsu/ai-site-connector/blob/b3fd47ac7f9023ea1b48e25e9877186d8d594983/includes/class-export-bundle.php): added `offloaded` to media audit `sum_keys`.
- [tests/phpunit/test-export-bundle-offloaded.php](https://github.com/tyhallcsu/ai-site-connector/blob/b3fd47ac7f9023ea1b48e25e9877186d8d594983/tests/phpunit/test-export-bundle-offloaded.php): five cases exercising actual build/section/collect through a mocked audit boundary, including 500+1 pagination, later-page offloaded media, single-page and truncation controls.

Verification:

- **Before:** three expected counter failures; two controls passed.
- **After:** five tests passed, 100 assertions, including scan budgets and deterministic data/hash checks.
- Syntax, scoped PHPCS, and `git diff --check` passed.
- Full PHPUnit: 2,155 tests, eight errors—one webhook test and seven uninstall permission errors. Full suite is not green; live WordPress integration was not run.

No commits, GitHub writes, extra workers, or handoff/worklog edits. Existing vendor symlink preserved.
