<?php
namespace RKGeronimo;

use RKGeronimo\Interfaces\InitInterface;
use Timber;

/**
 * Class: MembershipLog
 *
 * Audit log of membership changes. Records every change to a user's roles
 * or capabilities (from any code path that goes through the WordPress meta
 * API: the users list, the user edit screen, registration, plugins, WP-CLI)
 * and every membership fee marked paid or unpaid. Shown on
 * Korisnici > Dnevnik članstva, to super administrators only.
 *
 * Other code adds entries with:
 * do_action('rkg_membership_log', $userId, $event, $detail);
 *
 * @see InitInterface
 *
 * @SuppressWarnings(PHPMD.Superglobals)
 */
class MembershipLog implements InitInterface
{
    const PER_PAGE = 50;

    /**
     * Capability keys of a user before a meta update or delete, by user ID.
     *
     * @var array
     */
    private $pendingCaps = array();

    /**
     * Whether the log table exists, checked once per request.
     *
     * @var bool|null
     */
    private static $tableExists = null;

    /**
     * init
     *
     * @return void
     */
    public function init()
    {
        add_action('update_user_meta', array($this, 'rememberCaps'), 10, 3);
        add_action('updated_user_meta', array($this, 'logChangedCaps'), 10, 4);
        add_action('added_user_meta', array($this, 'logAddedCaps'), 10, 4);
        add_action('delete_user_meta', array($this, 'rememberCaps'), 10, 3);
        add_action('deleted_user_meta', array($this, 'logDeletedCaps'), 10, 3);

        add_action('rkg_membership_log', array($this, 'log'), 10, 3);

        add_action('admin_menu', array($this, 'createLogPage'));
    }

    /**
     * Event names and their labels on the log page.
     *
     * @return array
     */
    public static function events()
    {
        return array(
            'role_added'          => 'Dodana uloga',
            'role_removed'        => 'Uklonjena uloga',
            'cap_added'           => 'Dodano pravo',
            'cap_removed'         => 'Uklonjeno pravo',
            'subscription_paid'   => 'Označena plaćena članarina',
            'subscription_unpaid' => 'Označena neplaćena članarina',
            'role_change_blocked' => 'Blokiran pokušaj promjene uloge',
        );
    }

    /**
     * Add an entry to the log.
     *
     * @param int    $userId User the change applies to.
     * @param string $event  One of the keys of events().
     * @param string $detail Role, capability or year.
     *
     * @return void
     */
    public function log($userId, $event, $detail = '')
    {
        global $wpdb;

        if (!self::tableExists()) {
            return;
        }

        $wpdb->insert(
            self::tableName(),
            array(
                'created'  => current_time('mysql', true),
                'user_id'  => max(0, (int) $userId),
                'actor_id' => get_current_user_id(),
                'event'    => substr((string) $event, 0, 32),
                'detail'   => substr((string) $detail, 0, 191),
                'source'   => $this->requestSource(),
                'ip'       => $this->requestIp(),
            ),
            array('%s', '%d', '%d', '%s', '%s', '%s', '%s')
        );
    }

    /**
     * Store the user's capabilities before their capabilities meta is
     * updated or deleted.
     *
     * @param int|array $metaId
     * @param int       $userId
     * @param string    $metaKey
     *
     * @return void
     */
    public function rememberCaps($metaId, $userId, $metaKey)
    {
        if (!$userId || $metaKey !== self::capKey()) {
            return;
        }

        $this->pendingCaps[$userId] = self::grantedKeys(
            get_user_meta($userId, $metaKey, true)
        );
    }

    /**
     * Log the difference after the capabilities meta was updated.
     *
     * @param int    $metaId
     * @param int    $userId
     * @param string $metaKey
     * @param mixed  $metaValue
     *
     * @return void
     */
    public function logChangedCaps($metaId, $userId, $metaKey, $metaValue)
    {
        if ($metaKey !== self::capKey()) {
            return;
        }

        $old = isset($this->pendingCaps[$userId])
            ? $this->pendingCaps[$userId]
            : array();
        unset($this->pendingCaps[$userId]);

        $this->logDiff($userId, $old, self::grantedKeys($metaValue));
    }

