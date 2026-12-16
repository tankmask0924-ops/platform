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

use App\Dao\AdminPermissionDao;
use App\Dao\AdminRoleDao;
use App\Dao\AdminRolePermissionDao;
use App\Dao\AdminUserDao;
use App\Model\AdminPermission;
use App\Model\AdminRole;
use App\Model\AdminUser;
use App\Service\AbstractService;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use InvalidArgumentException;

/**
 * 管理后台账号的「首次开通」引导逻辑（requirements.md 8.3），由 App\Command\CreateAdminCommand
 * 这个一次性 CLI 命令调用——管理员账号不是自助注册的（见 App\Service\Admin\AuthService
 * 类注释），生产环境需要先有这样一条种子数据，这个 Service 就是那条种子数据的落地方式。
 *
 * 设计成可安全重复执行（操作员可能会再跑一次去建第二个管理员账号，或者在给一个新接口
 * 加上 #[RequiresPermission] 之后重新授权）：角色、权限、角色-权限授权关系都是
 * find-or-create / 先查后插，不会在重复执行时报错或产生重复数据；只有 AdminUser 本身
 * 按 username 唯一，重复用户名会被拒绝而不是覆盖或再插一条。
 */
class AdminBootstrapService extends AbstractService
{
    public const SUPER_ADMIN_ROLE_NAME = 'super_admin';

