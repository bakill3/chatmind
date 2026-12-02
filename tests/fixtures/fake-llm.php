<?php
// Minimal OpenAI-compatible endpoint for offline tests: always replies "bora ya".
header('Content-Type: application/json');
$in = json_decode((string) file_get_contents('php://input'), true) ?: [];
if (str_ends_with(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/models')) {
    echo json_encode(['data' => [['id' => 'fake']]]);
    return;
}
if (!empty($in['stream'])) {
    header('Content-Type: text/event-stream');
    echo 'data: ' . json_encode(['choices' => [['delta' => ['content' => 'bora ya']]]]) . "\n\ndata: [DONE]\n\n";
    return;
}
echo json_encode(['choices' => [['message' => ['content' => 'bora ya']]]]);
