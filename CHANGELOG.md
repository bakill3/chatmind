# Changelog

## Unreleased
- Photo descriptions skip animated stickers (the vision server answered them with an error that stalled the queue), and a server error right after a model swap is retried once
- Background jobs wait while memory or disk is short, and jobs that load a second model wait while you are drafting, so the reply model keeps the GPU. Replies are never throttled and the model is never downgraded (`BG_MIN_MEMORY_MB`)
- Default model for 8 GB GPUs is now `qwen3.5:9b`, chosen in a four-model benchmark and confirmed on a sealed test set; `LLM_FALLBACK_MODEL` (e.g. `qwen3:8b`) takes over if the default is missing or does not fit in memory
- Four drafts per reply, the streamed one included, ranked together; drafts in a dialect you never write (Brazilian forms for a European Portuguese writer) or with times, days or numbers nobody mentioned rank last
- Drafts that run on into the chat transcript ("Them: ...") are cut
- Semantic search: messages, voice-note transcripts and photo descriptions are embedded locally (`EMBED_MODEL`, default `embeddinggemma`) and fused with full-text search, so paraphrases and other languages are found
- Photos are described and their text read by a local vision model (`VISION_MODEL`, default `gemma4:e4b`), searchable and visible to the drafting model
- Voice notes are transcribed with faster-whisper and used in search, "Ask your chats" and drafts
- Shadow Mode separates a different decision from a style miss and scores style only where the draft meant the same thing
- Lab: rate drafts after the blind pick (would you send it, what is off), head-to-head duels between runs, a word-only judge, a sealed final split, best-of-k analysis and the `v4-rerank` variant
- `export-training` and `tools/finetune/train_qlora.py` for a LoRA adapter on your own replies, held out from every test set, with all caches on a drive of your choice
- Account safety: deleting an account needs the password and the typed email, always takes a backup first, and every step is in an audit trail; daily backups; tests can never open the real database
- Telegram full account export import; send replies through WhatsApp with a confirmation step; read-only MCP server; per-chat AI policy (default, isolated, excluded)
- WhatsApp session files are encrypted at rest; only one bridge runs at a time
- One-step Windows installer with a desktop shortcut; `serve --open`
- Replies on reasoning models (qwen3 and similar) skip the hidden thinking step on Ollama: about 1s instead of 15-30s
- Personal questions are never answered yes or no for you unless you say so in "What do you want to say?"; drafts that loop are trimmed
- Replies sound more like you: similar past exchanges are retrieved from all your chats and used as examples, and the prompt no longer pushes generic slang
- Personal messages are detected (EN/PT): no jokes or swearing, no deciding for you, and an automatic rewrite if the model laughs anyway
- Edited drafts are saved with the original and fed back as corrections
- Drafts are matched to your casing, period and emoji habits, with a style score shown under each reply
- `bin/chatmind style-test` measures drafts against your real replies; `bin/chatmind export-dataset` writes JSONL for LoRA fine-tuning
- WhatsApp linking retries the desktop profile before falling back, so full history comes through
- Soft glass redesign: frosted panels over ambient color, system blue accent, light mode by default
- WhatsApp media sync (photos, videos, voice notes, stickers, documents) with inline playback and range requests
- Profile pictures for synced chats
- Sidebar and dashboard update by themselves when chats sync; attachments fill in while a chat is open
- Deleting an account also unlinks WhatsApp and removes synced files
- Live WhatsApp sync: connect by QR code (linked device), automatic history import, new messages streamed into their conversations, live transcript updates with notifications
- Cross-conversation learning: a writing profile measured across all chats, approved replies shared between chats, and an optional AI personality read used in every prompt
- Versioned database migrations (existing databases upgrade automatically)
- Messages are ordered by timestamp, so out-of-order synced history displays correctly
- Instagram and Facebook Messenger imports (`message_N.json`, or a zipped thread), with Meta's double-encoded text repaired
- Real book covers in the persona picker (self-hosted, with typographic fallback)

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
