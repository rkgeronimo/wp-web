<?php
namespace RKGeronimo\MailingList;

/**
 * Class: Sync
 *
 * Makes the Google group match the website: users with the configured roles
 * are added, everyone else is removed, except group owners and managers,
 * nested groups and allowlisted addresses.
 *
 * Unsubscribes are respected. The sync remembers (user meta) which address it
 * saw in the group. If that member later disappears from the group while still
 * having a synced role, they left on purpose: they are marked as unsubscribed
 * and not added again. Joining the group again clears the mark, and so does
 * `wp rkg mailing-list resubscribe`.
 *
 * Logs and the stored summary contain counts only, never email addresses.
 *
 * @author morrigan <belma.dzi@gmail.com>
 */
class Sync
{
    const OPTION          = 'rkg_mailing_list_last_sync';
    const LOCK            = 'rkg_mailing_list_lock';
    const ALERT_THROTTLE  = 'rkg_mailing_list_alert_sent';
    const META_SYNCED     = 'rkg_mailing_list_synced_email';
    const META_OPTED_OUT  = 'rkg_mailing_list_unsubscribed';
    const PROTECTED_ROLES = array('OWNER', 'MANAGER');
    const PROTECTED_TYPES = array('GROUP', 'CUSTOMER');

    /**
     * @var GoogleGroupClient|null
     */
    private $client;

    /**
     * Constructor.
     *
     * @param GoogleGroupClient|null $client Built from the .env settings when
     *                                       not given.
     */
    public function __construct($client = null)
    {
        $this->client = $client;
    }

    /**
     * Work out what would change, without changing anything.
     *
     * Address lists are keyed by user ID where a website user is involved.
     *
     * @return array{
     *     desired: int,
     *     current: int,
     *     add: array<int, string>,
     *     remove: string[],
     *     unsubscribe: array<int, string>,
     *     unsubscribed: array<int, string>,
     *     rejoined: int[],
     *     mark_synced: array<int, string>
     * }
     */
    public function plan()
    {
        $users   = $this->desiredUsers();
        $current = $this->client()->listMembers();
        $allowed = array_flip(Config::allowlist());

        update_meta_cache('user', array_values($users));

        $add          = array();
        $unsubscribe  = array();
        $unsubscribed = array();
        $rejoined     = array();
        $markSynced   = array();
        foreach ($users as $email => $userId) {
            $syncedEmail = (string) get_user_meta($userId, self::META_SYNCED, true);
            $isOptedOut  = '' !== (string) get_user_meta(
                $userId,
                self::META_OPTED_OUT,
                true
            );

            if (isset($current[$email])) {
                if ($isOptedOut) {
                    $rejoined[] = $userId;
                }
                if ($syncedEmail !== $email) {
                    $markSynced[$userId] = $email;
                }
                continue;
            }

            if ($isOptedOut) {
                $unsubscribed[$userId] = $email;
            } elseif ($syncedEmail === $email) {
                // Was in the group with this address and left.
                $unsubscribe[$userId] = $email;
            } else {
                $add[$userId] = $email;
            }
        }

        $remove = array();
        foreach ($current as $email => $info) {
            if (isset($users[$email])
                || isset($allowed[$email])
                || in_array($info['role'], self::PROTECTED_ROLES, true)
                || in_array($info['type'], self::PROTECTED_TYPES, true)
            ) {
                continue;
            }
            $remove[] = $email;
        }

        asort($add);
        sort($remove);
        asort($unsubscribe);
        asort($unsubscribed);

        return array(
            'desired'      => count($users),
            'current'      => count($current),
            'add'          => $add,
            'remove'       => $remove,
            'unsubscribe'  => $unsubscribe,
            'unsubscribed' => $unsubscribed,
            'rejoined'     => $rejoined,
            'mark_synced'  => $markSynced,
        );
    }

