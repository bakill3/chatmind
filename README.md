<div align="center">

<img src="public/assets/img/favicon.svg" width="76" height="76" alt="ChatMind logo">

# ChatMind

**Replies that sound exactly like you, written by an AI that never leaves your machine.**

ChatMind imports your WhatsApp or Telegram history, measures *how you actually write*, and drafts replies in your voice with a local LLM. Approve the good ones and it gets better.

[![CI](https://github.com/bakill3/chatmind/actions/workflows/ci.yml/badge.svg)](https://github.com/bakill3/chatmind/actions/workflows/ci.yml)
![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777bb4?logo=php&logoColor=white)
![Zero dependencies](https://img.shields.io/badge/dependencies-0-success)
![Local first](https://img.shields.io/badge/local--first-no%20cloud-ff5a1f)
![Ollama](https://img.shields.io/badge/works%20with-Ollama%20·%20llama.cpp%20·%20LM%20Studio-black)

[Quick start](#quick-start) · [Features](#features) · [How it works](#how-it-works) · [Privacy](#privacy--security) · [Configuration](#configuration)

<img src="docs/screenshots/landing.png" alt="ChatMind landing page" width="100%">

</div>

---

## Why

Most "AI reply" tools give you the same polished, generic assistant voice. That isn't how you text.

ChatMind starts from your real messages. It measures concrete, checkable habits (*starts lowercase 97% of the time · laughs with "haha" · sends ~2 messages per turn · never ends with a period*) and turns them into a **style fingerprint** that conditions every reply. Then it learns from what you approve.

It's self-hosted, runs on the model you choose, and makes no outbound requests besides the one to your model server.

<table>
<tr>
<td width="50%"><img src="docs/screenshots/conversation-dark.png" alt="Reply Studio in dark mode"></td>
<td width="50%"><img src="docs/screenshots/insights-dark.png" alt="Conversation insights"></td>
</tr>
<tr>
<td align="center"><b>Reply Studio</b>: streaming replies in your voice</td>
<td align="center"><b>Insights</b>: who texts first, reply times, heatmap, fingerprint</td>
</tr>
</table>

## Quick start

You need **PHP 8.1+** and an **OpenAI-compatible model server**. [Ollama](https://ollama.com) is the easiest. No Composer, no Node, no database server: SQLite is created automatically.

```bash
git clone https://github.com/bakill3/chatmind.git && cd chatmind
ollama pull gemma3:4b          # ~3 GB, runs on most laptops
php bin/chatmind serve         # → http://127.0.0.1:8000
```

Create an account, click **Load demo chat**, and you're exploring in under a minute. `php bin/chatmind doctor` checks your setup if anything looks off.

<details>
<summary><b>Docker (app + Ollama in one command)</b></summary>

```bash
docker compose up -d           # → http://localhost:8000
```

The first start pulls `gemma3:4b` into a volume. Use another model with `LLM_MODEL=qwen3:8b docker compose up -d`. For an NVIDIA GPU, uncomment the `deploy` block in [`docker-compose.yml`](docker-compose.yml).

</details>

<details>
<summary><b>llama.cpp / LM Studio / other servers</b></summary>

Point `LLM_BASE_URL` in `.env` at any OpenAI-compatible `/v1` endpoint:

| Server | `LLM_BASE_URL` |
|---|---|
| Ollama | `http://127.0.0.1:11434/v1` |
| llama.cpp `llama-server` | `http://127.0.0.1:8080/v1` |
| LM Studio | `http://127.0.0.1:1234/v1` |
| vLLM / LocalAI | your server's `/v1` URL |

The helper scripts in [`scripts/`](scripts) set up `llama-cpp-python` with a small model:

```bash
bash scripts/setup_llama.sh                                     # macOS / Linux
powershell -ExecutionPolicy Bypass -File scripts\setup_llama.ps1  # Windows
```

</details>

<details>
<summary><b>Apache / XAMPP / shared hosting</b></summary>

Point the virtual host's document root at `public/`. If the project folder *must* be the web root, the included root `.htaccess` forwards requests to `public/` and blocks access to code, `.env` and the database. Serve it from a domain or subdomain root, not a sub-path like `/chatmind/`. MySQL/MariaDB is supported via `DB_DRIVER=mysql` (the schema is created automatically).

</details>

## Features

### Reply Studio
Paste what they said, optionally say **what you want to get across** (*"say yes but suggest Sunday instead"*), pick a tone, and watch the reply **stream in token by token**. Then **Approve** (it learns), **Copy**, **Edit**, ask for **Another take**, or mark it **Not like me**.

- **Style fingerprint**: measured length, casing, punctuation, emoji, laughter, double-texting and go-to openers
- **Learns from approvals**: approved replies become few-shot examples for that conversation
- **Tones**: Just me · Warmer · Playful · Direct · Formal · Apologetic, plus length and creativity controls
- **Smart guardrails**: never claims to be an AI, never invents plans or commitments, only swears if *you* do in that chat
- **Same language as the chat**: Portuguese chat in, Portuguese reply out
- **Reasoning models supported**: `<think>` blocks from models like qwen3 are stripped live from the stream

<img src="docs/screenshots/streaming.png" alt="A reply streaming in" width="100%">

### Persona lenses
Blend in communication principles from 25 classics across strategy, philosophy, negotiation, relationships and self-mastery (*Never Split the Difference*, *Meditations*, *How to Win Friends & Influence People*…). Principles are short paraphrases, and your own voice always wins.

<img src="docs/screenshots/personas.png" alt="Persona lenses picker" width="100%">

### Conversation insights
Computed instantly on import, no LLM needed:

- Who talks more, side-by-side writing comparison, **who starts conversations**
- **Median reply time** per person, messages per turn, question and emoji rates
- **Weekday × hour heatmap**, messages per month, longest streak, busiest day
- Top emoji, signature words, and **your style fingerprint** (exactly what the AI imitates)
- **AI relationship read** (optional): relationship type, tone, recurring topics, dynamic, and one tip, generated by your local model

### Search everything
<kbd>Ctrl</kbd> + <kbd>K</kbd> (or <kbd>/</kbd>) opens a command palette that jumps to conversations and searches **every message you've ever imported**. Picking a result opens the chat right at that message. Inside a chat, *Find* highlights matches and <kbd>Enter</kbd> cycles through them.

<img src="docs/screenshots/palette.png" alt="Command palette search" width="100%">

### And the rest
- **Imports**: WhatsApp `.txt` and `.zip` (iOS & Android, 12h/24h, any date order, multi-line messages), Telegram JSON, plain transcripts
- **Folders** (Work, Friends, Family, Social), inline rename, and a "You are" selector to fix who's who
- **Dark and light themes**, fully responsive down to phones
- **English and Portuguese** UI, with localized dates
- **Accounts** with rate-limited login, one-click **JSON export** and **delete everything**

<table>
<tr>
<td width="50%"><img src="docs/screenshots/conversation-light.png" alt="Light theme"></td>
<td width="50%"><img src="docs/screenshots/dashboard.png" alt="Dashboard"></td>
</tr>
<tr>
<td width="50%"><img src="docs/screenshots/landing-light.png" alt="Landing page, light theme"></td>
<td width="50%" align="center"><img src="docs/screenshots/mobile-chat.png" alt="Mobile" width="48%"> <img src="docs/screenshots/mobile-landing.png" alt="Mobile landing" width="48%"></td>
</tr>
</table>

## How it works

```mermaid
flowchart LR
    A[WhatsApp .txt / .zip<br/>Telegram JSON] --> B(Parser)
    B -->|normalized messages| C[(SQLite / MySQL)]
    C --> D(Analyzer)
    D -->|stats| I[Insights tab]
    D -->|style fingerprint| P(Prompt builder)
    C -->|recent transcript| P
    R[(Approved replies)] -->|few-shot examples| P
    U[Their message +<br/>your intent + tone] --> P
    P --> L{{Local LLM<br/>OpenAI-compatible}}
    L -->|SSE token stream| S[Reply Studio]
    S -->|Approve| R
```

1. **Parse.** One parser handles WhatsApp's many export dialects: bracketed iOS vs dashed Android lines, `12/31/24` vs `31/12/24` (detected across the whole file), 12h clocks with Unicode narrow no-break spaces, invisible direction marks, multi-line messages, media/deleted/call markers in several languages, UTF-16 files, and `.zip` archives. The raw file is discarded right after.
2. **Analyze.** Pure PHP computes per-person stats and the fingerprint in milliseconds, even for six-figure message counts.
3. **Prompt.** The conversation goes in as a labeled transcript (far more reliable on small local models than fake user/assistant turns), preceded by measured habits and your approved examples:
   ```text
   Measured writing habits of "Alex Morgan" (from 529 real messages):
   - Typical length: about 3.9 words per message.
   - Often sends 2 short messages in a row. You may split the reply into 2-3 short lines.
   - Usually starts messages in lowercase.
   - Rarely ends messages with a period.
   - Laughs by writing "haha".
   ```
4. **Stream.** PHP relays the model's server-sent events to the browser as they arrive, filtering reasoning tokens on the fly.
5. **Learn.** Approved replies are stored per conversation and become the first examples next time.

### Tested models

| Model | Size | Notes |
|---|---|---|
| `gemma3:4b` | 3.3 GB | **Default.** Fast, good style imitation, fine on CPU-only laptops |
| `qwen3:8b` | 5.2 GB | Follows instructions more precisely; best for the AI relationship read |

Any chat model on an OpenAI-compatible server works. Each user can pick their own model in **Settings**.

## Privacy & security

ChatMind is designed so your conversations stay yours.

- **No cloud, no telemetry, no CDNs.** Fonts, icons and scripts are self-hosted. The only outbound request is to the model server *you* configure.
- **Raw exports are never stored.** Files are parsed from PHP's temp upload and deleted. Only messages live in the database.
- **Strict Content-Security-Policy** (`script-src 'self'`, no inline scripts), `X-Frame-Options: DENY`, `nosniff`, same-origin referrers.
- **CSRF protection** on every state-changing request, `HttpOnly` + `SameSite` session cookies, session ID regeneration on login.
- **Password hashing** with `password_hash()`, timing-safe login, and **rate limiting** (8 attempts per 15 minutes per IP).
- **Every query is scoped to its owner**: integration tests verify that one user can't read, search, rename or delete another user's data.
- **No SSRF**: the model endpoint is set by the admin in `.env`, never by users.
- **Your data, your call**: export everything as JSON or delete your account and all data in one click. Set `ALLOW_REGISTRATION=false` to lock a personal instance.

Found a vulnerability? See [SECURITY.md](SECURITY.md).

## Configuration

Copy `.env.example` to `.env` (optional; defaults work). Real environment variables override the file.

| Variable | Default | Description |
|---|---|---|
| `LLM_BASE_URL` | `http://127.0.0.1:11434/v1` | OpenAI-compatible API base URL |
| `LLM_MODEL` | `gemma3:4b` | Default model (users can override in Settings) |
| `LLM_API_KEY` | *(empty)* | Bearer token, if your server needs one |
| `LLM_TIMEOUT` | `120` | Seconds before a generation times out |
| `LLM_MAX_TOKENS` | `1500` | Token budget per request (includes hidden reasoning on thinking models) |
| `DB_DRIVER` | `sqlite` | `sqlite` or `mysql` |
| `DB_PATH` | `storage/chatmind.sqlite` | SQLite file location |
| `DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` / `DB_PASS` | | MySQL / MariaDB connection |
| `ALLOW_REGISTRATION` | `true` | Set `false` after creating your account |
| `APP_LOCALE` | `en` | Default UI language for guests (`en`, `pt`) |
| `UPLOAD_MAX_MB` | `30` | Max import size (also raise PHP's `upload_max_filesize`) |
| `APP_DEBUG` | `false` | Show error details (never in production) |

## Project structure

```text
app/
  Chat/         Parser · Analyzer · PromptBuilder · Personas · Conversations (data access)
  Controllers/  Auth · App · Conversation · Reply (SSE streaming)
  Http/         Router · Auth · Csrf · Response (security headers)
  Llm/          OpenAI-compatible client · streaming <think> filter
  Support/      Self-hosted SVG icon set
bin/chatmind    CLI: serve · doctor · migrate
database/       SQLite & MySQL schemas (auto-applied)
lang/           en.php · pt.php
public/         Front controller + assets (CSS design system, vanilla JS, Inter font)
samples/        Fictional demo chat + its generator
tests/          Zero-dependency test runner and suites
views/          Plain PHP templates
```

## Development

```bash
php tests/run.php              # 30 tests: parser, analyzer, prompts, auth scoping, router, i18n
php tests/run.php Parser       # filter by file name
php bin/chatmind doctor        # environment check
node samples/generate-demo.js  # regenerate the fictional demo chat
```

CI runs linting, the test suite and an HTTP smoke test on PHP 8.1 to 8.4, and builds and boots the Docker image. Adding a language means copying `lang/en.php` to `lang/xx.php` and registering it in `app/I18n.php`. A test fails if any key is missing.

## Roadmap

- [x] Style fingerprint & streaming style-cloned replies
- [x] Approved replies reused as few-shot examples
- [x] Tone presets, intent mode, persona lenses
- [x] Folders, search across all conversations, insights dashboard
- [x] WhatsApp (iOS/Android/zip) and Telegram imports
- [x] Data export & account deletion
- [ ] Re-import / merge newer exports into an existing conversation
- [ ] Multiple reply variants side by side
- [ ] Per-contact personality profiles shared across conversations
- [ ] Signal, Messenger and Slack export formats
- [ ] Browser extension for capturing and approving replies in place

## License

Copyright © 2025 Gabriel Deodato Leite Brandão. All rights reserved. See [LICENSE](LICENSE).

The bundled [Inter](https://rsms.me/inter/) font is licensed under the [SIL Open Font License 1.1](public/assets/fonts/LICENSE-Inter.txt). The demo conversation is entirely fictional.
