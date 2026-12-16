<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 *
 */

namespace Piwik\Plugins\LoginLdap\tests\Integration;

use Piwik\Auth\Password;
use Piwik\Common;
use Piwik\Config;
use Piwik\Date;
use Piwik\Db;
use Piwik\EventDispatcher;
use Piwik\Plugins\LoginLdap\LdapInterop\UserMapper;
use Piwik\Plugins\LoginLdap\LdapInterop\UserSynchronizer;
use Piwik\Plugins\UsersManager\API as UsersManagerAPI;
use Piwik\Plugins\UsersManager\Model as UserModel;
use Piwik\Session\SessionAuth;
use Piwik\Session\SessionFingerprint;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * Linking an existing Matomo user to its LDAP entry, without an LDAP server: the LDAP entry is passed in.
 *
 * @group LoginLdap
 * @group LoginLdap_Integration
 * @group LoginLdap_UserSynchronizerLinkExistingUserTest
 */
class UserSynchronizerLinkExistingUserTest extends IntegrationTestCase
{
    private const LINKED_LOGIN = 'bruce';
    private const LINKED_LOCAL_PASSWORD = 'gamma-local-password-1';
    private const LINKED_LOCAL_EMAIL = 'bruce-local@example.org';
    private const LINKED_LDAP_EMAIL = 'bruce@ldap.example.org';

    private const OTHER_LOGIN = 'natasha';

    /**
     * @var UserModel
     */
    private $model;

    /**
     * @var array
     */
    private $configBackup;

    /**
     * @var array<string, string> session id per login
     */
    private $sessionIds = array();

    /**
     * @var bool whether updating a user fails after the user is written
     */
    private static $failAfterUserUpdate = false;

    public function setUp(): void
    {
        parent::setUp();

        $this->configBackup = Config::getInstance()->LoginLdap;

        Fixture::createWebsite('2013-01-01 00:00:00');

        $this->model = new UserModel();

        UsersManagerAPI::getInstance()->addUser(self::LINKED_LOGIN, self::LINKED_LOCAL_PASSWORD, self::LINKED_LOCAL_EMAIL);
        UsersManagerAPI::getInstance()->addUser(self::OTHER_LOGIN, 'widow-local-password-1', 'natasha@example.org');

        foreach (array(self::LINKED_LOGIN, self::OTHER_LOGIN) as $login) {
            $this->model->addTokenAuth($login, md5($login . 'token'), 'app token', Date::now()->getDatetime());
            $this->insertSessionRowForLogin($login);
        }
    }

    public function tearDown(): void
    {
        Config::getInstance()->LoginLdap = $this->configBackup;
        self::$failAfterUserUpdate = false;
        $_SESSION = array();

        parent::tearDown();
    }

    /**
     * @dataProvider getAuthenticationModes
     */
    public function test_synchronizeLdapUser_ReplacesCredentialsAndRevokesTokensAndSessions_OfALinkedNonLdapUser($loginLdapConfig)
    {
        Config::getInstance()->LoginLdap = array_merge(Config::getInstance()->LoginLdap, $loginLdapConfig);

        UserSynchronizer::makeConfigured()->synchronizeLdapUser(self::LINKED_LOGIN, $this->makeLdapUser());

        $user = $this->model->getUser(self::LINKED_LOGIN);
        $this->assertTrue((new UserMapper())->isUserLdapUser(self::LINKED_LOGIN));
        $this->assertSame(self::LINKED_LDAP_EMAIL, $user['email']);
        $this->assertFalse((new Password())->verify(md5(self::LINKED_LOCAL_PASSWORD), $user['password']));

        $this->assertEmpty($this->model->getAllNonSystemTokensForLogin(self::LINKED_LOGIN));
        $this->assertSame(0, $this->countSessionRowsFor(self::LINKED_LOGIN));

        // sessions are invalidated by timestamp only on Matomo versions that support it (6.0.0-b5 and newer)
        $canInvalidateSessions = method_exists(UserModel::class, 'invalidateUserSessions');
        if ($canInvalidateSessions) {
            // a session started from now on, such as the one of the login that triggered the synchronization, is kept
            $this->assertNotEmpty($user['ts_sessions_invalidated']);
            $this->assertLessThanOrEqual(time(), Date::factory($user['ts_sessions_invalidated'])->getTimestampUTC());
        }

        // nothing of another user is touched
        $this->assertCount(1, $this->model->getAllNonSystemTokensForLogin(self::OTHER_LOGIN));
        $this->assertSame(1, $this->countSessionRowsFor(self::OTHER_LOGIN));
        if ($canInvalidateSessions) {
            $other = $this->model->getUser(self::OTHER_LOGIN);
            $this->assertEmpty($other['ts_sessions_invalidated']);
        }
    }

