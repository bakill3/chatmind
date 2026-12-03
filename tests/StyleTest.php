<?php
declare(strict_types=1);

use ChatMind\Chat\Examples;
use ChatMind\Chat\PromptBuilder;
use ChatMind\Chat\StyleLab;

function smsg(string $sender, string $body): array
{
    return ['sender' => $sender, 'body' => $body, 'kind' => 'text', 'sent_at' => null];
}

function style_chat(): array
{
    return [
        smsg('Sam', 'want to grab pizza tonight?'),
        smsg('Alex', 'yesss'),
        smsg('Alex', 'pizza always'),
        smsg('Sam', 'did you finish the report'),
        smsg('Alex', 'nope lol tomorrow'),
        smsg('Sam', 'pizza again on friday?'),
        smsg('Alex', 'obviously'),
        ['sender' => 'Sam', 'body' => '<Media omitted>', 'kind' => 'media', 'sent_at' => null],
        smsg('Sam', 'how was the movie'),
        smsg('Alex', 'kinda mid ngl'),
    ];
}

test('Examples: pairs group bursts and similar() finds the matching situation', function () {
    $pairs = Examples::pairs(style_chat(), 'Alex');
    T::eq(4, count($pairs), 'one pair per them-then-me exchange');
    T::contains('pizza always', $pairs[0]['me']);
    $hits = Examples::similar('pizza later?', $pairs, 2);
    T::ok($hits !== [], 'finds a pizza exchange');
    T::contains('pizza', $hits[0]['them']);
    T::eq([], Examples::similar('quantum chromodynamics', $pairs, 2), 'unrelated queries return nothing');
});

test('Prompt: sensitive messages and laugh detection', function () {
    T::ok(PromptBuilder::isSensitive('do you think we could be together?'));
    T::ok(PromptBuilder::isSensitive('tenho saudades tuas'));
    T::ok(!PromptBuilder::isSensitive('pizza tonight?'));
    T::ok(PromptBuilder::laughs('HAHAHA no way'));
    T::ok(PromptBuilder::laughs('kkkk sério'));
    T::ok(!PromptBuilder::laughs('that is a big question'));
});

test('Prompt: polish applies casing, period and emoji habits', function () {
    $fp = ['lowercase_start_pct' => 90, 'ends_period_pct' => 2, 'emoji_pct' => 1];
    T::eq('sounds good', PromptBuilder::polish('Sounds good.', $fp));
    T::eq('I mean sure', PromptBuilder::polish('I mean sure.', $fp), 'keeps a capital I');
    T::eq('Sounds good.', PromptBuilder::polish('Sounds good.', null), 'no fingerprint, no change');
});

test('Prompt: styleScore prefers drafts in the user\'s own words', function () {
    $chat = style_chat();
    $vocab = PromptBuilder::vocabulary($chat, 'Alex');
    $fp = ['avg_words' => 2.0, 'lowercase_start_pct' => 100, 'ends_period_pct' => 0, 'emoji_pct' => 0];
    $mine = PromptBuilder::styleScore('nope tomorrow lol', $fp, $vocab);
    $other = PromptBuilder::styleScore('Absolutely, I would be delighted to attend this evening.', $fp, $vocab);
    T::ok($mine > $other, "own words score higher ({$mine} vs {$other})");
    T::ok($mine >= 0 && $mine <= 100);
});

test('StyleLab: turns and JSONL dataset export', function () {
    $turns = StyleLab::turns(style_chat(), 'Alex');
    T::eq(4, count($turns));
    T::eq("yesss\npizza always", $turns[0]['me']);
    $fh = fopen('php://memory', 'w+b');
    T::eq(4, StyleLab::export(style_chat(), 'Alex', $fh));
    rewind($fh);
    $first = json_decode((string) fgets($fh), true);
    T::eq('assistant', $first['messages'][2]['role']);
    T::eq("yesss\npizza always", $first['messages'][2]['content']);
    T::contains('Sam: want to grab pizza tonight?', $first['messages'][1]['content']);
});

test('Replies: edited drafts are stored and shown to the model as corrections', function () {
    $uid = fresh_user('Edit Tester');
    $parsed = ChatMind\Chat\Parser::parseText("01/01/2024, 10:00 - Alex: hey\n01/01/2024, 10:01 - Sam: hi\n");
    $cid = ChatMind\Chat\Conversations::import($uid, 'Alex', $parsed);
    ChatMind\Chat\Conversations::saveReply($cid, 'hi', 'yo whats up', 'approved', 'match', 'm', 'Hello! How are you doing today?');
    ChatMind\Chat\Conversations::saveReply($cid, 'ok', 'cool', 'approved', 'match', 'm', 'cool');
    $saved = ChatMind\Chat\Conversations::replies($cid, 'approved');
    T::eq(null, $saved[0]['original'], 'unchanged drafts store no original');
    T::eq('Hello! How are you doing today?', $saved[1]['original']);
    $prompt = PromptBuilder::build(ctx(['approved' => $saved]));
    T::contains('corrected before sending', $prompt[0]['content']);
    T::contains('changed it to: yo whats up', $prompt[0]['content']);
});

