<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 *
 */

namespace Piwik\Plugins\LoginLdap\tests\Integration;

use Piwik\AuthResult;
use Piwik\Config;
use Piwik\Plugins\LoginLdap\Auth\WebServerAuth;
use Piwik\Plugins\UsersManager\API as UsersManagerAPI;
use Piwik\Session;
use Piwik\Session\SessionAuth;
use Piwik\Session\SessionFingerprint;

/**
 * @group LoginLdap
 * @group LoginLdap_Integration
 * @group LoginLdap_WebServerAuthTest
 */
class WebServerAuthTest extends LdapIntegrationTest
{
    private $testSuperUserTokenAuth;

    public function setUp(): void
    {
        parent::setUp();

        $this->addPreexistingSuperUser();
        $this->testSuperUserTokenAuth = UsersManagerAPI::getInstance()->createAppSpecificTokenAuth(
            self::TEST_SUPERUSER_LOGIN,
            self::TEST_SUPERUSER_PASS,
            'test'
        );
    }

    public function test_WebServerAuth_Works_IfUserExists_RegardlessOfPassword()
    {
        Config::getInstance()->LoginLdap['use_webserver_auth'] = 1;

        $_SERVER['REMOTE_USER'] = self::TEST_LOGIN;

        $ldapAuth = WebServerAuth::makeConfigured();
        $ldapAuth->setPassword('slkdjfdslf');
        $authResult = $ldapAuth->authenticate();

        $this->assertEquals(1, $authResult->getCode());

        $ldapAuth = WebServerAuth::makeConfigured();
        $ldapAuth->setPassword(self::TEST_PASS);
        $authResult = $ldapAuth->authenticate();

        $this->assertEquals(1, $authResult->getCode());
    }

    public function test_WebServerAuth_Fails_IfUserDoesNotExist()
    {
        Config::getInstance()->LoginLdap['use_webserver_auth'] = 1;

        $_SERVER['REMOTE_USER'] = 'abcdefghijk';

        $ldapAuth = WebServerAuth::makeConfigured();
        $authResult = $ldapAuth->authenticate();

        $this->assertEquals(0, $authResult->getCode());
    }

    /**
     * @dataProvider getLoginsResolvingToTheSuperUser
     */
    public function test_WebServerAuth_Fails_IfAssertedLoginResolvesToDifferentExistingUser($remoteUser)
    {
        Config::getInstance()->LoginLdap['use_webserver_auth'] = 1;

        // each of these resolves to the existing super user through the collation of the login column, but the
        // web server authenticated a different principal
        $_SERVER['REMOTE_USER'] = $remoteUser;

        $ldapAuth = WebServerAuth::makeConfigured();
        $authResult = $ldapAuth->authenticate();

        $this->assertEquals(AuthResult::FAILURE, $authResult->getCode());
        $this->assertNotEquals(self::TEST_SUPERUSER_LOGIN, $authResult->getIdentity());
    }

    public function getLoginsResolvingToTheSuperUser()
    {
        return array(
            'accented character' => array(substr(self::TEST_SUPERUSER_LOGIN, 0, -1) . "\xc3\xa1"),
        );
    }

    public function test_WebServerAuth_Works_IfAssertedLoginDiffersFromTheStoredOneOnlyByAsciiCase()
    {
        Config::getInstance()->LoginLdap['use_webserver_auth'] = 1;

        $_SERVER['REMOTE_USER'] = strtoupper(self::TEST_SUPERUSER_LOGIN);

        $ldapAuth = WebServerAuth::makeConfigured();
        $authResult = $ldapAuth->authenticate();

        $this->assertEquals(AuthResult::SUCCESS_SUPERUSER_AUTH_CODE, $authResult->getCode());
        $this->assertEquals(self::TEST_SUPERUSER_LOGIN, $authResult->getIdentity());
    }

    public function test_WebServerAuth_Works_OnEveryRequest_IfTheUserIsProvisionedFromADifferentlyCasedLogin()
    {
        Config::getInstance()->LoginLdap['use_webserver_auth'] = 1;

        // the Matomo user does not exist yet, so it is created from the LDAP entry's own casing. Every later
        // request asserts the login the web server has, which must keep resolving to that user.
        $_SERVER['REMOTE_USER'] = strtoupper(self::TEST_LOGIN);

        foreach (array('first', 'second') as $request) {
            $authResult = WebServerAuth::makeConfigured()->authenticate();

            $this->assertEquals(AuthResult::SUCCESS, $authResult->getCode(), "failed on the {$request} request");
            $this->assertEquals(self::TEST_LOGIN, $authResult->getIdentity());
        }
    }

    public function test_WebServerAuth_Fails_IfUserIsNotPartOfRequiredGroup()
    {
        Config::getInstance()->LoginLdap['use_webserver_auth'] = 1;
        Config::getInstance()->LoginLdap['memberOf'] = "cn=S.H.I.E.L.D.," . self::SERVER_BASE_DN;

        $_SERVER['REMOTE_USER'] = self::TEST_LOGIN;

        $ldapAuth = WebServerAuth::makeConfigured();
        $authResult = $ldapAuth->authenticate();

        $this->assertEquals(0, $authResult->getCode());
    }

    public function test_WebServerAuth_Fails_IfAPreviouslySynchronizedUserNoLongerMatchesTheCustomFilter()
    {
        Config::getInstance()->LoginLdap['use_webserver_auth'] = 1;

        $_SERVER['REMOTE_USER'] = self::TEST_LOGIN;

        $authResult = WebServerAuth::makeConfigured()->authenticate();
        $this->assertEquals(AuthResult::SUCCESS, $authResult->getCode());

        Config::getInstance()->LoginLdap['filter'] = "(mobile=none)";

        $authResult = WebServerAuth::makeConfigured()->authenticate();
        $this->assertEquals(AuthResult::FAILURE, $authResult->getCode());
    }

