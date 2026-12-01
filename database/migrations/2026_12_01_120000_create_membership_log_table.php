<?php

/**
 * Create the membership audit log table
 *
 * Records every change to a user's roles or capabilities and every
 * membership fee row marked paid or unpaid, with who made the change, from
 * which request and from which IP address. Written by
 * RKGeronimo\MembershipLog and shown on Korisnici > Dnevnik članstva.
 */

return [
    /**
     * Run the migration (up)
     */
    'up' => function($wpdb) {
        $tableName      = $wpdb->prefix . 'rkg_membership_log';
        $charsetCollate = $wpdb->get_charset_collate();

        $wpdb->query(
            "CREATE TABLE IF NOT EXISTS {$tableName} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                created datetime NOT NULL,
                user_id bigint(20) unsigned NOT NULL DEFAULT 0,
                actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
                event varchar(32) NOT NULL,
                detail varchar(191) NOT NULL DEFAULT '',
                source varchar(255) NOT NULL DEFAULT '',
                ip varchar(45) NOT NULL DEFAULT '',
                PRIMARY KEY (id),
                KEY user_id (user_id),
                KEY actor_id (actor_id),
                KEY event_detail (event, detail),
                KEY created (created)
            ) {$charsetCollate}"
        );

        if ($wpdb->last_error) {
            throw new \Exception($wpdb->last_error);
        }
    },

    /**
     * Reverse the migration (down)
     */
    'down' => function($wpdb) {
        $tableName = $wpdb->prefix . 'rkg_membership_log';
        $wpdb->query("DROP TABLE IF EXISTS {$tableName}");
    }
];
