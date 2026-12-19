<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Tests\Integrity;

use DH\AuditorBundle\Integrity\TimestampHttpClient;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @internal
 */
#[Small]
final class TimestampHttpClientTest extends TestCase
{
    public function testTheRequestsOfTheAuthoritiesHaveTimeouts(): void
    {
        $options = null;
        $client = TimestampHttpClient::create(new MockHttpClient(static function (string $method, string $url, array $requestOptions) use (&$options): MockResponse {
            $options = $requestOptions;

            return new MockResponse('token');
        }));

        $response = $client->sendRequest($client->createRequest('POST', 'https://tsa.example.com/tsr'));

        $this->assertSame('token', (string) $response->getBody());
        $this->assertIsArray($options);
        $this->assertEqualsWithDelta(10.0, $options['timeout'], 0.0);
        $this->assertEqualsWithDelta(30.0, $options['max_duration'], 0.0);
    }

    public function testWithoutHttpClientOneIsCreated(): void
    {
        $this->assertNotSame(TimestampHttpClient::create(), TimestampHttpClient::create());
    }
}
