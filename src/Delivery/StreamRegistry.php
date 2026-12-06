<?php

declare(strict_types=1);

namespace Foxws\Media\Delivery;

use Closure;
use DateInterval;
use DateTimeInterface;
use Foxws\Media\Opener;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;

/**
 * The streams served by Route::mediaStream(), defined once, e.g. in a service provider.
 */
class StreamRegistry
{
    /** @var array<string, StreamDefinition> */
    protected array $definitions = [];

    public function __construct(protected Router $router) {}

    /**
     * Define how a stream is resolved from its route parameters, e.g.
     * fn (Video $video) => Media::fromDisk('videos')->open($video->renditions()).
     *
     * @param  Closure(mixed ...): (DirectStream|Opener)  $resolver
     */
    public function define(string $name, Closure $resolver): StreamDefinition
    {
        return $this->definitions[$name] = new StreamDefinition($name, $resolver);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function definition(string $name): StreamDefinition
    {
        return $this->definitions[$name] ?? throw new InvalidArgumentException("Media stream [{$name}] is not defined.");
    }

    /**
     * The URL of a stream's HLS playlist with fragmented MP4 (CMAF) segments, which DASH shares,
     * signed when the stream is. Encrypted streams need hlsUrl().
     *
     * @param  array<string, mixed>  $parameters
     * @param  DateTimeInterface|DateInterval|int|null  $expires  When a signed URL expires (seconds from now as int); null for the stream's lifetime.
     *
     * @throws InvalidArgumentException
     */
    public function url(string $name, array $parameters = [], DateTimeInterface|DateInterval|int|null $expires = null): string
    {
        return $this->routeUrl($name, 'cmaf', $parameters, $expires);
    }

    /**
     * The URL of a stream's HLS playlist with MPEG-TS segments, signed when the stream is.
     *
     * @param  array<string, mixed>  $parameters
     * @param  DateTimeInterface|DateInterval|int|null  $expires  When a signed URL expires (seconds from now as int); null for the stream's lifetime.
     *
     * @throws InvalidArgumentException
     */
    public function hlsUrl(string $name, array $parameters = [], DateTimeInterface|DateInterval|int|null $expires = null): string
    {
        return $this->routeUrl($name, 'hls', $parameters, $expires);
    }

    /**
     * The URL of a stream's DASH manifest, signed when the stream is.
     *
     * @param  array<string, mixed>  $parameters
     * @param  DateTimeInterface|DateInterval|int|null  $expires  When a signed URL expires (seconds from now as int); null for the stream's lifetime.
     *
     * @throws InvalidArgumentException
     */
    public function dashUrl(string $name, array $parameters = [], DateTimeInterface|DateInterval|int|null $expires = null): string
    {
        return $this->routeUrl($name, 'dash', $parameters, $expires);
    }

    /**
     * The URL of a stream's chapters as WebVTT, signed when the stream is.
     *
     * @param  array<string, mixed>  $parameters
     * @param  DateTimeInterface|DateInterval|int|null  $expires  When a signed URL expires (seconds from now as int); null for the stream's lifetime.
     *
     * @throws InvalidArgumentException
     */
    public function chaptersUrl(string $name, array $parameters = [], DateTimeInterface|DateInterval|int|null $expires = null): string
    {
        return $this->routeUrl($name, 'chapters', $parameters, $expires);
    }

    /**
     * @param  array<string, mixed>  $parameters
     *
     * @throws InvalidArgumentException
     */
    protected function routeUrl(string $name, string $role, array $parameters, DateTimeInterface|DateInterval|int|null $expires): string
    {
        $definition = $this->definition($name);
        $route = $this->route($name, $role);

        if ($expires !== null && ! $definition->isSigned()) {
            throw new InvalidArgumentException("Media stream [{$name}] is not signed, so its URLs can't expire. Call signed() on its definition.");
        }

        return $definition->isSigned()
            ? URL::temporarySignedRoute($route, $expires ?? now()->addSeconds($definition->lifetime()), $parameters)
            : URL::route($route, $parameters);
    }

    /**
     * The name of one of the stream's routes, wherever Route::mediaStream() registered it.
     *
     * @throws InvalidArgumentException
     */
    protected function route(string $name, string $role): string
    {
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (($route->defaults['mediaStream'] ?? null) === $name && str_ends_with((string) $route->getName(), ".{$role}")) {
                return (string) $route->getName();
            }
        }

        throw new InvalidArgumentException("Media stream [{$name}] has no route. Register one with Route::mediaStream().");
    }
}
