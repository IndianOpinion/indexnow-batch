<?php

declare(strict_types=1);

namespace IndianOpinion\IndexNowBatch\Tests\Unit;

use IndianOpinion\IndexNowBatch\Cli\RootCommand;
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

    public function testThePruneLooksEverySiteUpInOneQueryAndDeletesOncePerMissingSite(): void
    {
        global $wpdb;
        $wpdb->responder = static fn (string $method, string $sql) => $method === 'get_col'
            ? ['1', '2', '5', '9']
            : 3;
        $this->plugin->useRepository(new WpdbQueueRepository($wpdb));
        WpStubs::$sites = [1, 5];
        $wpdb->queries = [];

        $this->assertSame(6, $this->plugin->installer()->pruneDeletedSites());

        $this->assertSame([
            'SELECT DISTINCT site_id FROM wp_indexnow_batch_queue',
            'DELETE FROM wp_indexnow_batch_queue WHERE site_id = 2',
            'DELETE FROM wp_indexnow_batch_queue WHERE site_id = 9',
        ], array_values(array_filter($wpdb->queries, static fn (string $q): bool => !str_contains($q, 'wp_options'))));
        $this->assertCount(1, WpStubs::$siteQueries, 'one site lookup for every id, not one per id');
        $this->assertSame([1, 2, 5, 9], WpStubs::$siteQueries[0]['site__in']);
        $this->assertSame('ids', WpStubs::$siteQueries[0]['fields']);
        $this->assertSame(0, WpStubs::$siteQueries[0]['number']);
    }

    public function testThePruneRunsAtMostOnceADay(): void
    {
        $this->repo->otherSites = [2 => 5];
        WpStubs::$sites = [1, 3];
        $this->assertSame(5, $this->plugin->installer()->pruneDeletedSites());

        // Another site is deleted an hour later: nothing is read until a day
        // has passed since the last prune.
        $this->repo->otherSites = [3 => 4];
        WpStubs::$sites = [1];
        $this->clock->advance(3600);
        do_action(Options::CRON_HOOK);
        $this->assertSame([3 => 4], $this->repo->otherSites);
        $this->assertCount(1, WpStubs::$siteQueries);

        $this->clock->advance(86400 - 3600);
        do_action(Options::CRON_HOOK);
        $this->assertSame([], $this->repo->otherSites);
        $this->assertCount(2, WpStubs::$siteQueries);
    }

    public function testASiteLookupErrorNeverPrunes(): void
    {
        // get_site() and get_sites() answer "no such site" when the read of
        // the sites table fails; that must not cost a live site its queue.
        $this->repo->otherSites = [2 => 5, 3 => 1];
        WpStubs::$sitesError = 'MySQL server has gone away';

        $this->assertSame(0, $this->plugin->installer()->pruneDeletedSites());
        $this->assertSame([2 => 5, 3 => 1], $this->repo->otherSites);
        $this->assertStringContainsString('MySQL server has gone away', implode("\n", $this->logLines));

        // Not counted as a prune: the next run tries again.
        WpStubs::$sitesError = '';
        WpStubs::$sites = [1, 3];
        $this->clock->advance(900);
        $this->assertSame(5, $this->plugin->installer()->pruneDeletedSites());
    }

    public function testAnAnswerWithoutTheRunningSiteNeverPrunes(): void
    {
        // The site running the prune exists by definition. An answer that
        // leaves it out (an empty one included) is wrong, so nothing goes.
        $this->repo->otherSites = [2 => 5, 3 => 1];
        WpStubs::$sites = [];

        $this->assertSame(0, $this->plugin->installer()->pruneDeletedSites());
        $this->assertSame([2 => 5, 3 => 1], $this->repo->otherSites);
        $this->assertSame([1, 2, 3], WpStubs::$siteQueries[0]['site__in'], 'the running site is always looked up');
    }

    public function testAFlushFromTheSystemCrontabPrunesToo(): void
    {
        $this->repo->otherSites = [2 => 5];
        WpStubs::$sites = [1, 3];
        $root = new RootCommand($this->plugin);

        try {
            $root->flush([], ['dry-run' => true]);
        } catch (\CliExit) {
        }
        $this->assertSame([2 => 5], $this->repo->otherSites, 'a dry run changes nothing');

        try {
            $root->flush([], []);
        } catch (\CliExit) {
        }
        $this->assertSame([], $this->repo->otherSites);
    }

    public function testActivatingThePluginOnAnySiteCleansUpAfterADeletedOne(): void
    {
        // The issue's own case: active on subsite 2 alone, subsite 2 deleted,
        // so no site runs the plugin and no scheduled run follows. Activating
        // it again anywhere removes the leftover rows at once, even inside
        // the daily window.
        update_option(Options::PRUNED_AT, $this->clock->now());
        $this->repo->otherSites = [2 => 5];
        WpStubs::$sites = [1, 3];

        do_action('activate_' . plugin_basename($this->plugin->file()), false);

        $this->assertSame([], $this->repo->otherSites);
    }
}
