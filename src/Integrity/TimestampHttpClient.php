<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Integrity;

use DH\AuditorBundle\Tests\Integrity\TimestampHttpClientTest;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The PSR-18 client of the timestamp authorities given by URL: the HTTP client of the application when there is one,
 * with timeouts, so that an authority that never answers fails the seal instead of holding it.
 *
 * @see TimestampHttpClientTest
 */
final class TimestampHttpClient
{
    /**
     * Seconds without data after which a request fails.
     */
    public const int TIMEOUT = 10;

    /**
     * Seconds a request may last at most.
     */
    public const int MAX_DURATION = 30;

    public static function create(?HttpClientInterface $client = null): Psr18Client
    {
        return new Psr18Client(($client ?? HttpClient::create())->withOptions(['timeout' => self::TIMEOUT, 'max_duration' => self::MAX_DURATION]));
    }
}
