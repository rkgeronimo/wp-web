<?php
namespace RKGTheme\Admin;

use Timber;
use WP_User;

/**
 * Class: UsersList
 *
 * Promjena zadanog prikaza korisnika u admin sučelju
 *
 * @author Adrijan Adanić <adanic.ado@gmail.com>
 *
 */
class UsersList
{
    /**
     * init
     *
     * Inicijalizacija potrebnih akcija i filtara
     *
     * @return void
     */
    public function init()
    {
        add_filter('manage_users_columns', array($this, 'removeUsersColumns'));
        add_filter('manage_users_columns', array($this, 'addUsersColumns'));
        add_filter(
            'manage_users_custom_column',
            array($this, 'addColumnValue'),
            10,
            3
        );
        add_filter('bulk_actions-users', array($this, 'paySubscription'));
        add_filter(
            'handle_bulk_actions-users',
            array($this, 'paySubscriptionSave'),
            10,
            3
        );

        add_action('restrict_manage_users', array($this, 'changeRoles'));
        add_action('admin_init', array($this, 'changeRolesSave'));

        add_filter('user_row_actions', array($this, 'changeUserRowActions'), 10, 2);
    }

    /**
     * removeUsersColumns
     *
     * @param array $columnHeaders
     *
     * @return array
     */
    public function removeUsersColumns($columnHeaders)
    {
        unset($columnHeaders['email']);
        unset($columnHeaders['posts']);

        return $columnHeaders;
    }

    /**
     * addUsersColumns
     *
     * @param array $columnHeaders
     *
     * @return array
     */
    public function addUsersColumns($columnHeaders)
    {
        $columnHeaders['memberNumber'] = "Članski broj";
        $columnHeaders['oib']          = "OIB";
        $columnHeaders['currnetYear']  = "Članarina za ".date('Y');
        $columnHeaders['nextYear']     = "Članarina za ".(date('Y')+1);
        $columnHeaders['firstYear']    = "Član od";
        $columnHeaders['lastYear']     = "Zadnja aktivna godina";

        return $columnHeaders;
    }

    /**
     * addColumnValue
     *
     * @param mixed $val
     * @param mixed $columnName
     * @param mixed $userId
     *
     * @SuppressWarnings("unused")
     *
     * @return string
     */
    public function addColumnValue($val, $columnName, $userId)
    {
        global $wpdb;
        $number = null;
        $oib = null;
        $year   = null;
        $payed  = null;
        switch ($columnName) {
            case 'memberNumber':
                $number = get_user_meta(
                    $userId,
                    'memberNumber',
                    true
                );
                break;
            case 'oib':
                $oib = get_user_meta(
                    $userId,
                    'oib',
                    true
                );
                break;
            case 'currnetYear':
                $tableName = $wpdb->prefix."rkg_member_subscription";
                $payed     = $wpdb->get_row(
                    "SELECT * FROM "
                    .$tableName
                    ." WHERE user = ".$userId." AND year = ".date("Y")
                );
                break;
            case 'nextYear':
                $tableName = $wpdb->prefix."rkg_member_subscription";
                $payed     = $wpdb->get_row(
                    "SELECT * FROM "
                    .$tableName
                    ." WHERE user = ".$userId." AND year = ".(date("Y")+1)
                );
                break;
            case 'firstYear':
                $tableName = $wpdb->prefix."rkg_member_subscription";
                $year      = $wpdb->get_row(
                    "SELECT * FROM "
                    .$tableName
                    ." WHERE user = ".$userId
                    ." ORDER BY  year ASC"
                );
                break;
            case 'lastYear':
                $tableName = $wpdb->prefix."rkg_member_subscription";
                $year      = $wpdb->get_row(
                    "SELECT * FROM "
                    .$tableName
                    ." WHERE user = ".$userId
                    ." ORDER BY  year DESC"
                );
                break;
        }

        if ($payed) {
            return '<span class="dashicons dashicons-yes"></span>';
        }

        if ($year) {
            return $year->year;
        }

        if ($number) {
            return $number;
        }

        if ($oib) {
            return $oib;
        }

        return "&nbsp;";
    }

