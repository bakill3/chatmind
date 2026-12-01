# Security Policy

ChatMind handles private conversations, so security reports are taken seriously.

## Reporting a vulnerability

Please **do not open a public issue**. Use GitHub's
[private vulnerability reporting](https://github.com/bakill3/chatmind/security/advisories/new)
with a description, steps to reproduce, and the affected version or commit.

You can expect an acknowledgement within a few days and a fix or mitigation plan
once the issue is confirmed.

## Scope

In scope: authentication and session handling, CSRF, cross-user data access,
XSS and injection, file-upload handling, and anything that could leak imported
conversations.

Out of scope: vulnerabilities in your model server (Ollama, llama.cpp…) or in
a deployment you configured with `APP_DEBUG=true` in production.

## Hardening checklist for self-hosters

- Serve only the `public/` directory (or use the provided Docker image).
- Keep `APP_DEBUG=false` and use HTTPS when exposed beyond localhost.
- Set `ALLOW_REGISTRATION=false` once your account exists.
- Keep your model server bound to localhost or a private network.
