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

namespace App\Command;

use App\Dao\AdminUserDao;
use App\Notify\Sms\Mobile;
use Hyperf\Command\Annotation\Command;
use Hyperf\Command\Command as HyperfCommand;
use Symfony\Component\Console\Input\InputOption;

/**
 * 设置管理员手机号，登录短信验证码发到这里。平台启用短信后，没有手机号的管理员登不上；
 * 唯一的超级管理员没设置手机号、换了手机时用这个命令兜底。
 */
#[Command]
class SetAdminMobileCommand extends HyperfCommand
{
    public function __construct(private readonly AdminUserDao $adminUserDao)
    {
        parent::__construct('admin:set-mobile');
    }

    public function configure(): void
    {
        $this->setDescription('设置管理员手机号（登录短信验证码发到这里）')
            ->addOption('username', null, InputOption::VALUE_REQUIRED, '登录用户名')
            ->addOption('mobile', null, InputOption::VALUE_REQUIRED, '11 位手机号');

        parent::configure();
    }

    public function handle(): int
    {
        $admin = $this->adminUserDao->findByUsername(trim((string) $this->input->getOption('username')));
        if ($admin === null) {
            $this->error('管理员不存在');

            return self::FAILURE;
        }
        $mobile = Mobile::normalize($this->input->getOption('mobile'));
        if ($mobile === null) {
            $this->error('手机号必须是 11 位大陆手机号');

            return self::FAILURE;
        }
        $this->adminUserDao->update($admin->id, ['mobile' => $mobile]);
        $this->info("已设置 {$admin->username} 的手机号：" . Mobile::mask($mobile));

        return self::SUCCESS;
    }
}
