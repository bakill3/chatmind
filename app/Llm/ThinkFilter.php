<?php
declare(strict_types=1);

namespace ChatMind\Llm;

/**
 * Removes <think>…</think> reasoning blocks from a token stream. Tags may be
 * split across chunks, so partial tag prefixes are held back until resolved.
 */
final class ThinkFilter
{
    private const OPEN = '<think>';
    private const CLOSE = '</think>';

    private string $buffer = '';
    private bool $inside = false;

    /** Feed a chunk, get back whatever is safe to show. */
    public function push(string $chunk): string
    {
        $this->buffer .= $chunk;
        $out = '';
        while ($this->buffer !== '') {
            $tag = $this->inside ? self::CLOSE : self::OPEN;
            $pos = strpos($this->buffer, $tag);
            if ($pos !== false) {
                if (!$this->inside) {
                    $out .= substr($this->buffer, 0, $pos);
                }
                $this->buffer = substr($this->buffer, $pos + strlen($tag));
                $this->inside = !$this->inside;
                continue;
            }
            // Keep a possible partial tag at the end of the buffer.
            $keep = $this->partialSuffix($this->buffer, $tag);
            $emit = substr($this->buffer, 0, strlen($this->buffer) - $keep);
            if (!$this->inside) {
                $out .= $emit;
            }
            $this->buffer = substr($this->buffer, strlen($this->buffer) - $keep);
            break;
        }
        return $out;
    }

    /** Flush at end of stream. */
    public function finish(): string
    {
        $rest = $this->inside ? '' : $this->buffer;
        $this->buffer = '';
        return $rest;
    }

    private function partialSuffix(string $s, string $tag): int
    {
        $max = min(strlen($s), strlen($tag) - 1);
        for ($n = $max; $n > 0; $n--) {
            if (substr($s, -$n) === substr($tag, 0, $n)) {
                return $n;
            }
        }
        return 0;
    }
}
