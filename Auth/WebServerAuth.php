<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link https://matomo.org
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\LoginLdap\Auth;

use Exception;
use Piwik\Auth;
use Piwik\AuthResult;
use Piwik\Container\StaticContainer;
use Piwik\Piwik;
use Piwik\Plugins\LoginLdap\Config;
use Piwik\Plugins\LoginLdap\Ldap\Exceptions\ConnectionException;
use Piwik\Plugins\LoginLdap\LdapInterop\UserMapper;
use Piwik\Plugins\LoginLdap\LdapInterop\UserSynchronizer;
use Piwik\Plugins\LoginLdap\Model\LdapUsers;
use Piwik\Plugins\LoginLdap\UserIdentity;
use Piwik\Plugins\UsersManager\API as UsersManagerAPI;
use Piwik\Plugins\UsersManager\Model as UserModel;
use Piwik\Request;
use Piwik\Request\AuthenticationToken;
use Piwik\Session;
use Piwik\Session\SessionFingerprint;
use Piwik\SettingsServer;

/**
 * Auth implementation that assumes the web server that hosts Piwik has authenticated
 * users.
 *
 * Supports every type of authentication since authentication is delegated to the web server.
 *
 * ## Implementation Details
 *
 * Checks for the $_SERVER['REMOTE_USER'] variable, if present assumes the user was authenticated
 * by the web server.
 *
 * This auth implementation will still connect to LDAP in order to synchronize user details.
 *
 * If the `[LoginLdap] synchronize_users_after_login` option is set to 0, synchronization
 * will not occur after login.
 */
class WebServerAuth extends Base
{
    /**
     * Whether a user's LDAP information should be synchronized with Piwik's DB after each
     * successful login or not.
     *
     * @var bool
     */
    private $synchronizeUsersAfterSuccessfulLogin = true;

    /**
     * Fallback LDAP Auth implementation to use if REMOTE_USER is not found.
     *
     * @var Auth
     */
    private $fallbackAuth;

    /**
     * Attempts to authenticate with the information set on this instance.
     *
     * @return AuthResult
     */
    public function authenticate()
    {
        try {
            $webServerAuthUser = self::getAlreadyAuthenticatedLogin();

            if (empty($webServerAuthUser)) {
                $this->logger->debug("using web server authentication, but REMOTE_USER server variable not found.");

                return $this->tryFallbackAuth($onlySuperUsers = false, $this->fallbackAuth);
            } elseif (self::isRequestAuthenticatedByTokenAuth()) {
                $this->logger->debug("using web server authentication, but this request is authenticated by its token_auth.");

                return $this->tryFallbackAuth($onlySuperUsers = false, $this->fallbackAuth);
            } else {
                $this->login = self::getAssertedLogin();
                $this->password = '';

                $this->logger->info("User '{login}' authenticated by webserver.", array('login' => $this->login));

                // resolve the login before synchronizing, so that a login resolving to a different existing
                // user is rejected before synchronization writes to that user's row
                $this->getUserForLogin();

                if ($this->synchronizeUsersAfterSuccessfulLogin) {
                    $this->synchronizeLoggedInUser();
                } else {
                    $this->logger->debug("WebServerAuth::{func}: not synchronizing user '{login}'.", array(
                        'func' => __FUNCTION__,
                        'login' => $this->login
                    ));
                }

                $result = $this->makeSuccessLogin($this->getUserForLogin());
                $this->initializeSessionFingerprint($result);

                return $result;
            }
        } catch (ConnectionException $ex) {
            throw $ex;
        } catch (Exception $ex) {
            $this->logger->debug("WebServerAuth::{func} failed: {message}", array(
                'func' => __FUNCTION__,
                'message' => $ex->getMessage(),
                'exception' => $ex
            ));
        }

        return $this->makeAuthFailure();
    }

    /**
     * Gets the {@link $synchronizeUsersAfterSuccessfulLogin} property.
     *
     * @return boolean
     */
    public function isSynchronizeUsersAfterSuccessfulLogin()
    {
        return $this->synchronizeUsersAfterSuccessfulLogin;
    }

    /**
     * Sets the {@link $synchronizeUsersAfterSuccessfulLogin} property.
     *
     * @param boolean $synchronizeUsersAfterSuccessfulLogin
     */
    public function setSynchronizeUsersAfterSuccessfulLogin($synchronizeUsersAfterSuccessfulLogin)
    {
        $this->synchronizeUsersAfterSuccessfulLogin = $synchronizeUsersAfterSuccessfulLogin;
    }

