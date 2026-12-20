<?php

namespace App\Repositories;

use App\Data\FetchResult;
use App\Exceptions\MissingApiKey;
use App\Models\Account;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * OnlyFansAPI client (GET /api/profiles/{username}). Performs exactly one request
 * per call. It never retries or sleeps: retry policy belongs to the queue layer
 * so a worker is never pinned waiting.
 */
class OnlyFans
{
    public function fetch(Account $account, string $username): FetchResult
    {
        $path = $this->profilePath($username);
        $maxBytes = (int) config('refresh.max_response_bytes');
        $startedAt = hrtime(true);

        try {
            $response = $this->request($account)
                ->withOptions(['on_headers' => function (ResponseInterface $response) use ($maxBytes): void {
                    if ((int) $response->getHeaderLine('Content-Length') > $maxBytes) {
                        throw new RuntimeException('Upstream response exceeds max_response_bytes');
                    }
                }])
                ->get($path, config('services.fans.fresh') ? ['fresh' => 'true'] : []);
        } catch (ConnectionException|TransferException|MissingApiKey $exception) {
            return new FetchResult(
                status: null,
                body: '',
                headers: [],
                durationMs: $this->elapsedMs($startedAt),
                transportError: $this->describeTransportError($exception),
            );
        }

        $headers = [];
        foreach ($response->headers() as $name => $values) {
            $headers[strtolower($name)] = implode(', ', $values);
        }

        return new FetchResult(
            status: $response->status(),
            body: substr($response->body(), 0, $maxBytes + 1),
            headers: $headers,
            durationMs: $this->elapsedMs($startedAt),
        );
    }

    public function profilePath(string $username): string
    {
        return str_replace('{username}', rawurlencode($username), (string) config('services.fans.profile_path'));
    }

    /**
     * Base request for an account, using that account's own API key and no other.
     * OnlyFansAPI rate limits are shared by every key of a team. The key is attached
     * here and nowhere else, so it never reaches logs or the attempts ledger.
     *
     * @throws MissingApiKey
     */
    public function request(Account $account): PendingRequest
    {
        if (blank($account->api_key)) {
            throw new MissingApiKey("Account \"{$account->name}\" has no API key.");
        }

        return Http::baseUrl((string) config('services.fans.base_url'))
            ->acceptJson()
            ->timeout((float) config('services.fans.timeout'))
            ->connectTimeout((float) config('services.fans.connect_timeout'))
            ->withToken($account->api_key);
    }

    private function elapsedMs(int|float $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }

    private function describeTransportError(\Throwable $exception): string
    {
        $message = $exception->getMessage();

        return match (true) {
            $exception instanceof MissingApiKey => 'missing_api_key',
            str_contains($message, 'max_response_bytes') => 'response_too_large',
            str_contains($message, 'timed out'), str_contains($message, 'cURL error 28') => 'timeout',
            default => 'connection_error',
        };
    }
}
