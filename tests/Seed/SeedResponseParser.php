<?php

namespace App\Tests\Seed;

use App\Entity\Product;
use App\Service\Api\GeminiApi;
use App\Service\DmService;
use App\Service\HoferService;
use App\Service\LidlService;
use App\Service\MercatorService;
use App\Service\SparService;
use App\Service\TusService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Parses stored shop responses with the real shop services and never makes an HTTP request.
 * Tuš gets a Gemini client that throws.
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
            })->getProductsData(0),
            Product::SOURCE_LIDL => $this->parseLidl($response),
            Product::SOURCE_MERCATOR => (new class($response) extends MercatorService {
                public function __construct(private array $response)
                {
                }

                public function getJson(string $url): array
                {
                    return $this->response;
                }
            })->getProductsData('seed'),
            Product::SOURCE_SPAR => (new class($response) extends SparService {
                public function __construct(private array $response)
                {
                }

                public function getJson(string $url): array
                {
                    return $this->response;
                }
            })->getProductsData('seed'),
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

        return $service->parseItems($service->getPage(1));
    }

    private function parseTus(array $response): array
    {
        $gemini = new class('', new ArrayAdapter()) extends GeminiApi {
            public function apiRequest(string $query, array $jsonResponseStructure = [], ?string $imageBase64 = null, int $tries = 0)
            {
                throw new \LogicException('Seed responses must give every Tuš item priceEm and em: app:seed never calls Gemini.');
            }
        };

        // An in-memory cache keeps the fake Tuš session out of the app cache.
        $service = new class($response, $gemini) extends TusService {
            public function __construct(private array $response, GeminiApi $gemini)
            {
                parent::__construct(new ArrayAdapter(), $gemini);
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
