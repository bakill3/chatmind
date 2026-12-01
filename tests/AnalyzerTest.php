<?php
declare(strict_types=1);

use ChatMind\Chat\Analyzer;

function msg(string $sender, string $body, ?string $at, string $kind = 'text'): array
{
    return ['sender' => $sender, 'body' => $body, 'kind' => $kind, 'sent_at' => $at];
}

test('Analyzer: counts, initiations, reply times and bursts', function () {
    $s = Analyzer::analyze([
        msg('Sam', 'Morning! Coffee?', '2025-01-06 08:00:00'),      // Mon, initiates
        msg('Alex', 'yes', '2025-01-06 08:04:00'),                   // reply 240s
        msg('Alex', 'give me 10 haha', '2025-01-06 08:04:30'),       // burst
        msg('Sam', 'Great 😊', '2025-01-06 08:10:00'),                // reply 330s
        msg('Alex', 'u up? 😂', '2025-01-06 23:30:00'),               // >6h gap: initiates
        msg('Sam', '<Media omitted>', '2025-01-07 07:00:00', 'media'), // >6h gap: initiates
    ]);
    T::eq(6, $s['total']);
    T::eq(1, $s['media']);
    T::eq(3, $s['people']['Alex']['messages']);
    T::eq(3, $s['people']['Sam']['messages']);
    T::eq(1, $s['people']['Alex']['initiations']);
    T::eq(2, $s['people']['Sam']['initiations']);
    T::eq(240.0, $s['people']['Alex']['median_reply_s']);
    T::eq(330.0, $s['people']['Sam']['median_reply_s']);
    T::eq(1.5, $s['people']['Alex']['avg_burst'], '3 messages over 2 turns');
    T::eq('haha', $s['people']['Alex']['laugh']);
    T::eq(1, $s['people']['Sam']['media']);
});

test('Analyzer: heatmap, timeline, streaks and busiest day', function () {
    $s = Analyzer::analyze([
        msg('A', 'one', '2025-01-06 08:15:00'),  // Monday 08h
        msg('B', 'two', '2025-01-06 08:20:00'),
        msg('A', 'three', '2025-01-07 21:00:00'), // Tuesday 21h
        msg('B', 'four', '2025-01-08 10:00:00'),
        msg('A', 'five', '2025-03-01 10:00:00'),
    ]);
    T::eq(2, $s['heatmap'][0][8], 'Monday 08:00 bucket');
    T::eq(1, $s['heatmap'][1][21], 'Tuesday 21:00 bucket');
    T::eq(['2025-01', '2025-02', '2025-03'], array_column($s['timeline'], 'month'), 'gaps filled with empty months');
    T::eq(0, $s['timeline'][1]['count']);
    T::eq(3, $s['longest_streak']);
    T::eq(['date' => '2025-01-06', 'count' => 2], $s['busiest_day']);
    T::eq(4, $s['days_active']);
    T::eq(55, $s['span_days']);
});

test('Analyzer: casing, punctuation, emoji, stopwords and swearing', function () {
    $msgs = [];
    foreach (['hey whats up', 'lol ok 😂', 'pizza tonight?', 'pizza is life', 'damn that pizza was good', 'see u'] as $i => $b) {
        $msgs[] = msg('Alex', $b, sprintf('2025-02-01 10:%02d:00', $i));
    }
    $msgs[] = msg('Sam', 'Sounds good.', '2025-02-01 11:00:00');
    $s = Analyzer::analyze($msgs);
    $a = $s['people']['Alex'];
    T::eq(100.0, (float) $a['lowercase_start_pct']);
    T::eq(17.0, (float) $a['emoji_pct']);
    T::eq('pizza', $a['top_words'][0]['k'], 'stopwords filtered, frequency sorted');
    T::eq(3, $a['top_words'][0]['n']);
    T::ok($a['swear_pct'] > 0, 'swearing detected');
    T::eq(100.0, (float) $s['people']['Sam']['ends_period_pct']);
    T::eq('😂', $s['top_emojis'][0]['k']);
});

test('Analyzer: fingerprint for the chosen participant', function () {
    $msgs = [];
    for ($i = 0; $i < 10; $i++) {
        $msgs[] = msg('Me', 'haha ok sure ' . $i, sprintf('2025-02-01 10:%02d:00', $i * 2));
        $msgs[] = msg('You', 'Great!', sprintf('2025-02-01 10:%02d:30', $i * 2));
    }
    $s = Analyzer::analyze($msgs);
    $fp = Analyzer::fingerprint($s, 'Me');
    T::eq(10, $fp['messages']);
    T::eq('haha', $fp['laugh']);
    T::eq(['haha ok'], $fp['phrases']);
    T::eq(null, Analyzer::fingerprint($s, 'Nobody'));
});

test('Analyzer: handles transcripts without timestamps', function () {
    $s = Analyzer::analyze([msg('A', 'hi', null), msg('B', 'hello', null)]);
    T::eq(2, $s['total']);
    T::eq([], $s['timeline']);
    T::eq(null, $s['busiest_day']);
    T::eq(null, $s['people']['B']['median_reply_s']);
});
