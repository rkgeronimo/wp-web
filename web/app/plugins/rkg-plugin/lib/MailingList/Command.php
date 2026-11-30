<?php
namespace RKGeronimo\MailingList;

use WP_CLI;

/**
 * Class: Command
 *
 * Syncs the club mailing list (Google Workspace group) with website members.
 *
 * @author morrigan <belma.dzi@gmail.com>
 */
class Command
{
    /**
     * Make the Google group match the website now.
     *
     * Runs as a dry run while GOOGLE_GROUP_SYNC_DRY_RUN is not "false".
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Only report what would change.
     *
     * [--force]
     * : Apply the changes even if the safety brake would stop them.
     *
     * ## EXAMPLES
     *
     *     wp rkg mailing-list sync --dry-run
     *     wp rkg mailing-list sync
     *
     * @param array $args
     * @param array $assocArgs
     *
     * @return void
     */
    public function sync($args, $assocArgs)
    {
        $this->requireConfig();

        $dryRun = !empty($assocArgs['dry-run']) || Config::isDryRun();
        if (empty($assocArgs['dry-run']) && Config::isDryRun()) {
            WP_CLI::warning(
                'GOOGLE_GROUP_SYNC_DRY_RUN is not "false", so nothing will be '
                .'changed.'
            );
        }

        $sync   = new Sync();
        $result = $sync->run($dryRun, !empty($assocArgs['force']));
        $this->printResult($result);

        if (in_array($result['status'], array('error', 'aborted'), true)) {
            WP_CLI::error($result['message']);
        }
        if ('partial' === $result['status']) {
            WP_CLI::warning($result['message']);

            return;
        }
        WP_CLI::success('Done.');
    }

    /**
     * Show the last sync and what a sync would change right now.
     *
     * ## OPTIONS
     *
     * [--list]
     * : Also print the addresses that would be added and removed.
     *
     * @param array $args
     * @param array $assocArgs
     *
     * @return void
     */
    public function status($args, $assocArgs)
    {
        $this->requireConfig();

        WP_CLI::log('Group:    '.Config::groupEmail());
        WP_CLI::log('Roles:    '.implode(', ', Config::roles()));
        WP_CLI::log('Dry run:  '.(Config::isDryRun() ? 'yes' : 'no'));
        WP_CLI::log('');

        $last = Sync::lastResult();
        if ($last) {
            WP_CLI::log('Last sync: '.wp_date('Y-m-d H:i', $last['time']));
            $this->printResult($last);
        } else {
            WP_CLI::log('Last sync: never');
        }
        WP_CLI::log('');

        $sync = new Sync();
        try {
            $plan = $sync->plan();
        } catch (\Throwable $e) {
            WP_CLI::error('Could not read the group: '.$e->getMessage());
        }

        WP_CLI::log('Now:');
        WP_CLI::log('  website members: '.$plan['desired']);
        WP_CLI::log('  group members:   '.$plan['current']);
        WP_CLI::log('  would add:       '.count($plan['add']));
        WP_CLI::log('  would remove:    '.count($plan['remove']));

        $reason = $sync->brakeReason($plan);
        if ('' !== $reason) {
            WP_CLI::warning('Safety brake: '.$reason);
        }

        if (!empty($assocArgs['list'])) {
            foreach ($plan['add'] as $email) {
                WP_CLI::log('+ '.$email);
            }
            foreach ($plan['remove'] as $email) {
                WP_CLI::log('- '.$email);
            }
        }
    }

    /**
     * Stop with a clear message when the feature is not configured.
     *
     * @return void
     */
    private function requireConfig()
    {
        if (!Config::isEnabled()) {
            WP_CLI::error(
                'Mailing list sync is not configured. Set GOOGLE_GROUP_EMAIL '
                .'and the other GOOGLE_* keys in .env (see the rkg-plugin '
                .'README).'
            );
        }
    }

    /**
     * Print a sync summary.
     *
     * @param array $result
     *
     * @return void
     */
    private function printResult($result)
    {
        WP_CLI::log('  status:  '.$result['status']
            .($result['dry_run'] ? ' (dry run)' : ''));
        if ('' !== $result['message']) {
            WP_CLI::log('  message: '.$result['message']);
        }
        WP_CLI::log(
            sprintf(
                '  website members %d, group members %d, to add %d, '
                .'to remove %d, added %d, removed %d, errors %d',
                $result['desired'],
                $result['current'],
                $result['to_add'],
                $result['to_remove'],
                $result['added'],
                $result['removed'],
                $result['errors']
            )
        );
    }
}