    public function getAuthenticationModes()
    {
        return array(
            'LDAP authentication' => array(array('use_ldap_for_authentication' => 1)),
            'synchronization only, without synchronizing after login' => array(array(
                'use_ldap_for_authentication' => 0,
                'synchronize_users_after_login' => 0,
            )),
        );
    }

    public function test_synchronizeLdapUser_KeepsTokensAndSessions_OfAnAlreadyLinkedLdapUser()
    {
        (new UserMapper())->markUserAsLdapUser(self::LINKED_LOGIN);

        UserSynchronizer::makeConfigured()->synchronizeLdapUser(self::LINKED_LOGIN, $this->makeLdapUser());

        $user = $this->model->getUser(self::LINKED_LOGIN);
        $this->assertSame(self::LINKED_LDAP_EMAIL, $user['email']);
        $this->assertCount(1, $this->model->getAllNonSystemTokensForLogin(self::LINKED_LOGIN));
        $this->assertSame(1, $this->countSessionRowsFor(self::LINKED_LOGIN));
    }

    public function test_synchronizeLdapUser_AcceptsAPendingInvitationAndReplacesItsEmail()
    {
        $invitedLogin = 'clint';
        UsersManagerAPI::getInstance()->inviteUser($invitedLogin, 'clint-invited@example.org', 1);

        UserSynchronizer::makeConfigured()->synchronizeLdapUser($invitedLogin, $this->makeLdapUser($invitedLogin, 'clint@ldap.example.org'));

        $user = Db::fetchRow(
            'SELECT email, invite_token, invite_accept_at FROM ' . Common::prefixTable('user') . ' WHERE login = ?',
            array($invitedLogin)
        );
        $this->assertSame('clint@ldap.example.org', $user['email']);
        $this->assertNull($user['invite_token']);
        $this->assertNotEmpty($user['invite_accept_at']);
        $this->assertTrue((new UserMapper())->isUserLdapUser($invitedLogin));
    }

    public function test_synchronizeLdapUser_KeepsAPendingInvitation_IfTheUserCannotBeUpdated()
    {
        $invitedLogin = 'clint';
        UsersManagerAPI::getInstance()->inviteUser($invitedLogin, 'clint-invited@example.org', 1);
        $invitationBefore = $this->fetchInvitation($invitedLogin);

        try {
            // the LDAP e-mail belongs to another user, so the update fails
            UserSynchronizer::makeConfigured()->synchronizeLdapUser($invitedLogin, $this->makeLdapUser($invitedLogin, 'natasha@example.org'));
            $this->fail('The synchronization should fail.');
        } catch (\Exception $e) {
            // expected
        }

        $this->assertNotEmpty($invitationBefore['invite_token']);
        $this->assertEquals($invitationBefore, $this->fetchInvitation($invitedLogin));
        $this->assertFalse((new UserMapper())->isUserLdapUser($invitedLogin));
    }

    public function test_synchronizeLdapUser_EndsTheSessionsStartedBeforeTheLink_AlsoAfterLaterSynchronizations()
    {
        // the user and its password are older than its session
        Db::query(
            'UPDATE ' . Common::prefixTable('user') . ' SET date_registered = ?, ts_password_modified = ? WHERE login = ?',
            array('2020-01-01 00:00:00', '2020-01-01 00:00:00', self::LINKED_LOGIN)
        );
        $sessionStartedBeforeTheLink = Date::now()->getTimestampUTC() - 60;
        $this->assertTrue($this->authenticatesBySessionStartedAt(self::LINKED_LOGIN, $sessionStartedBeforeTheLink));

        UserSynchronizer::makeConfigured()->synchronizeLdapUser(self::LINKED_LOGIN, $this->makeLdapUser());

        $this->assertFalse($this->authenticatesBySessionStartedAt(self::LINKED_LOGIN, $sessionStartedBeforeTheLink));

        // synchronizing the linked user again keeps the time it was linked at
        UserSynchronizer::makeConfigured()->synchronizeLdapUser(self::LINKED_LOGIN, $this->makeLdapUser());

        $this->assertFalse($this->authenticatesBySessionStartedAt(self::LINKED_LOGIN, $sessionStartedBeforeTheLink));
        $this->assertTrue($this->authenticatesBySessionStartedAt(self::LINKED_LOGIN, Date::now()->getTimestampUTC()));
    }