    /**
     * Why the plan looks unsafe to apply, or an empty string when it is fine.
     *
     * @param array $plan Result of plan().
     *
     * @return string
     */
    public function brakeReason($plan)
    {
        if (0 === $plan['desired']) {
            return 'No website users have the synced roles ('
                .implode(', ', Config::roles()).').';
        }

        $limit = max(10, (int) ceil($plan['current'] * 0.25));
        if (count($plan['remove']) > $limit) {
            return sprintf(
                'The sync would remove %d of %d group members (limit %d).',
                count($plan['remove']),
                $plan['current'],
                $limit
            );
        }

        // Many members "leaving" at once points to a problem with the group
        // (for example it was emptied or recreated), not real unsubscribes.
        $limit = max(5, (int) ceil($plan['desired'] * 0.1));
        if (count($plan['unsubscribe']) > $limit) {
            return sprintf(
                '%d members are missing from the group and would be marked as '
                .'unsubscribed (limit %d).',
                count($plan['unsubscribe']),
                $limit
            );
        }

        return '';
    }

    /**
     * Run a full reconcile and store a summary of it.
     *
     * @param bool $dryRun Only report what would change.
     * @param bool $force  Apply even when the safety brake triggers.
     *
     * @return array Summary with counts only.
     */
    public function run($dryRun, $force = false)
    {
        $result = array(
            'time'             => time(),
            'dry_run'          => (bool) $dryRun,
            'status'           => 'ok',
            'message'          => '',
            'desired'          => 0,
            'current'          => 0,
            'to_add'           => 0,
            'to_remove'        => 0,
            'to_unsubscribe'   => 0,
            'unsubscribed'     => 0,
            'added'            => 0,
            'removed'          => 0,
            'new_unsubscribes' => 0,
            'errors'           => 0,
        );

        if (get_transient(self::LOCK)) {
            $result['status']  = 'skipped';
            $result['message'] = 'Another sync is already running.';

            return $result;
        }
        set_transient(self::LOCK, 1, 10 * MINUTE_IN_SECONDS);

        try {
            $result = $this->runUnlocked($result, $dryRun, $force);
        } finally {
            delete_transient(self::LOCK);
        }

        update_option(self::OPTION, $result, false);
        error_log(
            sprintf(
                'RKG mailing list sync: status=%s dry_run=%s desired=%d '
                .'current=%d to_add=%d to_remove=%d to_unsubscribe=%d '
                .'unsubscribed=%d added=%d removed=%d new_unsubscribes=%d '
                .'errors=%d',
                $result['status'],
                $result['dry_run'] ? 'yes' : 'no',
                $result['desired'],
                $result['current'],
                $result['to_add'],
                $result['to_remove'],
                $result['to_unsubscribe'],
                $result['unsubscribed'],
                $result['added'],
                $result['removed'],
                $result['new_unsubscribes'],
                $result['errors']
            )
        );

        return $result;
    }

    /**
     * Allow the sync to add a user again after they unsubscribed.
     *
     * @param int $userId
     *
     * @return void
     */
    public static function resubscribe($userId)
    {
        delete_user_meta($userId, self::META_OPTED_OUT);
        // Without this the next sync would see them missing and mark them
        // as unsubscribed again.
        delete_user_meta($userId, self::META_SYNCED);
    }

    /**
     * The summary of the last run, or null if it never ran.
     *
     * @return array|null
     */
    public static function lastResult()
    {
        $result = get_option(self::OPTION, null);

        return is_array($result) ? $result : null;
    }

    /**
     * Body of run(), executed while holding the lock.
     *
     * @param array $result
     * @param bool  $dryRun
     * @param bool  $force
     *
     * @return array
     */
    private function runUnlocked($result, $dryRun, $force)
    {
        try {
            $plan = $this->plan();
        } catch (\Throwable $e) {
            // Group-level errors carry no member addresses, so the message is
            // safe to keep. It is what tells an admin why auth failed.
            $result['status']  = 'error';
            $result['message'] = 'Could not read the group: '
                .get_class($e).': '.substr($e->getMessage(), 0, 300);
            if (!$dryRun) {
                $this->alert($result['message']);
            }

            return $result;
        }

        $result['desired']        = $plan['desired'];
        $result['current']        = $plan['current'];
        $result['to_add']         = count($plan['add']);
        $result['to_remove']      = count($plan['remove']);
        $result['to_unsubscribe'] = count($plan['unsubscribe']);
        $result['unsubscribed']   = count($plan['unsubscribed']);

        $reason = $force ? '' : $this->brakeReason($plan);
        if ('' !== $reason) {
            $result['status']  = 'aborted';
            $result['message'] = $reason;
            if (!$dryRun) {
                $this->alert($reason);
            }

            return $result;
        }

        if ($dryRun) {
            $result['status'] = 'dry-run';

            return $result;
        }

        return $this->applyPlan($plan, $result);
    }

