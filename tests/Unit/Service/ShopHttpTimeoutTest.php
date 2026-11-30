<?php

namespace App\Tests\Unit\Service;

use App\Service\AbstractShopService;
use PHPUnit\Framework\TestCase;

/**
 * A shop request that hangs must fail, since sync batches run one at a time inside the worker. Requests go to a local
 * socket that accepts connections (the kernel's backlog does) but never answers.
 */
final class ShopHttpTimeoutTest extends TestCase
{
    /** @var resource */
    private $server;
    private string $url;

    protected function setUp(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertNotFalse($server, $errorMessage);
        $this->server = $server;
        $this->url = 'http://'.stream_socket_get_name($server, false).'/';
    }

    protected function tearDown(): void
    {
        fclose($this->server);
    }

    private function service(): AbstractShopService
    {
        return new class extends AbstractShopService {
            protected const READ_TIMEOUT = 1;

            public function getProductData(string $url): array
            {
                return [];
            }
        };
    }

    public function testCurlRequestFailsWhenTheServerStopsResponding(): void
    {
        $start = microtime(true);

        try {
            $this->service()->curlRequest($this->url, ['query' => 'x']);
            self::fail('the request should have timed out');
        } catch (\Exception $e) {
            self::assertStringStartsWith('Curl error:', $e->getMessage());
        }

        self::assertLessThan(10, microtime(true) - $start);
    }

    public function testGetHtmlFailsWhenTheServerStopsResponding(): void
    {
        $start = microtime(true);

        try {
            // file_get_contents() warns before it returns false
            @$this->service()->getHtml($this->url);
            self::fail('the request should have timed out');
        } catch (\Exception $e) {
            self::assertSame('Failed to load HTML file', $e->getMessage());
        }

        self::assertLessThan(10, microtime(true) - $start);
    }
}
