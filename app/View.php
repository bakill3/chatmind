<?php
declare(strict_types=1);

namespace ChatMind;

/**
 * Plain-PHP templates. A view renders into $content, which the layout prints.
 */
final class View
{
    public static function render(string $view, array $data = [], ?string $layout = 'layouts/app'): string
    {
        $content = self::capture($view, $data);
        if ($layout === null) {
            return $content;
        }
        return self::capture($layout, $data + ['content' => $content]);
    }

    public static function partial(string $view, array $data = []): string
    {
        return self::capture('partials/' . $view, $data);
    }

    private static function capture(string $__view, array $__data): string
    {
        $__file = CM_ROOT . '/views/' . $__view . '.php';
        if (!is_file($__file)) {
            throw new \RuntimeException("View not found: {$__view}");
        }
        extract($__data, EXTR_SKIP);
        ob_start();
        try {
            require $__file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }
}
