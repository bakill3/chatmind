<?php
// Minimal OpenAI-compatible endpoint for offline tests. Replies "bora ya", except:
// memory questions get an answer citing excerpt [1] (or a bogus [99] when asked about "ghost").
header('Content-Type: application/json');
$in = json_decode((string) file_get_contents('php://input'), true) ?: [];
if (str_ends_with(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/models')) {
    echo json_encode(['data' => [['id' => 'fake']]]);
    return;
}
if (($in['model'] ?? '') === 'flaky-model' && !is_file($flag = sys_get_temp_dir() . '/cm-flaky-' . ($_SERVER['SERVER_PORT'] ?? ''))) {
    touch($flag); // first request after a model swap: 500, then fine
    http_response_code(500);
    echo json_encode(['error' => ['message' => 'llama-server not ready']]);
    return;
}
if (($in['model'] ?? '') === 'missing-model') {
    http_response_code(404);
    echo json_encode(['error' => ['message' => 'model "missing-model" not found, try pulling it first']]);
    return;
}
if (str_ends_with(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/embeddings')) {
    // Bag of words in 16 buckets, with a few synonyms sharing a bucket, so tests can
    // check that search finds a message by meaning without sharing a single word.
    $same = ['ferias' => 'vacation', 'férias' => 'vacation', 'holiday' => 'vacation', 'praia' => 'beach'];
    $data = [];
    foreach ((array) $in['input'] as $i => $text) {
        $v = array_fill(0, 300, 0.0);
        $text = preg_replace('/^(title: none \| text: |task: search result \| query: )/', '', mb_strtolower((string) $text));
        preg_match_all('/[\p{L}]{3,}/u', $text, $m);
        foreach ($m[0] as $w) {
            $v[crc32($same[$w] ?? $w) % 16] += 1.0;
        }
        $v[299] = 0.01;
        $data[] = ['index' => $i, 'embedding' => $v];
    }
    echo json_encode(['data' => $data]);
    return;
}
$system = (string) ($in['messages'][0]['content'] ?? '');
$user = end($in['messages'])['content'] ?? '';
$user = is_array($user) ? implode(' ', array_column($user, 'text')) : (string) $user;
$reply = 'bora ya';
if (str_contains($system, 'describe photos')) {
    $reply = "A receipt from a beach bar.\nText: Bar da Praia, 2 imperiais 4,00 EUR";
}
if (str_contains($system, 'numbered excerpts')) {
    $reply = str_contains($user, 'ghost') ? 'It was on Friday [99].' : 'On Saturday at 8 [1].';
}
if (!empty($in['stream'])) {
    header('Content-Type: text/event-stream');
    echo 'data: ' . json_encode(['choices' => [['delta' => ['content' => $reply]]]]) . "\n\ndata: [DONE]\n\n";
    return;
}
echo json_encode(['choices' => [['message' => ['content' => $reply]]]]);
