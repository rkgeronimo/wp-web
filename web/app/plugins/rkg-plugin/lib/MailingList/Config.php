<?php
namespace RKGeronimo\MailingList;

use function Env\env;

/**
 * Class: Config
 *
 * Reads the mailing list sync settings from the environment (.env).
 * The feature is off unless GOOGLE_GROUP_EMAIL is set, so local development
 * environments need no extra configuration.
 *
 * @author morrigan <belma.dzi@gmail.com>
 */
class Config
{
    /**
     * Address of the Google Workspace group, or an empty string when the
     * feature is not configured.
     *
     * @return string
     */
    public static function groupEmail()
    {
        return strtolower(trim((string) env('GOOGLE_GROUP_EMAIL')));
    }

    /**
     * Whether the sync is configured at all.
     *
     * @return bool
     */
    public static function isEnabled()
    {
        return '' !== self::groupEmail();
    }

    /**
     * Whether changes should only be reported, not applied. Defaults to true
     * so a fresh setup never changes the group by accident.
     *
     * @return bool
     */
    public static function isDryRun()
    {
        $value = env('GOOGLE_GROUP_SYNC_DRY_RUN');
        if (null === $value || '' === $value) {
            return true;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Absolute path to the service account JSON key.
     *
     * @return string
     */
    public static function keyPath()
    {
        return trim((string) env('GOOGLE_SA_KEY_PATH'));
    }

    /**
     * Workspace admin the service account acts as.
     *
     * @return string
     */
    public static function impersonate()
    {
        return trim((string) env('GOOGLE_SA_IMPERSONATE'));
    }

    /**
     * WordPress roles whose users belong on the list.
     *
     * @return string[]
     */
    public static function roles()
    {
        $roles = self::csv(env('GOOGLE_GROUP_SYNC_ROLES'), false);

        return $roles ? $roles : array('member', 'honorMember');
    }

    /**
     * Addresses that are never removed from the group.
     *
     * @return string[]
     */
    public static function allowlist()
    {
        return self::csv(env('GOOGLE_GROUP_SYNC_ALLOWLIST'), true);
    }

    /**
     * Split a comma-separated value into a clean list.
     *
     * @param mixed $value
     * @param bool  $lowercase
     *
     * @return string[]
     */
    private static function csv($value, $lowercase)
    {
        $items = array();
        foreach (explode(',', (string) $value) as $item) {
            $item = trim($item);
            if ('' === $item) {
                continue;
            }
            $items[] = $lowercase ? strtolower($item) : $item;
        }

        return array_values(array_unique($items));
    }
}
