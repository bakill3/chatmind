<?php
declare(strict_types=1);

namespace ChatMind\Http;

/**
 * Shared secret between ChatMind and its local bridges (bridge/whatsapp).
 * Generated on first use into storage/ (outside the web root), so there is
 * nothing to configure. BRIDGE_KEY in the environment overrides it (Docker).
 */
final class Bridge
{
    private const HEARTBEAT_TTL = 20;

    public static function keyFile(): string
    {
        return CM_ROOT . '/storage/bridge.key';
    }

    public static function key(): string
    {
        $env = getenv('BRIDGE_KEY');
        if (is_string($env) && strlen($env) >= 32) {
            return $env;
        }
        $file = self::keyFile();
        if (!is_file($file)) {
            file_put_contents($file, bin2hex(random_bytes(32)));
            @chmod($file, 0600);
        }
        return trim((string) file_get_contents($file));
    }

    /** Reject anything that doesn't carry the bridge key. */
    public static function verify(): void
    {
        $sent = (string) ($_SERVER['HTTP_X_BRIDGE_KEY'] ?? '');
        if ($sent === '' || !hash_equals(self::key(), $sent)) {
            Response::json(['ok' => false, 'error' => 'bad_bridge_key'], 401);
        }
    }

    public static function heartbeat(string $provider): void
    {
        @touch(CM_ROOT . "/storage/bridge-{$provider}.alive");
    }

    public static function online(string $provider): bool
    {
        $file = CM_ROOT . "/storage/bridge-{$provider}.alive";
        clearstatcache(true, $file);
        return is_file($file) && time() - (int) filemtime($file) < self::HEARTBEAT_TTL;
    }

    public static function input(): array
    {
        $data = json_decode((string) file_get_contents('php://input'), true);
        return is_array($data) ? $data : [];
    }
}
