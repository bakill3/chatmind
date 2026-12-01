<?php
declare(strict_types=1);

namespace ChatMind\Chat;

use RuntimeException;

/**
 * Turns chat exports into a normalized list of messages.
 *
 * Supported inputs:
 *  - WhatsApp .txt exports (Android "31/12/2024, 21:41 - Name: hi" and
 *    iOS "[31/12/24, 21:41:05] Name: hi"), 12h or 24h clocks, any date order
 *  - WhatsApp .zip exports (the chat .txt is extracted, media is ignored)
 *  - Telegram Desktop JSON exports (result.json)
 *  - Plain "Name: message" transcripts
 *
 * Output shape:
 *  [
 *    'source'       => 'whatsapp'|'telegram'|'generic',
 *    'title_hint'   => ?string   (name found in the export's filename/metadata),
 *    'participants' => string[]  (ordered by first appearance),
 *    'messages'     => list<array{sender:string, body:string, kind:string, sent_at:?string}>,
 *  ]
 *
 * kind is one of: text, media, deleted, call.
 */
final class Parser
{
    public const MAX_MESSAGES = 250_000;

    private const HEADER_RE = '/^[\x{200E}\x{200F}\x{202A}-\x{202E}\x{FEFF}\s]*\[?'
        . '(\d{1,4})[\/.\-](\d{1,2})[\/.\-](\d{1,4})[,.]?\s+'
        . '(\d{1,2})[:.](\d{2})(?:[:.](\d{2}))?'
        . '[\s\x{202F}\x{00A0}]*([AaPp]\.?\s?[Mm]\.?)?'
        . '\]?\s*(?:[-\x{2013}\x{2014}]\s+)?(.*)$/u';

    private const MEDIA_MARKERS = [
        '<media omitted>', '<multimédia omitido>', '<mídia oculta>', '<multimedia omitido>',
        'image omitted', 'video omitted', 'audio omitted', 'sticker omitted', 'gif omitted',
        'document omitted', 'contact card omitted', 'imagem não revelada', 'vídeo não revelado',
        'áudio ocultado', 'ficheiro de áudio não revelado', 'sticker não revelado', 'gif omitido',
        'documento não revelado', 'imagen omitida', 'video omitido', 'audio omitido',
        '<attached:', '<anexado:', '<adjunto:', '(file attached)', '(ficheiro anexado)', '(arquivo anexado)',
        'view once message', 'mensagem de visualização única',
    ];

    private const DELETED_MARKERS = [
        'this message was deleted', 'you deleted this message', 'mensagem apagada',
        'apagaste esta mensagem', 'esta mensagem foi apagada', 'você apagou esta mensagem',
        'se eliminó este mensaje', 'eliminaste este mensaje',
    ];

    private const CALL_MARKERS = [
        'missed voice call', 'missed video call', 'chamada de voz perdida',
        'chamada de vídeo perdida', 'chamada perdida', 'llamada perdida',
    ];

    private const EDITED_SUFFIX_RE = '/\s*<(?:this message was edited|mensagem editada|se editó este mensaje\.?)>\s*$/iu';

    private const FILENAME_TITLE_RE = '/(?:whatsapp chat with|whatsapp chat -|conversa do whatsapp com|conversa de whatsapp com|chat de whatsapp con|whatsapp-chat mit)\s+(.+)$/iu';

