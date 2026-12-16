<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 *
 */

namespace Piwik\Plugins\LoginLdap\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\AuthResult;
use Piwik\Config;
use Piwik\Log\LoggerInterface;
use Piwik\Plugins\LoginLdap\Auth\WebServerAuth;
use Piwik\Plugins\LoginLdap\LdapInterop\UserMapper;
use Piwik\Plugins\LoginLdap\LdapInterop\UserSynchronizer;
use Piwik\Plugins\LoginLdap\Model\LdapUsers;
use Piwik\Plugins\UsersManager\Model as UserModel;

/**
 * @group LoginLdap
 * @group LoginLdap_Unit
 * @group LoginLdap_WebServerAuthLdapUserNotFoundTest
 */
class WebServerAuthLdapUserNotFoundTest extends TestCase
{
    private const WEB_SERVER_LOGIN = 'wanda';

    /**
     * @var array
     */
    private $configBackup;

    public function setUp(): void
    {
        parent::setUp();

        $this->configBackup = Config::getInstance()->LoginLdap;
        Config::getInstance()->LoginLdap = array(
            'use_webserver_auth' => 1,
            'strip_domain_from_web_auth' => 0,
        );

        $_SERVER['REMOTE_USER'] = self::WEB_SERVER_LOGIN;
    }

    public function tearDown(): void
    {
        unset($_SERVER['REMOTE_USER']);
        Config::getInstance()->LoginLdap = $this->configBackup;

        parent::tearDown();
    }

    public function test_authenticate_Fails_AndEndsTheUsersSessions_IfLdapNoLongerReturnsAnLdapUser()
    {
        $result = $this->makeAuth($isLdapUser = true, $expectSessionsEnded = true)->authenticate();

        $this->assertEquals(AuthResult::FAILURE, $result->getCode());
    }

    public function test_authenticate_Succeeds_IfLdapDoesNotReturnAUserThatIsNotAnLdapUser()
    {
        $result = $this->makeAuth($isLdapUser = false, $expectSessionsEnded = false)->authenticate();

        $this->assertEquals(AuthResult::SUCCESS_SUPERUSER_AUTH_CODE, $result->getCode());
        $this->assertEquals(self::WEB_SERVER_LOGIN, $result->getIdentity());
    }

    public function test_authenticate_Succeeds_IfLdapReturnsTheUserForTheLoginWithoutTheUsernameSuffix()
    {
        $login = self::WEB_SERVER_LOGIN . '@example.com';
        $_SERVER['REMOTE_USER'] = $login;
        Config::getInstance()->LoginLdap['user_email_suffix'] = '@example.com';

        // the lookup appends the suffix, so only the login without it is the user's LDAP entry
        $ldapEntries = array(self::WEB_SERVER_LOGIN => array('uid' => array($login)));

        $result = $this->makeAuth($isLdapUser = true, $expectSessionsEnded = false, $login, $ldapEntries)->authenticate();

        $this->assertEquals(AuthResult::SUCCESS_SUPERUSER_AUTH_CODE, $result->getCode());
        $this->assertEquals($login, $result->getIdentity());
    }

    public function test_authenticate_Fails_IfLdapDoesNotReturnTheUserWithoutTheUsernameSuffixEither()
    {
        $login = self::WEB_SERVER_LOGIN . '@example.com';
        $_SERVER['REMOTE_USER'] = $login;
        Config::getInstance()->LoginLdap['user_email_suffix'] = '@example.com';

        $result = $this->makeAuth($isLdapUser = true, $expectSessionsEnded = true, $login)->authenticate();

        $this->assertEquals(AuthResult::FAILURE, $result->getCode());
    }

    public function test_authenticate_DoesNotLookUpAnEmptyLogin_IfTheLoginIsTheUsernameSuffix()
    {
        $login = '@example.com';
        $_SERVER['REMOTE_USER'] = $login;
        Config::getInstance()->LoginLdap['user_email_suffix'] = '@example.com';

        // an empty login would match any entry
        $ldapEntries = array('' => array('uid' => array('somebody')));

        $result = $this->makeAuth($isLdapUser = true, $expectSessionsEnded = true, $login, $ldapEntries)->authenticate();

        $this->assertEquals(AuthResult::FAILURE, $result->getCode());
    }

    private function makeAuth($isLdapUser, $expectSessionsEnded, $login = self::WEB_SERVER_LOGIN, $ldapEntries = array())
    {
        $auth = new WebServerAuth($this->createMock(LoggerInterface::class));

        $canDeleteSessions = method_exists(UserModel::class, 'deleteUserSessions');
        $usersModel = $this->getMockBuilder(UserModel::class)
                           // deleteUserSessions() is only available since Matomo 5.9.0
                           ->onlyMethods(array_merge(
                               array('getUser', 'generateRandomTokenAuth'),
                               $canDeleteSessions ? array('deleteUserSessions') : array()
                           ))
                           ->getMock();
        $usersModel->method('getUser')->willReturn(
            array('login' => $login, 'superuser_access' => 1, 'password' => 'whatever')
        );
        $usersModel->method('generateRandomTokenAuth')->willReturn('atoken');
        if ($canDeleteSessions) {
            $usersModel->expects($expectSessionsEnded ? $this->once() : $this->never())
                       ->method('deleteUserSessions')->with($login);
        }
        $auth->setUsersModel($usersModel);

        // LDAP returns nobody for the login, eg because the user no longer matches the required group or filter
        $ldapUsers = $this->getMockBuilder(LdapUsers::class)
                          ->disableOriginalConstructor()
                          ->onlyMethods(array('getUser'))
                          ->getMock();
        $ldapUsers->method('getUser')->willReturnCallback(function ($username) use ($ldapEntries) {
            return $ldapEntries[$username] ?? null;
        });
        $auth->setLdapUsers($ldapUsers);

        $userMapper = $this->getMockBuilder(UserMapper::class)
                           ->onlyMethods(array('isUserLdapUser'))
                           ->getMock();
        $userMapper->method('isUserLdapUser')->with($login)->willReturn($isLdapUser);

        $synchronizer = $this->getMockBuilder(UserSynchronizer::class)
                             ->onlyMethods(array('synchronizeLdapUser', 'synchronizePiwikAccessFromLdap'))
                             ->getMock();
        $synchronizer->expects($this->never())->method('synchronizeLdapUser');
        $synchronizer->setUserMapper($userMapper);
        $auth->setUserSynchronizer($synchronizer);

        return $auth;
    }
}
