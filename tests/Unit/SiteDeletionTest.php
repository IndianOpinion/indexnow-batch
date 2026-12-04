<?php

declare(strict_types=1);

namespace IndianOpinion\IndexNowBatch\Tests\Unit;

use IndianOpinion\IndexNowBatch\Options;
use IndianOpinion\IndexNowBatch\Queue\WpdbQueueRepository;
use IndianOpinion\IndexNowBatch\Tests\TestCase;
use WpStubs;

/**
 * Rows of a deleted network site leave the shared table.
 *
 * In core, network admin deletion runs wpmu_delete_blog() then
 * wp_delete_site(), which fires wp_uninitialize_site in the main site's
 * request. Plugins loaded there are the network active ones, must-use
 * plugins and the main site's own active plugins; switch_to_blog() loads
 * none. So the hook reaches this plugin only when it is loaded in that
 * request, and the scheduled prune covers the rest.
 */
final class SiteDeletionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WpStubs::$multisite = true;
        WpStubs::$sites = [1, 2, 3];
    }

    public function testDeletingASiteThroughTheCoreHookRemovesOnlyItsRows(): void
    {
        $this->repo->add($this->url(1), 1, $this->clock->now());
        $this->repo->otherSites = [2 => 4, 3 => 2];

        WpStubs::$sites = [1, 3];
        do_action('wp_uninitialize_site', new \WP_Site(2));

        $this->assertSame([1, 3], $this->repo->siteIds());
        $this->assertCount(1, $this->repo->rows, 'the current site keeps its rows');
    }

    public function testRowsOfASiteDeletedWhileThePluginWasNotLoadedGoOnTheNextScheduledRun(): void
    {
        // Active on site 2 alone, not network wide. Deleting site 2 from
        // the network admin runs as the main site, where the plugin is not
        // loaded, so no hook of ours fires: the site simply disappears.
        $this->repo->otherSites = [2 => 5];
        WpStubs::$sites = [1, 3];

        do_action(Options::CRON_HOOK);

        $this->assertSame([], $this->repo->siteIds());
        $this->assertSame([], $this->repo->otherSites);
    }

    public function testADeactivatedOrArchivedSiteKeepsItsRows(): void
    {
        // get_site() still returns a site that is only flagged deleted or
        // archived, so its rows stay until the site is really removed.
        $this->repo->otherSites = [2 => 5, 3 => 1];

        do_action(Options::CRON_HOOK);

        $this->assertSame([2, 3], $this->repo->siteIds());
    }

    public function testSingleSiteInstallsNeverRunThePrune(): void
    {
        WpStubs::$multisite = false;
        WpStubs::$sites = [1];
        $this->repo->otherSites = [7 => 3];

        $this->assertSame(0, $this->plugin->installer()->pruneDeletedSites());
        $this->assertSame([7 => 3], $this->repo->otherSites);
    }

    public function testNoPruneBeforeTheTableIsInstalled(): void
    {
        delete_option(Options::SCHEMA);
        $this->repo->otherSites = [2 => 5];
        WpStubs::$sites = [1];

        $this->assertSame(0, $this->plugin->installer()->pruneDeletedSites());
        $this->assertSame([2 => 5], $this->repo->otherSites);
    }

    public function testThePruneIssuesOneDistinctReadAndOneDeletePerMissingSite(): void
    {
        global $wpdb;
        $wpdb->responder = static fn (string $method, string $sql) => $method === 'get_col'
            ? ['1', '2', '5']
            : 3;
        $this->plugin->useRepository(new WpdbQueueRepository($wpdb));
        WpStubs::$sites = [1, 5];
        $wpdb->queries = [];

        $this->assertSame(3, $this->plugin->installer()->pruneDeletedSites());

        $this->assertSame([
            'SELECT DISTINCT site_id FROM wp_indexnow_batch_queue',
            'DELETE FROM wp_indexnow_batch_queue WHERE site_id = 2',
        ], array_values(array_filter($wpdb->queries, static fn (string $q): bool => !str_contains($q, 'wp_options'))));
    }
}
