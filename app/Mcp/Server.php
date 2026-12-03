<?php
declare(strict_types=1);

namespace ChatMind\Mcp;

use ChatMind\Chat\Conversations;
use ChatMind\Chat\Copilot;
use ChatMind\Chat\Drafter;
use ChatMind\Chat\Memory;
use ChatMind\Chat\Voice;
use ChatMind\Database;
use ChatMind\Llm\Client;

/**
 * Model Context Protocol server over stdio (php bin/chatmind mcp --user=N).
 *
 * Read-only by design: it can search, answer from your chats and draft replies, but it
 * cannot send anything or change data. Chats with AI turned off are never exposed.
 * Whatever client you connect sees what these tools return, so connect only clients
 * you trust with your messages.
 */
final class Server
{
    private const VERSION = '2025-06-18';

    public function __construct(private int $userId)
    {
    }

    public function run($in = STDIN, $out = STDOUT): void
    {
        while (($line = fgets($in)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $reply = $this->handle(json_decode($line, true));
            if ($reply !== null) {
                fwrite($out, json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
                fflush($out);
            }
        }
    }

    /** One JSON-RPC message in, one response out (null for notifications). */
    public function handle(mixed $msg): ?array
    {
        if (!is_array($msg) || ($msg['jsonrpc'] ?? null) !== '2.0' || !isset($msg['method'])) {
            return ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid request']];
        }
        if (!array_key_exists('id', $msg)) {
            return null; // notification, e.g. notifications/initialized
        }
        $id = $msg['id'];
        try {
            $result = match ($msg['method']) {
                'initialize' => [
                    'protocolVersion' => self::VERSION,
                    'capabilities' => ['tools' => new \stdClass()],
                    'serverInfo' => ['name' => 'chatmind', 'version' => '1.0'],
                    'instructions' => 'Read-only access to the user\'s chat history. Nothing can be sent from here.',
                ],
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => self::tools()],
                'tools/call' => $this->call((string) ($msg['params']['name'] ?? ''), (array) ($msg['params']['arguments'] ?? [])),
                default => throw new \DomainException('Method not found', -32601),
            };
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (\DomainException $e) {
            return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $e->getCode() ?: -32602, 'message' => $e->getMessage()]];
        } catch (\Throwable $e) {
            // Tool failures are reported to the model as a result, per the spec.
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => 'Error: ' . $e->getMessage()]], 'isError' => true]];
        }
    }

    public static function tools(): array
    {
        $str = static fn (string $d) => ['type' => 'string', 'description' => $d];
        return [
            ['name' => 'search_messages', 'description' => 'Full-text search across the user\'s chats. Returns matching messages with chat, sender and date.',
                'inputSchema' => ['type' => 'object', 'properties' => ['query' => $str('Words to look for'), 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50]], 'required' => ['query']]],
            ['name' => 'ask_chats', 'description' => 'Answer a question using only the user\'s messages, with numbered citations. Runs on the user\'s local model.',
                'inputSchema' => ['type' => 'object', 'properties' => ['question' => $str('The question')], 'required' => ['question']]],
            ['name' => 'waiting_on_me', 'description' => 'Chats where someone asked the user something and got no answer yet, plus things the user promised to do this week.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass()]],
            ['name' => 'draft_reply', 'description' => 'Draft the user\'s next message in a chat, in their own style. Returns text only: nothing is sent.',
                'inputSchema' => ['type' => 'object', 'properties' => ['conversation_id' => ['type' => 'integer'], 'intent' => $str('Optional: what the reply should say')], 'required' => ['conversation_id']]],
        ];
    }

    private function call(string $name, array $a): array
    {
        $text = match ($name) {
            'search_messages' => $this->search((string) ($a['query'] ?? ''), (int) ($a['limit'] ?? 20)),
            'ask_chats' => $this->ask((string) ($a['question'] ?? '')),
            'waiting_on_me' => $this->waiting(),
            'draft_reply' => $this->draft((int) ($a['conversation_id'] ?? 0), (string) ($a['intent'] ?? '')),
            default => throw new \DomainException('Unknown tool: ' . $name, -32602),
        };
        return ['content' => [['type' => 'text', 'text' => $text]]];
    }

    private function search(string $q, int $limit): string
    {
        $hits = Memory::search($this->userId, $q, max(1, min(50, $limit)), null, true);
        if (!$hits) {
            return 'No messages found.';
        }
        return implode("\n", array_map(static fn ($h) => sprintf('[chat %d "%s", %s] %s: %s',
            $h['conversation_id'], $h['title'], substr((string) $h['sent_at'], 0, 16), $h['mine'] ? 'me' : $h['sender'], $h['body']), $hits));
    }

    private function ask(string $question): string
    {
        $r = Memory::ask(new Client($this->model()), $this->userId, $question);
        if (!$r['found']) {
            return 'Not found in the user\'s chats.';
        }
        $src = array_map(static fn ($s) => "[{$s['n']}] chat {$s['conversation_id']} \"{$s['title']}\", " . substr((string) $s['sent_at'], 0, 10), $r['sources']);
        return $r['answer'] . "\n\nSources:\n" . implode("\n", $src);
    }

    private function waiting(): string
    {
        $out = [];
        foreach (Copilot::waiting($this->userId, 6, true) as $w) {
            $out[] = "Waiting: chat {$w['conversation_id']} \"{$w['title']}\" ({$w['sent_at']}): {$w['body']}";
        }
        foreach (Copilot::promises($this->userId, 5, true) as $p) {
            $out[] = "Promised: chat {$p['conversation_id']} \"{$p['title']}\" ({$p['sent_at']}): {$p['body']}";
        }
        return $out ? implode("\n", $out) : 'Nothing waiting.';
    }

    private function draft(int $cid, string $intent): string
    {
        $c = Conversations::find($this->userId, $cid);
        if (!$c || ($c['ai_policy'] ?? 'default') === 'exclude') {
            throw new \DomainException('No such chat, or AI is turned off for it', -32602);
        }
        $c = Conversations::ensureStats($this->userId, $c);
        $d = Drafter::prepare(Drafter::context($this->userId, $c, Conversations::allMessages($cid), ['intent' => mb_substr($intent, 0, 500)]));
        $voice = Voice::model($this->userId);
        $out = Drafter::best(new Client($this->model()), $d, 0.8, $voice ? Drafter::CANDIDATES : 1, $voice ? static fn (string $t) => $voice->prob($t) : null);
        return $out['reply'];
    }

    private function model(): ?string
    {
        $stmt = Database::pdo()->prepare('SELECT llm_model FROM users WHERE id = ?');
        $stmt->execute([$this->userId]);
        return ($m = (string) $stmt->fetchColumn()) !== '' ? $m : null;
    }
}
