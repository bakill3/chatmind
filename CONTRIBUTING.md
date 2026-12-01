# Contributing to ChatMind

Thanks for your interest! A few guidelines keep the project easy to work on.

## Principles

- **Zero runtime dependencies.** No Composer packages, no npm build step, no CDNs.
  Plain PHP 8.1+, vanilla JS and CSS.
- **Privacy first.** Never add telemetry, third-party requests or anything that
  sends conversation data anywhere except the configured model server.
- **Every user-facing string is translated.** Add keys to both `lang/en.php` and
  `lang/pt.php` (a test enforces this).

## Getting started

```bash
php bin/chatmind doctor   # check your environment
php bin/chatmind serve    # http://127.0.0.1:8000
php tests/run.php         # run the test suite
```

Never commit real chat exports. Use `samples/` (fictional) or synthetic fixtures in tests.

## Pull requests

1. Keep changes focused. One feature or fix per PR.
2. Add or update tests in `tests/` for parser, analyzer or prompt changes.
3. Make sure `php tests/run.php` passes and pages work in both light and dark themes.
4. Describe *why* the change is needed, and include screenshots for UI changes.

## Adding an import format

Add a `parseXxx()` method to `app/Chat/Parser.php` returning the normalized shape
documented at the top of that file, detect it in `parseFile()`, and add tests with
a small synthetic sample.
