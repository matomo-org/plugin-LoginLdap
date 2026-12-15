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
use Piwik\Config;
use Piwik\Log\LoggerInterface;
use Piwik\Option;
use Piwik\Plugins\LoginLdap\LdapInterop\UserAccessAttributeParser;
use Piwik\Plugins\SitesManager\API as SitesManagerAPI;
use Piwik\SettingsPiwik;

/**
 * @group LoginLdap
 * @group LoginLdap_Unit
 * @group LoginLdap_UserAccessAttributeParserTest
 */
class UserAccessAttributeParserTest extends TestCase
{
    /**
     * @var UserAccessAttributeParser
     */
    private $userAccessAttributeParser;

    /**
     * @var array
     */
    private $generalConfig;

    public function setUp(): void
    {
        parent::setUp();

        Config::getInstance()->LoginLdap = array();

        $this->generalConfig = Config::getInstance()->General;
        $this->setTrustedHosts(array('whatever.com', 'www.whatever.com'));

        $this->setSitesManagerApiMock();

        $this->userAccessAttributeParser = new UserAccessAttributeParser();
    }

    public function tearDown(): void
    {
        Config::getInstance()->General = $this->generalConfig;
        Option::setSingletonInstance(null);
    }

    public function test_makeConfigured_CreatesCorrectInstance_WhenAllConfigOptionsSpecified()
    {
        Config::getInstance()->LoginLdap = array(
            'user_access_attribute_server_specification_delimiter' => '#',
            'user_access_attribute_server_separator' => '|',
            'instance_name' => 'myPiwik'
        );

        $parser = UserAccessAttributeParser::makeConfigured();

        $this->assertEquals('#', $parser->getServerSpecificationDelimiter());
        $this->assertEquals('|', $parser->getServerIdsSeparator());
        $this->assertEquals('myPiwik', $parser->getThisPiwikInstanceName());
    }

    public function test_makeConfigured_CreatesCorrectInstance_WhenNoConfigOptionsSpecified()
    {
        $parser = UserAccessAttributeParser::makeConfigured();

        $this->assertEquals(';', $parser->getServerSpecificationDelimiter());
        $this->assertEquals(':', $parser->getServerIdsSeparator());
        $this->assertNull($parser->getThisPiwikInstanceName());
    }

    public function getInstanceNamesToTest()
    {
        return array(
            array('myPiwik'),
            array(null)
        );
    }

    public function getInstanceUrlVariationsToTest()
    {
        return array(
            array("https://whatever.com", "whatever.com"),
            array("https://whatever.com", "http://whatever.com"),
            array("https://whatever.com", "https://whatever.com"),
            array("https://whatever.com", "https://whatever.com:80"),
            array("http://whatever.com/what/ever?abc", "whatever.com/what/ever"),
            array("http://whatever.com/what/ever?abc", "https://whatever.com/what/ever"),
            array("http://whatever.com/what/ever?abc", "http://whatever.com/what/ever"),
            array("http://whatever.com/what/ever?abc", "whatever.com/what/ever?def"),
            array("www.whatever.com", "www.whatever.com"),
            array("www.whatever.com", "www.whatever.com?abc#def"),
            array("http://whatever.com:80", "whatever.com"),
            array("http://whatever.com/", "whatever.com"),
            array("http://whatever.com/index.php", "whatever.com/index.php"),
            array("http://whatever.com/index.php", "whatever.com/index.php/"),
        );
    }

