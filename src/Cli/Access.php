<?php

declare(strict_types=1);

namespace IndianOpinion\IndexNowBatch\Cli;

use IndianOpinion\IndexNowBatch\Admin\StatusPage;

/**
 * Capability check for the subcommands that change state.
 *
 * WP-CLI run without `--user` acts as no user and is trusted like the
 * shell it runs in. Run with `--user`, the named user must hold the same
 * capability the status page requires, so a low-privilege account named
 * on the command line cannot rotate the key, pause, flush or edit the
 * queue.
 */
final class Access
{
    public static function requireCapability(string $command): void
    {
        if (get_current_user_id() === 0) {
            return;
        }
        if (!current_user_can(StatusPage::CAPABILITY)) {
            \WP_CLI::error(sprintf(
                '%s needs the %s capability, which the --user given does not have. Nothing was changed.',
                $command,
                StatusPage::CAPABILITY
            ));
        }
    }
}
