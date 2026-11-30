<?php
namespace RKGeronimo\MailingList;

use Google\Client;
use Google\Service\Directory;
use Google\Service\Directory\Member;
use Google\Service\Exception as GoogleServiceException;

/**
 * Class: GoogleGroupClient
 *
 * Thin wrapper around the Admin SDK Directory API for one Workspace group.
 *
 * @author morrigan <belma.dzi@gmail.com>
 */
class GoogleGroupClient
{
    /**
     * @var Directory
     */
    private $service;

    /**
     * @var string
     */
    private $groupEmail;

    /**
     * Build the client from a service account key with domain-wide
     * delegation.
     *
     * @param string $groupEmail
     * @param string $keyPath
     * @param string $impersonate
     *
     * @throws \RuntimeException When the key or admin user is missing.
     */
    public function __construct($groupEmail, $keyPath, $impersonate)
    {
        if ('' === $keyPath || !is_readable($keyPath)) {
            throw new \RuntimeException(
                'GOOGLE_SA_KEY_PATH is not set or the key file is not readable.'
            );
        }
        if ('' === $impersonate) {
            throw new \RuntimeException('GOOGLE_SA_IMPERSONATE is not set.');
        }

        $client = new Client();
        $client->setApplicationName('RK Geronimo mailing list sync');
        $client->setAuthConfig($keyPath);
        $client->setSubject($impersonate);
        $client->setScopes(array(Directory::ADMIN_DIRECTORY_GROUP_MEMBER));

        $this->service    = new Directory($client);
        $this->groupEmail = $groupEmail;
    }

    /**
     * All current group members, keyed by lowercase email.
     *
     * @return array<string, array{role: string, type: string}>
     */
    public function listMembers()
    {
        $members   = array();
        $pageToken = null;
        do {
            $params = array('maxResults' => 200);
            if ($pageToken) {
                $params['pageToken'] = $pageToken;
            }
            $response = $this->service->members->listMembers(
                $this->groupEmail,
                $params
            );
            foreach ((array) $response->getMembers() as $member) {
                $email = strtolower(trim((string) $member->getEmail()));
                if ('' === $email) {
                    continue;
                }
                $members[$email] = array(
                    'role' => (string) $member->getRole(),
                    'type' => (string) $member->getType(),
                );
            }
            $pageToken = $response->getNextPageToken();
        } while ($pageToken);

        return $members;
    }

    /**
     * Add an address as a regular member. Already being a member is fine.
     *
     * Google may store a different form of the address than the one given:
     * Gmail ignores dots, and an alias resolves to the account's primary
     * address. The stored form is returned so the sync can recognise the
     * member later.
     *
     * @param string $email
     *
     * @return string The address as the group stores it.
     */
    public function addMember($email)
    {
        $member = new Member();
        $member->setEmail($email);
        $member->setRole('MEMBER');
        try {
            $created = $this->service->members->insert($this->groupEmail, $member);

            return $this->storedAddress($created, $email);
        } catch (GoogleServiceException $e) {
            if (409 !== $e->getCode()) {
                throw $e;
            }
        }

        // Already a member, possibly under another form of the address.
        try {
            $existing = $this->service->members->get($this->groupEmail, $email);

            return $this->storedAddress($existing, $email);
        } catch (GoogleServiceException $e) {
            return strtolower($email);
        }
    }

    /**
     * Remove an address. Not being a member is fine.
     *
     * @param string $email
     *
     * @return void
     */
    public function removeMember($email)
    {
        try {
            $this->service->members->delete($this->groupEmail, $email);
        } catch (GoogleServiceException $e) {
            if (404 !== $e->getCode()) {
                throw $e;
            }
        }
    }

    /**
     * Lowercase address from an API member, or the requested one as fallback.
     *
     * @param Member|null $member
     * @param string      $fallback
     *
     * @return string
     */
    private function storedAddress($member, $fallback)
    {
        $email = $member ? strtolower(trim((string) $member->getEmail())) : '';

        return '' !== $email ? $email : strtolower($fallback);
    }
}
