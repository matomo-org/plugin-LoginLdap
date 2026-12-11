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

    public function test_authenticate_Fails_IfLdapNoLongerReturnsAnLdapUser()
    {
        $result = $this->makeAuth($isLdapUser = true)->authenticate();

        $this->assertEquals(AuthResult::FAILURE, $result->getCode());
    }

    public function test_authenticate_Succeeds_IfLdapDoesNotReturnAUserThatIsNotAnLdapUser()
    {
        $result = $this->makeAuth($isLdapUser = false)->authenticate();

        $this->assertEquals(AuthResult::SUCCESS_SUPERUSER_AUTH_CODE, $result->getCode());
        $this->assertEquals(self::WEB_SERVER_LOGIN, $result->getIdentity());
    }

    private function makeAuth($isLdapUser)
    {
        $auth = new WebServerAuth($this->createMock(LoggerInterface::class));

        $usersModel = $this->getMockBuilder(UserModel::class)
                           ->onlyMethods(array('getUser', 'generateRandomTokenAuth'))
                           ->getMock();
        $usersModel->method('getUser')->willReturn(
            array('login' => self::WEB_SERVER_LOGIN, 'superuser_access' => 1, 'password' => 'whatever')
        );
        $usersModel->method('generateRandomTokenAuth')->willReturn('atoken');
        $auth->setUsersModel($usersModel);

        // LDAP returns nobody, eg because the user no longer matches the required group or filter
        $ldapUsers = $this->getMockBuilder(LdapUsers::class)
                          ->disableOriginalConstructor()
                          ->onlyMethods(array('getUser'))
                          ->getMock();
        $ldapUsers->method('getUser')->willReturn(null);
        $auth->setLdapUsers($ldapUsers);

        $userMapper = $this->getMockBuilder(UserMapper::class)
                           ->onlyMethods(array('isUserLdapUser'))
                           ->getMock();
        $userMapper->method('isUserLdapUser')->with(self::WEB_SERVER_LOGIN)->willReturn($isLdapUser);

        $synchronizer = $this->getMockBuilder(UserSynchronizer::class)
                             ->onlyMethods(array('synchronizeLdapUser', 'synchronizePiwikAccessFromLdap'))
                             ->getMock();
        $synchronizer->expects($this->never())->method('synchronizeLdapUser');
        $synchronizer->setUserMapper($userMapper);
        $auth->setUserSynchronizer($synchronizer);

        return $auth;
    }
}