    /** Parse an uploaded file. $originalName is used for format and title hints. */
    public static function parseFile(string $path, string $originalName): array
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext === 'zip') {
            [$raw, $innerName] = self::readZip($path);
            return self::parseText($raw, $innerName !== '_chat.txt' ? $innerName : $originalName);
        }
        $raw = (string) file_get_contents($path);
        if ($ext === 'json' || (ltrim($raw)[0] ?? '') === '{') {
            $json = json_decode(self::toUtf8($raw), true);
            if (is_array($json)) {
                return self::parseTelegram($json);
            }
        }
        return self::parseText($raw, $originalName);
    }

    public static function parseText(string $raw, ?string $filename = null): array
    {
        $text = self::toUtf8($raw);
        $hint = null;
        if ($filename !== null) {
            $base = pathinfo($filename, PATHINFO_FILENAME);
            if (preg_match(self::FILENAME_TITLE_RE, $base, $m)) {
                $hint = trim($m[1]);
            }
        }

        $result = self::parseWhatsApp($text);
        if (count($result['messages']) < 2) {
            $result = self::parseGeneric($text);
        }
        if (count($result['messages']) < 1) {
            throw new RuntimeException('parse_failed');
        }
        $result['title_hint'] = $hint;
        return $result;
    }

    public static function parseWhatsApp(string $text): array
    {
        $records = [];
        $current = null;
        foreach (preg_split("/\r\n|\n|\r/", $text) ?: [] as $line) {
            if (preg_match(self::HEADER_RE, $line, $m)) {
                if ($current !== null) {
                    $records[] = $current;
                }
                $current = [
                    'd' => [(int) $m[1], (int) $m[2], (int) $m[3], strlen($m[1]) === 4],
                    't' => [(int) $m[4], (int) $m[5], (int) ($m[6] ?? 0), strtolower(substr($m[7] ?? '', 0, 1))],
                    'rest' => $m[8],
                ];
                if (count($records) >= self::MAX_MESSAGES) {
                    break;
                }
            } elseif ($current !== null) {
                $current['rest'] .= "\n" . $line;
            }
        }
        if ($current !== null) {
            $records[] = $current;
        }

        $order = self::detectDateOrder($records);
        $messages = [];
        $participants = [];
        foreach ($records as $r) {
            // System lines ("Messages are end-to-end encrypted") have no "Name: " part.
            if (!preg_match('/^([^:\n]{1,80}?):\s?(.*)$/su', $r['rest'], $mm)) {
                continue;
            }
            $sender = self::cleanName($mm[1]);
            if ($sender === '') {
                continue;
            }
            [$body, $kind] = self::classify($mm[2]);
            // iOS prefixes system lines ("Messages are end-to-end encrypted", "X created group")
            // with U+200E and attributes them to the chat name. Drop them unless they're media.
            if ($kind === 'text' && str_starts_with($mm[2], "\u{200E}")) {
                continue;
            }
            if ($body === '' && $kind === 'text') {
                continue;
            }
            $participants[$sender] = true;
            $messages[] = [
                'sender' => $sender,
                'body' => $body,
                'kind' => $kind,
                'sent_at' => self::buildDate($r['d'], $r['t'], $order),
            ];
        }

        return [
            'source' => 'whatsapp',
            'title_hint' => null,
            'participants' => array_keys($participants),
            'messages' => $messages,
        ];
    }

    public static function parseTelegram(array $json): array
    {
        $chat = $json;
        if (isset($json['chats']['list']) && is_array($json['chats']['list'])) {
            $chat = null;
            foreach ($json['chats']['list'] as $c) {
                if (!empty($c['messages'])) {
                    $chat = $c;
                    break;
                }
            }
        }
        if (!is_array($chat) || !isset($chat['messages']) || !is_array($chat['messages'])) {
            throw new RuntimeException('parse_failed');
        }

        $messages = [];
        $participants = [];
        foreach ($chat['messages'] as $msg) {
            if (($msg['type'] ?? '') !== 'message' || empty($msg['from'])) {
                continue;
            }
            $sender = self::cleanName((string) $msg['from']);
            $text = self::telegramText($msg['text'] ?? '');
            $kind = 'text';
            if ($text === '' && (isset($msg['media_type']) || isset($msg['photo']) || isset($msg['file']))) {
                $kind = 'media';
                $text = '[' . ($msg['media_type'] ?? (isset($msg['photo']) ? 'photo' : 'file')) . ']';
            }
            if ($text === '') {
                continue;
            }
            $ts = isset($msg['date']) ? strtotime((string) $msg['date']) : false;
            $participants[$sender] = true;
            $messages[] = [
                'sender' => $sender,
                'body' => $text,
                'kind' => $kind,
                'sent_at' => $ts ? date('Y-m-d H:i:s', $ts) : null,
            ];
            if (count($messages) >= self::MAX_MESSAGES) {
                break;
            }
        }
        if (!$messages) {
            throw new RuntimeException('parse_failed');
        }
        return [
            'source' => 'telegram',
            'title_hint' => isset($chat['name']) && is_string($chat['name']) ? $chat['name'] : null,
            'participants' => array_keys($participants),
            'messages' => $messages,
        ];
    }

    /** Fallback for transcripts without timestamps: "Name: message" per line. */
    public static function parseGeneric(string $text): array
    {
        $messages = [];
        $participants = [];
        foreach (preg_split("/\r\n|\n|\r/", $text) ?: [] as $line) {
            if (preg_match('/^\s*([^:]{1,40}):\s+(.+)$/u', $line, $m)) {
                $sender = self::cleanName($m[1]);
                $participants[$sender] = true;
                $messages[] = ['sender' => $sender, 'body' => trim($m[2]), 'kind' => 'text', 'sent_at' => null];
            } elseif ($messages && trim($line) !== '') {
                $messages[count($messages) - 1]['body'] .= "\n" . trim($line);
            }
        }
        // A real conversation has at least two voices.
        if (count($participants) < 2) {
            $messages = [];
            $participants = [];
        }
        return ['source' => 'generic', 'title_hint' => null, 'participants' => array_keys($participants), 'messages' => $messages];
    }

    /** Convert UTF-16 / Windows-1252 / BOM-prefixed text to clean UTF-8. */
    public static function toUtf8(string $raw): string
    {
        if (str_starts_with($raw, "\xFF\xFE")) {
            $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($raw, "\xFE\xFF")) {
            $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        } elseif (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        } elseif (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        return $raw;
    }

    /** @return array{0:string,1:string} body, kind */
    private static function classify(string $body): array
    {
        $body = preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{FEFF}]/u', '', $body) ?? $body;
        $body = preg_replace(self::EDITED_SUFFIX_RE, '', $body) ?? $body;
        $body = trim($body);
        $lower = mb_strtolower($body);

        foreach (self::DELETED_MARKERS as $marker) {
            if (str_starts_with($lower, $marker)) {
                return [$body, 'deleted'];
            }
        }
        foreach (self::CALL_MARKERS as $marker) {
            if (str_starts_with($lower, $marker)) {
                return [$body, 'call'];
            }
        }
        if ($lower === 'null') {
            return ['[media]', 'media'];
        }
        if (mb_strlen($lower) < 160) {
            foreach (self::MEDIA_MARKERS as $marker) {
                if (str_contains($lower, $marker)) {
                    return [$body, 'media'];
                }
            }
        }
        return [$body, 'text'];
    }

    /** Decide whether dates are D/M/Y, M/D/Y or Y/M/D by looking at all of them. */
    private static function detectDateOrder(array $records): string
    {
        $hasAmPm = false;
        foreach ($records as $r) {
            if ($r['d'][3]) {
                return 'ymd';
            }
            if ($r['d'][0] > 12) {
                return 'dmy';
            }
            if ($r['d'][1] > 12) {
                return 'mdy';
            }
            if ($r['t'][3] !== '') {
                $hasAmPm = true;
            }
        }
        // Ambiguous: 12-hour clocks are overwhelmingly US-style exports.
        return $hasAmPm ? 'mdy' : 'dmy';
    }

    private static function buildDate(array $d, array $t, string $order): ?string
    {
        [$a, $b, $c] = $d;
        [$y, $mo, $day] = match ($order) {
            'ymd' => [$a, $b, $c],
            'mdy' => [$c, $a, $b],
            default => [$c, $b, $a],
        };
        if ($y < 100) {
            $y += ($y > (int) date('y') + 1) ? 1900 : 2000;
        }
        [$h, $min, $s, $ampm] = $t;
        if ($ampm === 'p' && $h < 12) {
            $h += 12;
        } elseif ($ampm === 'a' && $h === 12) {
            $h = 0;
        }
        if (!checkdate($mo, $day, $y) || $h > 23 || $min > 59 || $s > 59) {
            return null;
        }
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $day, $h, $min, $s);
    }

    private static function cleanName(string $name): string
    {
        $name = preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{FEFF}~]/u', '', $name) ?? $name;
        return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    }

    private static function telegramText(mixed $text): string
    {
        if (is_string($text)) {
            return trim($text);
        }
        if (!is_array($text)) {
            return '';
        }
        $out = '';
        foreach ($text as $part) {
            $out .= is_string($part) ? $part : (string) ($part['text'] ?? '');
        }
        return trim($out);
    }

    /** @return array{0:string,1:string} raw text, inner filename */
    private static function readZip(string $path): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new RuntimeException('zip_unsupported');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('parse_failed');
        }
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = basename((string) ($stat['name'] ?? ''));
                if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'txt' && ($stat['size'] ?? 0) < 200 * 1024 * 1024) {
                    $data = $zip->getFromIndex($i);
                    if ($data !== false) {
                        return [$data, $name];
                    }
                }
            }
        } finally {
            $zip->close();
        }
        throw new RuntimeException('parse_failed');
    }
}