    /**
     * Log the capabilities a user got when the meta was first added (new
     * account, or a user whose capabilities meta was missing).
     *
     * @param int    $metaId
     * @param int    $userId
     * @param string $metaKey
     * @param mixed  $metaValue
     *
     * @return void
     */
    public function logAddedCaps($metaId, $userId, $metaKey, $metaValue)
    {
        if ($metaKey !== self::capKey()) {
            return;
        }

        $this->logDiff($userId, array(), self::grantedKeys($metaValue));
    }

    /**
     * Log the capabilities a user lost when the meta was deleted (for
     * example when the user is deleted).
     *
     * @param array  $metaIds
     * @param int    $userId
     * @param string $metaKey
     *
     * @return void
     */
    public function logDeletedCaps($metaIds, $userId, $metaKey)
    {
        if (!$userId || $metaKey !== self::capKey()) {
            return;
        }

        $old = isset($this->pendingCaps[$userId])
            ? $this->pendingCaps[$userId]
            : array();
        unset($this->pendingCaps[$userId]);

        $this->logDiff($userId, $old, array());
    }

    /**
     * createLogPage
     *
     * @return void
     */
    public function createLogPage()
    {
        if (!self::canView()) {
            return;
        }

        add_users_page(
            'Dnevnik članstva',
            'Dnevnik članstva',
            'manage_options',
            'rkg_membership_log',
            array($this, 'logPage')
        );
    }

    /**
     * Only super administrators (role god) can see the log.
     *
     * @return bool
     */
    private static function canView()
    {
        return current_user_can('manage_options')
            && in_array('god', (array) wp_get_current_user()->roles, true);
    }

    /**
     * Admin page: the log, filterable by user, actor and event.
     *
     * @return void
     */
    public function logPage()
    {
        global $wpdb;

        $context = Timber::context();
        if (!self::canView()) {
            Timber::render('single-no-pasaran.twig', $context);
            return;
        }

        $context['tableMissing'] = !self::tableExists();
        $context['events']       = self::events();
        $context['pageUrl']      = admin_url('users.php?page=rkg_membership_log');

        $filters = array(
            'user_id'  => isset($_GET['user_id']) ? absint($_GET['user_id']) : 0,
            'actor_id' => isset($_GET['actor_id']) ? absint($_GET['actor_id']) : 0,
            'event'    => isset($_GET['event']) && is_string($_GET['event'])
                && array_key_exists($_GET['event'], self::events())
                ? $_GET['event']
                : '',
        );
        $context['filters'] = $filters;

        $context['entries'] = array();
        $context['total']   = 0;
        $paged              = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;

        if (!$context['tableMissing']) {
            $where  = array('1=1');
            $params = array();
            if ($filters['user_id']) {
                $where[]  = 'l.user_id = %d';
                $params[] = $filters['user_id'];
            }
            if ($filters['actor_id']) {
                $where[]  = 'l.actor_id = %d';
                $params[] = $filters['actor_id'];
            }
            if ($filters['event']) {
                $where[]  = 'l.event = %s';
                $params[] = $filters['event'];
            }
            $whereSql = implode(' AND ', $where);
            $table    = self::tableName();

            $countSql = "SELECT COUNT(*) FROM {$table} l WHERE {$whereSql}";
            $context['total'] = (int) $wpdb->get_var(
                $params ? $wpdb->prepare($countSql, $params) : $countSql
            );

            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT l.*, u.display_name AS user_name,
                        u.user_login AS user_login,
                        a.display_name AS actor_name
                    FROM {$table} l
                    LEFT JOIN {$wpdb->users} u ON u.ID = l.user_id
                    LEFT JOIN {$wpdb->users} a ON a.ID = l.actor_id
                    WHERE {$whereSql}
                    ORDER BY l.id DESC
                    LIMIT %d OFFSET %d",
                    array_merge(
                        $params,
                        array(self::PER_PAGE, ($paged - 1) * self::PER_PAGE)
                    )
                )
            );

