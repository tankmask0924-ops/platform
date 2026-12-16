<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace HyperfTest\Cases\Admin;

use App\Model\SystemSetting;
use App\Service\Setting\SiteSettingService;
use HyperfTest\HttpTestCase;

use function Hyperf\Support\make;

/**
 * 系统名称：后台修改，两个后台不登录也能读。
 *
 * @internal
 * @coversNothing
 */
class SiteSettingControllerTest extends HttpTestCase
{
    use CreatesAdmins;

    private const PASSWORD = 'correct-password';

    private ?array $original = null;

    protected function setUp(): void
    {
        parent::setUp();
        $row = SystemSetting::query()->where('key', SiteSettingService::KEY)->first();
        $this->original = $row?->getAttributes();
    }

    protected function tearDown(): void
    {
        SystemSetting::query()->where('key', SiteSettingService::KEY)->delete();
        if ($this->original !== null) {
            SystemSetting::query()->insert($this->original);
        }
        make(SiteSettingService::class)->flush();
        $this->cleanUpAdmins();

        parent::tearDown();
    }

    public function testSaveShowAndClear()
    {
        $token = $this->loginAs($this->createAdminWithPermissions(['setting.view', 'setting.manage']));

        $saved = $this->body($this->jsonRequest('PUT', '/admin/site-settings', $token, ['site_name' => '  某某  开放平台 ']));
        $this->assertSame(['site_name' => '某某 开放平台'], $saved);
        $this->assertSame('某某 开放平台', $this->body($this->jsonRequest('GET', '/admin/site', null))['site_name']);
        $this->assertSame('某某 开放平台', $this->body($this->jsonRequest('GET', '/merchant/site', null))['site_name']);
        $this->assertSame('某某 开放平台', $this->body($this->jsonRequest('GET', '/admin/site-settings', $token))['site_name']);

        $tooLong = $this->jsonRequest('PUT', '/admin/site-settings', $token, ['site_name' => str_repeat('长', 31)]);
        $this->assertSame(422, $tooLong->getStatusCode());

        $this->assertSame(['site_name' => ''], $this->body($this->jsonRequest('PUT', '/admin/site-settings', $token, ['site_name' => ''])));
        $this->assertNull(SystemSetting::query()->where('key', SiteSettingService::KEY)->first());
        $this->assertSame('', $this->body($this->jsonRequest('GET', '/admin/site', null))['site_name']);
    }

    public function testChangingNeedsManagePermission()
    {
        $token = $this->loginAs($this->createAdminWithPermissions(['setting.view']));

        $this->assertSame(200, $this->jsonRequest('GET', '/admin/site-settings', $token)->getStatusCode());
        $this->assertSame(403, $this->jsonRequest('PUT', '/admin/site-settings', $token, ['site_name' => 'x'])->getStatusCode());
    }
}
