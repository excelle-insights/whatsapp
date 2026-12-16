<?php
declare(strict_types=1);

namespace ExcelleInsights\WhatsApp\Tests\Support;

use ExcelleInsights\WhatsApp\Contracts\HttpClientInterface;

/**
 * Scripted Graph API: responses are matched by "METHOD path-substring" and
 * every request is recorded with the bearer token it carried.
 */
final class FakeHttpClient implements HttpClientInterface
{
    /** @var list<array{method: string, url: string, token: ?string, body: mixed}> */
    public array $requests = [];

    /** @var array<string, array{status: int, body: mixed}> */
    private array $routes = [];

    public function on(string $method, string $pathContains, mixed $body, int $status = 200): self
    {
        $this->routes[strtoupper($method) . ' ' . $pathContains] = ['status' => $status, 'body' => $body];
        return $this;
    }

    public function send(string $method, string $url, array $headers = [], $body = null): array
    {
        $auth = $headers['Authorization'] ?? null;
        $this->requests[] = [
            'method' => strtoupper($method),
            'url'    => $url,
            'token'  => $auth ? substr($auth, 7) : null,
            'body'   => $body,
        ];

        // Longest matching pattern wins so specific routes beat generic ones.
        $best = null;
        foreach ($this->routes as $key => $response) {
            [$m, $path] = explode(' ', $key, 2);
            if ($m === strtoupper($method) && str_contains($url, $path)) {
                if ($best === null || strlen($path) > strlen($best[0])) {
                    $best = [$path, $response];
                }
            }
        }

        if ($best === null) {
            return ['status' => 404, 'headers' => [], 'body' => json_encode(['error' => ['message' => "no fake route for {$method} {$url}"]])];
        }

        return ['status' => $best[1]['status'], 'headers' => [], 'body' => json_encode($best[1]['body'])];
    }

    /** @return list<array{method: string, url: string, token: ?string, body: mixed}> */
    public function requestsTo(string $method, string $pathContains): array
    {
        return array_values(array_filter(
            $this->requests,
            static fn($r) => $r['method'] === strtoupper($method) && str_contains($r['url'], $pathContains)
        ));
    }
}
