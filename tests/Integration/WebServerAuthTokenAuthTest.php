<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 *
 */

namespace Piwik\Plugins\LoginLdap\tests\Integration;

use Piwik\Access;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\Piwik;
use Piwik\Plugins\LoginLdap\Auth\WebServerAuth;
use Piwik\Plugins\LoginLdap\LdapInterop\UserMapper;
use Piwik\Plugins\UsersManager\API as UsersManagerAPI;
use Piwik\Plugins\UsersManager\Model as UserModel;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * In web server auth mode, Reporting API requests are authenticated by their token_auth, not by the web
 * server's login, and the web server's login only skips password confirmation for that same user.
 * Needs no LDAP server: users are not synchronized after login.
 *
 * @group LoginLdap
 * @group LoginLdap_Integration
 * @group LoginLdap_WebServerAuthTokenAuthTest
 */
class WebServerAuthTokenAuthTest extends IntegrationTestCase
{
    private const WEB_SERVER_LOGIN = 'tony';
    private const TOKEN_LOGIN = 'peter';

    /**
     * @var array
     */
    private $configBackup;

    /**
     * @var array
     */
    private $getBackup;

    /**
     * @var mixed
     */
    private $authBackup;

    /**
     * @var mixed
     */
    private $accessBackup;

    /**
     * @var string
     */
    private $tokenOfOtherUser;

    public function setUp(): void
    {
        parent::setUp();

        $this->configBackup = Config::getInstance()->LoginLdap;
        $this->getBackup = $_GET;
        $this->authBackup = StaticContainer::get('Piwik\Auth');
        $this->accessBackup = StaticContainer::get('Piwik\Access');

        Fixture::createWebsite('2013-01-01 00:00:00');

        $api = UsersManagerAPI::getInstance();
        $api->addUser(self::WEB_SERVER_LOGIN, 'web-server-user-password-1', 'tony@example.org');
        (new UserModel())->setSuperUserAccess(self::WEB_SERVER_LOGIN, true);
        $api->addUser(self::TOKEN_LOGIN, 'token-user-password-1', 'peter@example.org');
        $api->setUserAccess(self::TOKEN_LOGIN, 'view', array(1));

        $userMapper = new UserMapper();
        $userMapper->markUserAsLdapUser(self::WEB_SERVER_LOGIN);
        $userMapper->markUserAsLdapUser(self::TOKEN_LOGIN);

        $this->tokenOfOtherUser = md5('a token of ' . self::TOKEN_LOGIN);
        (new UserModel())->addTokenAuth(self::TOKEN_LOGIN, $this->tokenOfOtherUser, 'app token', Date::now()->getDatetime());

        Config::getInstance()->LoginLdap = array_merge(Config::getInstance()->LoginLdap, array(
            'use_webserver_auth' => 1,
            'synchronize_users_after_login' => 0,
            'enable_password_confirmation' => 1,
        ));

        StaticContainer::getContainer()->set('Piwik\Auth', WebServerAuth::makeConfigured());

        $_SERVER['REMOTE_USER'] = self::WEB_SERVER_LOGIN;
    }

    public function tearDown(): void
    {
        unset($_SERVER['REMOTE_USER']);
        $_GET = $this->getBackup;
        StaticContainer::getContainer()->set('Piwik\Auth', $this->authBackup);
        StaticContainer::getContainer()->set('Piwik\Access', $this->accessBackup);
        Config::getInstance()->LoginLdap = $this->configBackup;

        parent::tearDown();
    }

    /**
     * @dataProvider getApiMethods
     */
    public function test_apiRequestWithoutToken_IsNotAuthenticatedAsTheWebServerUser($method)
    {
        $_GET = array('module' => 'API', 'method' => $method);

        $this->assertFalse($this->reloadAccessWithToken(''));
        $this->assertSame('anonymous', Piwik::getCurrentUserLogin());
        $this->assertFalse(Piwik::hasUserSuperUserAccess());
    }

    public function getApiMethods()
    {
        return array(
            'single method' => array('UsersManager.setUserAccess'),
            'bulk request' => array('API.getBulkRequest'),
        );
    }

