<?php
declare(strict_types=1);

namespace ChatMind\Llm;

use ChatMind\Config;
use RuntimeException;

/**
 * Client for any OpenAI-compatible chat completions API:
 * Ollama, llama.cpp server, LM Studio, vLLM, LocalAI, or OpenAI itself.
 */
final class Client
{
    private string $baseUrl;
    private string $model;
    private string $apiKey;
    private int $timeout;
    /** Used once if the default model is missing or fails to load (LLM_FALLBACK_MODEL). */
    private ?string $fallback = null;
    private const RETRY_PAUSE_US = 2_000_000;

    public function __construct(?string $model = null)
    {
        $this->baseUrl = rtrim((string) Config::get('LLM_BASE_URL'), '/');
        // Accept a full ".../chat/completions" URL too (v1 config compatibility).
        $this->baseUrl = preg_replace('#/chat/completions$#', '', $this->baseUrl) ?? $this->baseUrl;
        $this->model = $model ?: (string) Config::get('LLM_MODEL');
        // Only the default model falls back: an explicit model (a benchmark, vision,
        // embeddings) must fail loudly rather than quietly become another model.
        if (!$model) {
            $fb = trim((string) Config::get('LLM_FALLBACK_MODEL'));
            $this->fallback = $fb !== '' && $fb !== $this->model ? $fb : null;
        }
        $this->apiKey = (string) Config::get('LLM_API_KEY');
        $this->timeout = Config::int('LLM_TIMEOUT', 120);
    }

    public function model(): string
    {
        return $this->model;
    }

    /** Non-streaming completion. */
    public function complete(array $messages, array $options = []): string
    {
        return $this->withFallback(fn () => $this->completeOnce($messages, $options));
    }

    private function completeOnce(array $messages, array $options): string
    {
        $payload = $this->payload($messages, $options, false);
        $raw = $this->request('/chat/completions', $payload);
        $data = json_decode($raw, true);
        $content = $data['choices'][0]['message']['content'] ?? null;
        if (!is_string($content)) {
            throw new RuntimeException('llm_bad_response');
        }
        $filter = new ThinkFilter();
        return trim($filter->push($content) . $filter->finish());
    }

    /**
     * Streaming completion. $onDelta receives visible text as it arrives.
     * Returns the full visible text.
     */
    public function stream(array $messages, array $options, callable $onDelta): string
    {
        $started = false;
        $tracked = static function (string $d) use ($onDelta, &$started): void {
            $started = true;
            $onDelta($d);
        };
        // Falling back halfway through a streamed reply would mix two models: only before the first token.
        return $this->withFallback(fn () => $this->streamOnce($messages, $options, $tracked), static fn () => !$started);
    }

    /**
     * Run $call; if the model is missing or failed to load (Ollama answers 500 when it runs
     * out of memory) and a fallback is set, switch to it for good and run $call again.
     */
    private function withFallback(callable $call, ?callable $canRetry = null): string
    {
        try {
            try {
                return $call();
            } catch (RuntimeException $e) {
                // Ollama can answer 500 to the first request right after it swaps models
                // (seen with gemma4 after qwen3.5 was evicted). Same model, once more.
                if ($e->getMessage() !== 'llm_http_500' || ($canRetry && !$canRetry())) {
                    throw $e;
                }
                usleep(self::RETRY_PAUSE_US);
                return $call();
            }
        } catch (RuntimeException $e) {
            $loadFailure = in_array($e->getMessage(), ['llm_model_missing', 'llm_http_500'], true);
            if ($this->fallback === null || !$loadFailure || ($canRetry && !$canRetry())) {
                throw $e;
            }
            error_log("llm: {$this->model} unavailable ({$e->getMessage()}), using {$this->fallback}");
            $this->model = $this->fallback;
            $this->fallback = null;
            return $call();
        }
    }