    /**
     * Gets the {@link $fallbackAuth} property.
     *
     * @return Auth
     */
    public function getFallbackAuth()
    {
        return $this->fallbackAuth;
    }

    /**
     * Sets the {@link $fallbackAuth} property.
     *
     * @param Auth $fallbackAuth
     */
    public function setFallbackAuth($fallbackAuth)
    {
        $this->fallbackAuth = $fallbackAuth;
    }

    private static function getAlreadyAuthenticatedLogin()
    {
        return @$_SERVER['REMOTE_USER'];
    }

    /**
     * Returns the login the web server authenticated for this request, or null when it authenticated nobody.
     *
     * The single answer to "who does the web server say this is", so that authentication, the session guard
     * and {@link self::isCurrentRequestWebServerAuthenticated()} cannot disagree about it.
     *
     * The value is returned as the web server gave it. Trimming it here would let "ironman " authenticate as
     * "ironman", which is a row the login column's collation returns for it and which the login comparison
     * exists to refuse. Trimming decides only whether anybody was asserted at all, so that a REMOTE_USER of
     * "  ", or one that strips to nothing such as "SHIELD\\", names nobody rather than the empty login.
     *
     * @return string|null
     */
    public static function getAssertedLogin(): ?string
    {
        $webServerAuthUser = self::getAlreadyAuthenticatedLogin();

        if (empty($webServerAuthUser)) {
            return null;
        }

        if (Config::getStripDomainFromWebAuth()) {
            $webServerAuthUser = preg_replace('/(.*?\\\\)|(@.*)/', '', $webServerAuthUser);
        }

        return trim($webServerAuthUser) === '' ? null : $webServerAuthUser;
    }

    /**
     * Returns whether the web server authenticated somebody for this request.
     *
     * It has to agree with {@link self::getAssertedLogin()}: an assertion naming nobody authenticates nobody.
     * To skip Matomo's own password confirmation, use {@link self::isCurrentUserWebServerAuthenticated()}.
     *
     * @return bool
     */
    public static function isCurrentRequestWebServerAuthenticated(): bool
    {
        $auth = StaticContainer::get('Piwik\Auth');

        return $auth instanceof WebServerAuth && self::getAssertedLogin() !== null;
    }

    /**
     * Returns whether the web server authenticated the user this request is served as.
     *
     * Callers use this to skip Matomo's own password confirmation. A request served as a different user than
     * the web server asserted, such as an API request authenticated by another user's token_auth, has no web
     * server login standing in for that user's password, so it must not skip anything.
     *
     * @return bool
     */
    public static function isCurrentUserWebServerAuthenticated(): bool
    {
        if (!self::isCurrentRequestWebServerAuthenticated()) {
            return false;
        }

        $currentUserLogin = Piwik::getCurrentUserLogin();

        return $currentUserLogin !== 'anonymous' && self::isAssertedLogin($currentUserLogin);
    }

    /**
     * Returns whether the given Matomo login is the one the web server asserted: the asserted login itself, or,
     * when the username suffix is appended to LDAP logins, the asserted login with that suffix, which is the
     * Matomo login the user is synchronized to.
     *
     * @internal
     * @param string $login
     * @return bool
     */
    public static function isAssertedLogin(string $login): bool
    {
        $assertedLogin = self::getAssertedLogin();

        if ($assertedLogin === null) {
            return false;
        }

        return UserIdentity::isSameLogin($assertedLogin, $login)
            || UserIdentity::isSameLogin(UserMapper::makeConfigured()->getExpectedLdapUsername($assertedLogin), $login);
    }

    /**
     * Returns whether this request is authenticated by its token_auth instead of the web server's login.
     *
     * Reporting API and tracking requests are authenticated by their token_auth, as in the other auth modes.
     * The API check mirrors core's Request::isApiHttpRequest(), which is internal and not available in every
     * supported Matomo version.
     *
     * Other requests that carry a token_auth which is not a session token, such as an embedded widget or
     * dashboard, are authenticated by that token too, as core does when it starts no session for them. The
     * page then hands the same token to its own API requests.
     *
     * @return bool
     */
    private static function isRequestAuthenticatedByTokenAuth(): bool
    {
        if (SettingsServer::isTrackerApiRequest()) {
            return true;
        }

        $action = Piwik::getAction();

        if (Piwik::getModule() === 'API' && (empty($action) || $action === 'index')) {
            return true;
        }

        // AuthenticationToken is only available since Matomo 5.4.0; earlier versions read the request parameters
        if (!class_exists(AuthenticationToken::class)) {
            $request = Request::fromRequest();

            return $request->getStringParameter('token_auth', '') !== ''
                && !$request->getBoolParameter('force_api_session', false);
        }

        $token = StaticContainer::get(AuthenticationToken::class);

        return $token->getAuthToken() !== '' && !$token->isSessionToken();
    }

