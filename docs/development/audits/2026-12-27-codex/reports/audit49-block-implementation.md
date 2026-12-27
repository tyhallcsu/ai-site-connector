Implemented only the depth-truncation fix.

Files:
- [includes/class-block-edit.php](https://github.com/tyhallcsu/ai-site-connector/blob/b3fd47ac7f9023ea1b48e25e9877186d8d594983/includes/class-block-edit.php): records omitted descendants separately from the stop signal, preserving later siblings and row-limit stopping.
- [tests/phpunit/test-mcp-block-paths.php](https://github.com/tyhallcsu/ai-site-connector/blob/b3fd47ac7f9023ea1b48e25e9877186d8d594983/tests/phpunit/test-mcp-block-paths.php): covers exact depth, deeper trees, MCP parity, later siblings, and row limits.

Checks:
- **Before fix:** 8 tests, 262 assertions; exactly 2 depth-truncation failures.
- **After fix:** same tests pass; with permission tests, 14 tests and 278 assertions pass.
- Syntax, applicable PHPCS/PHP 7.4 compatibility checks, and `git diff --check` pass.

Limitations: runtime testing used PHP 8.4. Full suite completed with 2,155 tests and 8 errors outside this scope: one webhook fixture error and seven uninstall filesystem-permission errors.

No GitHub writes, commits, pushes, merges, extra workers, or handoff/worklog edits.