    /**
     * @dataProvider getInstanceNamesToTest
     */
    public function test_getSiteIdsFromAccessAttribute_ReturnsCorrectSiteIdList_WhenNoInstanceUsed($instanceName)
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName($instanceName);

        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute("1,2,3");
        $this->assertEquals(array(1,2,3), $ids);

        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute("2");
        $this->assertEquals(array(2), $ids);

        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute('all');
        $this->assertEquals(array(1,2,3,4,5,6), $ids);
    }

    public function test_getSiteIdsFromAccessAttribute_ReturnsCorrectSiteIdList_WhenDifferentInstanceNamesUsed()
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('myPiwik');

        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute("myPiwik:1,2;otherPiwik:4;myPiwik:3");
        $this->assertEquals(array(1,2,3), $ids);

        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute("  myPiwik  :  1,2 ;  other:3 ");
        $this->assertEquals(array(1,2), $ids);
    }

    public function test_getSiteIdsFromAccessAttribute_ReturnsCorrectSiteIdList_WhenInstanceNameContainsASlash()
    {
        // The instance name goes into a pattern delimited by "/", so an unescaped slash in it used to
        // make preg_match warn and match nothing, and the user was granted no sites at all.
        $this->userAccessAttributeParser->setThisPiwikInstanceName('my/Piwik');

        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute("my/Piwik:1,2;otherPiwik:4");
        $this->assertEquals(array(1, 2), $ids);
    }

    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsTrue_WhenSeparatorsContainASlash()
    {
        // The separators are interpolated into a character class in a pattern delimited by "/", so
        // an unescaped slash used to make preg_split return false and array_map() fatal on PHP 8.
        // Only the superuser attribute is split this way, which is why this is not a site ID test.
        $this->userAccessAttributeParser->setServerIdsSeparator('/');
        $this->userAccessAttributeParser->setThisPiwikInstanceName('myPiwik');

        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute('otherPiwik/myPiwik'));
        $this->assertFalse($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute('otherPiwik/thirdPiwik'));
    }

    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsTrue_WhenInstanceNameContainsASlash()
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('my/Piwik');

        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute('otherPiwik;my/Piwik'));
        $this->assertFalse($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute('otherPiwik;thirdPiwik'));
    }

    public function test_getSiteIdsFromAccessAttribute_ReturnsCorrectSiteIdList_WhenAllStringUsed()
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('myPiwik');

        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute("otherPiwik:1,2;myPiwik:all;another:3");
        $this->assertEquals(array(1,2,3,4,5,6), $ids);
    }

    /**
     * @dataProvider getInstanceUrlVariationsToTest
     */
    public function test_getSiteIdsFromAccessAttribute_ReturnsCorrectSiteIdList_WhenDifferentInstanceUrlUsed($thisUrl, $instanceId)
    {
        $this->setThisPiwikUrl($thisUrl);
        $this->userAccessAttributeParser->setServerIdsSeparator('|');

        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute($instanceId . "|1,2,3");
        $this->assertEquals(array(1,2,3), $ids);
    }

    public function test_getSiteIdsFromAccessAttribute_ReturnsCorrectSiteIdList_WhenAttributeValueIsMalformed_AndMatchingInstanceByUrl()
    {
        $this->setThisPiwikUrl("http://whatever.com/a?b=c");

        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute(";;whatever.com/a:1,2,3;*{}@@.co?m:1,2;;");
        $this->assertEquals(array(1,2,3), $ids);

        $this->setThisPiwikUrl("ht??p://@@.com");

        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute("whatever.com:1,2,3");
        $this->assertEquals(array(), $ids);

        $this->userAccessAttributeParser->setThisPiwikInstanceName("myPi|wik");

        // only 'myPi|wik' is the configured instance ID. 'myPi|wik = view' and 'myPi | wik' are different
        // identifiers and no longer contribute their sites
        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute(" ; ; myPi|wik : 1,2 ; myPi|wik = view:3,def; myPi | wik:4,5 ; ; ");
        $this->assertEquals(array(1,2), $ids);
    }

    public function test_getSiteIdsFromAccessAttribute_ReturnsCorrectSiteIdList_WhenCustomDelimitersAreUsed()
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('myPiwik');
        $this->userAccessAttributeParser->setServerSpecificationDelimiter('#');
        $this->userAccessAttributeParser->setServerIdsSeparator('|');

        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute("1,2");
        $this->assertEquals(array(1,2), $ids);

        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute("wrongPiwik|all#myPiwik|1,2#anotherPiwik|3,4");
        $this->assertEquals(array(1,2), $ids);

        $this->userAccessAttributeParser->setThisPiwikInstanceName(null);

        $this->setThisPiwikUrl("http://whatever.com:80");

        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute("whatever.com:80|1,2,3#whatever.com:8080|3,4");
        $this->assertEquals(array(1,2,3), $ids);

        $ids = $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute("http://whatever.com:801|1,2#whatever.com:80|3,4#http://whatever.com:80|5,6");
        $this->assertEquals(array(3,4,5,6), $ids);
    }

    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsTrue_IfNoInstanceSpecified()
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('myPiwik');

        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute(""));
        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("1"));
        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("true"));
        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("tRuE"));

        $this->assertFalse($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("false"));
        $this->assertFalse($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("server"));
    }

    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsTrue_IfInstanceInSpecifiedList()
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('myPiwik');

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("myPiwik");
        $this->assertTrue($hasSuperUserAccess);

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("somePiwik;myPiwik;anotherPiwik");
        $this->assertTrue($hasSuperUserAccess);

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("myPiwik : somePiwik : anotherPiwik");
        $this->assertTrue($hasSuperUserAccess);

        $this->userAccessAttributeParser->setThisPiwikInstanceName(null);
        $this->userAccessAttributeParser->setServerIdsSeparator('|');
        $this->setThisPiwikUrl("https://whatever.com/piwik");

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("whatever.com/piwik");
        $this->assertTrue($hasSuperUserAccess);

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("http://whatever.com/piwik|anotherpiwik.com");
        $this->assertTrue($hasSuperUserAccess);

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute(" anotherpiwik.com  |  https://whatever.com/piwik ");
        $this->assertTrue($hasSuperUserAccess);
    }

    /**
     * @dataProvider getInstanceIdsThatAreNotThisInstance
     */
    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsFalse_IfInstanceIdOnlyContainsTheInstanceName($instanceId)
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('matomo-prod');

        $this->assertFalse($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute($instanceId));
    }

    /**
     * @dataProvider getInstanceIdsThatAreNotThisInstance
     */
    public function test_getSiteIdsFromAccessAttribute_ReturnsNoSites_IfInstanceIdOnlyContainsTheInstanceName($instanceId)
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('matomo-prod');

        $this->assertEquals(array(), $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute($instanceId . ":1,2,3"));
    }

    public function getInstanceIdsThatAreNotThisInstance()
    {
        return array(
            'suffix' => array('matomo-prod-eu'),
            'prefix' => array('eu-matomo-prod'),
            'surrounding text' => array('the matomo-prod instance'),
            'unrelated' => array('matomo-stage'),

            // '0' used to be treated as an unspecified instance ID, which matched every instance
            'zero' => array('0'),
        );
    }

    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsTrue_IfInstanceIdIsTheInstanceName()
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('matomo-prod');

        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute('matomo-prod'));
        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute('  matomo-prod  '));
        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute('matomo-prod-eu;matomo-prod'));
    }

    /**
     * @dataProvider getNumericValuesThatAreNotOne
     */
    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsFalse_IfNumericValueIsNotExactlyOne($attributeValue)
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('7');

        $this->assertFalse($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute($attributeValue));
    }

    public function getNumericValuesThatAreNotOne()
    {
        // each of these equals 1 in a loose comparison, but only names another instance
        return array(
            'leading zero' => array('07'),
            'leading zeros' => array('001'),
            'decimal' => array('1.0'),
            'exponent' => array('1e0'),
            'plus sign' => array('+1'),
        );
    }

    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsTrue_IfNumericInstanceNameMatchesExactly()
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('07');

        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute('07'));
        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute('1'));
        $this->assertFalse($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute('7'));
    }

    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsFalse_IfInstanceNotInAttribute()
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('myPiwik');

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("whatever");
        $this->assertFalse($hasSuperUserAccess);

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("one;two;three");
        $this->assertFalse($hasSuperUserAccess);

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("one:two:three");
        $this->assertFalse($hasSuperUserAccess);

        $this->userAccessAttributeParser->setThisPiwikInstanceName(null);
        $this->userAccessAttributeParser->setServerIdsSeparator('|');
        $this->setThisPiwikUrl("https://whatever.com/piwik");

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("https://whatever.com:8080/piwik");
        $this->assertFalse($hasSuperUserAccess);

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("https://whatever.com:8080");
        $this->assertFalse($hasSuperUserAccess);
    }

    /**
     * @dataProvider getSuperUserAttributesWithStrayDelimiters
     */
    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsFalse_IfOtherInstancesHaveAStrayDelimiter($attributeValue)
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('myPiwik');

        $this->assertFalse($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute($attributeValue));
    }

    /**
     * @dataProvider getSuperUserAttributesWithStrayDelimiters
     */
    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsFalse_IfOtherInstanceUrlsHaveAStrayDelimiter($attributeValue)
    {
        $this->setThisPiwikUrl("https://whatever.com/piwik");

        $this->assertFalse($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute($attributeValue));
    }

    public function getSuperUserAttributesWithStrayDelimiters()
    {
        return array(
            'trailing delimiter' => array('otherPiwik;'),
            'leading delimiter' => array(';otherPiwik'),
            'doubled delimiter' => array('otherPiwik;;anotherPiwik'),
            'trailing separator' => array('otherPiwik:'),
            'delimiters only' => array(' ; : '),
        );
    }

    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsTrue_IfThisInstanceHasAStrayDelimiter()
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('myPiwik');

        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute('myPiwik;'));
        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute(';otherPiwik;;myPiwik'));
    }

    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsCorrectResult_IfAttributeValueIsMalformed()
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('myPiwik');

        // an instance ID is only this instance when it is exactly the configured name. Malformed values are
        // no longer searched for the name, since that made one instance's grant apply to another.
        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute(" myPiwik = superuser ; whatever");
        $this->assertFalse($hasSuperUserAccess);

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("anothe; superuser = myPiwik ; whatever");
        $this->assertFalse($hasSuperUserAccess);

        $this->userAccessAttributeParser->setThisPiwikInstanceName(null);
        $this->userAccessAttributeParser->setServerSpecificationDelimiter('|');
        $this->setThisPiwikUrl("https://whatever.com/piwik");

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("whatever.com/piwik | @{}{}@ | /&/?//");
        $this->assertTrue($hasSuperUserAccess);
    }

    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsCorrectResult_WhenCustomDelimetersAreUsed()
    {
        $this->userAccessAttributeParser->setThisPiwikInstanceName('myPiwik');
        $this->userAccessAttributeParser->setServerSpecificationDelimiter('#');
        $this->userAccessAttributeParser->setServerIdsSeparator('|');

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("anoth | myPiwik | whatever");
        $this->assertTrue($hasSuperUserAccess);

        $hasSuperUserAccess = $this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute("a # myPiwik # c");
        $this->assertTrue($hasSuperUserAccess);
    }

    /**
     * @dataProvider getUrlsWhoseHostIsNotATrustedHost
     */
    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsFalse_IfHostIsNotATrustedHost($trustedHosts, $thisUrl, $instanceId)
    {
        $this->setTrustedHosts($trustedHosts);
        $this->setThisPiwikUrl($thisUrl);
        $this->userAccessAttributeParser->setServerIdsSeparator('|');

        $this->assertFalse($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute($instanceId));
    }

    /**
     * @dataProvider getUrlsWhoseHostIsNotATrustedHost
     */
    public function test_getSiteIdsFromAccessAttribute_ReturnsNoSites_IfHostIsNotATrustedHost($trustedHosts, $thisUrl, $instanceId)
    {
        $this->setTrustedHosts($trustedHosts);
        $this->setThisPiwikUrl($thisUrl);
        $this->userAccessAttributeParser->setServerIdsSeparator('|');

        $this->assertEquals(array(), $this->userAccessAttributeParser->getSiteIdsFromAccessAttribute($instanceId . '|1,2,3'));
    }

    public function getUrlsWhoseHostIsNotATrustedHost()
    {
        return array(
            'different host' => array(array('whatever.com'), 'https://staging.whatever.com', 'staging.whatever.com'),
            'no trusted hosts' => array(array(), 'https://whatever.com', 'whatever.com'),
            'unrelated trusted host' => array(array('another.com'), 'https://whatever.com', 'whatever.com'),
            'different port' => array(array('whatever.com'), 'http://whatever.com:9999', 'whatever.com:9999'),
            'different port than the trusted host' => array(array('whatever.com:8080'), 'http://whatever.com:9999', 'whatever.com:9999'),
        );
    }

    public function test_getSiteIdsFromAccessAttribute_LogsIgnoredUrlInstanceIdsOnce_IfHostIsNotATrustedHost()
    {
        $this->setTrustedHosts(array('whatever.com'));
        $this->setThisPiwikUrl('https://staging.whatever.com');

        $logger = $this->getMockBuilder(LoggerInterface::class)->getMock();
        $logger->expects($this->once())->method('warning');

        $parser = new UserAccessAttributeParser($logger);
        $parser->setServerIdsSeparator('|');

        $this->assertEquals(array(), $parser->getSiteIdsFromAccessAttribute('staging.whatever.com|1;another.com|2'));
        $this->assertEquals(array(), $parser->getSiteIdsFromAccessAttribute('staging.whatever.com|3'));
    }

    public function test_getSiteIdsFromAccessAttribute_LogsInvalidUrl_IfThisInstanceUrlIsInvalid()
    {
        $this->setThisPiwikUrl('http://:80');

        $logger = $this->getMockBuilder(LoggerInterface::class)->getMock();
        $logger->expects($this->once())->method('warning')->with($this->stringContains('Invalid Piwik URL'));

        $parser = new UserAccessAttributeParser($logger);
        $parser->setServerIdsSeparator('|');

        $this->assertEquals(array(), $parser->getSiteIdsFromAccessAttribute('whatever.com|1'));
    }

    /**
     * @dataProvider getTrustedHostVariationsToTest
     */
    public function test_getSuperUserAccessFromSuperUserAttribute_ReturnsTrue_IfHostIsATrustedHost($trustedHost, $thisUrl, $instanceId)
    {
        $this->setTrustedHosts(array('another.com', $trustedHost));
        $this->setThisPiwikUrl($thisUrl);
        $this->userAccessAttributeParser->setServerIdsSeparator('|');

        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute($instanceId));
    }

    public function getTrustedHostVariationsToTest()
    {
        return array(
            'same host' => array('staging.whatever.com', 'https://staging.whatever.com', 'staging.whatever.com'),
            'trusted host with port' => array('whatever.com:8080', 'http://whatever.com:8080/matomo', 'whatever.com:8080/matomo'),
            'different case and trailing dot' => array('WhatEver.com.', 'https://whatever.com', 'whatever.com'),
            'ipv6 host with port' => array('[::1]:8080', 'http://[::1]:8080', '[::1]:8080'),
            'default port' => array('whatever.com', 'https://whatever.com:443', 'whatever.com:443'),
        );
    }

    public function test_getSuperUserAccessFromSuperUserAttribute_IgnoresTrustedHosts_IfInstanceNameIsSet()
    {
        $this->setTrustedHosts(array());
        $this->setThisPiwikUrl('https://staging.whatever.com');
        $this->userAccessAttributeParser->setThisPiwikInstanceName('myPiwik');

        $this->assertTrue($this->userAccessAttributeParser->getSuperUserAccessFromSuperUserAttribute('myPiwik'));
    }

    private function setSitesManagerApiMock()
    {
        $mock = $this->getMockBuilder('stdClass')
                     ->addMethods(array('getSitesIdWithAtLeastViewAccess', 'getAllSitesId'))
                     ->getMock();
        $mock->expects($this->any())->method('getSitesIdWithAtLeastViewAccess')->willReturn(array(1,2,3,4,5,6));
        $mock->expects($this->any())->method('getAllSitesId')->willReturn(array(1,2,3,4,5,6));
        SitesManagerAPI::setSingletonInstance($mock);
    }

    private function setThisPiwikUrl($thisUrl)
    {
        $mock = $this->getMockBuilder('stdClass')
                     ->addMethods(array('getValue'))
                     ->getMock();
        $mock->expects($this->any())->method('getValue')->willReturnCallback(function ($key) use ($thisUrl) {
            if ($key == SettingsPiwik::OPTION_PIWIK_URL) {
                return $thisUrl;
            } else {
                return "...";
            }
        });

        Option::setSingletonInstance($mock);
    }

    private function setTrustedHosts($trustedHosts)
    {
        $general = Config::getInstance()->General;
        $general['trusted_hosts'] = $trustedHosts;
        Config::getInstance()->General = $general;
    }
}
