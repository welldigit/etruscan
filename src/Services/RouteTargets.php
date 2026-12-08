<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * The app's routes as test evidence: which controller a route name or a
 * request path reaches. Feature tests rarely name the controller they
 * exercise; they call `route('monitors.index')` or `->get('/monitors')`.
 * Reading the router (nothing is requested, nothing booted beyond what
 * artisan already booted) turns those calls into a link to the class.
 */
#[\EtruscanNode('route-targets')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('evidence')]
final readonly class RouteTargets
{
    /**
     * @param  array<string, string>  $byName  Route name => lower-cased controller FQCN.
     * @param  list<array{pattern: string, controller: string}>  $byPath  URI pattern => lower-cased controller FQCN.
     */
    public function __construct(private array $byName = [], private array $byPath = []) {}

    public static function fromRouter(?Router $router = null): self
    {
        $router ??= app('router');
        $byName = [];
        $byPath = [];

        foreach ($router->getRoutes()->getRoutes() as $route) {
            $controller = self::controller($route);

            if ($controller === null) {
                continue;
            }

            if (is_string($route->getName()) && $route->getName() !== '') {
                $byName[$route->getName()] = $controller;
            }

            $byPath[] = ['pattern' => self::pattern($route->uri()), 'controller' => $controller];
        }

        return new self($byName, $byPath);
    }

    public function forName(string $name): ?string
    {
        return $this->byName[$name] ?? null;
    }

    /**
     * The controller a test request reaches. Parts of the path the test
     * builds at run time ("/monitors/{$monitor->uuid}") arrive as a NUL
     * byte, which matches any one path segment.
     */
    public function forPath(string $path): ?string
    {
        $path = (string) preg_replace('#^[a-z][a-z0-9+.-]*://[^/]*#i', '', $path);
        $path = trim(explode('?', explode('#', $path, 2)[0], 2)[0], '/');

        foreach ($this->byPath as $route) {
            if (preg_match($route['pattern'], $path) === 1) {
                return $route['controller'];
            }
        }

        return null;
    }

    private static function controller(Route $route): ?string
    {
        $uses = $route->getAction('uses');

        if (! is_string($uses) || $uses === '') {
            return null;
        }

        return strtolower(ltrim(explode('@', $uses, 2)[0], '\\'));
    }

    private static function pattern(string $uri): string
    {
        $segments = [];

        foreach (explode('/', trim($uri, '/')) as $segment) {
            $segments[] = match (true) {
                preg_match('/^\{[^}]+\?\}$/', $segment) === 1 => '(?:/[^/]+)?',
                default => '/'.preg_replace_callback(
                    '/\{[^}]+\}|[^{]+/',
                    static fn (array $part): string => str_starts_with($part[0], '{') ? '[^/]+' : preg_quote($part[0], '#'),
                    $segment,
                ),
            };
        }

        $pattern = implode('', $segments);

        return '#^'.substr($pattern, str_starts_with($pattern, '/') ? 1 : 0).'$#';
    }
}
