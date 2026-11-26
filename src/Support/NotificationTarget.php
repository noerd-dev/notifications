<?php

declare(strict_types=1);

namespace NoerdNotifications\Support;

use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Where a click on a notification leads — without the module knowing who owns
 * the target:
 *
 * - `route` + `component` + `arguments`: a record, opened like
 *   Noerd::modalFor() (the route wins when registered, the component is the
 *   fallback when the owning module has none)
 * - `url`: a plain page (a list, a report), navigated to
 */
final readonly class NotificationTarget
{
    /**
     * @param  array<string, mixed>  $arguments
     */
    public function __construct(
        public ?string $route = null,
        public ?string $component = null,
        public array $arguments = [],
        public ?string $url = null,
    ) {}

    /**
     * @param  array<string, mixed>|null  $target
     */
    public static function fromArray(?array $target): self
    {
        return new self(
            route: $target['route'] ?? null,
            component: $target['component'] ?? null,
            arguments: is_array($target['arguments'] ?? null) ? $target['arguments'] : [],
            url: $target['url'] ?? null,
        );
    }

    /**
     * A path on the own host: a leading slash, no protocol-relative `//`, no
     * backslash a browser would read as one and no control character.
     */
    public static function isSafeRelativePath(?string $path): bool
    {
        return is_string($path)
            && str_starts_with($path, '/')
            && ! str_starts_with($path, '//')
            && ! str_contains($path, '\\')
            && preg_match('/[\x00-\x1F\x7F]/', $path) !== 1;
    }

    public function isEmpty(): bool
    {
        return $this->route === null && $this->component === null && $this->url === null;
    }

    /**
     * The relative URL that opens the target as a page: the route with its
     * arguments when it is registered, else the plain url when it is a safe
     * relative path. Null = nothing to navigate to (a component-only target).
     */
    public function relativeUrl(): ?string
    {
        if ($this->route !== null && Route::has($this->route)) {
            try {
                return route($this->route, $this->arguments, false);
            } catch (Throwable) {
                // A missing route parameter: fall through to the plain url.
            }
        }

        return self::isSafeRelativePath($this->url) ? $this->url : null;
    }

    /**
     * @return array{route: ?string, component: ?string, arguments: array<string, mixed>, url: ?string}
     */
    public function toArray(): array
    {
        return [
            'route' => $this->route,
            'component' => $this->component,
            'arguments' => $this->arguments,
            'url' => $this->url,
        ];
    }
}
