<?php
declare(strict_types=1);

use ChatMind\Lab\Dataset;
use ChatMind\Lab\Judge;
use ChatMind\Lab\Stats;

test('Lab: AUC, Wilson and bootstrap intervals behave', function () {
    T::eq(1.0, Stats::auc([0.9, 0.8], [0.1, 0.2]));
    T::eq(0.5, Stats::auc([0.5, 0.5], [0.5, 0.5]), 'ties count half');
    T::eq(0.0, Stats::auc([0.1], [0.9]));
    $w = Stats::wilson(50, 100);
    T::ok($w['lo'] < 0.5 && $w['hi'] > 0.5 && $w['lo'] > 0.39, 'wilson 50/100 brackets 0.5');
    $m = Stats::mean(array_fill(0, 50, 1.0) + array_fill(50, 50, 0.0));
    T::ok(abs($m['mean'] - 0.5) < 1e-9 && $m['lo'] < 0.5 && $m['hi'] > 0.5);
    T::eq($m, Stats::mean(array_fill(0, 50, 1.0) + array_fill(50, 50, 0.0)), 'seeded: same interval every time');
    $d = Stats::pairedDiff([1, 1, 1, 1], [1, 1, 1, 1]);
    T::ok(abs($d['mean']) < 1e-12);
});

test('Lab: the judge separates two writing styles it was trained on', function () {
    $a = ['haha ok', 'ya bora', 'siga 😂', 'nah tou cansado', 'ahah fixe', 'ok ok', 'bora lá', 'ya ya'];
    $b = ['Sounds great! Let me know.', 'Absolutely, I would love to.', 'Thank you so much!', 'Of course, see you then.'];
    $samples = [];
    foreach (array_merge($a, $a, $a) as $t) { $samples[] = [$t, 1, 1.0]; }
    foreach (array_merge($b, $b, $b, $b, $b, $b) as $t) { $samples[] = [$t, 0, 1.0]; }
    $j = Judge::train($samples, 3);
    T::ok($j->prob('ahah ya bora') > 0.5, 'unseen text in style A');
    T::ok($j->prob('That sounds great, thank you!') < 0.5, 'unseen text in style B');
});

test('Lab: bursts join double texts and remember what they answer', function () {
    $m = static fn ($id, $s, $b, $at) => ['id' => $id, 'sender' => $s, 'body' => $b, 'kind' => 'text', 'sent_at' => $at];
    $b = Dataset::bursts([
        $m(1, 'Sam', 'hey', '2025-01-01 10:00:00'),
        $m(2, 'Sam', 'free tonight?', '2025-01-01 10:00:05'),
        $m(3, 'Me', 'ya', '2025-01-01 10:01:00'),
        $m(4, 'Me', 'pizza?', '2025-01-01 10:01:04'),
    ], 'Me');
    T::eq(2, count($b));
    T::eq("hey\nfree tonight?", $b[1]['prev']);
    T::eq("ya\npizza?", $b[1]['text']);
    T::eq(3, $b[1]['id']);
    T::ok($b[1]['mine'] && !$b[0]['mine']);
});

test('Lab: LoRA export stops before the eval cutoff and skips excluded chats', function () {
    $u = sync_user('Lora');
    $t0 = time() - 200 * 86400;
    $msgs = static function (string $p, int $days) use ($t0): array {
        $out = [];
        for ($d = 0; $d < $days; $d++) {
            $out[] = wa_msg("{$p}a{$d}", $t0 + $d * 86400, "pergunta {$p} {$d}");
            $out[] = wa_msg("{$p}b{$d}", $t0 + $d * 86400 + 60, "resposta {$p} {$d}", true);
        }
        return $out;
    };
    \ChatMind\Chat\Sync::ingest($u, 'Lora', 'whatsapp', [
        ['external_id' => 'l1@s.whatsapp.net', 'title' => 'Ana', 'messages' => $msgs('ana', 40)],
        ['external_id' => 'l2@s.whatsapp.net', 'title' => 'Segredo', 'messages' => $msgs('seg', 40)],
    ]);
    \ChatMind\Database::pdo()->exec("UPDATE conversations SET ai_policy = 'exclude' WHERE user_id = {$u} AND title = 'Segredo'");
    $fh = fopen('php://memory', 'w+b');
    $r = Dataset::exportTraining($u, $fh);
    rewind($fh);
    $rows = array_map(static fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) stream_get_contents($fh))));
    T::eq($r['examples'], count($rows));
    T::ok($r['examples'] >= 30 && $r['examples'] < 40, 'only replies before the cutoff: ' . $r['examples']);
    $text = json_encode($rows, JSON_UNESCAPED_UNICODE);
    T::ok(!str_contains($text, 'seg '), 'excluded chats never become training data');
    T::ok(!str_contains($text, 'resposta ana 39'), 'the newest replies (eval sets) are held out');
    T::eq('resposta ana 0', $rows[0]['messages'][2]['content']);
    T::ok(str_contains($rows[1]['messages'][1]['content'], 'Lora (me): resposta ana 0'), 'earlier turns are the context');
});

test('Lab: LoRA export leaves out isolated chats and private details', function () {
    foreach (['manda para joao.silva@mail.pt', 'liga 912 345 678', 'vê https://x.pt/a', 'PT50 0002 0123 1234 5678 9015 4'] as $t) {
        T::ok(Dataset::private($t), "private: {$t}");
    }
    foreach (['às 21h no 25 de abril', 'paguei 12,50', 'kkkk sim', 'em 2026'] as $t) {
        T::ok(!Dataset::private($t), "not private: {$t}");
    }
    T::eq('liga […] amanha', Dataset::redact('liga 912 345 678 amanha'));
    $u = sync_user('Iso');
    $t0 = time() - 200 * 86400;
    $msgs = static function (string $p, int $days) use ($t0): array {
        $out = [];
        for ($d = 0; $d < $days; $d++) {
            $out[] = wa_msg("{$p}a{$d}", $t0 + $d * 86400, "pergunta {$p} {$d}");
            $out[] = wa_msg("{$p}b{$d}", $t0 + $d * 86400 + 60, $d === 3 ? 'o meu numero e 912345678' : "resposta {$p} {$d}", true);
        }
        return $out;
    };
    \ChatMind\Chat\Sync::ingest($u, 'Iso', 'whatsapp', [
        ['external_id' => 'i1@s.whatsapp.net', 'title' => 'Open', 'messages' => $msgs('open', 40)],
        ['external_id' => 'i2@s.whatsapp.net', 'title' => 'Closed', 'messages' => $msgs('closed', 40)],
    ]);
    \ChatMind\Database::pdo()->exec("UPDATE conversations SET ai_policy = 'isolated' WHERE user_id = {$u} AND title = 'Closed'");
    $fh = fopen('php://memory', 'w+b');
    $r = Dataset::exportTraining($u, $fh);
    rewind($fh);
    $text = (string) stream_get_contents($fh);
    T::ok(!str_contains($text, 'resposta closed'), 'isolated chats stay out of shared weights');
    T::ok(!str_contains($text, '912345678'), 'phone numbers are never trained on');
    T::ok($r['skipped']['isolated'] > 0 && $r['skipped']['private'] === 1, json_encode($r['skipped']));
});
