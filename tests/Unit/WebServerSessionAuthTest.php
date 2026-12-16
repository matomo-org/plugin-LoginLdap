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
use Piwik\Plugins\LoginLdap\Auth\WebServerSessionAuth;
use Piwik\Session\SessionAuth;
use Piwik\Session\SessionFingerprint;

/**
 * @group LoginLdap
 * @group LoginLdap_Unit
 * @group LoginLdap_WebServerSessionAuthTest
 */
class WebServerSessionAuthTest extends TestCase
{
    private const SESSION_USER = 'karen';
    private const OTHER_SESSION_NAMESPACE = 'Piwik_Login';

    /**
     * @var array
     */
    private $sessionBackup;

    /**
     * @var array
     */
    private $configBackup;

    public function setUp(): void
    {
        parent::setUp();

        $this->sessionBackup = $_SESSION ?? array();
        $this->configBackup = Config::getInstance()->LoginLdap;

        Config::getInstance()->LoginLdap = array(
            'use_webserver_auth' => 1,
            'strip_domain_from_web_auth' => 0,
        );

        $_SESSION = array(
            SessionFingerprint::USER_NAME_SESSION_VAR_NAME => self::SESSION_USER,
            // a namespace belonging to the session's user that SessionFingerprint::clear() does not touch,
            // so that the tests can tell the wipe in endSession() from clear() emptying the array by itself
            self::OTHER_SESSION_NAMESPACE => array('redirectParams' => 'whatever'),
        );
    }

    public function tearDown(): void
    {
        $_SESSION = $this->sessionBackup;
        unset($_SERVER['REMOTE_USER']);

        Config::getInstance()->LoginLdap = $this->configBackup;

        parent::tearDown();
    }

    public function test_authenticate_UsesTheSessionAuth_IfTheWebServerAssertsTheSessionUser()
    {
        $_SERVER['REMOTE_USER'] = self::SESSION_USER;

        $result = $this->makeAuth($this->makeWrappedAuth($isCalled = true))->authenticate();

        $this->assertEquals(AuthResult::SUCCESS, $result->getCode());
        $this->assertEquals(self::SESSION_USER, $result->getIdentity());
        $this->assertSessionWasKept();
    }

    public function test_authenticate_UsesTheSessionAuth_IfTheWebServerAssertsNobody()
    {
        unset($_SERVER['REMOTE_USER']);

        $result = $this->makeAuth($this->makeWrappedAuth($isCalled = true))->authenticate();

        $this->assertEquals(AuthResult::SUCCESS, $result->getCode());
        $this->assertSessionWasKept();
    }

    public function test_authenticate_UsesTheSessionAuth_IfThereIsNoSessionYet()
    {
        $_SESSION = array();

        $_SERVER['REMOTE_USER'] = 'someoneelse';

        $result = $this->makeAuth($this->makeWrappedAuth($isCalled = true))->authenticate();

        $this->assertEquals(AuthResult::SUCCESS, $result->getCode());
    }

    public function test_authenticate_UsesTheSessionAuth_IfWebServerAuthIsNotUsed()
    {
        Config::getInstance()->LoginLdap = array('use_webserver_auth' => 0);

        $_SERVER['REMOTE_USER'] = 'someoneelse';

        $result = $this->makeAuth($this->makeWrappedAuth($isCalled = true))->authenticate();

        $this->assertEquals(AuthResult::SUCCESS, $result->getCode());
        $this->assertSessionWasKept();
    }

    /**
     * @dataProvider getLoginsThatAreNotTheSessionUser
     */
    public function test_authenticate_EndsTheSession_IfTheWebServerAssertsSomebodyElse($remoteUser)
    {
        $_SERVER['REMOTE_USER'] = $remoteUser;

        $result = $this->makeAuth($this->makeWrappedAuth($isCalled = false))->authenticate();

        $this->assertEquals(AuthResult::FAILURE, $result->getCode());
        $this->assertSame('', $result->getIdentity());
        $this->assertSessionWasEnded();
    }

    public function getLoginsThatAreNotTheSessionUser()
    {
        return array(
            'a different user' => array('bob'),

            // the session guard uses the same comparison WebServerAuth uses, so a session it keeps is always
            // one WebServerAuth would authenticate
            'accented character' => array("\xc3\xa1aren"),
            'kelvin sign' => array("\xe2\x84\xaaaren"),

            // not trimmed into the session's user, for the same reason WebServerAuth will not authenticate it
            'surrounding whitespace' => array(' ' . self::SESSION_USER . ' '),
        );
    }