    public function test_WebServerAuth_Fails_IfUserIsNotMatchedByCustomFilter()
    {
        Config::getInstance()->LoginLdap['use_webserver_auth'] = 1;
        Config::getInstance()->LoginLdap['filter'] = "(mobile=none)";

        $_SERVER['REMOTE_USER'] = self::TEST_LOGIN;

        $ldapAuth = WebServerAuth::makeConfigured();
        $authResult = $ldapAuth->authenticate();

        $this->assertEquals(0, $authResult->getCode());
    }

    public function test_WebServerAuth_Fails_IfUserNoRemoteUserExists_AndNoUserSpecifiedThroughAuth()
    {
        Config::getInstance()->LoginLdap['use_webserver_auth'] = 1;

        unset($_SERVER['REMOTE_USER']);

        $ldapAuth = WebServerAuth::makeConfigured();
        $authResult = $ldapAuth->authenticate();

        $this->assertEquals(0, $authResult->getCode());
    }

    public function test_WebServerAuth_UsesCorrectFallbackAuth_IfNoRemoteUserExists_AndAuthDetailsSpecified()
    {
        Config::getInstance()->LoginLdap['use_webserver_auth'] = 1;

        unset($_SERVER['REMOTE_USER']);

        $ldapAuth = WebServerAuth::makeConfigured();
        $ldapAuth->setLogin(self::TEST_LOGIN);
        $ldapAuth->setPassword(self::TEST_PASS);
        $authResult = $ldapAuth->authenticate();

        $this->assertEquals(1, $authResult->getCode());
    }

    public function test_WebServerAuth_ReturnsCorrectCodeForSuperUsers()
    {
        Config::getInstance()->LoginLdap['use_webserver_auth'] = 1;

        $_SERVER['REMOTE_USER'] = self::TEST_SUPERUSER_LOGIN;

        $ldapAuth = WebServerAuth::makeConfigured();
        $authResult = $ldapAuth->authenticate();

        $this->assertEquals(AuthResult::SUCCESS_SUPERUSER_AUTH_CODE, $authResult->getCode());
    }

    public function test_SuperUsersCanLogin_IfWebServerAuthUsed_AndWebServerAuthSetupIncorrectly()
    {
        unset($_SERVER['REMOTE_USER']);

        $ldapAuth = WebServerAuth::makeConfigured();
        $ldapAuth->setLogin(self::TEST_SUPERUSER_LOGIN);
        $ldapAuth->setPassword(self::TEST_SUPERUSER_PASS);
        $authResult = $ldapAuth->authenticate();

        $this->assertEquals(AuthResult::SUCCESS_SUPERUSER_AUTH_CODE, $authResult->getCode());

        $ldapAuth = WebServerAuth::makeConfigured();
        $ldapAuth->setLogin(self::TEST_SUPERUSER_LOGIN);
        $ldapAuth->setTokenAuth($this->testSuperUserTokenAuth);
        $authResult = $ldapAuth->authenticate();

        $this->assertEquals(AuthResult::SUCCESS_SUPERUSER_AUTH_CODE, $authResult->getCode());
    }

    public function test_WebServerAuth_Fails_IfDomainNotStrippedCorrectly()
    {
        Config::getInstance()->LoginLdap['use_webserver_auth'] = 1;

        Config::getInstance()->LoginLdap['strip_domain_from_web_auth'] = 1;
        $_SERVER['REMOTE_USER'] = self::TEST_LOGIN . '@shield.org';
        $ldapAuth = WebServerAuth::makeConfigured();
        $authResult = $ldapAuth->authenticate();
        $this->assertEquals(AuthResult::SUCCESS, $authResult->getCode());

        Config::getInstance()->LoginLdap['strip_domain_from_web_auth'] = 0;
        $_SERVER['REMOTE_USER'] = self::TEST_LOGIN . '@shield.org';
        $ldapAuth = WebServerAuth::makeConfigured();
        $authResult = $ldapAuth->authenticate();
        $this->assertEquals(AuthResult::FAILURE, $authResult->getCode());
    }

    /**
     * @runInSeparateProcess
     */
    public function test_WebServerAuth_CreatesReusableAuthenticatedSession()
    {
        Config::getInstance()->LoginLdap['use_webserver_auth'] = 1;

        Session::start();
        $originalSessionId = session_id();

        $_SERVER['REMOTE_USER'] = self::TEST_LOGIN;

        $ldapAuth = WebServerAuth::makeConfigured();
        $authResult = $ldapAuth->authenticate();

        $this->assertEquals(AuthResult::SUCCESS, $authResult->getCode());
        $this->assertNotSame($originalSessionId, session_id());

        $sessionFingerprint = new SessionFingerprint();
        $this->assertEquals(self::TEST_LOGIN, $sessionFingerprint->getUser());
        $this->assertSame($authResult->getTokenAuth(), $sessionFingerprint->getSessionTokenAuth());

        $sessionAuth = new SessionAuth(null, false);
        $sessionAuthResult = $sessionAuth->authenticate();

        $this->assertEquals(AuthResult::SUCCESS, $sessionAuthResult->getCode());
        $this->assertSame(self::TEST_LOGIN, $sessionAuthResult->getIdentity());
    }
}
