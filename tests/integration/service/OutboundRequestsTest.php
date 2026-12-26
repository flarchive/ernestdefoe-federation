<?php

namespace ErnestDefoe\Federation\Tests\integration\service;

use ErnestDefoe\Federation\Service\ActorFetcher;
use ErnestDefoe\Federation\Service\UrlGuard;
use ErnestDefoe\Federation\Tests\integration\FederationTestCase;
use ErnestDefoe\Federation\Tests\integration\Listener;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;

/** Where requests to other servers go, and how much is taken from them. */
class OutboundRequestsTest extends FederationTestCase
{
    /** @var list<array{RequestInterface, array<string, mixed>}> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->enable();
    }

    /** A guard that found this address for every host. */
    private function guard(string $ip): void
    {
        $guard = $this->createStub(UrlGuard::class);
        $guard->method('pinnedIp')->willReturn($ip);
        $this->app()->getContainer()->instance(UrlGuard::class, $guard);
    }

    /** The fetcher with a server that answers this, taking the body in pieces as cURL does. */
    private function fetcher(Response $answer): ActorFetcher
    {
        $this->guard('1.1.1.1');

        return $this->app()->getContainer()->make(ActorFetcher::class, ['handler' => function (RequestInterface $request, array $options) use ($answer) {
            $this->asked[] = [$request, $options];
            if (isset($options['on_headers'])) {
                $options['on_headers']($answer);
            }
            foreach (str_split((string) $answer->getBody(), 16384) as $part) {
                if ($options['sink']->write($part) !== strlen($part)) {
                    return Create::rejectionFor(new RequestException('Failed writing', $request));
                }
            }
            $options['sink']->rewind();

            return Create::promiseFor($answer->withBody($options['sink']));
        }]);
    }

    public static function requests(): array
    {
        return [
            'reading an actor' => ['read'],
            'delivering' => ['deliver'],
        ];
    }

    private function ask(string $what, ActorFetcher $fetcher, string $url): mixed
    {
        return $what === 'read' ? $fetcher->fetchActor($url) : $fetcher->deliver(null, $url, ['type' => 'Create']);
    }

    #[Test]
    #[DataProvider('requests')]
    public function the_connection_goes_to_the_address_that_was_checked(string $what)
    {
        $listener = new Listener();
        $this->guard('127.0.0.1');

        $this->ask($what, $this->app()->getContainer()->make(ActorFetcher::class), "https://nowhere.invalid:{$listener->port}/users/a");

        $this->assertTrue($listener->wasReached());
    }

    #[Test]
    #[DataProvider('requests')]
    public function neither_a_proxy_nor_a_redirect_leads_past_the_check(string $what)
    {
        $result = $this->ask($what, $this->fetcher(new Response(302, ['Location' => 'https://127.0.0.1/'])), 'https://remote.example/users/a');

        $this->assertContains($result, [null, 302]);
        $this->assertCount(1, $this->asked);
        [, $options] = $this->asked[0];
        $this->assertSame('', $options['proxy']);
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame(['remote.example:443:1.1.1.1'], $options['curl'][CURLOPT_RESOLVE]);
    }

    #[Test]
    public function an_actor_document_may_be_one_megabyte()
    {
        $document = fn (int $bytes) => new Response(200, [], json_encode(['id' => 'a', 'fill' => str_repeat('a', $bytes)]));

        $this->assertSame('a', $this->fetcher($document(1000000))->fetchActor('https://remote.example/users/fits')['id'] ?? null);
        $this->assertNull($this->fetcher($document(1048576))->fetchActor('https://remote.example/users/large'));
    }

    #[Test]
    public function a_delivery_counts_whatever_the_answer_says_or_how_long_it_is()
    {
        $this->assertSame(202, $this->fetcher(new Response(202))->deliver(null, 'https://remote.example/inbox', []));
        $this->assertSame(202, $this->fetcher(new Response(202, [], str_repeat('a', 5000000)))->deliver(null, 'https://remote.example/inbox', []));
        $this->assertSame(410, $this->fetcher(new Response(410, [], 'gone'))->deliver(null, 'https://remote.example/inbox', []));
    }

    #[Test]
    public function only_public_addresses_are_asked()
    {
        $guard = new UrlGuard();

        foreach (['1.1.1.1', '103.195.100.103', '[2606:4700::1111]'] as $host) {
            $this->assertSame(trim($host, '[]'), $guard->pinnedIp("https://$host/a"), $host);
        }
        foreach ([
            'localhost', 'example.com.', '127.0.0.1', '127.0.0.1.', '0177.0.0.1', '2130706433', '127.1', '0.0.0.0', '10.0.0.1', '100.64.0.1', '168.63.129.16', '169.254.169.254',
            '172.16.0.1', '192.0.0.9', '192.0.2.1', '192.168.0.1', '198.18.0.1', '198.51.100.1', '203.0.113.1', '224.0.0.1', '255.255.255.255',
            '[::]', '[::1]', '[::ffff:127.0.0.1]', '[::ffff:8.8.8.8]', '[64:ff9b::7f00:1]', '[2001::1]', '[2001:db8::1]', '[2002:7f00:1::]', '[3fff::1]', '[5f00::1]', '[fc00::1]', '[fe80::1]', '[fec0::1]', '[ff02::1]',
        ] as $host) {
            $this->assertNull($guard->pinnedIp("https://$host/a"), $host);
        }
        $this->assertNull($guard->pinnedIp('http://1.1.1.1/a'));
    }
}