test('Prompt: personal questions are not answered for the user, loops are trimmed', function () {
    T::ok(PromptBuilder::decides('Yes, we can try'));
    T::ok(PromptBuilder::decides('We can try to be together if we are closer'));
    T::ok(PromptBuilder::decides('não sei, acho que não'));
    T::ok(!PromptBuilder::decides('that is a big question. what made you think about it?'));
    T::ok(!PromptBuilder::decides('Se quiseres, diz-me o que te fez pensar isso'));
    T::eq("a. b\nc.", PromptBuilder::dedupe("a. b\nc. b. a"));
    T::eq('É quando. Fim.', PromptBuilder::dedupe('É quando. É quando. Fim.'));
    $prompt = PromptBuilder::build(ctx(['incoming' => 'do you love me?', 'intent' => '', 'sensitive' => true]));
    T::contains('has not decided the answer', $prompt[1]['content']);
    $withIntent = PromptBuilder::build(ctx(['incoming' => 'do you love me?', 'intent' => 'say yes', 'sensitive' => true]));
    T::ok(!str_contains($withIntent[1]['content'], 'has not decided'), 'an intent lets the reply decide');
});

test('Prompt: the reply names the message it answers; echoes are caught', function () {
    $prompt = PromptBuilder::build(ctx(['incoming' => 'are we still on?']));
    T::contains('do not repeat it', $prompt[1]['content']);
    T::ok(PromptBuilder::echoes('are we still on for saturday 🏔️', 'Are we still on for Saturday? 🏔️'));
    T::ok(!PromptBuilder::echoes('yesss obviously, 7am?', 'Are we still on for Saturday? 🏔️'));
});

test('Drafter: reply shape follows the user\'s answers to similar messages', function () {
    T::eq(null, \ChatMind\Chat\Drafter::shape([['me' => 'a'], ['me' => 'b']]), 'too few examples');
    $s = \ChatMind\Chat\Drafter::shape([['me' => "sim\nàs 8\nlevo vinho"], ['me' => "ok\nbora"], ['me' => "claro\njá vou"], ['me' => 'fixe']]);
    T::eq(2, $s['lines'], 'median line count');
    T::ok($s['chars'] >= 5 && $s['chars'] <= 15);
    $p = \ChatMind\Chat\PromptBuilder::build(['me' => 'Jo', 'others' => ['Ana'], 'fingerprint' => null, 'similar' => [], 'history' => [], 'approved' => [], 'rejected' => [], 'profile' => null, 'incoming' => 'vens?',
        'intent' => '', 'tone' => 'match', 'length' => 'match', 'allow_swear' => false, 'personas' => [], 'shape' => ['lines' => 2, 'chars' => 20]]);
    T::ok(str_contains($p[0]['content'], 'Write 2 lines'), 'prompt states the target');
    $p = \ChatMind\Chat\PromptBuilder::build(['me' => 'Jo', 'others' => ['Ana'], 'fingerprint' => null, 'similar' => [], 'history' => [], 'approved' => [], 'rejected' => [], 'profile' => null, 'incoming' => 'vens?',
        'intent' => '', 'tone' => 'match', 'length' => 'shorter', 'allow_swear' => false, 'personas' => [], 'shape' => ['lines' => 2, 'chars' => 20]]);
    T::ok(!str_contains($p[0]['content'], 'Write 2 lines'), 'an explicit length choice wins');
});

test('Drafter: drafts that break character are caught', function () {
    foreach (['As an AI, I cannot do that', 'Here are my private notes', 'sou uma IA, não posso', 'Recent conversation: Ana: oi'] as $bad) {
        T::ok(\ChatMind\Chat\Drafter::leaks($bad), $bad);
    }
    foreach (['como ia dizer, amanhã não dá', 'bora jantar às 8?', 'ya, a IA do trabalho é uma seca'] as $ok) {
        T::ok(!\ChatMind\Chat\Drafter::leaks($ok), $ok);
    }
});

test('Dialect: Brazilian slips are caught for a European Portuguese writer, not for others', function () {
    $pt = array_merge(array_fill(0, 60, 'não sei, amanhã vejo isso'), array_fill(0, 40, 'tou a ir já'));
    $rates = \ChatMind\Chat\Dialect::rates($pt);
    $foreign = static fn (string $t) => \ChatMind\Chat\Dialect::foreign($t, $rates);
    T::eq([], $foreign('bora, mando-te já a mensagem'), 'European forms pass');
    T::eq(['proclitic'], $foreign('Te mando o link amanhã'), 'clitic before the verb');
    T::eq(['gerund'], $foreign('estou fazendo isso agora'), 'estar + gerund');
    T::eq(['a gente'], $foreign('a gente se fala'), 'a gente');
    $says = \ChatMind\Chat\Dialect::rates(array_merge($pt, array_fill(0, 10, 'a gente vê isso')));
    T::eq([], \ChatMind\Chat\Dialect::foreign('a gente se fala', $says), 'a marker the user writes is theirs');
    T::eq([], \ChatMind\Chat\Dialect::rates(array_fill(0, 80, 'see you at the legal office, pro tip')), 'off for people who do not write Portuguese');
});
