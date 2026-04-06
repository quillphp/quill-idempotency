<?php

declare(strict_types=1);

namespace Quill\Idempotency;

use Quill\Contracts\ConfigurableMiddleware;
use Quill\Contracts\MiddlewareInterface;
use Quill\Contracts\StorageInterface;
use Quill\Http\Request;
use Quill\Http\HttpResponse;
use Quill\Runtime\Json;

/**
 * Idempotency middleware to prevent duplicate operations.
 * Requires a StorageInterface backend (Redis, APCu, etc.).
 */
class Idempotency implements MiddlewareInterface
{
    use ConfigurableMiddleware;

    /** @var array<string, mixed> */
    protected array $config = [];

    private StorageInterface $storage;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge(self::defaults(), $config);
        $this->storage = $this->config['storage'];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function defaults(): array
    {
        return [
            'storage'        => null, // REQUIRED: StorageInterface
            'header'         => 'X-Idempotency-Key',
            'ttl'            => 86400, // 24 hours
            'methods'        => ['POST', 'PATCH', 'PUT'],
            'cached_header'  => 'X-Idempotency-Cached',
        ];
    }

    public function handle(Request $request, callable $next): mixed
    {
        // Only apply to configured methods
        if (!in_array($request->method(), $this->config['methods'], true)) {
            return $next($request);
        }

        $key = $request->header($this->config['header']);
        if (!$key) {
            return $next($request);
        }

        $storageKey = "idempotency:{$key}";
        
        // 1. Check if we have a cached response
        $cached = $this->storage->get($storageKey);
        if ($cached !== null) {
            // Check for lock state
            if ($cached === 'IN_PROGRESS') {
                return new HttpResponse(['error' => 'Conflict: Request matching this idempotency key is already in progress.'], 409);
            }

            $decoded = Json::decode($cached);
            $response = new HttpResponse(
                $decoded['data'],
                (int)$decoded['status'],
                (array)($decoded['headers'] ?? [])
            );
            
            // Add cached header
            $response->header($this->config['cached_header'], 'true');
            return $response;
        }

        // 2. Set 'IN_PROGRESS' lock
        // Note: StorageInterface doesn't have NX support in standard contract, 
        // but we should ideally use an atomic 'set if not exists'. 
        // For now, we simulate with a short TTL.
        $this->storage->set($storageKey, 'IN_PROGRESS', 60);

        try {
            /** @var mixed $response */
            $response = $next($request);

            // 3. Cache the response if it's an HttpResponse
            if ($response instanceof HttpResponse) {
                $payload = Json::encode([
                    'status'  => $response->status,
                    'data'    => $response->data,
                    'headers' => $response->headers,
                ]);
                $this->storage->set($storageKey, $payload, (int)$this->config['ttl']);
            } else {
                // If response isn't object, we can't easily cache it in structured way here
                // but we clear the lock.
                $this->storage->delete($storageKey);
            }

            return $response;
        } catch (\Throwable $e) {
            // Clear lock on failure
            $this->storage->delete($storageKey);
            throw $e;
        }
    }
}
