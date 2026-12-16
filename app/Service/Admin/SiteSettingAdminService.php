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

namespace App\Service\Admin;

use App\Dao\AdminOperationLogDao;
use App\Dao\SystemSettingDao;
use App\Model\AdminUser;
use App\Service\AbstractService;
use App\Service\Setting\SiteSettingService;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;

/**
 * 系统设置 - 系统名称：最多 30 个字，留空表示用打包时的默认名称（管理后台「系统管理后台」、商户后台「商户管理后台」）。
 * 存 system_settings 的 site_name，保存记操作日志。
 */
class SiteSettingAdminService extends AbstractService
{
    private const MODULE = 'system';

    #[Inject]
    protected SiteSettingService $siteSettingService;

    #[Inject]
    protected SystemSettingDao $systemSettingDao;

    #[Inject]
    protected AdminOperationLogDao $operationLogDao;

    /**
     * @return array{site_name: string}
     */
    public function show(): array
    {
        return ['site_name' => $this->siteSettingService->name()];
    }

    /**
     * @return array{site_name: string}
     */
    public function update(AdminUser $operator, mixed $name, ?string $ip): array
    {
        $name = is_string($name) ? trim(preg_replace('/\s+/u', ' ', $name) ?? '') : '';
        if (mb_strlen($name) > SiteSettingService::MAX_LENGTH) {
            throw new HttpException(422, '系统名称最多 ' . SiteSettingService::MAX_LENGTH . ' 个字');
        }
        $before = $this->siteSettingService->name();
        if ($before === $name) {
            return ['site_name' => $name];
        }

        Db::transaction(function () use ($operator, $name, $before, $ip) {
            $row = $this->systemSettingDao->findByKey(SiteSettingService::KEY);
            if ($name === '') {
                $row?->delete();
            } else {
                $attrs = ['value' => json_encode($name, JSON_UNESCAPED_UNICODE), 'description' => '系统名称', 'updated_by' => $operator->id];
                $row ? $row->fill($attrs)->save() : $this->systemSettingDao->create(['key' => SiteSettingService::KEY] + $attrs);
            }
            $this->operationLogDao->record($operator->id, self::MODULE, 'update_site_name', 'system_setting', null, ['site_name' => $before], ['site_name' => $name], $ip);
        });
        $this->siteSettingService->flush();

        return ['site_name' => $name];
    }
}
