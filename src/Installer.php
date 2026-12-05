<?php

declare(strict_types=1);

namespace IndianOpinion\IndexNowBatch;

use IndianOpinion\IndexNowBatch\Queue\Schema;
use IndianOpinion\IndexNowBatch\Queue\SchemaException;

/**
 * Activation, must-use install on first init, deactivation, and network sites.
 */
final class Installer
{
    public function __construct(private Plugin $plugin)
    {
    }

    /** Seconds between two prunes on one site. */
    public const PRUNE_INTERVAL = 86400;

    public function activate(bool $networkWide = false): void
    {
        $this->forEachSite($networkWide, fn () => $this->installSite());
        // A plugin active on one subsite that was then deleted leaves rows
        // that no scheduled run will ever see. Activating it again anywhere
        // cleans them up now.
        $this->plugin->pruneDeletedSites(true);
    }

    public function deactivate(bool $networkWide = false): void
    {
        $this->forEachSite($networkWide, fn () => $this->plugin->scheduler()->clear());
    }

    /**
     * Creates the table, the key and the schedule for the current site.
     * Records a schema error instead of throwing, so a failed install never
     * breaks the request; the plugin then refuses to queue or flush.
     */
    public function installSite(): bool
    {
        try {
            $this->plugin->schema()->install();
        } catch (SchemaException $e) {
            update_option(Options::SCHEMA_ERROR, $e->getMessage(), true);
            $this->plugin->logger()->error('configuration error: ' . $e->getMessage());

            return false;
        }
        update_option(Options::SCHEMA, Schema::VERSION, true);
        delete_option(Options::SCHEMA_ERROR);
        $this->plugin->refresh();
        if ($this->plugin->keys()->configError() === null) {
            $this->plugin->keys()->key();
        }
        $this->plugin->scheduler()->ensure($this->plugin->settings()->interval(), $this->plugin->clock()->now());

        return true;
    }

    /**
     * On `init`: installs when the schema version is missing or old. This is
     * how must-use installs, where activation hooks never fire, get their
     * table and schedule. After a failed install it retries only in admin
     * and CLI requests, so a broken database does not cost every page view.
     */
    public function maybeInstall(): void
    {
        if (get_option(Options::SCHEMA) === Schema::VERSION) {
            return;
        }
        $error = get_option(Options::SCHEMA_ERROR, '');
        if (is_string($error) && $error !== '' && !is_admin() && !(defined('WP_CLI') && constant('WP_CLI'))) {
            return;
        }
        $this->installSite();
    }

    /**
     * wp_initialize_site: a new site of a network where the plugin is network active.
     */
    public function onNewSite(\WP_Site $site): void
    {
        if (!function_exists('is_plugin_active_for_network')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if (!is_plugin_active_for_network(plugin_basename($this->plugin->file()))) {
            return;
        }
        switch_to_blog((int) $site->blog_id);
        try {
            $this->installSite();
        } finally {
            restore_current_blog();
        }
    }

    /**
     * wp_uninitialize_site: drops that site's rows from the shared table.
     *
     * This only runs when the plugin is loaded in the request that deletes
     * the site: network active, a must-use install, or active on the site
     * the request runs as (the main site, for the network admin). A plugin
     * active on the deleted subsite alone is not loaded there, so
     * pruneDeletedSites() catches those rows later.
     */
    public function onDeleteSite(\WP_Site $site): void
    {
        if ($this->plugin->schemaReady()) {
            $this->plugin->repo()->deleteSite((int) $site->blog_id);
        }
    }

    /**
     * Drops the rows of every site that no longer exists in the network.
     * Runs from the scheduled run and the CLI flush of any site where the
     * plugin is active, at most once a day per site, and on activation.
     * A deactivated or archived site still exists and keeps its rows.
     *
     * The ids in the table are looked up in one get_sites() call. Nothing
     * is deleted when that lookup reports a database error, or when its
     * answer leaves out the site running the prune (which exists by
     * definition), so a failed read never costs a live site its queue.
     *
     * @param bool $force Ignore the once-a-day limit.
     * @return int Rows removed.
     */
    public function pruneDeletedSites(bool $force = false): int
    {
        if (!is_multisite() || !$this->plugin->schemaReady()) {
            return 0;
        }
        $now = $this->plugin->clock()->now();
        $last = get_option(Options::PRUNED_AT, 0);
        if (!$force && is_numeric($last) && $now - (int) $last < self::PRUNE_INTERVAL && $now >= (int) $last) {
            return 0;
        }
        $siteIds = $this->plugin->repo()->siteIds();
        $current = get_current_blog_id();
        $lookup = array_values(array_unique(array_merge($siteIds, [$current])));
        sort($lookup);

        $db = $this->plugin->db();
        // Clears last_error, so an error read below comes from this lookup.
        // A lookup answered from the object cache runs no query and stays clean.
        $db->flush();
        $found = array_map('intval', get_sites([
            'site__in' => $lookup,
            'fields' => 'ids',
            'number' => 0,
            'update_site_meta_cache' => false,
        ]));
        if ($db->last_error !== '' || !in_array($current, $found, true)) {
            $this->plugin->logger()->error(sprintf(
                'skipped pruning rows of deleted sites: the site lookup failed (%s)',
                $db->last_error !== '' ? $db->last_error : 'the running site was not found'
            ));

            return 0;
        }
        update_option(Options::PRUNED_AT, $now, false);

        $removed = 0;
        foreach (array_diff($siteIds, $found) as $siteId) {
            $count = $this->plugin->repo()->deleteSite($siteId);
            $removed += $count;
            $this->plugin->logger()->debug(sprintf('removed %d queue rows of deleted site %d', $count, $siteId));
        }

        return $removed;
    }

    private function forEachSite(bool $networkWide, callable $work): void
    {
        if (!$networkWide || !is_multisite()) {
            $work();

            return;
        }
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
            switch_to_blog((int) $siteId);
            try {
                $this->plugin->refresh();
                $work();
            } finally {
                restore_current_blog();
                $this->plugin->refresh();
            }
        }
    }
}