    public function test_apiRequestWithAnotherUsersToken_IsServedAsThatUser_AndRequiresTheirPassword()
    {
        $_GET = array('module' => 'API', 'method' => 'UsersManager.getUsers');

        $this->assertTrue($this->reloadAccessWithToken($this->tokenOfOtherUser));
        $this->assertSame(self::TOKEN_LOGIN, Piwik::getCurrentUserLogin());
        $this->assertFalse(Piwik::hasUserSuperUserAccess());

        $this->assertFalse(WebServerAuth::isCurrentUserWebServerAuthenticated());
        $this->assertTrue(Piwik::doesUserRequirePasswordConfirmation(self::TOKEN_LOGIN));
    }

    public function test_embeddedPageWithAToken_AndItsApiRequests_AreServedAsTheTokenUser()
    {
        $_GET = array('module' => 'Widgetize', 'action' => 'iframe', 'token_auth' => $this->tokenOfOtherUser);

        $this->assertTrue($this->reloadAccessWithToken($this->tokenOfOtherUser));
        $this->assertSame(self::TOKEN_LOGIN, Piwik::getCurrentUserLogin());

        // the page hands the token it was served with to its API requests
        $pageTokenAuth = Access::getInstance()->getTokenAuth();
        $this->assertSame($this->tokenOfOtherUser, $pageTokenAuth);

        $_GET = array('module' => 'API', 'method' => 'VisitsSummary.get', 'token_auth' => $pageTokenAuth, 'force_api_session' => '0');

        $this->assertTrue($this->reloadAccessWithToken($pageTokenAuth));
        $this->assertSame(self::TOKEN_LOGIN, Piwik::getCurrentUserLogin());
        $this->assertTrue(Piwik::isUserHasViewAccess(1));
    }

    public function test_uiRequest_IsAuthenticatedAsTheWebServerUser_AndSkipsTheirPasswordConfirmation()
    {
        $_GET = array('module' => 'CoreHome', 'action' => 'index');

        $this->assertTrue($this->reloadAccessWithToken(''));
        $this->assertSame(self::WEB_SERVER_LOGIN, Piwik::getCurrentUserLogin());
        $this->assertTrue(Piwik::hasUserSuperUserAccess());

        $this->assertTrue(WebServerAuth::isCurrentUserWebServerAuthenticated());
        $this->assertFalse(Piwik::doesUserRequirePasswordConfirmation(self::WEB_SERVER_LOGIN));
    }

    public function test_webServerUser_WithTheUsernameSuffix_SkipsTheirPasswordConfirmation()
    {
        Config::getInstance()->LoginLdap = array_merge(Config::getInstance()->LoginLdap, array(
            'user_email_suffix' => '@shield.test',
            'append_user_email_suffix_to_username' => 1,
        ));
        $suffixedLogin = self::WEB_SERVER_LOGIN . '@shield.test';
        UsersManagerAPI::getInstance()->addUser($suffixedLogin, 'suffixed-user-password-1', 'tony@shield.test');
        (new UserMapper())->markUserAsLdapUser($suffixedLogin);

        // the request is served as the user the asserted login is synchronized to
        $this->setCurrentUser($suffixedLogin);
        $this->assertTrue(WebServerAuth::isCurrentUserWebServerAuthenticated());
        $this->assertFalse(Piwik::doesUserRequirePasswordConfirmation($suffixedLogin));

        // but not as any other user
        $this->setCurrentUser(self::TOKEN_LOGIN);
        $this->assertFalse(WebServerAuth::isCurrentUserWebServerAuthenticated());
        $this->assertTrue(Piwik::doesUserRequirePasswordConfirmation(self::TOKEN_LOGIN));
    }

    private function setCurrentUser(string $login): void
    {
        $access = new FakeAccess();
        FakeAccess::$identity = $login;
        FakeAccess::$superUser = false;
        StaticContainer::getContainer()->set('Piwik\Access', $access);
    }

    private function reloadAccessWithToken(string $tokenAuth): bool
    {
        // what LoginLdap::apiRequestAuthenticate() does for API requests
        $auth = StaticContainer::get('Piwik\Auth');
        $auth->setLogin(null);
        $auth->setTokenAuth($tokenAuth);

        $access = Access::getInstance();
        $access->setSuperUserAccess(false);

        return $access->reloadAccess($auth);
    }
}
