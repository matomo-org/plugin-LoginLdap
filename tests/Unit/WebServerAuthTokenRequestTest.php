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
use Piwik\Auth;
use Piwik\AuthResult;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Log\LoggerInterface;
use Piwik\Plugins\LoginLdap\Auth\WebServerAuth;
use Piwik\Plugins\LoginLdap\LdapInterop\UserSynchronizer;
use Piwik\Plugins\LoginLdap\Model\LdapUsers;
use Piwik\Plugins\UsersManager\Model as UserModel;
use Piwik\Request\AuthenticationToken;

/**
 * @group LoginLdap
 * @group LoginLdap_Unit
 * @group LoginLdap_WebServerAuthTokenRequestTest
 */
class WebServerAuthTokenRequestTest extends TestCase
{
    private const WEB_SERVER_LOGIN = 'ironman';

    /**
     * @var array
     */
    private $configBackup;

    /**
     * @var array
     */
    private $getBackup;

    public function setUp(): void
    {
        parent::setUp();

        $this->configBackup = Config::getInstance()->LoginLdap;
        Config::getInstance()->LoginLdap = array(
            'use_webserver_auth' => 1,
            'strip_domain_from_web_auth' => 0,
        );

        $this->getBackup = $_GET;
        $_SERVER['REMOTE_USER'] = self::WEB_SERVER_LOGIN;

        // some Matomo versions keep the token an instance detected before, so each test starts with a new one
        $this->resetAuthenticationToken();
    }

    private function resetAuthenticationToken(): void
    {
        // AuthenticationToken is only available since Matomo 5.4.0
        if (class_exists(AuthenticationToken::class)) {
            StaticContainer::getContainer()->set(AuthenticationToken::class, new AuthenticationToken());
        }
    }

    public function tearDown(): void
    {
        unset($_SERVER['REMOTE_USER']);
        unset($GLOBALS['PIWIK_TRACKER_MODE']);
        $_GET = $this->getBackup;
        Config::getInstance()->LoginLdap = $this->configBackup;

        parent::tearDown();
    }

    /**
     * @dataProvider getRequestsAuthenticatedByTokenAuth
     */
    public function test_authenticate_UsesTheFallbackAuth_IfTheRequestIsAuthenticatedByTokenAuth($query)
    {
        $_GET = $query;

        $fallbackResult = new AuthResult(AuthResult::FAILURE, '', '');
        $auth = $this->makeAuth($this->makeFallbackAuth($fallbackResult), $expectSynchronization = false);
        $auth->setTokenAuth('a-token-of-nobody');

        $this->assertSame($fallbackResult, $auth->authenticate());
    }

    public function getRequestsAuthenticatedByTokenAuth()
    {
        return array(
            'API without action' => array(array('module' => 'API', 'method' => 'UsersManager.getUsers')),
            'API index action' => array(array('module' => 'API', 'action' => 'index', 'method' => 'API.getBulkRequest')),
            'embedded widget' => array(array('module' => 'Widgetize', 'action' => 'iframe', 'token_auth' => 'a-token-of-nobody')),
        );
    }

    public function test_authenticate_UsesTheFallbackAuth_OnTrackingRequests()
    {
        $_GET = array();
        $GLOBALS['PIWIK_TRACKER_MODE'] = true;

        $fallbackResult = new AuthResult(AuthResult::FAILURE, '', '');
        $auth = $this->makeAuth($this->makeFallbackAuth($fallbackResult), $expectSynchronization = false);

        $this->assertSame($fallbackResult, $auth->authenticate());
    }

    public function test_authenticate_ServesTheTokenUser_IfTheFallbackAuthAcceptsTheToken()
    {
        $_GET = array('module' => 'API', 'method' => 'UsersManager.getUsers');

        $fallbackResult = new AuthResult(AuthResult::SUCCESS, 'thor', 'thors-token');
        $auth = $this->makeAuth($this->makeFallbackAuth($fallbackResult), $expectSynchronization = false);

        $this->assertSame('thor', $auth->authenticate()->getIdentity());
    }

