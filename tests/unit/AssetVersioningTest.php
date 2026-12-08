<?php
namespace Tests\unit;
/**
 * Copyright 2026 OpenStack Foundation
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 * http://www.apache.org/licenses/LICENSE-2.0
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 **/

use App\libs\Utils\Html\HtmlBuilder;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use PHPUnit\Framework\TestCase;

/**
 * Regression: nginx serves /assets/ with a one-year immutable Cache-Control and
 * the bundles keep the same file name across releases, so a browser that had
 * loaded the login page before a release kept running the previous login.js.
 * After the MFA release that bundle had no screen for the 2FA step and the page
 * rendered empty. script_to()/style_to() must emit a URL that changes with the
 * release.
 */
final class AssetVersioningTest extends TestCase
{
    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->publicDir = sys_get_temp_dir() . '/idp-public-' . uniqid('', true);
        mkdir($this->publicDir . '/assets/css', 0777, true);

        // An un-booted Application with the two services the helpers resolve is
        // enough; booting the whole app would need a database.
        $app = new Application(dirname(__DIR__, 2));
        $app->usePublicPath($this->publicDir);
        $app->instance('request', Request::create('https://idp.test/auth/login'));
        $app->singleton('url', fn ($app) => new UrlGenerator(new RouteCollection(), $app['request']));
        $app->singleton('html_utils', fn ($app) => new HtmlBuilder($app['url']));
    }

    protected function tearDown(): void
    {
        foreach (['/.versions', '/assets/login.js', '/assets/css/login.css'] as $file) {
            @unlink($this->publicDir . $file);
        }
        @rmdir($this->publicDir . '/assets/css');
        @rmdir($this->publicDir . '/assets');
        @rmdir($this->publicDir);
        Container::setInstance(null);
        parent::tearDown();
    }

    /**
     * Same shape the image build writes to public/.versions.
     */
    private function writeVersionsFile(string $sha): void
    {
        file_put_contents($this->publicDir . '/.versions', implode("\n", [
            'APP_GIT_REPO: https://github.com/OpenStackweb/openstackid.git',
            'APP_GIT_REF: v5.0.0',
            'APP_GIT_SHA: ' . $sha,
            'APP_GIT_CACHE_INVALIDATOR: 52-1',
            '',
        ]));
    }

    private function attribute(string $name, $html): string
    {
        $this->assertSame(
            1,
            preg_match('/\s' . $name . '="([^"]*)"/', (string) $html, $matches),
            "no $name attribute in: $html"
        );
        return html_entity_decode($matches[1]);
    }

    public function testAssetUrlsCarryTheReleaseShaEvenWithoutTheAssetFile(): void
    {
        // The k8s php container holds public/.versions but not the webpack
        // output (only the nginx image has it), so no asset file is created here.
        $this->writeVersionsFile('69ed19697a0d3e499e694d91238f6f1f2a1510dc');

        $this->assertStringEndsWith(
            '/assets/login.js?v=69ed19697a0d',
            $this->attribute('src', script_to('assets/login.js'))
        );
        $this->assertStringEndsWith(
            '/assets/css/login.css?v=69ed19697a0d',
            $this->attribute('href', style_to('assets/css/login.css'))
        );
    }

    public function testANewReleaseChangesTheAssetUrl(): void
    {
        $this->writeVersionsFile('69ed19697a0d3e499e694d91238f6f1f2a1510dc');
        $before = $this->attribute('src', script_to('assets/login.js'));

        $this->writeVersionsFile('9a6ef1004c1d2b7e8f3a5d6c7b8a9e0f1a2b3c4d');
        $after = $this->attribute('src', script_to('assets/login.js'));

        $this->assertStringEndsWith('/assets/login.js?v=9a6ef1004c1d', $after);
        $this->assertNotSame($before, $after);
    }

    public function testWithoutAReleaseFileTheAssetMtimeIsTheVersion(): void
    {
        // Deployments that build the assets next to the code (dev host, local)
        // write no .versions file.
        $asset = $this->publicDir . '/assets/login.js';
        touch($asset, 1765207901);

        $this->assertStringEndsWith(
            '/assets/login.js?v=1765207901',
            $this->attribute('src', script_to('assets/login.js'))
        );

        // a rebuild changes the URL
        touch($asset, 1765294301);
        clearstatcache();

        $this->assertStringEndsWith(
            '/assets/login.js?v=1765294301',
            $this->attribute('src', script_to('assets/login.js'))
        );
    }

    public function testAnUnknownShaIsNotUsedAsVersion(): void
    {
        // Dockerfile default when CI passes no APP_GIT_SHA.
        $this->writeVersionsFile('unknown');

        $this->assertStringEndsWith(
            '/assets/login.js',
            $this->attribute('src', script_to('assets/login.js'))
        );
    }

    public function testTheVersionIsAppendedToAnExistingQueryString(): void
    {
        $this->writeVersionsFile('69ed19697a0d3e499e694d91238f6f1f2a1510dc');

        $this->assertStringEndsWith(
            '/assets/login.js?lang=en&v=69ed19697a0d',
            $this->attribute('src', script_to('assets/login.js?lang=en'))
        );
    }
}
