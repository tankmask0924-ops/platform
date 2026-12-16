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

namespace App\Service\Setting;

use App\Dao\SystemSettingDao;
use App\Service\AbstractService;
use Hyperf\Cache\Annotation\Cacheable;
use Hyperf\Cache\Annotation\CacheEvict;
use Hyperf\Di\Annotation\Inject;

/**
 * 系统名称（后台「系统设置 - 系统参数」顶部的基本设置里改，见 SiteSettingAdminService）。
 * 两个后台的左上角、登录页、浏览器标题都用它；两个后台每次打开都要读，缓存 5 分钟，保存时清掉。
 */
class SiteSettingService extends AbstractService
{
    public const KEY = 'site_name';

    public const MAX_LENGTH = 30;

    #[Inject]
    protected SystemSettingDao $systemSettingDao;

    /**
     * 没设置过返回空字符串，前端用打包时的默认名称。
     */
    #[Cacheable(prefix: 'site_setting', value: 'name', ttl: 300)]
    public function name(): string
    {
        $name = $this->systemSettingDao->getValue(self::KEY);

        return is_string($name) ? $name : '';
    }

    #[CacheEvict(prefix: 'site_setting', value: 'name')]
    public function flush(): void
    {
    }
}
