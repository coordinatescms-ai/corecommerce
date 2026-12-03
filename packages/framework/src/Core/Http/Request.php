<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Http;

/**
 * A snapshot of the current HTTP request. Controllers and services read input from here and never touch
 * $_GET / $_POST / $_SERVER directly, so the same code can be run from a test or a console with plain arrays.
 */
final class Request
{
    public readonly ParameterBag $query;
    public readonly ParameterBag $post;
    public readonly ParameterBag $server;
    public readonly ParameterBag $cookies;
    public readonly ParameterBag $files;

    /** @param array<string, mixed> $query @param array<string, mixed> $post @param array<string, mixed> $server */
    public function __construct(array $query = [], array $post = [], array $server = [], array $cookies = [], array $files = [])
    {
        $this->query = new ParameterBag($query);
        $this->post = new ParameterBag($post);
        $this->server = new ParameterBag($server);
        $this->cookies = new ParameterBag($cookies);
        $this->files = new ParameterBag($files);
    }

    /** Built from the PHP globals at the moment of the call, so it always shows their current state. */
    public static function fromGlobals(): self
    {
        return new self($_GET, $_POST, $_SERVER, $_COOKIE, $_FILES);
    }

    public function method(): string
    {
        return strtoupper($this->server->string('REQUEST_METHOD', 'GET'));
    }

    public function isPost(): bool
    {
        return $this->method() === 'POST';
    }

    public function header(string $name): string
    {
        return $this->server->string('HTTP_' . strtoupper(str_replace('-', '_', $name)));
    }
}
