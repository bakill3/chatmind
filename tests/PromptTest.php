<?php
declare(strict_types=1);

use ChatMind\Chat\Personas;
use ChatMind\Chat\PromptBuilder;
use ChatMind\Llm\ThinkFilter;

function ctx(array $over = []): array
{
    return $over + [
        'me' => 'Alex',
        'others' => ['Sam'],
        'fingerprint' => [
            'messages' => 120, 'avg_words' => 4.2, 'avg_burst' => 2.1, 'lowercase_start_pct' => 91,
            'ends_period_pct' => 3, 'question_pct' => 20, 'exclaim_pct' => 5, 'emoji_pct' => 30,
            'top_emojis' => ['😂', '🙌'], 'laugh' => 'haha', 'phrases' => ['ok but', 'wait what'],
            'swears' => true, 'median_reply_s' => 120.0,
        ],
        'profile' => ['relationship' => 'friend', 'summary' => 'Close friends who hike.'],
        'history' => [
            ['sender' => 'Sam', 'body' => 'Coffee tomorrow?', 'kind' => 'text'],
            ['sender' => 'Alex', 'body' => 'yesss', 'kind' => 'text'],
            ['sender' => 'Sam', 'body' => '<Media omitted>', 'kind' => 'media'],
            ['sender' => 'Sam', 'body' => 'deleted', 'kind' => 'deleted'],
        ],
        'approved' => [['incoming' => 'You up?', 'reply' => 'always haha']],
        'incoming' => 'Want to hike Saturday?',
        'intent' => 'say yes but later than 7',
        'tone' => 'playful',
        'length' => 'shorter',
        'allow_swear' => false,
        'personas' => [],
    ];
}

test('Prompt: fingerprint, rules, examples and transcript are all present', function () {
    [$sys, $user] = PromptBuilder::build(ctx());
    T::eq('system', $sys['role']);
    T::contains('ghost-writing the next chat message as "Alex"', $sys['content']);
    T::contains('about 4.2 words', $sys['content']);
    T::contains('starts messages in lowercase', $sys['content']);
    T::contains('😂 🙌', $sys['content']);
    T::contains('"haha"', $sys['content']);
    T::contains('Relationship: friend.', $sys['content']);
    T::contains('No swearing.', $sys['content'], 'swearing off unless allowed AND detected');
    T::contains('playful', $sys['content']);
    T::contains('shorter than usual', $sys['content']);
    T::contains("Them: You up?\nAlex: always haha", $sys['content'], 'approved replies used as examples first');
    T::contains('Alex (me): yesss', $user['content']);
    T::contains('Sam: [media]', $user['content']);
    T::ok(!str_contains($user['content'], 'deleted'), 'deleted messages excluded');
    T::contains('New message from Sam:', $user['content']);
    T::contains('say yes but later than 7', $user['content']);
});

test('Prompt: swearing needs both permission and history', function () {
    [$sys] = PromptBuilder::build(ctx(['allow_swear' => true]));
    T::contains('Casual swearing is fine', $sys['content']);
    $c = ctx(['allow_swear' => true]);
    $c['fingerprint']['swears'] = false;
    [$sys] = PromptBuilder::build($c);
    T::contains('No swearing.', $sys['content']);
});

test('Prompt: empty incoming continues the conversation; personas add techniques', function () {
    [, $user] = PromptBuilder::build(ctx(['incoming' => '', 'intent' => '']));
    T::contains("Write Alex's next message", $user['content']);
    [$sys] = PromptBuilder::build(ctx(['personas' => Personas::select(['never_split', 'nope'])]));
    T::contains('Label their emotion', $sys['content']);
    T::eq(1, count(Personas::select(['never_split', 'nope'])), 'unknown persona ids ignored');
    T::eq(5, count(Personas::select(array_column(Personas::all(), 'id'))), 'capped at 5');
    T::eq(25, count(Personas::all()));
});

test('Prompt: cleanReply strips name prefixes and wrapping quotes', function () {
    T::eq('sounds good', PromptBuilder::cleanReply('Alex: sounds good', 'Alex'));
    T::eq('sounds good', PromptBuilder::cleanReply('"sounds good"', 'Alex'));
    T::eq('"a" and "b"', PromptBuilder::cleanReply('"a" and "b"', 'Alex'), 'inner quotes kept');
});

test('Prompt: extractJson tolerates fences, chatter and think blocks', function () {
    $raw = "<think>hmm</think>Sure! Here you go:\n```json\n{\"relationship\":\"friend\",\"tone\":[\"warm\"]}\n```";
    T::eq(['relationship' => 'friend', 'tone' => ['warm']], PromptBuilder::extractJson($raw));
    T::eq(null, PromptBuilder::extractJson('no json here'));
});

