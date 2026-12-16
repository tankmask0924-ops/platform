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

namespace HyperfTest;

use Hyperf\DbConnection\Db;
use PHPUnit\Event\TestRunner\Finished;
use PHPUnit\Event\TestRunner\FinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * 登录、改密码这些接口会顺带写登录日志（security_logs），几乎每个登录的用例都会写，各用例不逐个清理。
 * 测试库和开发库是同一个，跑完全部用例后统一删掉：账号已经不存在（用例删掉了）的日志，
 * 和这次运行期间写的、账号不存在（unknown_user）的登录失败日志。
 */
final class SecurityLogCleanupExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $startedAt = date('Y-m-d H:i:s');
        $facade->registerSubscriber(new class($startedAt) implements FinishedSubscriber {
            public function __construct(private readonly string $startedAt)
            {
            }

            public function notify(Finished $event): void
            {
                $startedAt = $this->startedAt;
                Db::table('security_logs')
                    ->where(static fn ($q) => $q
                        ->where(static fn ($m) => $m->where('portal', 'merchant')->whereNotNull('merchant_id')->whereNotIn('merchant_id', Db::table('merchants')->select('id')))
                        ->orWhere(static fn ($a) => $a->where('portal', 'admin')->whereNotNull('user_id')->whereNotIn('user_id', Db::table('admin_users')->select('id')))
                        ->orWhere(static fn ($u) => $u->whereNull('user_id')->where('created_at', '>=', $startedAt)))
                    ->delete();
            }
        });
    }
}