    /**
     * paySubscription
     *
     * @param array $bulkActions
     *
     * @return array
     */
    public function paySubscription($bulkActions)
    {
        $bulkActions['payCurrent'] = __(
            'Plaćena članarina za '.date("Y"),
            'payCurrent'
        );
        $bulkActions['payNext']    = __(
            'Plaćena članarina za '.(date("Y")+1),
            'payNext'
        );
        $bulkActions['payCurrentNot'] = __(
            'Nije plaćena članarina za '.date("Y"),
            'payCurrent'
        );
        $bulkActions['payNextNot']    = __(
            'Nije plaćena članarina za '.(date("Y")+1),
            'payNext'
        );
        $bulkActions['setHonorMember']    = __(
            'Proglasi počasnog člana',
            'setHonorMember'
        );

        return $bulkActions;
    }

    /**
     * paySubscriptionSave
     *
     * @param string $redirectTo
     * @param string $doaction
     * @param array  $userIds
     *
     * @return string
     */
    public function paySubscriptionSave($redirectTo, $doaction, $userIds)
    {
        if ('payCurrent' === $doaction) {
            foreach ($userIds as $userId) {
                $this->markPaid($userId, (int) date("Y"));

                $user = new WP_User($userId);
                $user->add_role('member');
                $user->remove_role('user');

                $memberNumber = get_user_meta(
                    $userId,
                    'memberNumber',
                    true
                );

                if (empty($memberNumber)) {
                    for ($i = 1; $i < 999; $i++) {
                        $tempNumber =
                            str_pad($i, 2, "0", STR_PAD_LEFT).'/'.date('y');
                        $members    = get_users(array(
                            'meta_key' => 'memberNumber',
                            'meta_value' => $tempNumber,
                        ));
                        if (empty($members)) {
                            add_user_meta(
                                $userId,
                                'memberNumber',
                                $tempNumber,
                                true
                            );
                            break;
                        };
                    }

                }

            }
            $redirectTo = add_query_arg(
                'bulk_users_processed',
                count($userIds),
                $redirectTo
            );

            return $redirectTo;
        } elseif ('payCurrentNot' === $doaction) {
            foreach ($userIds as $userId) {
                $this->markUnpaid($userId, (int) date("Y"));

                $user = new WP_User($userId);
                $user->remove_role('member');
                $user->add_role('user');
            }
            $redirectTo = add_query_arg(
                'bulk_users_processed',
                count($userIds),
                $redirectTo
            );

            return $redirectTo;
        } elseif ('payNext' === $doaction) {
            foreach ($userIds as $userId) {
                $this->markPaid($userId, (int) date("Y") + 1);
            }
            $redirectTo = add_query_arg(
                'bulk_users_processed',
                count($userIds),
                $redirectTo
            );

            return $redirectTo;
        } elseif ('payNextNot' === $doaction) {
            foreach ($userIds as $userId) {
                $this->markUnpaid($userId, (int) date("Y") + 1);
            }
            $redirectTo = add_query_arg(
                'bulk_users_processed',
                count($userIds),
                $redirectTo
            );

            return $redirectTo;
        } elseif ('setHonorMember' === $doaction) {
            foreach ($userIds as $userId) {
                $user = new WP_User($userId);
                $user->set_role('honorMember');
            }
            $redirectTo = add_query_arg(
                'bulk_users_processed',
                count($userIds),
                $redirectTo
            );

            return $redirectTo;
        }

        return $redirectTo;
    }