    /**
     * 当前生产代码里真实会被 App\Middleware\AdminPermissionMiddleware 检查到的
     * 权限编码全集——即所有实际挂了 #[App\Annotation\RequiresPermission(...)] 的
     * Controller 方法对应的编码。截至本任务，App\Controller\Admin\MerchantController
     * 挂了 #[RequiresPermission('merchant.view')]（列表 + 详情 + 资金流水）、
     * #[RequiresPermission('merchant.review')]（入驻审核通过/驳回）和
     * #[RequiresPermission('merchant.balance_adjust')]（手动调账，requirements.md
     * 4.3，独立权限编码——财务改余额是有实际资金影响的动作，不跟"查看"共用一档），
     * App\Controller\Admin\SupplierController 挂了 #[RequiresPermission('supplier.view')]
     * （列表 + 详情）和 #[RequiresPermission('supplier.manage')]（新建/修改/启停），
     * App\Controller\Admin\ProductMappingController 挂了
     * #[RequiresPermission('product_mapping.view')]（列表）和
     * #[RequiresPermission('product_mapping.manage')]（新建 + 改价/优先级/状态/
     * 详情更新），App\Controller\Admin\RechargeRequestController 挂了
     * #[RequiresPermission('recharge.view')]（充值申请列表）和
     * #[RequiresPermission('recharge.manage')]（充值申请审核通过/驳回），
     * requirements.md 8.3 列的其它管理后台模块都还没有对应的 Controller/Service，
     * 为它们现在就编一个权限编码是没有意义的占位（没有任何中间件会去检查它，
     * 加了也白加）。
     *
     * **重要（容易忘的操作陷阱）**：以后每在某个 Controller 方法上新增一个
     * `#[RequiresPermission('some.new.code')]`，必须同步把 'some.new.code' 加进下面
     * 这个数组，并重新跑一次 `admin:create`（或者手动把新权限授权给已有角色）。否则
     * 'some.new.code' 永远不会出现在 admin_permissions 表里，
     * AdminRolePermissionDao::roleHasPermission() 对它的查询永远查不到匹配行，
     * AdminPermissionMiddleware 会把这当成「没有权限」直接 403 拒绝——包括这里创建的
     * super_admin 角色在内的所有角色都会被拒绝，即使 super_admin 在直觉上「应该」
     * 无所不能。这个失败是「closed（拒绝）」而不是报错，很容易被误判成别的 bug。
     *
     * @var array<int, array{code: string, module: string, name: string, type: string}>
     */
    public const KNOWN_PERMISSIONS = [
        ['code' => 'merchant.view', 'module' => 'merchant', 'name' => '商户列表查看', 'type' => 'action'],
        ['code' => 'merchant.review', 'module' => 'merchant', 'name' => '商户入驻审核', 'type' => 'action'],
        ['code' => 'merchant.balance_adjust', 'module' => 'merchant', 'name' => '商户余额手动调账', 'type' => 'action'],
        ['code' => 'merchant.manage', 'module' => 'merchant', 'name' => '商户启用禁用/等级/限流/重置密码/删除', 'type' => 'action'],
        ['code' => 'merchant.credit', 'module' => 'merchant', 'name' => '商户授信额度', 'type' => 'action'],
        ['code' => 'funding.config', 'module' => 'funding', 'name' => '收款配置（收款账户、支付宝转账账户、分配商户）', 'type' => 'action'],
        ['code' => 'subscription.view', 'module' => 'subscription', 'name' => '业务线开通申请查看', 'type' => 'action'],
        ['code' => 'subscription.review', 'module' => 'subscription', 'name' => '业务线开通审核', 'type' => 'action'],
        ['code' => 'supplier.view', 'module' => 'supplier', 'name' => '供应商配置查看', 'type' => 'action'],
        ['code' => 'supplier.manage', 'module' => 'supplier', 'name' => '供应商配置管理', 'type' => 'action'],
        ['code' => 'product_mapping.view', 'module' => 'product_mapping', 'name' => '商品映射查看', 'type' => 'action'],
        ['code' => 'product_mapping.manage', 'module' => 'product_mapping', 'name' => '商品映射管理', 'type' => 'action'],
        ['code' => 'recharge.view', 'module' => 'recharge', 'name' => '充值申请查看', 'type' => 'action'],
        ['code' => 'recharge.manage', 'module' => 'recharge', 'name' => '充值申请审核', 'type' => 'action'],
        ['code' => 'merchant_level.view', 'module' => 'merchant_level', 'name' => '商户等级查看', 'type' => 'action'],
        ['code' => 'merchant_level.manage', 'module' => 'merchant_level', 'name' => '商户等级管理', 'type' => 'action'],
        ['code' => 'product.view', 'module' => 'product', 'name' => '本地商品查看', 'type' => 'action'],
        ['code' => 'product.manage', 'module' => 'product', 'name' => '本地商品管理', 'type' => 'action'],
        ['code' => 'order.view', 'module' => 'order', 'name' => '订单查看', 'type' => 'action'],
        ['code' => 'order.manage', 'module' => 'order', 'name' => '订单手动查询供应商/重推回调', 'type' => 'action'],
        ['code' => 'order.resolve', 'module' => 'order', 'name' => '异常单人工处理', 'type' => 'action'],
        ['code' => 'aftersale.view', 'module' => 'aftersale', 'name' => '售后争议查看', 'type' => 'action'],
        ['code' => 'aftersale.handle', 'module' => 'aftersale', 'name' => '售后争议处理（驳回/确认未到账退款）', 'type' => 'action'],
        ['code' => 'rebate.view', 'module' => 'rebate', 'name' => '商户返佣明细查看', 'type' => 'action'],
        ['code' => 'admin_user.view', 'module' => 'system', 'name' => '管理员账号查看', 'type' => 'action'],
        ['code' => 'admin_user.manage', 'module' => 'system', 'name' => '管理员账号管理', 'type' => 'action'],
        ['code' => 'role.view', 'module' => 'system', 'name' => '角色权限查看', 'type' => 'action'],
        ['code' => 'role.manage', 'module' => 'system', 'name' => '角色权限管理', 'type' => 'action'],
        ['code' => 'setting.view', 'module' => 'system', 'name' => '系统参数查看', 'type' => 'action'],
        ['code' => 'setting.manage', 'module' => 'system', 'name' => '系统参数修改', 'type' => 'action'],
        ['code' => 'operation_log.view', 'module' => 'system', 'name' => '操作日志查看', 'type' => 'action'],
        ['code' => 'security_log.view', 'module' => 'system', 'name' => '登录日志查看', 'type' => 'action'],
        ['code' => 'alert.view', 'module' => 'alert', 'name' => '告警查看', 'type' => 'action'],
        ['code' => 'alert.handle', 'module' => 'alert', 'name' => '告警标记处理/忽略', 'type' => 'action'],
        ['code' => 'reconciliation.view', 'module' => 'reconciliation', 'name' => '对账差异查看', 'type' => 'action'],
        ['code' => 'reconciliation.handle', 'module' => 'reconciliation', 'name' => '对账差异标记处理/重跑批次', 'type' => 'action'],
        ['code' => 'report.view', 'module' => 'report', 'name' => '财务报表查看', 'type' => 'action'],
        ['code' => 'pricing.view', 'module' => 'pricing', 'name' => '加价规则查看/价格预览', 'type' => 'action'],
        ['code' => 'pricing.manage', 'module' => 'pricing', 'name' => '加价规则设置', 'type' => 'action'],
    ];