    public function test_synchronizeLdapUser_KeepsThePasswordChangeTime_OfAnAlreadyLinkedLdapUser()
    {
        (new UserMapper())->markUserAsLdapUser(self::LINKED_LOGIN);
        Db::query(
            'UPDATE ' . Common::prefixTable('user') . ' SET ts_password_modified = ? WHERE login = ?',
            array('2020-06-01 00:00:00', self::LINKED_LOGIN)
        );

        UserSynchronizer::makeConfigured()->synchronizeLdapUser(self::LINKED_LOGIN, $this->makeLdapUser());

        $this->assertSame('2020-06-01 00:00:00', $this->model->getUser(self::LINKED_LOGIN)['ts_password_modified']);
    }

    public function test_synchronizeLdapUser_RevokesTheCredentials_IfTheUpdateFailsAfterTheUserIsWritten()
    {
        $invitedLogin = 'clint';
        UsersManagerAPI::getInstance()->inviteUser($invitedLogin, 'clint-invited@example.org', 1);
        $this->model->addTokenAuth($invitedLogin, md5($invitedLogin . 'token'), 'app token', Date::now()->getDatetime());

        self::$failAfterUserUpdate = true;
        EventDispatcher::getInstance()->addObserver('UsersManager.updateUser.end', function () {
            if (self::$failAfterUserUpdate) {
                throw new \Exception('The notification could not be sent.');
            }
        });

        try {
            UserSynchronizer::makeConfigured()->synchronizeLdapUser($invitedLogin, $this->makeLdapUser($invitedLogin, 'clint@ldap.example.org'));
            $this->fail('The synchronization should fail.');
        } catch (\Exception $e) {
            $this->assertStringStartsWith('The notification could not be sent.', $e->getMessage());
        }

        // the user already has the LDAP credentials, so its invitation is not restored and its app tokens are revoked
        $invitation = $this->fetchInvitation($invitedLogin);
        $this->assertSame('clint@ldap.example.org', $invitation['email']);
        $this->assertNull($invitation['invite_token']);
        $this->assertEmpty($this->model->getAllNonSystemTokensForLogin($invitedLogin));
    }

    /**
     * Returns whether core's session authentication accepts a session of the user started at the given time.
     */
    private function authenticatesBySessionStartedAt(string $login, int $startTime): bool
    {
        $_SESSION = array();
        (new SessionFingerprint())->initialize($login, 'session-token', false, $startTime);

        $result = (new SessionAuth(new UserModel(), $shouldDestroySession = false))->authenticate();
        $_SESSION = array();

        return $result->wasAuthenticationSuccessful();
    }

    private function fetchInvitation(string $login): array
    {
        return Db::fetchRow(
            'SELECT email, invite_token, invite_link_token, invite_expired_at, invite_accept_at FROM '
                . Common::prefixTable('user') . ' WHERE login = ?',
            array($login)
        );
    }

    private function makeLdapUser($login = self::LINKED_LOGIN, $email = self::LINKED_LDAP_EMAIL)
    {
        return array(
            'uid' => $login,
            'mail' => $email,
            'cn' => ucfirst($login),
        );
    }

    private function insertSessionRowForLogin(string $login): void
    {
        $_SESSION = array();
        $fingerprint = new SessionFingerprint();
        $fingerprint->initialize($login, 'session-token');

        $data = serialize(\Zend_Session::buildSessionData($_SESSION));
        $_SESSION = array();

        $this->sessionIds[$login] = hash('sha512', uniqid($login, true));

        Db::query(
            'INSERT INTO `' . Common::prefixTable('session') . '` (`id`, `modified`, `lifetime`, `data`) VALUES (?, ?, ?, ?)',
            array($this->sessionIds[$login], time(), 7200, $data)
        );
    }

    private function countSessionRowsFor(string $login): int
    {
        return (int) Db::fetchOne(
            'SELECT COUNT(*) FROM `' . Common::prefixTable('session') . '` WHERE `id` = ?',
            array($this->sessionIds[$login])
        );
    }
}
