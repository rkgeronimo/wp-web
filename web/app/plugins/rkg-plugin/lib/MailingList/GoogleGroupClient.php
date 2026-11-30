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
     * @param string $email
     *
     * @return void
     */
    public function addMember($email)
    {
        $member = new Member();
        $member->setEmail($email);
        $member->setRole('MEMBER');
        try {
            $this->service->members->insert($this->groupEmail, $member);
        } catch (GoogleServiceException $e) {
            if (409 !== $e->getCode()) {
                throw $e;
            }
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
}
