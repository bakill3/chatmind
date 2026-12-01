# Changelog

## 2.0.0: complete rewrite

### Added
- Streaming replies (Server-Sent Events) with stop, edit, copy and "another take"
- Measured **style fingerprint** (length, casing, punctuation, emoji, laughter, bursts, openers)
- Approved replies are stored and reused as few-shot examples (previously a stub)
- Intent mode ("what do you want to say?"), tone presets and length control
- Persona lenses: 25 books with paraphrased principles (previously 10, and never loaded)
- Insights dashboard: share of voice, reply times, initiations, heatmap, timeline, streaks, emoji, words
- Optional AI relationship read using the local model (JSON mode with automatic fallback)
- Command palette (Ctrl+K) searching every imported message, jump-to-message
- WhatsApp `.zip`, iOS 12h exports, Telegram JSON and plain transcript imports
- "You are" participant selector, folders, inline rename, conversation delete
- Monochrome design system (self-hosted Inter, hairline borders, single accent), bento landing page, dark/light themes, responsive layout, English + Portuguese UI
- Settings: per-user model, language, JSON data export, account deletion
- Zero-config SQLite (MySQL still supported), auto-migrations
- `bin/chatmind` CLI (`serve`, `doctor`, `migrate`), Docker + Ollama compose file
- Test suite (parser, analyzer, prompts, auth scoping, router, i18n) and GitHub Actions CI
- Fictional demo conversation with a reproducible generator

### Security
- CSRF enforced on every state-changing request (helpers previously existed but were unused)
- Redirects now stop execution (previously pages kept running after `Location:` headers)
- Session regeneration on login, hardened cookies, rate-limited login
- Strict Content-Security-Policy and security headers, errors no longer displayed in production
- Raw uploads are no longer stored on disk
- Chart tooltips render untrusted participant names as text only
- MySQL-safe LIKE escaping for search; idle-based timeout for long streams

### Removed
- jQuery, Bootstrap and CDN-hosted fonts and icons
- Four duplicated WhatsApp parsers, replaced by one tested parser

## 1.0.0
- Initial release: WhatsApp TXT import, conversation viewer, AI reply generator.
