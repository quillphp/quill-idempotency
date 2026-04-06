<?php

namespace Quill\Idempotency\Tests\Feature;

use Quill\Idempotency\Tests\TestCase;
use Quill\Idempotency\Idempotency;
use Quill\Http\HttpResponse;
use Quill\Contracts\StorageInterface;

class IdempotencyTest extends TestCase
{
    private array $memoryStorage = [];

    /**
     * Create a simple in-memory mock for StorageInterface.
     */
    protected function getStorageMock(): StorageInterface
    {
        return new class($this->memoryStorage) implements StorageInterface {
            private array $db;
            public function __construct(array &$db) { $this->db = &$db; }
            public function get(string $key): ?string { return $this->db[$key] ?? null; }
            public function set(string $key, string $value, int $ttl = 0): void { 
                $this->db[$key] = $value; 
            }
            public function delete(string $key): void { unset($this->db[$key]); }
            public function reset(): void { $this->db = []; }
            public function close(): void {}
        };
    }

    /**
     * Verify that the first request with a unique key saves the response to storage.
     */
    public function test_first_request_saves_response(): void
    {
        $storage = $this->getStorageMock();
        $middleware = Idempotency::new([
            'storage'   => $storage,
            'header'    => 'X-Idempotency-Key'
        ]);
        
        $request = $this->createRequest('POST', '/api/orders', [
            'X-Idempotency-Key' => 'unique-key-1'
        ]);
        
        $response = $middleware->handle($request, $this->getNextHandler(201, ['id' => 100]));
        
        $this->assertEquals(201, $response->status);
        $this->assertNotNull($storage->get('idempotency:unique-key-1'));
    }

    /**
     * Verify that a second request with the same key returns the cached response without calling the handler.
     */
    public function test_second_request_returns_cached_response(): void
    {
        $storage = $this->getStorageMock();
        $middleware = Idempotency::new([
            'storage'   => $storage,
            'header'    => 'X-Idempotency-Key'
        ]);
        
        $request = $this->createRequest('POST', '/api/orders', [
            'X-Idempotency-Key' => 'repeat-key-1'
        ]);
        
        // Initial request processing
        $middleware->handle($request, $this->getNextHandler(201, ['id' => 200]));
        
        // Duplicate request processing
        $response = $middleware->handle($request, function() {
            throw new \Exception("The middleware handler should not be called for a cached idempotent request.");
        });
        
        $this->assertEquals(201, $response->status);
        $this->assertEquals(200, $response->data['id']);
        $this->assertEquals('true', $response->headers['X-Idempotency-Cached']);
    }

    /**
     * Verify that missing idempotency key allows the request to pass through without caching.
     */
    public function test_missing_key_is_ignored(): void
    {
        $storage = $this->getStorageMock();
        $middleware = Idempotency::new(['storage' => $storage]);
        
        $request = $this->createRequest('POST', '/api/orders');
        $response = $middleware->handle($request, $this->getNextHandler(200, ['status' => 'processed']));
        
        $this->assertEquals(200, $response->status);
        $this->assertArrayNotHasKey('X-Idempotency-Cached', $response->headers);
    }
}
