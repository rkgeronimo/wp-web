<?php
namespace RKGeronimo;

use RKGeronimo\Interfaces\InitInterface;
use RKGeronimo\MailingList\Command;
use RKGeronimo\MailingList\Config;
use RKGeronimo\MailingList\Sync;

/**
 * Class: MailingList
 *
 * Keeps the club's Google Workspace group in sync with website members.
 * Does nothing unless GOOGLE_GROUP_EMAIL is set in .env, so development
 * environments are unaffected. Setup is described in the plugin README.
 *
 * @author morrigan <belma.dzi@gmail.com>
 *
 * @see InitInterface
 */
class MailingList implements InitInterface
{
    const DAILY_HOOK = 'rkg_mailing_list_daily';
    const SOON_HOOK  = 'rkg_mailing_list_soon';

    /**
     * init
     *
     * @return void
     */
    public function init()
    {
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('rkg mailing-list', Command::class);
        }

        if (!Config::isEnabled()) {
            // Clean up if the feature was configured before and turned off.
            if (wp_next_scheduled(self::DAILY_HOOK)) {
                wp_clear_scheduled_hook(self::DAILY_HOOK);
            }

            return;
        }

        add_action(self::DAILY_HOOK, array($this, 'reconcile'));
        add_action(self::SOON_HOOK, array($this, 'reconcile'));

        if (!wp_next_scheduled(self::DAILY_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK);
        }

        add_action('add_user_role', array($this, 'onRoleChange'), 10, 2);
        add_action('remove_user_role', array($this, 'onRoleChange'), 10, 2);
        add_action('set_user_role', array($this, 'onSetRole'), 10, 3);
        add_action('profile_update', array($this, 'onProfileUpdate'), 10, 2);
        add_action('deleted_user', array($this, 'scheduleSoon'));
    }

    /**
     * Cron callback: run a full reconcile with the .env settings.
     *
     * @return void
     */
    public function reconcile()
    {
        $sync = new Sync();
        $sync->run(Config::isDryRun());
    }

    /**
     * A role was added or removed.
     *
     * @param int    $userId
     * @param string $role
     *
     * @return void
     */
    public function onRoleChange($userId, $role)
    {
        if (in_array($role, Config::roles(), true)) {
            $this->scheduleSoon();
        }
    }

    /**
     * A user's roles were replaced.
     *
     * @param int      $userId
     * @param string   $role
     * @param string[] $oldRoles
     *
     * @return void
     */
    public function onSetRole($userId, $role, $oldRoles)
    {
        $touched = array_merge(array($role), (array) $oldRoles);
        if (array_intersect($touched, Config::roles())) {
            $this->scheduleSoon();
        }
    }

    /**
     * A user's profile was saved; only an email change matters.
     *
     * @param int      $userId
     * @param \WP_User $oldUser
     *
     * @return void
     */
    public function onProfileUpdate($userId, $oldUser)
    {
        $user = get_userdata($userId);
        if (!$user || !$oldUser
            || strtolower($user->user_email) === strtolower($oldUser->user_email)
        ) {
            return;
        }
        if (array_intersect((array) $user->roles, Config::roles())) {
            $this->scheduleSoon();
        }
    }

    /**
     * Queue one reconcile a minute from now. Many changes in one request,
     * such as an admin bulk action, still produce a single sync.
     *
     * @return void
     */
    public function scheduleSoon()
    {
        if (!wp_next_scheduled(self::SOON_HOOK)) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::SOON_HOOK);
        }
    }
}
