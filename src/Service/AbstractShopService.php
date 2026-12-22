<?php

namespace App\Service;

/**
 * Fetches a shop's API or HTML and normalizes each product into a plain array, which ProductUpdater stores.
 *
 * Every service returns items with these keys:
 *  - source: a Product::SOURCE_* constant
 *  - productId, title, url
 *  - price, regularPrice, and discount in percent (see getDiscount())
 *  - unit, unitPrice, unitQuantity: see unitPriceCalculation(). All three are null when the shop gives no unit price
 *    (see ProductUpdater::withUnitPrice())
 *  - ean (optional): in the format of parseEan()
 *  - promotionEndsDate (optional): a \DateTime or null
 */
abstract class AbstractShopService
{
    /** Seconds to wait for a shop's server to accept the connection. */
    protected const CONNECT_TIMEOUT = 10;
    /**
     * Seconds a request may go without receiving data. A sync batch runs inside the one worker, which handles a
     * message at a time, so a request that hangs must fail rather than block every sync and scheduled command.
     */
    protected const READ_TIMEOUT = 60;
    /** Seconds a curl request may take in all, a response that trickles in included. */
    protected const TOTAL_TIMEOUT = 300;

    public function curlRequest(string $url, array $data = [], array $headers = []): ?array
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, static::CONNECT_TIMEOUT);
        curl_setopt($ch, CURLOPT_TIMEOUT, static::TOTAL_TIMEOUT);
        // under 1 byte a second for READ_TIMEOUT seconds: the server stopped sending
        curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1);
        curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, static::READ_TIMEOUT);

        $headers[] = 'Content-Type: application/json';

        if ($data) {
            curl_setopt($ch, CURLOPT_POST, true);

            $jsonData = json_encode($data);
            $jsonData = str_replace('"variables":[]', '"variables":{}', $jsonData); // Fix empty variables array -> convert to object
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonData);
            $headers[] = 'content-length: '.strlen($jsonData);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = curl_exec($ch);
        if (false === $response) {
            throw new \Exception('Curl error: '.curl_error($ch));
        }

        $response = json_decode($response, true);

        return $response;
    }

    public function getJson(string $url): array
    {
        $json = file_get_contents($url, false, $this->streamContext());
        if (false === $json) {
            return [];
        }

        return json_decode($json, true);
    }

    /**
     * For file_get_contents(): fails a request that receives no data for READ_TIMEOUT seconds (PHP's
     * default_socket_timeout would apply otherwise).
     */
    protected function streamContext()
    {
        return stream_context_create(['http' => ['timeout' => static::READ_TIMEOUT]]);
    }

    public function parsePrice(string $price): float
    {
        $price = str_replace(['€', ' ', 'prej'], '', $price);
        $price = (float) str_replace([','], '.', trim($price));

        return $price;
    }

    /**
     * Turns a comma-separated list of EANs into Product.ean's format: wrapped in commas (",123,456,"), without invalid
     * codes. The search finds an EAN by matching "%,term,%".
     */
    public function parseEan(?string $ean): ?string
    {
        if (!$ean) {
            return null;
        }

        $ean = explode(',', $ean);
        $ean = array_map('trim', $ean);
        $ean = array_filter($ean, function ($value) {
            return preg_match('/^\d{8,13}$/', $value);
        });

        if (!$ean) {
            return null;
        }

        $ean = ','.implode(',', $ean).',';

        return $ean;
    }

    /** Discount in whole percent, null when the price is not below the regular price. */
    public function getDiscount(float $price, float $regularPrice): ?int
    {
        return $regularPrice > $price ? (int) round(100 - ($price * 100 / $regularPrice)) : null;
    }

    /**
     * Converts a shop's unit price to a price per kg, l, m or kos (piece). An unknown unit is priced per piece.
     *
     * @return array{string, int, float} unit, unitQuantity, unitPrice
     */
    public function unitPriceCalculation(string $unitBase, float $unitPrice, float $price): array
    {
        $unitBase = strtolower(str_replace([' '], '', $unitBase));

        $unitQuantity = 1;
        switch ($unitBase) {
            case '1ml':
            case 'ml':
                $unitPrice *= 10;
                // no break
            case '10ml':
                $unitPrice *= 10;
                // no break
            case '100ml':
                $unitPrice *= 10;
                // no break
            case 'l':
            case '1l':
                $unit = 'l';
                break;
            case '100l':
                $unitPrice /= 10;
                // no break
            case '10l':
                $unitPrice /= 10;
                $unit = 'l';
                break;
            case 'g':
                $unitPrice *= 10;
                // no break
            case '10g':
                $unitPrice *= 10;
                // no break
            case '100g':
                $unitPrice *= 10;
                // no break
            case 'kg':
            case '1kg':
                $unit = 'kg';
                break;
            case 'par': // DM - Par koles
                $unitQuantity = 2;
                $unitPrice = $price / 2;
                $unit = 'kos';
                break;
            case 'm':
            case '1m':
                $unit = 'm';
                break;
            case '100m':
                $unitPrice /= 10;
                // no break
            case '10m':
                $unit = 'm';
                $unitPrice /= 10;
                break;
            default:
                $unit = 'kos';
                $unitPrice = $price;
                break;
        }

        return [$unit, $unitQuantity, $unitPrice];
    }
}