    /**
     * markPaid
     *
     * Adds the membership fee row for the year and logs it, unless the
     * user already has one.
     *
     * @param int $userId
     * @param int $year
     *
     * @return void
     */
    private function markPaid($userId, $year)
    {
        global $wpdb;
        $tableName = $wpdb->prefix."rkg_member_subscription";

        $existing = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM ".$tableName." WHERE user = %d AND year = %d",
                $userId,
                $year
            )
        );

        $wpdb->replace(
            $tableName,
            array(
                'user'    => $userId,
                'year'    => $year,
            )
        );

        if (!$existing) {
            do_action('rkg_membership_log', $userId, 'subscription_paid', $year);
        }
    }

    /**
     * markUnpaid
     *
     * Deletes the membership fee rows for the year and logs it, if there
     * were any.
     *
     * @param int $userId
     * @param int $year
     *
     * @return void
     */
    private function markUnpaid($userId, $year)
    {
        global $wpdb;
        $tableName = $wpdb->prefix."rkg_member_subscription";

        $deleted = $wpdb->delete(
            $tableName,
            array(
                'user'    => $userId,
                'year'    => $year,
            )
        );

        if ($deleted) {
            do_action('rkg_membership_log', $userId, 'subscription_unpaid', $year);
        }
    }

    /**
     * changeRoles
     *
     * Renders the add/revoke role controls above and below the users list.
     * The submitted form is handled by changeRolesSave().
     *
     * @param string $which top or bottom
     *
     * @return void
     */
    public function changeRoles($which)
    {
        if (!current_user_can('promote_users')) {
            return;
        }

        $context                 = Timber::context();
        $context['which']        = $which;
        $context['roleEditList'] = $this->assignableRoles();
        $templates               = array('userRolesEdit.twig');
        Timber::render($templates, $context);
    }

    /**
     * changeRolesSave
     *
     * Handles the add/revoke role controls. Runs on admin_init, which also
     * fires for admin-ajax.php and admin-post.php requests from visitors
     * who are not logged in, so the request is checked for the capability,
     * the users list nonce and an allowed role before any role changes.
     * Rejected requests are written to the membership log.
     *
     * @return void
     *
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    public function changeRolesSave()
    {
        foreach (array('top', 'bottom') as $which) {
            $role = isset($_GET['rkg_add_role_'.$which])
                ? wp_unslash($_GET['rkg_add_role_'.$which])
                : '';
            if (!is_string($role) || $role === '') {
                continue;
            }

            if (!empty($_GET['rkg_add_role_submit_'.$which])) {
                $this->applyRoleChange($role, true);
            }
            if (!empty($_GET['rkg_revoke_role_submit_'.$which])) {
                $this->applyRoleChange($role, false);
            }
        }
    }

    /**
     * applyRoleChange
     *
     * @param string $role
     * @param bool   $add  true to add the role, false to revoke it
     *
     * @return void
     *
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    private function applyRoleChange($role, $add)
    {
        $userIds = isset($_GET['users'])
            ? array_filter(array_map('intval', (array) $_GET['users']))
            : array();
        $nonce   = isset($_GET['_wpnonce']) && is_string($_GET['_wpnonce'])
            ? $_GET['_wpnonce']
            : '';

        if (!current_user_can('promote_users')
            || !wp_verify_nonce($nonce, 'bulk-users')
            || !array_key_exists($role, $this->assignableRoles())
        ) {
            $detail = ($add ? 'add:' : 'revoke:').$role;
            foreach (array_slice($userIds ? $userIds : array(0), 0, 20) as $userId) {
                do_action('rkg_membership_log', $userId, 'role_change_blocked', $detail);
            }
            wp_die('Nemaš ovlasti za promjenu uloga.', '', array('response' => 403));
        }

        foreach ($userIds as $userId) {
            if (!current_user_can('promote_user', $userId)) {
                continue;
            }
            $user = new WP_User($userId);
            if ($add) {
                $user->add_role($role);
            } else {
                $user->remove_role($role);
            }
        }

        wp_safe_redirect(admin_url('users.php'));
        exit;
    }

    /**
     * Roles that can be added or revoked with the users list controls.
     * Membership roles are changed with the membership bulk actions.
     *
     * @return array role => name
     */
    private function assignableRoles()
    {
        if (!function_exists('get_editable_roles')) {
            include_once ABSPATH.'wp-admin/includes/user.php';
        }

        $roles = array();
        foreach (get_editable_roles() as $key => $details) {
            $roles[$key] = $details['name'];
        }
        unset($roles['honorMember']);
        unset($roles['user']);
        unset($roles['member']);

        return $roles;
    }

    /**
     * changeUserRowActions
     *
     * @param mixed $actions
     * @param mixed $userObject
     *
     * @return array
     */
    public function changeUserRowActions($actions, $userObject)
    {
        unset($actions['delete']);
        unset($actions['view']);

        return $actions;
    }
}