    /**
     * 预置角色（requirements.md 2.1「预置超级管理员、运营、财务、客服」）的初始权限，
     * 只在角色不存在时按这里建一次，之后在后台怎么改都不会被覆盖。
     *
     * @var array<string, array{remark: string, permissions: list<string>}>
     */
    public const PRESET_ROLES = [
        '运营' => [
            'remark' => '商户入驻与等级、商品、映射、订单跟进',
            'permissions' => [
                'merchant.view', 'merchant.review', 'merchant.manage', 'subscription.view', 'subscription.review',
                'merchant_level.view', 'merchant_level.manage',
                'product.view', 'product.manage', 'product_mapping.view', 'product_mapping.manage', 'supplier.view',
                'order.view', 'order.manage', 'aftersale.view',
                'alert.view', 'alert.handle',
                // 电影票、快递的加价规则跟商品定价是同一件事，归运营
                'pricing.view', 'pricing.manage',
                // 运营能看对账差异（多半是供应商侧的问题，要他们去跟供应商对），
                // 但标记处理和重跑归财务
                'reconciliation.view',
            ],
        ],
        '财务' => [
            'remark' => '充值审核、调账、资金核对',
            'permissions' => [
                'merchant.view', 'merchant.balance_adjust', 'merchant.credit', 'recharge.view', 'recharge.manage', 'order.view', 'aftersale.view', 'rebate.view',
                // 收款账户归财务管
                'funding.config',
                // 供应商余额不足、商户欠款超线这类告警是财务要盯的，但处理与否由运营决定
                'alert.view',
                // 对账是财务的活（requirements.md 8.3 跟财务报表放在一起），
                // 查差异、标记处理、重跑批次都给财务
                'reconciliation.view', 'reconciliation.handle',
                // 财务报表把全平台的成本价和毛利摊开，只给财务，不给运营和客服
                'report.view',
                // 加价规则决定毛利，财务要能看（改由运营负责）
                'pricing.view',
            ],
        ],
        '客服' => [
            'remark' => '订单查询、异常单与售后争议处理',
            'permissions' => [
                'merchant.view', 'recharge.view', 'order.view', 'order.manage', 'order.resolve', 'aftersale.view', 'aftersale.handle',
            ],
        ],
    ];

    /**
     * 密码最低长度，跟 App\Service\Merchant\AuthService::MIN_PASSWORD_LENGTH 保持一致
     * （同一套「8 位以上，不做复杂度校验」的判断，两个后台的密码强度要求没有理由不一样）。
     */
    private const MIN_PASSWORD_LENGTH = 8;

    #[Inject]
    protected AdminUserDao $adminUserDao;

    #[Inject]
    protected AdminRoleDao $adminRoleDao;

    #[Inject]
    protected AdminPermissionDao $adminPermissionDao;

    #[Inject]
    protected AdminRolePermissionDao $adminRolePermissionDao;

    /**
     * 创建一个拥有当前已知全部权限的超级管理员账号，find-or-create 角色/权限/授权关系，
     * 只有最终的 AdminUser 行是本次调用真正新建的东西。
     */
    public function createSuperAdmin(string $username, string $password, ?string $realName = null): AdminUser
    {
        $username = trim($username);
        $realName = $this->resolveRealName($realName, $username);

        $this->validate($username, $password);

        return Db::transaction(function () use ($username, $password, $realName) {
            $role = $this->ensureSuperAdminRole();
            $this->ensureRoleHasKnownPermissions($role);
            $this->ensurePresetRoles();

            return $this->adminUserDao->create([
                'username' => $username,
                'password' => password_hash($password, PASSWORD_BCRYPT),
                'real_name' => $realName,
                'role_id' => $role->id,
                'status' => 'active',
            ]);
        });
    }

