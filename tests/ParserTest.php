<?php
declare(strict_types=1);

use ChatMind\Chat\Parser;

test('Parser: Android 24h export with system line and multi-line message', function () {
    $txt = "01/03/2025, 09:12 - Messages and calls are end-to-end encrypted.\n"
        . "01/03/2025, 09:44 - Sam Rivera: Good morning!\n"
        . "01/03/2025, 09:50 - Alex Morgan: hey\n"
        . "second line\n"
        . "13/03/2025, 22:05 - Sam Rivera: Night: see you tomorrow\n";
    $r = Parser::parseText($txt);
    T::eq('whatsapp', $r['source']);
    T::eq(3, count($r['messages']), 'system line is skipped');
    T::eq(['Sam Rivera', 'Alex Morgan'], $r['participants']);
    T::eq("hey\nsecond line", $r['messages'][1]['body'], 'continuation lines are appended');
    T::eq('2025-03-13 22:05:00', $r['messages'][2]['sent_at'], 'day > 12 forces D/M/Y');
    T::eq('Night: see you tomorrow', $r['messages'][2]['body'], 'colons inside the body are kept');
});

test('Parser: iOS export with brackets, seconds, LRM marks and narrow no-break space AM/PM', function () {
    $nnbsp = "\u{202F}";
    $txt = "\u{200E}[12/31/24, 9:41:05{$nnbsp}PM] Jordan: Happy new year!\n"
        . "[1/1/25, 12:03:00{$nnbsp}AM] Casey: \u{200E}image omitted\n"
        . "[1/1/25, 12:04:10{$nnbsp}AM] Casey: You too 🎉\n";
    $r = Parser::parseText($txt);
    T::eq(3, count($r['messages']));
    T::eq('2024-12-31 21:41:05', $r['messages'][0]['sent_at'], '12h PM + M/D/Y');
    T::eq('2025-01-01 00:03:00', $r['messages'][1]['sent_at'], '12 AM is midnight');
    T::eq('media', $r['messages'][1]['kind']);
    T::eq('Jordan', $r['messages'][0]['sender'], 'LRM stripped from header');
});

test('Parser: deleted, edited, missed calls and media markers in EN/PT', function () {
    $txt = "05/06/2024, 10:00 - Ana: <Multimédia omitido>\n"
        . "05/06/2024, 10:01 - Ana: Mensagem apagada\n"
        . "05/06/2024, 10:02 - Rui: Missed voice call\n"
        . "05/06/2024, 10:03 - Rui: até logo <This message was edited>\n";
    $r = Parser::parseText($txt);
    T::eq(['media', 'deleted', 'call', 'text'], array_column($r['messages'], 'kind'));
    T::eq('até logo', $r['messages'][3]['body'], 'edited suffix removed');
});

test('Parser: ambiguous dates default to D/M/Y without AM/PM', function () {
    $txt = "02/03/2024, 10:00 - A: one\n02/03/2024, 10:05 - B: two\n";
    $r = Parser::parseText($txt);
    T::eq('2024-03-02 10:00:00', $r['messages'][0]['sent_at']);
});

test('Parser: dotted dates and year-first dates', function () {
    $r = Parser::parseText("24.12.23, 18:30 - A: frohe weihnachten\n24.12.23, 18:31 - B: danke\n");
    T::eq('2023-12-24 18:30:00', $r['messages'][0]['sent_at']);
    $r = Parser::parseText("2024-07-04, 09:00 - A: hi\n2024-07-04, 09:01 - B: yo\n");
    T::eq('2024-07-04 09:00:00', $r['messages'][0]['sent_at']);
    T::eq('2024-07-04 09:01:00', $r['messages'][1]['sent_at']);
});

test('Parser: UTF-16LE with BOM is decoded', function () {
    $utf8 = "10/10/2024, 10:10 - João: olá\n10/10/2024, 10:11 - Maria: tudo bem?\n";
    $raw = "\xFF\xFE" . mb_convert_encoding($utf8, 'UTF-16LE', 'UTF-8');
    $r = Parser::parseText($raw);
    T::eq('João', $r['messages'][0]['sender']);
    T::eq('tudo bem?', $r['messages'][1]['body']);
});

test('Parser: title hint from WhatsApp filenames', function () {
    $txt = "01/01/2024, 10:00 - A: hi\n01/01/2024, 10:01 - B: hey\n";
    T::eq('Sam Rivera', Parser::parseText($txt, 'WhatsApp Chat with Sam Rivera.txt')['title_hint']);
    T::eq('Diana', Parser::parseText($txt, 'Conversa do WhatsApp com Diana.txt')['title_hint']);
    T::eq(null, Parser::parseText($txt, 'export.txt')['title_hint']);
});

test('Parser: generic "Name: message" transcript fallback', function () {
    $r = Parser::parseText("Alice: hey there\nBob: hi!\nhow are you\nAlice: good\n");
    T::eq('generic', $r['source']);
    T::eq(3, count($r['messages']));
    T::eq("hi!\nhow are you", $r['messages'][1]['body']);
    T::eq(null, $r['messages'][0]['sent_at']);
});

