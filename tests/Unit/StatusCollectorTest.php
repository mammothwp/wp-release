<?php

declare(strict_types=1);

namespace MammothWP\WPRelease\Tests\Unit;

use MammothWP\WPRelease\Config\Config;
use MammothWP\WPRelease\Deploy\WporgStatusFetcher;
use MammothWP\WPRelease\Http\HttpResponse;
use MammothWP\WPRelease\Status\StatusCollector;
use MammothWP\WPRelease\Tests\Support\FakeHttp;
use PHPUnit\Framework\TestCase;

final class StatusCollectorTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/mmwp-fixture-plugin';

    /**
     * Verifies: reports published state.
     * @return void
     */
    public function testReportsPublishedState(): void
    {
        $http = new FakeHttp([
            'GET https://plugins.svn.wordpress.org/mmwp-fixture-plugin/' => new HttpResponse(200),
            'GET https://plugins.svn.wordpress.org/mmwp-fixture-plugin/tags/' => new HttpResponse(200, '<li><a href="1.2.0/">1.2.0/</a></li>'),
        ]);
        $status = (new StatusCollector(new WporgStatusFetcher($http)))
            ->collect(new Config(self::FIXTURE, 'mmwp-fixture-plugin'));
        self::assertSame('1.2.0', $status['header_version']);
        self::assertSame('1.2.0', $status['readme_stable_tag']);
        self::assertSame('yes', $status['on_wordpress_org']);
        self::assertSame('nothing (already released)', $status['deploy_wporg_would']);
        self::assertArrayNotHasKey('on_github', $status);
        self::assertArrayNotHasKey('release_github_would', $status);
    }

    /**
     * Verifies: unreachable services report unknown.
     * @return void
     */
    public function testUnreachableServicesReportUnknown(): void
    {
        $http = new FakeHttp([
            'GET https://plugins.svn.wordpress.org/mmwp-fixture-plugin/' => new HttpResponse(0),
        ]);
        $status = (new StatusCollector(new WporgStatusFetcher($http)))
            ->collect(new Config(self::FIXTURE, 'mmwp-fixture-plugin'));
        self::assertSame('unknown', $status['on_wordpress_org']);
    }
}