    /**
     * 把 KNOWN_PERMISSIONS 里的权限补齐到超级管理员角色上（缺的权限行一并建出来）。
     * 新增权限编码后，已有的超级管理员账号不会自动拿到——createSuperAdmin() 只在
     * 新建账号时顺带补一次——部署后执行 `admin:sync-permissions` 调这里。幂等。
     * 还没有超级管理员角色（从没执行过 admin:create）时什么都不建，返回 null。
     *
     * @return null|int 这次新授予的权限数
     */
    public function syncSuperAdminPermissions(): ?int
    {
        $role = $this->findSuperAdminRole();
        if ($role === null) {
            return null;
        }

        return Db::transaction(function () use ($role) {
            $this->ensurePresetRoles();

            return $this->ensureRoleHasKnownPermissions($role);
        });
    }

    public function ensurePermission(string $code): AdminPermission
    {
        $permission = $this->adminPermissionDao->findByCode($code);
        if ($permission) {
            return $permission;
        }
        foreach (self::KNOWN_PERMISSIONS as $definition) {
            if ($definition['code'] === $code) {
                return $this->adminPermissionDao->create($definition);
            }
        }

        throw new InvalidArgumentException("未知的权限编码：{$code}");
    }

    private function validate(string $username, string $password): void
    {
        if ($username === '') {
            throw new InvalidArgumentException('username 不能为空');
        }

        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new InvalidArgumentException('密码长度至少 ' . self::MIN_PASSWORD_LENGTH . ' 位');
        }

        if ($this->adminUserDao->findByUsername($username)) {
            throw new InvalidArgumentException("用户名「{$username}」已存在");
        }
    }

    private function resolveRealName(?string $realName, string $username): string
    {
        $realName = $realName !== null ? trim($realName) : '';

        return $realName !== '' ? $realName : $username;
    }

    private function findSuperAdminRole(): ?AdminRole
    {
        return $this->adminRoleDao->newQuery()->where('name', self::SUPER_ADMIN_ROLE_NAME)->first();
    }

    private function ensureSuperAdminRole(): AdminRole
    {
        $role = $this->findSuperAdminRole();
        if ($role) {
            return $role;
        }

        return $this->adminRoleDao->create([
            'name' => self::SUPER_ADMIN_ROLE_NAME,
            'is_system' => true,
            'remark' => '超级管理员，拥有系统当前已知的全部权限（见 AdminBootstrapService::KNOWN_PERMISSIONS）',
        ]);
    }

    private function ensurePresetRoles(): void
    {
        foreach (self::PRESET_ROLES as $name => $preset) {
            if ($this->adminRoleDao->newQuery()->where('name', $name)->exists()) {
                continue;
            }
            $role = $this->adminRoleDao->create(['name' => $name, 'is_system' => true, 'remark' => $preset['remark']]);
            foreach ($preset['permissions'] as $code) {
                $this->adminRolePermissionDao->create([
                    'role_id' => $role->id,
                    'permission_id' => $this->ensurePermission($code)->id,
                ]);
            }
        }
    }

    /**
     * @return int 新授予的权限数
     */
    private function ensureRoleHasKnownPermissions(AdminRole $role): int
    {
        $granted = 0;
        foreach (self::KNOWN_PERMISSIONS as $definition) {
            $permission = $this->ensurePermission($definition['code']);

            // 先查后插而不是直接 create() 再 catch 唯一约束冲突：这个方法只会被
            // admin:create / admin:sync-permissions 这两个单进程、串行执行的 CLI 命令调用，不存在并发写入
            // 同一个 (role_id, permission_id) 的场景，先查后插足够幂等，也比 try/catch
            // 唯一约束异常更直白。
            $alreadyGranted = $this->adminRolePermissionDao->newQuery()
                ->where('role_id', $role->id)
                ->where('permission_id', $permission->id)
                ->exists();

            if (! $alreadyGranted) {
                $this->adminRolePermissionDao->create([
                    'role_id' => $role->id,
                    'permission_id' => $permission->id,
                ]);
                ++$granted;
            }
        }

        return $granted;
    }
}
