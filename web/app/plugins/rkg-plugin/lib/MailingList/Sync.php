<?php
namespace RKGeronimo\MailingList;

/**
 * Class: Sync
 *
 * Makes the Google group match the website: users with the configured roles
 * are added, everyone else is removed, except group owners and managers,
 * nested groups and allowlisted addresses.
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
     * @return array{desired: int, current: int, add: string[], remove: string[]}
     */
    public function plan()
    {
        $desired = $this->desiredEmails();
        $current = $this->client()->listMembers();

        $desiredSet = array_flip($desired);
        $allowed    = array_flip(Config::allowlist());

        $add = array();
        foreach ($desired as $email) {
            if (!isset($current[$email])) {
                $add[] = $email;
            }
        }

        $remove = array();
        foreach ($current as $email => $info) {
            if (isset($desiredSet[$email])
                || isset($allowed[$email])
                || in_array($info['role'], self::PROTECTED_ROLES, true)
                || in_array($info['type'], self::PROTECTED_TYPES, true)
            ) {
                continue;
            }
            $remove[] = $email;
        }

        sort($add);
        sort($remove);

        return array(
            'desired' => count($desired),
            'current' => count($current),
            'add'     => $add,
            'remove'  => $remove,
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
            'time'      => time(),
            'dry_run'   => (bool) $dryRun,
            'status'    => 'ok',
            'message'   => '',
            'desired'   => 0,
            'current'   => 0,
            'to_add'    => 0,
            'to_remove' => 0,
            'added'     => 0,
            'removed'   => 0,
            'errors'    => 0,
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
                .'current=%d to_add=%d to_remove=%d added=%d removed=%d '
                .'errors=%d',
                $result['status'],
                $result['dry_run'] ? 'yes' : 'no',
                $result['desired'],
                $result['current'],
                $result['to_add'],
                $result['to_remove'],
                $result['added'],
                $result['removed'],
                $result['errors']
            )
        );

        return $result;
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

        $result['desired']   = $plan['desired'];
        $result['current']   = $plan['current'];
        $result['to_add']    = count($plan['add']);
        $result['to_remove'] = count($plan['remove']);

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

        foreach ($plan['add'] as $email) {
            $this->apply('addMember', $email, 'added', $result);
        }
        foreach ($plan['remove'] as $email) {
            $this->apply('removeMember', $email, 'removed', $result);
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
     * @return void
     */
    private function apply($method, $email, $counter, &$result)
    {
        try {
            $this->client()->$method($email);
            $result[$counter]++;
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
        }
    }

    /**
     * Lowercase, valid, unique emails of users with the synced roles.
     *
     * @return string[]
     */
    private function desiredEmails()
    {
        $emails = get_users(
            array(
                'role__in' => Config::roles(),
                'fields'   => 'user_email',
            )
        );

        $clean = array();
        foreach ($emails as $email) {
            $email = strtolower(trim((string) $email));
            if ('' !== $email && is_email($email)) {
                $clean[$email] = true;
            }
        }

        return array_keys($clean);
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