test('Parser: rejects files without a conversation', function () {
    T::throws(fn () => Parser::parseText("just some notes\nnothing to see\n"));
    T::throws(fn () => Parser::parseText(''));
});

test('Parser: Telegram JSON export (rich text, media, service messages)', function () {
    $json = [
        'name' => 'Sam',
        'type' => 'personal_chat',
        'messages' => [
            ['type' => 'service', 'date' => '2024-01-01T10:00:00', 'action' => 'phone_call'],
            ['type' => 'message', 'date' => '2024-01-01T10:01:00', 'from' => 'Sam', 'text' => 'hello'],
            ['type' => 'message', 'date' => '2024-01-01T10:02:00', 'from' => 'Me', 'text' => ['look ', ['type' => 'bold', 'text' => 'this']]],
            ['type' => 'message', 'date' => '2024-01-01T10:03:00', 'from' => 'Me', 'text' => '', 'photo' => 'photos/1.jpg'],
        ],
    ];
    $r = Parser::parseTelegram($json);
    T::eq('telegram', $r['source']);
    T::eq('Sam', $r['title_hint']);
    T::eq(3, count($r['messages']));
    T::eq('look this', $r['messages'][1]['body']);
    T::eq('media', $r['messages'][2]['kind']);
    T::eq('2024-01-01 10:01:00', $r['messages'][0]['sent_at']);
});

test('Parser: parseFile detects JSON and zip archives', function () {
    $dir = sys_get_temp_dir() . '/cm-test-' . bin2hex(random_bytes(4));
    mkdir($dir);
    $json = $dir . '/result.json';
    file_put_contents($json, json_encode(['name' => 'X', 'messages' => [
        ['type' => 'message', 'date' => '2024-01-01T10:01:00', 'from' => 'X', 'text' => 'a'],
        ['type' => 'message', 'date' => '2024-01-01T10:02:00', 'from' => 'Y', 'text' => 'b'],
    ]]));
    T::eq('telegram', Parser::parseFile($json, 'result.json')['source']);

    if (class_exists(ZipArchive::class)) {
        $zipPath = $dir . '/chat.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('_chat.txt', "[01/02/2024, 10:00:00] Lee: hey\n[01/02/2024, 10:01:00] Kim: hi\n");
        $zip->addFromString('IMG-0001.jpg', 'binary');
        $zip->close();
        $r = Parser::parseFile($zipPath, 'WhatsApp Chat - Lee.zip');
        T::eq(2, count($r['messages']));
        T::eq('Lee', $r['title_hint'], 'title taken from the zip filename when inner file is _chat.txt');
        unlink($zipPath);
    }
    unlink($json);
    rmdir($dir);
});

test('Parser: the bundled demo chat parses cleanly', function () {
    $r = Parser::parseFile(CM_ROOT . '/samples/WhatsApp Chat with Sam Rivera.txt', 'WhatsApp Chat with Sam Rivera.txt');
    T::eq(['Sam Rivera', 'Alex Morgan'], $r['participants']);
    T::ok(count($r['messages']) > 700, 'has hundreds of messages');
    T::eq('Sam Rivera', $r['title_hint']);
    foreach ($r['messages'] as $m) {
        if ($m['sent_at'] === null) {
            T::ok(false, 'every demo message has a timestamp');
            break;
        }
    }
});

test('Parser: iOS system lines attributed to the chat name are dropped', function () {
    $lrm = "\u{200E}";
    $txt = "[01/02/2024, 10:00:00] Trip Group: {$lrm}Messages and calls are end-to-end encrypted.\n"
        . "[01/02/2024, 10:00:05] Trip Group: {$lrm}Alice created group “Trip Group”\n"
        . "[01/02/2024, 10:01:00] Alice: who's in?\n"
        . "[01/02/2024, 10:02:00] Bob: {$lrm}image omitted\n"
        . "[01/02/2024, 10:03:00] Bob: me!\n";
    $r = Parser::parseText($txt);
    T::eq(['Alice', 'Bob'], $r['participants'], 'the group name is not a participant');
    T::eq(['text', 'media', 'text'], array_column($r['messages'], 'kind'), 'media markers with LRM are kept');
});

/** Encode text the way Meta's export does: each UTF-8 byte as a Latin-1 char. */
function meta_mojibake(string $s): string
{
    return mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
}