test('ThinkFilter: strips reasoning blocks even when tags are split across chunks', function () {
    $f = new ThinkFilter();
    $out = '';
    foreach (['<thi', 'nk>secret ', 'plan</th', 'ink>\n\nHello', ' <', 'b>world'] as $chunk) {
        $out .= $f->push($chunk);
    }
    $out .= $f->finish();
    T::eq('\n\nHello <b>world', $out);

    $f = new ThinkFilter();
    T::eq('plain text', $f->push('plain text') . $f->finish(), 'passthrough without tags');
    $f = new ThinkFilter();
    T::eq('', $f->push('<think>never closed') . $f->finish(), 'unterminated block dropped');
});

test('Drafter: times, days and numbers nobody mentioned are flagged as invented', function () {
    $u = static fn (string $r, string $k) => \ChatMind\Chat\Drafter::unsupported($r, $k);
    T::eq([], $u('bora às 20h no sábado', 'jantar sábado às 20h?'), 'repeating what was said is fine');
    T::eq(['domingo', '21:30'], $u('fica para domingo às 21:30', 'quando é o jantar?'), 'made-up time and day');
    T::eq([], $u('siga, logo vejo', 'vens hoje?'), 'no specifics, nothing flagged');
});

test('Client: the default model falls back once when it is missing, explicit models never do', function () {
    \ChatMind\Config::set('LLM_BASE_URL', fake_llm());
    \ChatMind\Config::set('LLM_MODEL', 'missing-model');
    \ChatMind\Config::set('LLM_FALLBACK_MODEL', 'fake');
    try {
        $c = new \ChatMind\Llm\Client();
        T::eq('bora ya', $c->complete([['role' => 'user', 'content' => 'vens?']]));
        T::eq('fake', $c->model(), 'later calls go straight to the fallback');
        $streamed = '';
        T::eq('bora ya', (new \ChatMind\Llm\Client())->stream([['role' => 'user', 'content' => 'vens?']], [], static function (string $d) use (&$streamed) { $streamed .= $d; }));
        T::eq('bora ya', $streamed, 'streaming falls back before the first token');
        $err = null;
        try {
            (new \ChatMind\Llm\Client('missing-model'))->complete([['role' => 'user', 'content' => 'x']]);
        } catch (\RuntimeException $e) {
            $err = $e->getMessage();
        }
        T::eq('llm_model_missing', $err, 'an explicit model (benchmarks, vision) is never swapped');
    } finally {
        \ChatMind\Config::set('LLM_MODEL', 'fake');
        \ChatMind\Config::set('LLM_FALLBACK_MODEL', '');
    }
});

test('Drafter: the streamed draft competes with the new ones under the same rules', function () {
    \ChatMind\Config::set('LLM_BASE_URL', fake_llm());
    $all = [['sender' => 'Ana', 'body' => 'vens?', 'kind' => 'text', 'sent_at' => '2026-01-01 10:00:00']];
    $d = \ChatMind\Chat\Drafter::prepare(['me' => 'Me', 'others' => ['Ana'], 'history' => $all, 'all' => $all, 'incoming' => '',
        'dialect' => \ChatMind\Chat\Dialect::rates(array_fill(0, 80, 'não sei, amanhã vejo isso'))]);
    $streamed = ['reply' => 'a gente se vê lá', 'attempts' => 1, 'reason' => null];
    $out = \ChatMind\Chat\Drafter::best(new \ChatMind\Llm\Client('fake'), $d, 0.8, 1, static fn (string $t) => $t === 'a gente se vê lá' ? 0.99 : 0.1, [], $streamed);
    T::eq(2, count($out['candidates']), 'streamed + new');
    T::eq('bora ya', $out['reply'], 'a Brazilian slip loses even with a higher voice score');
});

test('Prompt: a reply that runs on into the transcript is cut where the other side starts', function () {
    $c = static fn (string $r) => \ChatMind\Chat\PromptBuilder::cleanReply($r, 'Gabriel Brandão');
    T::eq("Com certeza\nàs 10h?", $c("Com certeza\nàs 10h?\nThem: só consigo segunda\nGabriel Brandão: Uiii"));
    T::eq('Siga', $c("Siga\nGabriel Brandão (me): amanhã falamos"));
    T::eq("Text: o recibo diz 4€\nboa", $c("Text: o recibo diz 4€\nboa"), 'other labels are left alone');
});

test('Client: a 500 right after a model swap is retried once on the same model', function () {
    $url = fake_llm();
    \ChatMind\Config::set('LLM_BASE_URL', $url);
    @unlink(sys_get_temp_dir() . '/cm-flaky-' . parse_url($url, PHP_URL_PORT));
    $c = new \ChatMind\Llm\Client('flaky-model');
    T::eq('bora ya', $c->complete([['role' => 'user', 'content' => 'vens?']]));
    T::eq('flaky-model', $c->model(), 'no fallback, same model');
    @unlink(sys_get_temp_dir() . '/cm-flaky-' . parse_url($url, PHP_URL_PORT));
});