            $roleNames = wp_roles()->role_names;
            foreach ($rows as $row) {
                $row->eventLabel = isset($context['events'][$row->event])
                    ? $context['events'][$row->event]
                    : $row->event;
                $row->detailLabel = isset($roleNames[$row->detail])
                    ? translate_user_role($roleNames[$row->detail])
                        .' ('.$row->detail.')'
                    : $row->detail;
                $row->date = get_date_from_gmt($row->created, 'd.m.Y. H:i:s');
                $context['entries'][] = $row;
            }
        }

        $context['paged']      = $paged;
        $context['totalPages'] = max(1, (int) ceil($context['total'] / self::PER_PAGE));
        $context['prevUrl']    = $paged > 1
            ? add_query_arg(array_filter($filters + array('paged' => $paged - 1)), $context['pageUrl'])
            : '';
        $context['nextUrl']    = $paged < $context['totalPages']
            ? add_query_arg(array_filter($filters + array('paged' => $paged + 1)), $context['pageUrl'])
            : '';

        Timber::render(array('membershipLog.twig'), $context);
    }

    /**
     * Log one entry per role or capability that was added or removed.
     *
     * @param int   $userId
     * @param array $old
     * @param array $new
     *
     * @return void
     */
    private function logDiff($userId, $old, $new)
    {
        foreach (array_diff($new, $old) as $key) {
            $this->log(
                $userId,
                wp_roles()->is_role($key) ? 'role_added' : 'cap_added',
                $key
            );
        }
        foreach (array_diff($old, $new) as $key) {
            $this->log(
                $userId,
                wp_roles()->is_role($key) ? 'role_removed' : 'cap_removed',
                $key
            );
        }
    }

    /**
     * Keys of a capabilities meta value that are granted.
     *
     * @param mixed $value
     *
     * @return array
     */
    private static function grantedKeys($value)
    {
        $value = maybe_unserialize($value);
        if (!is_array($value)) {
            return array();
        }

        return array_map('strval', array_keys(array_filter($value)));
    }

    /**
     * Where the change came from: request method and path, the action and
     * the names (not values) of the request parameters.
     *
     * @return string
     */
    private function requestSource()
    {
        if (defined('WP_CLI') && WP_CLI) {
            return 'wp-cli';
        }
        if (PHP_SAPI === 'cli') {
            $script = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '';
            return substr('cli '.basename($script), 0, 255);
        }
        if (wp_doing_cron()) {
            return 'cron';
        }

        $method = isset($_SERVER['REQUEST_METHOD'])
            ? preg_replace('/[^A-Z]/', '', strtoupper($_SERVER['REQUEST_METHOD']))
            : '';
        $path   = isset($_SERVER['REQUEST_URI'])
            ? (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)
            : '';
        $parts  = array(trim($method.' '.$path));

        foreach (array('action', 'action2') as $name) {
            if (isset($_REQUEST[$name]) && is_string($_REQUEST[$name])
                && $_REQUEST[$name] !== '-1'
            ) {
                $parts[] = $name.'='.self::cleanKey($_REQUEST[$name]);
            }
        }
        if (!empty($_GET)) {
            $parts[] = 'get:'.implode(',', array_map(array(__CLASS__, 'cleanKey'), array_keys($_GET)));
        }
        if (!empty($_POST)) {
            $parts[] = 'post:'.implode(',', array_map(array(__CLASS__, 'cleanKey'), array_keys($_POST)));
        }

        return substr(implode(' ', $parts), 0, 255);
    }

    /**
     * Client IP address. Only REMOTE_ADDR is used, because forwarding
     * headers can be set by the client.
     *
     * @return string
     */
    private function requestIp()
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    /**
     * cleanKey
     *
     * @param mixed $key
     *
     * @return string
     */
    private static function cleanKey($key)
    {
        return substr(preg_replace('/[^A-Za-z0-9_\-\[\]]/', '', (string) $key), 0, 40);
    }

    /**
     * Meta key that holds a user's roles and capabilities.
     *
     * @return string
     */
    private static function capKey()
    {
        global $wpdb;

        return $wpdb->get_blog_prefix().'capabilities';
    }

    /**
     * tableName
     *
     * @return string
     */
    private static function tableName()
    {
        global $wpdb;

        return $wpdb->prefix.'rkg_membership_log';
    }

    /**
     * Whether the migration that creates the log table has been run.
     *
     * @return bool
     */
    private static function tableExists()
    {
        global $wpdb;

        if (self::$tableExists === null) {
            $table = self::tableName();
            self::$tableExists = $wpdb->get_var(
                $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))
            ) === $table;
        }

        return self::$tableExists;
    }
}