test('Parser: Instagram / Messenger export (mojibake, ordering, system lines, media)', function () {
    $json = [
        'participants' => [['name' => 'Sam'], ['name' => meta_mojibake('João')]],
        'title' => 'Sam',
        'thread_path' => 'inbox/sam_123',
        'messages' => [ // newest first, as Meta exports them
            ['sender_name' => 'Sam', 'timestamp_ms' => 1717000400000, 'content' => 'she reacted badly to the news'],
            ['sender_name' => 'Sam', 'timestamp_ms' => 1717000300000, 'content' => meta_mojibake('Reacted 😂 to your message')],
            ['sender_name' => meta_mojibake('João'), 'timestamp_ms' => 1717000200000, 'photos' => [['uri' => 'x.jpg']]],
            ['sender_name' => 'Sam', 'timestamp_ms' => 1717000100000, 'content' => 'Liked a message'],
            ['sender_name' => meta_mojibake('João'), 'timestamp_ms' => 1717000000000, 'content' => meta_mojibake('olá 😂 tudo bem?')],
        ],
    ];
    $r = Parser::parseInstagram([$json]);
    T::eq('instagram', $r['source']);
    T::eq('Sam', $r['title_hint']);
    T::eq(['João', 'Sam'], $r['participants'], 'names decoded, ordered by first message');
    T::eq(3, count($r['messages']), 'reactions and likes are dropped');
    T::eq('olá 😂 tudo bem?', $r['messages'][0]['body'], 'mojibake reversed, oldest first');
    T::eq('media', $r['messages'][1]['kind']);
    T::eq('she reacted badly to the news', $r['messages'][2]['body'], 'normal text mentioning "reacted" is kept');
    T::eq(date('Y-m-d H:i:s', 1717000000), $r['messages'][0]['sent_at']);
    T::ok(Parser::isMetaExport($json));
    T::eq(false, Parser::isMetaExport(['name' => 'x', 'messages' => [['type' => 'message', 'from' => 'a']]]), 'Telegram is not mistaken for Meta');
});

test('Parser: fixMetaText leaves normal UTF-8 alone', function () {
    T::eq('olá 😂', Parser::fixMetaText('olá 😂'));
    T::eq('plain ascii', Parser::fixMetaText('plain ascii'));
});

test('Parser: Instagram zip with a long thread split across files', function () {
    if (!class_exists(ZipArchive::class)) {
        return;
    }
    $mk = fn (array $msgs) => json_encode(['participants' => [['name' => 'A'], ['name' => 'B']], 'title' => 'B', 'thread_path' => 'inbox/b_1', 'messages' => $msgs]);
    $zipPath = sys_get_temp_dir() . '/cm-ig-' . bin2hex(random_bytes(4)) . '.zip';
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::CREATE);
    $zip->addFromString('messages/inbox/b_1/message_1.json', $mk([['sender_name' => 'B', 'timestamp_ms' => 3000, 'content' => 'third'], ['sender_name' => 'A', 'timestamp_ms' => 2000, 'content' => 'second']]));
    $zip->addFromString('messages/inbox/b_1/message_2.json', $mk([['sender_name' => 'A', 'timestamp_ms' => 1000, 'content' => 'first']]));
    $zip->addFromString('messages/inbox/other_9/message_1.json', $mk([['sender_name' => 'Z', 'timestamp_ms' => 1, 'content' => 'other thread']]));
    $zip->close();
    $r = Parser::parseFile($zipPath, 'instagram-b.zip');
    unlink($zipPath);
    T::eq(['first', 'second', 'third'], array_column($r['messages'], 'body'), 'files merged and sorted; other threads ignored');
    T::eq('instagram', $r['source']);
});

test('Parser: a full Telegram export imports every chat, idempotently', function () {
    $json = ['personal_information' => ['user_id' => 42, 'first_name' => 'Gabi'], 'chats' => ['list' => [
        ['id' => 7, 'name' => 'Rita', 'type' => 'personal_chat', 'messages' => [
            ['id' => 1, 'type' => 'message', 'date_unixtime' => '1700000000', 'from' => 'Rita', 'from_id' => 'user7', 'text' => 'vens jantar?'],
            ['id' => 2, 'type' => 'message', 'date_unixtime' => '1700000060', 'from' => 'Gabi', 'from_id' => 'user42', 'text' => [['type' => 'plain', 'text' => 'bora']]],
            ['id' => 3, 'type' => 'service', 'date_unixtime' => '1700000070', 'action' => 'pin_message'],
        ]],
        ['id' => 9, 'name' => 'Saved', 'type' => 'saved_messages', 'messages' => [['id' => 1, 'type' => 'message', 'date_unixtime' => '1', 'from' => 'Gabi', 'from_id' => 'user42', 'text' => 'nota']]],
    ]]];
    $f = tempnam(sys_get_temp_dir(), 'tg');
    file_put_contents($f, json_encode($json));
    $chats = \ChatMind\Chat\Parser::telegramAccount($f, 'result.json');
    T::eq(1, count($chats), 'saved messages are skipped');
    T::eq(2, count($chats[0]['messages']), 'service messages are skipped');
    T::eq(true, $chats[0]['messages'][1]['from_me']);
    T::eq(null, \ChatMind\Chat\Parser::telegramAccount($f, 'chat.txt'));
    $u = sync_user('Gabi');
    $r1 = \ChatMind\Chat\Sync::ingest($u, 'Gabi', 'telegram', $chats);
    $r2 = \ChatMind\Chat\Sync::ingest($u, 'Gabi', 'telegram', $chats);
    T::eq(2, $r1['messages']);
    T::eq(0, $r2['messages'], 're-importing adds nothing');
    @unlink($f);
});