    private function synchronizeLoggedInUser()
    {
        $ldapUser = $this->ldapUsers->getUser($this->login);

        if (empty($ldapUser)) {
            // an LDAP user that LDAP no longer returns, eg because it no longer matches the required group or filter,
            // must not keep logging in with the access it was last synchronized with
            $user = $this->getUserForLogin();
            $userMapper = $this->userSynchronizer->getUserMapper();
            if (
                !empty($user)
                && $userMapper->isUserLdapUser($user['login'])
                && !$this->isFoundInLdapWithoutUsernameSuffix()
            ) {
                $this->logger->warning(
                    "WebServerAuth::{func}: refusing to authenticate LDAP user '{login}': it is not found in LDAP, or no "
                        . "longer matches the configured user filter or required group.",
                    array('func' => __FUNCTION__, 'login' => $this->login)
                );

                // other sessions of the user end too, so that they do not outlive the refusal
                $this->endUserSessions($user['login']);

                throw new Exception("Web server authenticated LDAP user '{$this->login}' is not found in LDAP.");
            }

            // users that are not LDAP users can still log in through the web server
            $this->logger->warning("Cannot find web server authenticated user {login} in LDAP!", array('login' => $this->login));
            return;
        }

        $this->synchronizeLdapUser($ldapUser);
    }

    /**
     * Returns whether LDAP returns the user when the lookup does not append the username suffix a second time.
     *
     * Logins synchronized with `append_user_email_suffix_to_username` already end with the suffix. When the web
     * server asserts such a login and the domain is not stripped from it, the lookup appends the suffix again and
     * finds nothing, although the user is still in LDAP.
     *
     * @return bool
     */
    private function isFoundInLdapWithoutUsernameSuffix(): bool
    {
        if (!Config::shouldAppendUserEmailSuffixToUsername()) {
            return false;
        }

        $suffix = (string) Config::getLdapUserEmailSuffix();
        $login = (string) $this->login;

        // a login that is only the suffix would look up without any login condition, which matches anybody
        if (
            $suffix === ''
            || strlen($login) <= strlen($suffix)
            || strcasecmp(substr($login, -strlen($suffix)), $suffix) !== 0
        ) {
            return false;
        }

        return !empty($this->ldapUsers->getUser(substr($login, 0, -strlen($suffix))));
    }

    private function endUserSessions(string $login): void
    {
        // Model::deleteUserSessions() is only available since Matomo 5.9.0
        if (method_exists($this->usersModel, 'deleteUserSessions')) {
            $this->usersModel->deleteUserSessions($login);
        }
    }

    private function initializeSessionFingerprint(AuthResult $authResult): void
    {
        if (!Session::isSessionStarted() || !Session::isWritable()) {
            return;
        }

        $sessionFingerprint = new SessionFingerprint();
        $isSameUser = $sessionFingerprint->getUser() === $authResult->getIdentity();
        $hasVerifiedTwoFactor = $isSameUser && $sessionFingerprint->hasVerifiedTwoFactor();

        Session::regenerateId();

        $sessionFingerprint->initialize(
            $authResult->getIdentity(),
            $authResult->getTokenAuth()
        );

        if ($hasVerifiedTwoFactor) {
            $sessionFingerprint->setTwoFactorAuthenticationVerified();
        }
    }

    /**
     * Returns a WebServerAuth instance configured with INI config.
     *
     * @return WebServerAuth
     */
    public static function makeConfigured()
    {
        $result = new WebServerAuth();
        $result->setLdapUsers(LdapUsers::makeConfigured());
        $result->setUsersManagerAPI(UsersManagerAPI::getInstance());
        $result->setUsersModel(new UserModel());
        $result->setUserSynchronizer(UserSynchronizer::makeConfigured());

        $synchronizeUsersAfterSuccessfulLogin = Config::getShouldSynchronizeUsersAfterLogin();
        $result->setSynchronizeUsersAfterSuccessfulLogin($synchronizeUsersAfterSuccessfulLogin);

        if (Config::getUseLdapForAuthentication()) {
            $fallbackAuth = LdapAuth::makeConfigured();
        } else {
            $fallbackAuth = SynchronizedAuth::makeConfigured();
        }

        $result->setFallbackAuth($fallbackAuth);

        return $result;
    }
}
