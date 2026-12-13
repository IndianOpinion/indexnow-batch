<?php

declare(strict_types=1);

namespace IndianOpinion\IndexNowBatch\Tests\Unit;

use IndianOpinion\IndexNowBatch\Flush\EndpointGuard;
use IndianOpinion\IndexNowBatch\Options;
use IndianOpinion\IndexNowBatch\Queue\QueueRow;
use IndianOpinion\IndexNowBatch\Settings;
use IndianOpinion\IndexNowBatch\Tests\TestCase;
use WpStubs;

final class EndpointGuardTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function localEndpoints(): array
    {
        return [
            'loopback' => ['https://127.0.0.1:8940/indexnow-canary'],
            'loopback range' => ['https://127.8.9.10/indexnow'],
            'rfc1918 10' => ['https://10.0.0.5/indexnow'],
            'rfc1918 172' => ['https://172.16.4.4/indexnow'],
            'rfc1918 192' => ['https://192.168.1.10/indexnow'],
            'link-local metadata' => ['https://169.254.169.254/latest'],
            'unspecified' => ['https://0.0.0.0/indexnow'],
            'shared address space' => ['https://100.64.0.1/indexnow'],
            'localhost' => ['https://localhost/indexnow'],
            'localhost with dot' => ['https://LOCALHOST./indexnow'],
            'dot localhost' => ['https://relay.localhost/indexnow'],
            'decimal loopback' => ['https://2130706433/indexnow'],
            'short loopback' => ['https://127.1/indexnow'],
            'hex loopback' => ['https://0x7f.0.0.1/indexnow'],
            'ipv6 loopback' => ['https://[::1]/indexnow'],
            'ipv6 link-local' => ['https://[fe80::1]/indexnow'],
            'ipv6 unique local' => ['https://[fd00::1]/indexnow'],
            'ipv4-mapped loopback' => ['https://[::ffff:127.0.0.1]/indexnow'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('localEndpoints')]
    public function testLocalEndpointIsRefusedAtSaveAndFallsBackToTheDefault(string $endpoint): void
    {
        $warnings = [];
        $stored = Settings::sanitizeStored(['endpoint' => $endpoint], $warnings);
        $this->assertSame(Settings::DEFAULT_ENDPOINT, $stored['endpoint']);
        $this->assertStringContainsString('loopback, private or reserved', implode("\n", $warnings));
        $this->assertArrayNotHasKey('allow_local_endpoint', $stored, 'the opt-in is never stored');

        $this->assertSame(Settings::DEFAULT_ENDPOINT, Settings::fromArray(['endpoint' => $endpoint])->endpoint());
        $this->assertNotNull((new EndpointGuard(false, static fn (): array => ['93.184.215.14']))->refusal($endpoint));
    }

    public function testPublicEndpointsAreKept(): void
    {
        foreach (['https://www.bing.com/indexnow', 'https://api.indexnow.org/indexnow', 'https://93.184.215.14/indexnow', 'https://[2606:4700::1111]/indexnow'] as $endpoint) {
            $this->assertSame($endpoint, Settings::fromArray(['endpoint' => $endpoint])->endpoint());
            $this->assertNull((new EndpointGuard(false, static fn (): array => ['93.184.215.14']))->refusal($endpoint), $endpoint);
        }
    }

    public function testTheStoredSettingIsCheckedWhenRead(): void
    {
        // A value written straight into the option, past the form.
        update_option(Options::SETTINGS, ['endpoint' => 'https://192.168.0.2/indexnow']);
        $this->plugin->refresh();
        $this->assertSame(Settings::DEFAULT_ENDPOINT, $this->plugin->settings()->endpoint());
        $this->assertStringContainsString('loopback, private or reserved', implode("\n", $this->plugin->settings()->warnings()));
    }

    public function testFilteredLocalEndpointFallsBackToTheDefault(): void
    {
        add_filter('indexnow_batch_endpoint', static fn (): string => 'https://10.1.2.3/indexnow');
        $this->plugin->refresh();
        $this->assertSame(Settings::DEFAULT_ENDPOINT, $this->plugin->submitter()->endpoint());
        $this->assertStringContainsString('loopback, private or reserved', $this->logLines[0]);
    }

    public function testHostNameThatResolvesToAPrivateAddressIsNotSent(): void
    {
        $this->settings(['endpoint' => 'https://relay.example.net/indexnow']);
        $this->plugin->useHostResolver(static fn (string $host): array => ['198.51.100.7', '10.0.0.9']);
        $this->repo->add($this->url(1), null, $this->clock->now());
        $this->clock->advance(3600);

        $record = $this->flush();
        $this->assertSame([], WpStubs::$posts_sent);
        $this->assertSame('transport_error', $record['outcome']);
        $this->assertStringContainsString('resolves to a loopback, private or reserved address', $record['error']);
        $this->assertCount(1, $this->repo->inState(QueueRow::PENDING), 'the row waits for a fixed endpoint');
    }

    public function testHostNameThatDoesNotResolveIsNotSent(): void
    {
        $guard = new EndpointGuard(false, static fn (): array => []);
        $this->assertSame('endpoint host did not resolve; not sent', $guard->refusal('https://nowhere.invalid/indexnow'));
    }

    public function testPublicEndpointIsSentThroughTheSafeHttpCall(): void
    {
        $this->repo->add($this->url(1), null, $this->clock->now());
        $this->clock->advance(3600);
        $this->assertSame('submitted', $this->flush()['outcome']);
        $this->assertCount(1, WpStubs::$posts_sent);
        $this->assertSame(Settings::DEFAULT_ENDPOINT, WpStubs::$posts_sent[0]['url']);
        $this->assertTrue(WpStubs::$posts_sent[0]['args']['reject_unsafe_urls'] ?? false);
    }

    public function testAllowLocalOptInSendsToALocalRelay(): void
    {
        // What INDEXNOW_BATCH_ALLOW_LOCAL_ENDPOINT does, set through the filter.
        $this->settings(['allow_local_endpoint' => true, 'endpoint' => 'https://127.0.0.1:8940/relay']);
        $this->assertTrue($this->plugin->settings()->allowLocalEndpoint());
        $this->assertSame('https://127.0.0.1:8940/relay', $this->plugin->settings()->endpoint());

        $this->repo->add($this->url(1), null, $this->clock->now());
        $this->clock->advance(3600);
        $this->assertSame('submitted', $this->flush()['outcome']);
        $this->assertSame('https://127.0.0.1:8940/relay', WpStubs::$posts_sent[0]['url']);
        $this->assertArrayNotHasKey('reject_unsafe_urls', WpStubs::$posts_sent[0]['args']);
    }

    public function testTheOptInCannotBeSavedFromTheForm(): void
    {
        $stored = Settings::sanitizeStored(['allow_local_endpoint' => true, 'endpoint' => 'https://10.0.0.1/indexnow']);
        $this->assertArrayNotHasKey('allow_local_endpoint', $stored);
        $this->assertSame(Settings::DEFAULT_ENDPOINT, $stored['endpoint']);
    }
}
