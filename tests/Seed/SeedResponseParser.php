<?php

namespace App\Tests\Seed;

use App\Entity\Product;
use App\Service\DmService;
use App\Service\HoferService;
use App\Service\LidlService;
use App\Service\MercatorService;
use App\Service\SparService;
use App\Service\TusService;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Parses stored shop responses with the real shop services and never makes an HTTP request.
 */
final class SeedResponseParser
{
    /**
     * @return list<array> normalized items, see AbstractShopService
     */
    public function parse(string $source, array $response): array
    {
        return match ($source) {
            Product::SOURCE_DM => (new class($response) extends DmService {
                public function __construct(private array $response)
                {
                    parent::__construct(new NullLogger());
                }

                public function getJson(string $url): array
                {
                    return $this->response;
                }
            })->getProductsData('seed'),
            Product::SOURCE_HOFER => (new class($response) extends HoferService {
                public function __construct(private array $response)
                {
                }

                public function getJson(string $url): array
                {
                    return $this->response;
                }
            })->getProductsData(0)['items'],
            Product::SOURCE_LIDL => $this->parseLidl($response),
            Product::SOURCE_MERCATOR => (new class($response) extends MercatorService {
                public function __construct(private array $response)
                {
                    parent::__construct(new NullLogger());
                }

                public function getJson(string $url): array
                {
                    return $this->response;
                }
            })->getProductsData('seed'),
            Product::SOURCE_SPAR => $this->parseSpar($response),
            Product::SOURCE_TUS => $this->parseTus($response),
            default => throw new \InvalidArgumentException(sprintf('No seed parser for source "%s".', $source)),
        };
    }

    private function parseLidl(array $response): array
    {
        $service = new class($response) extends LidlService {
            public function __construct(private array $response)
            {
            }

            public function getJson(string $url): array
            {
                return $this->response;
            }
        };

        return $service->parseItems($service->getPage(1)['items']);
    }

    private function parseSpar(array $response): array
    {
        // An in-memory cache keeps the fake API key out of the app cache.
        $service = new class($response) extends SparService {
            public function __construct(private array $response)
            {
                parent::__construct(new ArrayAdapter());
            }

            public function curlRequest(string $url, array $data = [], array $headers = []): array
            {
                return $this->response;
            }

            protected function getHomePage(): string
            {
                return '"dplApiKey":"seed"';
            }
        };

        return $service->getProductsData('seed');
    }

    private function parseTus(array $response): array
    {
        // An in-memory cache keeps the fake Tuš session out of the app cache.
        $service = new class($response) extends TusService {
            public function __construct(private array $response)
            {
                parent::__construct(new ArrayAdapter());
            }

            public function curlRequest(string $url, array $data = [], array $headers = []): array
            {
                return $this->response;
            }

            protected function getApiVersion(): string
            {
                return 'seed';
            }

            protected function getSessionId(): string
            {
                return 'seed';
            }
        };

        return $service->getProductsData('seed', 'seed');
    }
}
