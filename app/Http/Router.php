<?php
declare(strict_types=1);

namespace ChatMind\Http;

/**
 * Tiny regex router. Patterns use {name} placeholders that match one path
 * segment, or {id} which only matches digits.
 */
final class Router
{
    /** @var array<int,array{string,string,callable}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->routes[] = ['GET', $pattern, $handler];
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->routes[] = ['POST', $pattern, $handler];
    }

    /**
     * @return array{0:?callable,1:array<string,string>,2:bool} handler, params, methodMismatch
     */
    public function match(string $method, string $path): array
    {
        $path = '/' . trim($path, '/');
        $methodMismatch = false;
        foreach ($this->routes as [$m, $pattern, $handler]) {
            $regex = '#^' . preg_replace_callback('/\{(\w+)\}/', static function ($x) {
                return $x[1] === 'id' ? '(?P<id>\d+)' : '(?P<' . $x[1] . '>[^/]+)';
            }, rtrim($pattern, '/') ?: '/') . '$#';
            if (preg_match($regex, $path, $matches)) {
                if ($m !== $method) {
                    $methodMismatch = true;
                    continue;
                }
                $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
                return [$handler, $params, false];
            }
        }
        return [null, [], $methodMismatch];
    }

    public function dispatch(string $method, string $uri): void
    {
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        [$handler, $params, $mismatch] = $this->match($method, rawurldecode($path));
        if ($handler === null) {
            Response::error($mismatch ? 405 : 404);
            return;
        }
        $handler($params);
    }
}