    private function streamOnce(array $messages, array $options, callable $onDelta): string
    {
        $payload = $this->payload($messages, $options, true);
        $filter = new ThinkFilter();
        $buffer = '';
        $full = '';
        $errorBody = '';

        $ch = curl_init($this->baseUrl . '/chat/completions');
        curl_setopt_array($ch, [
            // No total cap on streams (slow CPUs, reasoning models): abort only when the server goes silent.
            CURLOPT_TIMEOUT => 0,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => $this->timeout,
        ] + $this->curlOptions($payload) + [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$buffer, &$full, &$errorBody, $filter, $onDelta): int {
                $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if ($status >= 400) {
                    $errorBody .= $chunk;
                    return strlen($chunk);
                }
                $buffer .= $chunk;
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $pos));
                    $buffer = substr($buffer, $pos + 1);
                    if (!str_starts_with($line, 'data:')) {
                        continue;
                    }
                    $data = trim(substr($line, 5));
                    if ($data === '[DONE]') {
                        continue;
                    }
                    $json = json_decode($data, true);
                    $delta = $json['choices'][0]['delta']['content'] ?? '';
                    if (is_string($delta) && $delta !== '') {
                        $visible = $filter->push($delta);
                        if ($visible !== '') {
                            $full .= $visible;
                            $onDelta($visible);
                        }
                    }
                }
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno || $ok === false) {
            throw new RuntimeException('llm_unreachable');
        }
        if ($status >= 400) {
            throw new RuntimeException(self::describeError($status, $errorBody));
        }
        $rest = $filter->finish();
        if ($rest !== '') {
            $full .= $rest;
            $onDelta($rest);
        }
        return $full;
    }

    /** @return string[] model ids exposed by the server */
    public function models(): array
    {
        $raw = $this->request('/models', null, 5);
        $data = json_decode($raw, true);
        $ids = [];
        foreach ((array) ($data['data'] ?? []) as $m) {
            if (isset($m['id']) && is_string($m['id'])) {
                $ids[] = $m['id'];
            }
        }
        sort($ids);
        return $ids;
    }

    /**
     * Embeddings for a batch of texts (OpenAI-compatible /embeddings), in input order.
     *
     * @param list<string> $inputs
     * @return list<list<float>>
     */
    public function embed(array $inputs): array
    {
        $data = json_decode($this->request('/embeddings', ['model' => $this->model, 'input' => array_values($inputs)]), true);
        $rows = (array) ($data['data'] ?? []);
        usort($rows, static fn ($a, $b) => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));
        $out = array_map(static fn ($r) => array_map('floatval', (array) ($r['embedding'] ?? [])), $rows);
        if (count($out) !== count($inputs)) {
            throw new RuntimeException('llm_bad_embeddings');
        }
        return $out;
    }

    private function payload(array $messages, array $options, bool $stream): array
    {
        return [
            'model' => $this->model,
            'messages' => $messages,
            'temperature' => (float) ($options['temperature'] ?? 0.8),
            'max_tokens' => (int) ($options['max_tokens'] ?? Config::int('LLM_MAX_TOKENS', 1500)),
            'stream' => $stream,
        ] + (isset($options['seed']) ? ['seed' => (int) $options['seed']] : [])
          + (isset($options['json']) ? ['response_format' => ['type' => 'json_object']] : [])
          + (($options['think'] ?? true) === false && $this->canSkipThinking() ? ['reasoning_effort' => 'none'] : []);
    }

    /**
     * Reasoning models (qwen3, deepseek-r1...) think for hundreds of tokens before a
     * one-line chat reply: 15-30s of waiting for nothing. Ollama turns that off with
     * reasoning_effort "none". Other servers may reject the field, so it is only sent
     * to Ollama unless LLM_NO_THINK=1 (or 0 to never send it).
     */
    private function canSkipThinking(): bool
    {
        $flag = Config::get('LLM_NO_THINK');
        if ($flag !== null && $flag !== '') {
            return in_array(strtolower((string) $flag), ['1', 'true', 'yes', 'on'], true);
        }
        return str_contains($this->baseUrl, ':11434') || stripos($this->baseUrl, 'ollama') !== false;
    }

    private function curlOptions(?array $payload, ?int $timeout = null): array
    {
        $headers = ['Accept: application/json, text/event-stream'];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }
        $opts = [
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout ?? $this->timeout,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($payload !== null) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        }
        return $opts;
    }

    private function request(string $path, ?array $payload, ?int $timeout = null): string
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, $this->curlOptions($payload, $timeout) + [CURLOPT_RETURNTRANSFER => true]);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($errno || $raw === false) {
            throw new RuntimeException('llm_unreachable');
        }
        if ($status >= 400) {
            throw new RuntimeException(self::describeError($status, (string) $raw));
        }
        return (string) $raw;
    }

    private static function describeError(int $status, string $body): string
    {
        $data = json_decode($body, true);
        $msg = $data['error']['message'] ?? $data['error'] ?? null;
        if ($status === 404 && is_string($msg) && stripos($msg, 'model') !== false) {
            return 'llm_model_missing';
        }
        if ($status === 401 || $status === 403) {
            return 'llm_auth';
        }
        return 'llm_http_' . $status;
    }
}