    public function test_authenticate_ServesAnEmbeddedPageAndItsApiRequestsWithTheEmbeddedToken()
    {
        $fallbackAuth = $this->createMock(Auth::class);
        $fallbackAuth->expects($this->exactly(2))->method('setTokenAuth')->with('thors-token');
        $fallbackAuth->expects($this->exactly(2))->method('authenticate')
                     ->willReturn(new AuthResult(AuthResult::SUCCESS, 'thor', 'thors-token'));
        $auth = $this->makeAuth($fallbackAuth, $expectSynchronization = false);
        $auth->setTokenAuth('thors-token');

        $_GET = array('module' => 'Widgetize', 'action' => 'iframe', 'token_auth' => 'thors-token');
        $pageResult = $auth->authenticate();

        $this->assertSame('thor', $pageResult->getIdentity());

        // the page hands the token it was served with to its API requests
        $_GET = array('module' => 'API', 'method' => 'VisitsSummary.get', 'token_auth' => $pageResult->getTokenAuth(), 'force_api_session' => '0');
        $this->resetAuthenticationToken(); // a new request
        $auth->setTokenAuth($pageResult->getTokenAuth());

        $this->assertSame('thor', $auth->authenticate()->getIdentity());
    }

    /**
     * @dataProvider getRequestsAuthenticatedByTheWebServer
     */
    public function test_authenticate_LogsInTheWebServerUser_OnOtherRequests($query)
    {
        $_GET = $query;

        $fallbackAuth = $this->createMock(Auth::class);
        $fallbackAuth->expects($this->never())->method('authenticate');

        $result = $this->makeAuth($fallbackAuth, $expectSynchronization = true)->authenticate();

        $this->assertEquals(AuthResult::SUCCESS, $result->getCode());
        $this->assertEquals(self::WEB_SERVER_LOGIN, $result->getIdentity());
    }

    public function getRequestsAuthenticatedByTheWebServer()
    {
        return array(
            'dashboard' => array(array('module' => 'CoreHome', 'action' => 'index')),
            'no module' => array(array()),
            'API UI action' => array(array('module' => 'API', 'action' => 'listAllAPI')),
            'session token' => array(array('module' => 'CoreHome', 'action' => 'index', 'token_auth' => 'a-session-token', 'force_api_session' => '1')),
        );
    }

    private function makeFallbackAuth(AuthResult $result)
    {
        $fallbackAuth = $this->createMock(Auth::class);
        $fallbackAuth->expects($this->once())->method('authenticate')->willReturn($result);

        return $fallbackAuth;
    }

    private function makeAuth($fallbackAuth, $expectSynchronization)
    {
        $auth = new WebServerAuth($this->createMock(LoggerInterface::class));
        $auth->setFallbackAuth($fallbackAuth);

        $userRow = array('login' => self::WEB_SERVER_LOGIN, 'superuser_access' => 0, 'password' => 'whatever');

        $usersModel = $this->getMockBuilder(UserModel::class)
                           ->onlyMethods(array('getUser', 'generateRandomTokenAuth'))
                           ->getMock();
        $usersModel->method('getUser')->willReturn($userRow);
        $usersModel->method('generateRandomTokenAuth')->willReturn('atoken');
        $auth->setUsersModel($usersModel);

        $ldapUsers = $this->getMockBuilder(LdapUsers::class)
                          ->disableOriginalConstructor()
                          ->onlyMethods(array('getUser'))
                          ->getMock();
        $ldapUsers->method('getUser')->willReturn(array('uid' => array(self::WEB_SERVER_LOGIN)));
        $auth->setLdapUsers($ldapUsers);

        $synchronizer = $this->getMockBuilder(UserSynchronizer::class)
                             ->onlyMethods(array('synchronizeLdapUser', 'synchronizePiwikAccessFromLdap'))
                             ->getMock();
        $synchronizer->expects($expectSynchronization ? $this->once() : $this->never())
                     ->method('synchronizeLdapUser')
                     ->willReturn($userRow);
        $auth->setUserSynchronizer($synchronizer);

        return $auth;
    }
}