    /**
     * @dataProvider getRemoteUsersOfASuffixedSessionUser
     */
    public function test_authenticate_WithTheUsernameSuffix_KeepsOnlyTheSessionOfTheSuffixedAssertedLogin($remoteUser, $isKept)
    {
        Config::getInstance()->LoginLdap = array(
            'use_webserver_auth' => 1,
            'strip_domain_from_web_auth' => 0,
            'user_email_suffix' => '@shield.test',
            'append_user_email_suffix_to_username' => 1,
        );
        $_SESSION[SessionFingerprint::USER_NAME_SESSION_VAR_NAME] = self::SESSION_USER . '@shield.test';

        $_SERVER['REMOTE_USER'] = $remoteUser;

        $result = $this->makeAuth($this->makeWrappedAuth($isCalled = $isKept))->authenticate();

        if ($isKept) {
            $this->assertEquals(AuthResult::SUCCESS, $result->getCode());
            $this->assertSessionWasKept(self::SESSION_USER . '@shield.test');
        } else {
            $this->assertEquals(AuthResult::FAILURE, $result->getCode());
            $this->assertSessionWasEnded();
        }
    }

    public function getRemoteUsersOfASuffixedSessionUser()
    {
        return array(
            // users are synchronized to the asserted login with the suffix appended
            'the asserted login' => array(self::SESSION_USER, true),
            'the asserted login with the suffix' => array(self::SESSION_USER . '@shield.test', true),
            'a different user' => array('bob', false),
        );
    }

    public function test_authenticate_UsesTheSessionAuth_IfTheAssertedLoginDiffersOnlyByAsciiCase()
    {
        $_SERVER['REMOTE_USER'] = ucfirst(self::SESSION_USER);

        $result = $this->makeAuth($this->makeWrappedAuth($isCalled = true))->authenticate();

        $this->assertEquals(AuthResult::SUCCESS, $result->getCode());
        $this->assertSessionWasKept();
    }

    /**
     * @dataProvider getRemoteUsersThatStripToNothing
     */
    public function test_authenticate_UsesTheSessionAuth_IfTheAssertedLoginStripsToNothing($remoteUser)
    {
        Config::getInstance()->LoginLdap = array(
            'use_webserver_auth' => 1,
            'strip_domain_from_web_auth' => 1,
        );

        $_SERVER['REMOTE_USER'] = $remoteUser;

        $result = $this->makeAuth($this->makeWrappedAuth($isCalled = true))->authenticate();

        $this->assertEquals(AuthResult::SUCCESS, $result->getCode());
        $this->assertSessionWasKept();
    }

    public function getRemoteUsersThatStripToNothing()
    {
        return array(
            'domain only' => array('SHIELD\\'),
            'at sign only' => array('@shield.org'),
            'whitespace only' => array('   '),
        );
    }

    public function test_authenticate_UsesTheSessionAuth_IfOnlyTheStrippedDomainDiffers()
    {
        Config::getInstance()->LoginLdap = array(
            'use_webserver_auth' => 1,
            'strip_domain_from_web_auth' => 1,
        );

        $_SERVER['REMOTE_USER'] = 'SHIELD\\' . self::SESSION_USER;

        $result = $this->makeAuth($this->makeWrappedAuth($isCalled = true))->authenticate();

        $this->assertEquals(AuthResult::SUCCESS, $result->getCode());
        $this->assertSessionWasKept();
    }

    public function test_authenticate_EndsTheSession_IfTheDomainIsNotStripped()
    {
        $_SERVER['REMOTE_USER'] = 'SHIELD\\' . self::SESSION_USER;

        $result = $this->makeAuth($this->makeWrappedAuth($isCalled = false))->authenticate();

        $this->assertEquals(AuthResult::FAILURE, $result->getCode());
        $this->assertSessionWasEnded();
    }

    private function assertSessionWasKept($sessionUser = self::SESSION_USER)
    {
        $this->assertEquals($sessionUser, (new SessionFingerprint())->getUser());
        $this->assertArrayHasKey(self::OTHER_SESSION_NAMESPACE, $_SESSION);
    }

    private function assertSessionWasEnded()
    {
        $this->assertNull((new SessionFingerprint())->getUser());
        $this->assertArrayNotHasKey(self::OTHER_SESSION_NAMESPACE, $_SESSION);
        $this->assertEquals(array(), $_SESSION);
    }

    private function makeAuth(SessionAuth $wrapped)
    {
        return new WebServerSessionAuth(
            $wrapped,
            $this->createMock(LoggerInterface::class),
            $shouldDestroySession = false
        );
    }

    private function makeWrappedAuth($isCalled)
    {
        $wrapped = $this->getMockBuilder(SessionAuth::class)
                        ->onlyMethods(array('authenticate'))
                        ->getMock();

        $wrapped->expects($isCalled ? $this->once() : $this->never())
                ->method('authenticate')
                ->willReturn(new AuthResult(AuthResult::SUCCESS, self::SESSION_USER, 'atoken'));

        return $wrapped;
    }
}