    /**
     * Apply a plan that passed the safety brake.
     *
     * @param array $plan
     * @param array $result
     *
     * @return array
     */
    private function applyPlan($plan, $result)
    {
        foreach ($plan['mark_synced'] as $userId => $email) {
            update_user_meta($userId, self::META_SYNCED, $email);
        }
        foreach ($plan['rejoined'] as $userId) {
            delete_user_meta($userId, self::META_OPTED_OUT);
        }
        foreach ($plan['unsubscribe'] as $userId => $email) {
            update_user_meta($userId, self::META_OPTED_OUT, time());
            $result['new_unsubscribes']++;
        }

        foreach ($plan['add'] as $userId => $email) {
            if ($this->apply('addMember', $email, 'added', $result)) {
                update_user_meta($userId, self::META_SYNCED, $email);
            }
        }
        foreach ($plan['remove'] as $email) {
            if ($this->apply('removeMember', $email, 'removed', $result)) {
                // Removed because they lost the role. Forget the address, so
                // being added back later is not mistaken for an unsubscribe.
                delete_metadata('user', 0, self::META_SYNCED, $email, true);
            }
        }

        if ($result['errors'] > 0) {
            $result['status']  = 'partial';
            $result['message'] = sprintf(
                '%d change(s) failed and will be retried on the next sync.',
                $result['errors']
            );
        }

        return $result;
    }

    /**
     * Apply one change and count the outcome.
     *
     * @param string $method  GoogleGroupClient method name.
     * @param string $email
     * @param string $counter Result key to increment on success.
     * @param array  $result
     *
     * @return bool Whether the change succeeded.
     */
    private function apply($method, $email, $counter, &$result)
    {
        try {
            $this->client()->$method($email);
            $result[$counter]++;

            return true;
        } catch (\Throwable $e) {
            // The exception message can contain the address; log the code only.
            $result['errors']++;
            error_log(
                sprintf(
                    'RKG mailing list sync: %s failed (%s, code %s)',
                    $method,
                    get_class($e),
                    $e->getCode()
                )
            );

            return false;
        }
    }

    /**
     * Users with the synced roles, as lowercase email => user ID.
     *
     * @return array<string, int>
     */
    private function desiredUsers()
    {
        $users = get_users(
            array(
                'role__in' => Config::roles(),
                'fields'   => array('ID', 'user_email'),
            )
        );

        $byEmail = array();
        foreach ($users as $user) {
            $email = strtolower(trim((string) $user->user_email));
            if ('' !== $email && is_email($email)) {
                $byEmail[$email] = (int) $user->ID;
            }
        }

        return $byEmail;
    }

    /**
     * The Google client, built from the .env settings on first use.
     *
     * @return GoogleGroupClient
     */
    private function client()
    {
        if (null === $this->client) {
            $this->client = new GoogleGroupClient(
                Config::groupEmail(),
                Config::keyPath(),
                Config::impersonate()
            );
        }

        return $this->client;
    }

    /**
     * Tell the site admin that an automatic sync did not run. Sent at most
     * once every 12 hours.
     *
     * @param string $reason
     *
     * @return void
     */
    private function alert($reason)
    {
        if (get_transient(self::ALERT_THROTTLE)) {
            return;
        }
        set_transient(self::ALERT_THROTTLE, 1, 12 * HOUR_IN_SECONDS);

        wp_mail(
            get_option('admin_email'),
            '[RK Geronimo] Mailing list sync stopped',
            "The automatic mailing list sync did not change the Google group.\n\n"
            ."Reason: ".$reason."\n\n"
            ."Check the members' roles on the website, then on the server run:\n"
            ."  wp rkg mailing-list status --list\n"
            ."  wp rkg mailing-list sync --force   "
            ."(only if the listed changes are intended)\n"
        );
    }
}
