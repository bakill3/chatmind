<div align="center">

<img src="public/assets/img/favicon.svg" width="72" height="72" alt="ChatMind logo">

# ChatMind

Replies that sound like you, written by an AI that runs on your own machine.

[![CI](https://github.com/bakill3/chatmind/actions/workflows/ci.yml/badge.svg)](https://github.com/bakill3/chatmind/actions/workflows/ci.yml)
![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777bb4?logo=php&logoColor=white)
![Dependencies](https://img.shields.io/badge/dependencies-0-success)
![Local first](https://img.shields.io/badge/local--first-no%20cloud-007aff)
![Models](https://img.shields.io/badge/works%20with-Ollama%20·%20llama.cpp%20·%20LM%20Studio-black)

<img src="docs/demo.gif" alt="A reply being generated in the Reply Studio and approved" width="100%">

</div>

ChatMind connects to your WhatsApp (scan a QR code once) or imports WhatsApp, Telegram and Instagram exports. It measures how you write in every chat: how long your messages are, whether you start in lowercase, which emoji you use, how you laugh, how often you send two or three messages in a row. Then a local language model drafts replies that follow those habits. When you approve a reply, it becomes an example for the next one.

Everything runs on hardware you control. The only network request ChatMind makes is to the model server you point it at.

<p align="center">
  <img src="docs/screenshots/landing.png" alt="Landing page" width="49%">
  <img src="docs/screenshots/synced-chat.png" alt="A synced WhatsApp group with a photo and a voice note" width="49%">
</p>

## Quick start

You need PHP 8.1 or newer and an OpenAI-compatible model server. [Ollama](https://ollama.com) is the easiest. There is no Composer, npm build or database server to set up; ChatMind creates a SQLite file on first run.

```bash
git clone https://github.com/bakill3/chatmind.git && cd chatmind
ollama pull gemma3:4b          # about 3 GB
php bin/chatmind serve         # http://127.0.0.1:8000
```

Create an account, then click **Connect WhatsApp** and scan the QR code with your phone, or click **Load demo chat** to try it with a fictional conversation. If something looks off, `php bin/chatmind doctor` checks PHP extensions, storage, the database and the model server.

On Windows, one script installs everything that is missing (PHP, Ollama, Node.js), downloads the model and puts a ChatMind shortcut on the desktop. After that, double-click the shortcut or `ChatMind.cmd` to start the app and open it in your browser:

```powershell
powershell -ExecutionPolicy Bypass -File scripts\install-windows.ps1 -Model qwen3.5:9b
```

WhatsApp sync needs [Node.js 20+](https://nodejs.org). `serve` installs and starts the sync bridge on its own the first time. Without Node, everything except live sync still works.

<details>
<summary>Docker (app, WhatsApp bridge and Ollama)</summary>

```bash
docker compose up -d           # http://localhost:8000
```

The first start downloads `gemma3:4b` into a volume. To use another model, run `LLM_MODEL=qwen3:8b docker compose up -d`. For an NVIDIA GPU, uncomment the `deploy` block in [`docker-compose.yml`](docker-compose.yml).

</details>

<details>
<summary>llama.cpp, LM Studio and other servers</summary>

Set `LLM_BASE_URL` in `.env` to any OpenAI-compatible `/v1` endpoint:

| Server | `LLM_BASE_URL` |
|---|---|
| Ollama | `http://127.0.0.1:11434/v1` |
| llama.cpp `llama-server` | `http://127.0.0.1:8080/v1` |
| LM Studio | `http://127.0.0.1:1234/v1` |
| vLLM, LocalAI | your server's `/v1` URL |

[`scripts/`](scripts) has helpers that install `llama-cpp-python` with a small model.

</details>

<details>
<summary>Apache, XAMPP or shared hosting</summary>

Point the document root at `public/`. If the project folder has to be the web root, the root `.htaccess` forwards requests to `public/` and blocks code, `.env` and the database. Serve it from a domain or subdomain root, not a path like `/chatmind/`. For MySQL or MariaDB, set `DB_DRIVER=mysql`; the schema is created on first run. Run `php bin/chatmind bridge` next to it for WhatsApp sync.

</details>

## WhatsApp, synced live

ChatMind links to WhatsApp the same way WhatsApp Web does. You open *Linked devices* on your phone, scan the code, and your chats and groups import with their names, profile pictures, photos, videos, voice notes and documents. New messages show up in ChatMind within a few seconds. If the chat is open, the message appears in the transcript with a notification, and new chats appear in the sidebar without a reload.

<p align="center">
  <img src="docs/screenshots/whatsapp-connect.png" alt="Connect WhatsApp with a QR code" width="49%">
  <img src="docs/screenshots/dashboard.png" alt="Dashboard with synced chats and profile pictures" width="49%">
</p>

The sync runs in a small local process ([`bridge/whatsapp`](bridge/whatsapp)) built on [Baileys](https://github.com/WhiskeySockets/Baileys), an open-source WhatsApp Web client. It talks only to your ChatMind. Media downloads in the background, newest first, and files that WhatsApp's servers no longer keep are requested again from your phone. Disconnecting removes ChatMind from your linked devices and deletes its session files. Baileys is unofficial, so treat this as a personal, local tool.

Exports still work if you prefer them: WhatsApp `.txt` and `.zip` (iOS and Android, 12 or 24 hour clocks, any date order), Telegram's `result.json`, and Instagram or Messenger's `message_1.json` from *Download your information*.

## Replies in your voice

Paste what someone sent, or leave the box empty to answer the latest message. You can also say what you want the reply to get across, for example "say yes but suggest Sunday". The reply streams in as the model writes it. Approve it, copy it, edit it, ask for another version, or mark it as "not like me".

<p align="center">
  <img src="docs/screenshots/conversation-light.png" alt="Reply Studio in light mode" width="49%">
  <img src="docs/screenshots/conversation-dark.png" alt="Reply Studio in dark mode" width="49%">
</p>

The prompt includes your measured habits, your recent messages and the replies you approved. Tones (warmer, playful, direct, formal, apologetic), length and creativity adjust the result. ChatMind tells the model never to claim it is an AI, never to invent plans, and to swear only if you do in that chat. Replies come back in the language of the conversation, and reasoning models such as qwen3 have their hidden "thinking" removed from the stream.

It also learns across chats. Your writing profile combines every conversation, so a new chat with three messages still gets your usual style, and a reply you approve in one chat is used as an example in the others. In Settings you can ask the model to describe your personality, humor and recurring expressions; every reply uses that description too.

<p align="center">
  <img src="docs/screenshots/writing-profile.png" alt="Writing profile and personality summary" width="49%">
  <img src="docs/screenshots/personas.png" alt="Persona lenses with book covers" width="49%">
</p>

Persona lenses add short communication principles paraphrased from 25 books, from *Never Split the Difference* to *Meditations*. In my tests, *Never Split the Difference* reliably made replies acknowledge the other person's feelings first, while lenses close to your existing style change less.

### Getting the voice right

Small local models drift toward a generic chat voice ("HAHA seriously? nah man"), so ChatMind does a few things to keep them close to how you actually write:

- **Similar past replies.** Before writing, it searches all your history for moments when someone said something like the message you're answering, and shows the model what you replied then.
- **Personal messages get handled differently.** "Do you think we could be together?" is not a joke prompt. ChatMind spots messages like that (in English and Portuguese), turns off laughing and swearing, and tells the model not to answer yes or no for you. If the model laughs anyway, the draft is thrown away and rewritten. To give a real answer, type it in "What do you want to say?"
- **Your edits count.** If you change a draft before approving it, the before and after are both saved and shown to the model next time as a correction.
- **Post-processing.** Drafts are adjusted to your casing, final-period and emoji habits, and each one gets a score showing how close it is to your style.

To measure all of this, `php bin/chatmind style-test <id>` hides your last real replies in a chat, generates new ones from the history before them, and prints both side by side with scores. Use it to compare models: a 7–8B model like `qwen3:8b` follows the voice noticeably better than a 4B one.

For the closest match, fine-tune. `php bin/chatmind export-training --user=ID` writes your replies from every chat (except chats with AI turned off, and never the replies the benchmarks test on) as chat-format JSONL, and [`tools/finetune/train_qlora.py`](tools/finetune/train_qlora.py) turns it into a LoRA adapter that Ollama loads on top of the base model. Point `--dir` at a drive with room: caches, checkpoints and the adapter all go there.

Shadow Mode drafts a reply in the background whenever someone messages you, and compares it with what you actually send from your phone. Nothing is sent. Settings shows how often the draft sounded like you, counted only over the times it meant the same thing: a draft that decided something different is a different decision, not a style miss.

## Insights

Every conversation gets statistics as soon as it's imported, with no model involved: who sends more messages, who starts conversations, median reply times, messages per turn, a weekday and hour heatmap, messages per month, the longest daily streak, top emoji and signature words. An optional AI read summarizes the relationship, recurring topics and the dynamic between you, with one tip.

<p align="center">
  <img src="docs/screenshots/insights.png" alt="Insights tab" width="70%">
</p>

Press Ctrl+K anywhere to search every message you've imported and jump to the exact spot in the chat. Search matches words and meaning: "birthday dinner" also finds "jantar de anos". Voice notes are transcribed and photos described (with any text in them read), so both are searchable too.

"Ask your chats" answers questions from your messages and cites the ones it used; if they don't say, it says so. The Time Machine shows any day across all your chats, with a calendar of how much you talked and a cited summary of the day.

<p align="center">
  <img src="docs/screenshots/palette.png" alt="Search across all conversations" width="70%">
</p>

The interface comes in English and Portuguese, in light and dark, and works on phones.

<p align="center">
  <img src="docs/screenshots/landing-dark.png" alt="Landing page in dark mode" width="54%">
  <img src="docs/screenshots/mobile-chat.png" alt="Chat on a phone" width="20%">
  <img src="docs/screenshots/mobile-sidebar.png" alt="Sidebar on a phone" width="20%">
</p>

## How it works

```mermaid
flowchart LR
    W[WhatsApp linked device] --> BR(Bridge)
    E[Exports: WhatsApp, Telegram, Instagram] --> P(Parser)
    BR -->|messages, media, avatars| DB[(SQLite or MySQL)]
    P --> DB
    DB --> A(Analyzer)
    A --> I[Insights]
    A -->|fingerprint per chat and across chats| PB(Prompt builder)
    R[(Approved replies)] --> PB
    U[Their message, your intent, tone] --> PB
    PB --> L{{Local LLM}}
    L -->|streamed tokens| S[Reply Studio]
    S -->|approve| R
```

Messages are stored once, with WhatsApp's own IDs, so history that arrives twice is not duplicated. They are ordered by timestamp because synced history arrives out of order. Statistics are recomputed lazily after new messages arrive. The prompt sends the conversation as a labeled transcript, which small local models follow far better than alternating chat turns, after a list of measured habits like this one:

```text
Measured writing habits of "Alex Morgan" (from 529 real messages in this chat):
- Typical length: about 3.9 words per message.
- Often sends 2 short messages in a row. You may split the reply into 2-3 short lines.
- Usually starts messages in lowercase.
- Rarely ends messages with a period.
- Laughs by writing "haha".
```

I tested it with `gemma3:4b` (fast, fine on a laptop CPU), `qwen3:8b` and `qwen3.5:9b`. On an 8 GB GPU `qwen3.5:9b` sounds most like the user in blind benchmarks, with `qwen3:8b` as a good fallback (see [docs/evaluation.md](docs/evaluation.md)). Each user can pick a model in Settings.

## Privacy and security

ChatMind has no cloud component, telemetry, CDN or third-party font. Uploaded exports are parsed from PHP's temporary file and deleted; only the messages are kept. Synced media and profile pictures live in `storage/`, outside the web root, and are served only to their owner.

Every form and API call checks a CSRF token. Session cookies are `HttpOnly` and `SameSite`, the session ID changes on login, and failed logins are rate limited. Pages send a strict Content-Security-Policy with no inline scripts. Every query is scoped to the logged-in user, and the test suite checks that one user can't read, search, rename or delete another user's data or files. The model endpoint comes from `.env`, so users can't make the server call arbitrary URLs. The bridge authenticates with a key generated into `storage/`, and the file paths it reports are validated before ChatMind accepts them.

You can export all your data as JSON or delete your account in Settings. Deleting the account also removes synced files and unlinks WhatsApp. Set `ALLOW_REGISTRATION=false` once your own account exists. Security reports go through [SECURITY.md](SECURITY.md).

## Configuration

Copy `.env.example` to `.env` if you want to change defaults. Environment variables override the file.

| Variable | Default | Meaning |
|---|---|---|
| `LLM_BASE_URL` | `http://127.0.0.1:11434/v1` | OpenAI-compatible API base URL |
| `LLM_MODEL` | `gemma3:4b` | Default model; users can override it |
| `LLM_FALLBACK_MODEL` | (none) | Used if the default model is missing or fails to load, e.g. `qwen3:8b` |
| `LLM_API_KEY` | empty | Bearer token, if the server needs one |
| `LLM_TIMEOUT` | `120` | Seconds of silence before a request gives up |
| `LLM_MAX_TOKENS` | `1500` | Token budget per request, including hidden reasoning |
| `DB_DRIVER` | `sqlite` | `sqlite` or `mysql` |
| `DB_PATH` | `storage/chatmind.sqlite` | SQLite file |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | | MySQL or MariaDB connection |
| `ALLOW_REGISTRATION` | `true` | Set to `false` after creating your account |
| `APP_LOCALE` | `en` | Default language for visitors (`en`, `pt`) |
| `UPLOAD_MAX_MB` | `30` | Largest import accepted |
| `SYNC_MEDIA` | `1` | Set to `0` to sync messages without downloading media |
| `MEDIA_MAX_MB` | `64` | Larger WhatsApp files are skipped |
| `EMBED_MODEL` | `embeddinggemma` | Embedding model for semantic search (`ollama pull embeddinggemma`); `off` keeps full-text search only |
| `VISION_MODEL` | `gemma4:e4b` | Model that describes photos and reads their text (`php bin/chatmind describe`) |
| `BG_MIN_MEMORY_MB` | `3072` | Background jobs (photo descriptions, transcription, indexing, Shadow drafts) wait while less memory than this is free. Replies you ask for are never held back |
| `SHADOW_MODEL` | `LLM_MODEL` | Faster model for Shadow Mode's background drafts |
| `WHISPER_MODEL`, `WHISPER_DEVICE` | `small`, `cpu` | Voice-note transcription (faster-whisper in `storage/py/venv`) |

## Project layout

```text
app/Chat/         parser, analyzer, prompt builder, sync, media, profile, personas
app/Controllers/  auth, dashboard, conversations, replies (streaming), connections, media
app/Http/         router, auth, CSRF, bridge key, security headers
app/Llm/          OpenAI-compatible client and the <think> filter
bridge/whatsapp/  Node service that links WhatsApp and pushes messages, media and avatars
bin/chatmind      serve, bridge, doctor, migrate
database/         base schemas and numbered migrations
lang/             English and Portuguese
public/           front controller, CSS, JavaScript, fonts, book covers
samples/          the fictional demo chat and the script that generates it
tests/            dependency-free test runner and suites
views/            PHP templates
```

## Development

```bash
php tests/run.php              # 48 tests
php bin/chatmind doctor        # environment check
php bin/chatmind style-test 3  # score drafts against your real replies in chat 3
node samples/generate-demo.js  # rebuild the demo chat
```

CI lints PHP and JavaScript, runs the tests and an HTTP smoke test on PHP 8.1 to 8.4, and builds and starts the Docker image. To add a language, copy `lang/en.php` to `lang/xx.php` and register it in `app/I18n.php`; a test fails if any key is missing.

## Roadmap

- [x] Live WhatsApp sync with media and profile pictures
- [x] Writing profile and approvals shared across conversations
- [x] Streaming replies, intent, tones and persona lenses
- [x] Insights, search, folders
- [x] WhatsApp, Telegram and Instagram imports
- [ ] Instagram live sync through a browser extension
- [x] Style test and fine-tuning dataset export
- [x] Benchmarks with a sealed test set, two independent judges and blind human tests
- [x] Shadow Mode, semantic search, voice notes, photos, Ask your chats, Time Machine
- [x] MCP server, Telegram account import, send through WhatsApp
- [ ] Results of a LoRA fine-tune against the best base pipeline
- [ ] Several reply drafts side by side
- [ ] Signal and Slack exports

## License

Copyright © 2025 Gabriel Deodato Leite Brandão. All rights reserved. See [LICENSE](LICENSE).

The bundled [Inter](https://rsms.me/inter/) font uses the [SIL Open Font License 1.1](public/assets/fonts/LICENSE-Inter.txt). Book covers come from [Open Library](https://openlibrary.org). The demo conversation, the people in the screenshots and their profile pictures are fictional.
