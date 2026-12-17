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

namespace App\Dao;

use App\Model\Merchant;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Model\Collection;
use Hyperf\DbConnection\Db;

class MerchantDao extends AbstractDao
{
    protected string $model = Merchant::class;

    public function find(int $id): ?Merchant
    {
        return Merchant::findFromCache($id);
    }

    /**
     * 按一批 id 取商户，走 model-cache（缓存里没有的才回源查库并写回缓存）。列表页给每行补商户手机号/邮箱
     * 这类场景统一用它，不要各自 `newQuery()->whereIn()` 绕过缓存。空数组直接返回空集合。
     *
     * 已删除（软删除）的商户 model-cache 查不到，再直接查一次库补上：订单、流水、返佣这些历史记录还要显示它，
     * 是否已删除看 deleted_at。
     *
     * @param array<int|string> $ids
     * @return Collection<int, Merchant> 按商户 id 作键
     */
    public function findMany(array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $found = Merchant::findManyFromCache($ids)->keyBy('id');
        $missing = array_values(array_diff($ids, $found->keys()->all()));
        if ($missing !== []) {
            foreach (Merchant::onlyTrashed()->whereIn('id', $missing)->get() as $merchant) {
                $found->put($merchant->id, $merchant);
            }
        }

        return $found;
    }

    /**
     * 同 findMany()，名字写明会带上已删除的商户（登录日志这类显示历史的地方用）。
     *
     * @param array<int|string> $ids
     * @return Collection<int, Merchant>
     */
    public function findManyWithTrashed(array $ids): Collection
    {
        return $this->findMany($ids);
    }

    /**
     * 这些 id 里有几个是存在（未删除）的商户，分配收款账户时校验用。
     *
     * @param list<int> $ids
     */
    public function countExisting(array $ids): int
    {
        return $ids === [] ? 0 : $this->newQuery()->whereIn('id', $ids)->count();
    }

    /**
     * 按手机号找未删除的商户（绑定手机时查重）。
     */
    public function findByPhone(string $phone): ?Merchant
    {
        return $this->newQuery()->where('phone', $phone)->first();
    }

    /**
     * 按 app_key 查商户。app_key 不是主键，model-cache 只覆盖主键查询，
     * 这里走普通查询，不做额外缓存。
     */
    public function findByAppKey(string $appKey): ?Merchant
    {
        return $this->newQuery()->where('app_key', $appKey)->first();
    }

    /**
     * 事务内加行锁读商户账户，供 App\Service\Merchant\BalanceService 的
     * freeze/deduct/unfreeze 使用（requirements.md 4.5：并发下单要求先在事务里
     * 锁住商户账户再检查/变更余额，多笔订单排队依次处理）。不能用
     * find()/findFromCache()：那两个要么走缓存要么是无锁的普通查询，
     * 拿到的行在并发场景下不构成互斥，锁不住。调用方必须已经身处
     * Hyperf\DbConnection\Db::transaction() 里，否则 lockForUpdate() 不生效
     * （MySQL 的 SELECT ... FOR UPDATE 脱离事务毫无意义）。
     *
     * 带上已删除的商户：删除前已经出结果的订单、返佣这些后台流程还要记账，不能因为商户删了就报「商户不存在」。
     * 删除本身要求没有在途的订单和待处理的资金（见 MerchantAdminService::delete()），正常不会碰到。
     */
    public function lockForUpdate(int $id): ?Merchant
    {
        return Merchant::withTrashed()->where('id', $id)->lockForUpdate()->first();
    }

    /**
     * 删除商户时在事务里锁住未删除的商户行。
     */
    public function lockActiveForUpdate(int $id): ?Merchant
    {
        return $this->newQuery()->where('id', $id)->lockForUpdate()->first();
    }

    /**
     * 系统管理后台（web/admin）「商户列表」用（requirements.md 8.3），按创建时间倒序。
     *
     * 没有用 Hyperf\Database\Model\Builder::paginate()（会返回真正的
     * LengthAwarePaginator）——那个方法运行时依赖 `hyperf/paginator` 包
     * （composer.lock 里标注为"建议"依赖，实际没有被安装，见 composer.lock
     * 里 `hyperf/paginator` 那行的 suggest 注释），真调用会抛
     * `Class "Hyperf\Paginator\Paginator" not found`。补装这个新依赖超出本任务
     * 范围（只是要一个「分页 + 总数」的后台列表，不值得为此新增一个包依赖），
     * 所以跟 App\Dao\UserDao::paginate() 一样手写 forPage()+get()，
     * 只是多加一个 count() 方法来拿总数，两次查询自己组装成分页结果，
     * 效果等价于 LengthAwarePaginator 但不需要那个包。
     *
     * @param array{keyword?: string, status?: string, merchant_ids?: list<int>} $filters keyword 按 ID、手机号、邮箱查；
     *                                                                                    merchant_ids 是按资质名称查出来的商户
     */
    public function paginate(int $page, int $perPage, array $filters = []): Collection
    {
        return $this->filtered($filters)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();
    }

    /**
     * @param array{keyword?: string, status?: string, merchant_ids?: list<int>} $filters
     */
    public function count(array $filters = []): int
    {
        return $this->filtered($filters)->count();
    }

    /**
     * 冻结余额定时核对用（App\Service\Reconciliation\FrozenBalanceCheckService）：冻结余额不为 0 的商户，
     * 按 id 作键。直接读库不走 model-cache：核对要的是此刻的真实值。
     *
     * @param null|list<int> $merchantIds 只查这些商户（复查、指定范围核对时用），不管冻结余额是不是 0
     * @return array<int, string>
     */
    public function frozenBalances(?array $merchantIds = null): array
    {
        $query = $this->newQuery();
        $merchantIds === null ? $query->where('frozen_balance', '<>', 0) : $query->whereIn('id', $merchantIds);

        return $query->pluck('frozen_balance', 'id')
            ->mapWithKeys(static fn ($balance, $id) => [(int) $id => (string) $balance])
            ->all();
    }

    /**
     * 透支超过预警线的商户（可用余额 < −(授信额度 + 预警线)），给告警巡检用，按 id 作键、值为可用余额。直接读库。
     *
     * @return array<int, string>
     */
    public function debtBeyond(string $threshold): array
    {
        return $this->newQuery()
            ->whereRaw('available_balance < -(credit_limit + ?)', [$threshold])
            ->pluck('available_balance', 'id')
            ->mapWithKeys(static fn ($balance, $id) => [(int) $id => (string) $balance])
            ->all();
    }

    /**
     * 累计消费结转用：所有商户（含已删除的，历史数据照样结转）的 id 和结转到哪天。
     *
     * @return list<array{id: int, consumed_until: null|string}>
     */
    public function consumptionCursors(): array
    {
        return Merchant::withTrashed()->orderBy('id')->get(['id', 'consumed_until'])
            ->map(static fn (Merchant $m) => ['id' => (int) $m->id, 'consumed_until' => $m->consumed_until?->toDateString()])
            ->values()
            ->all();
    }

    /**
     * 累计消费结转：consumed_until 还是 $from 时才加（防止重复结转），改完清掉 model-cache。
     */
    public function settleConsumption(int $id, ?string $from, string $until, string $amount): bool
    {
        $builder = Merchant::withTrashed()->where('id', $id);
        $from === null ? $builder->whereNull('consumed_until') : $builder->where('consumed_until', $from);
        $updated = $builder->update([
            'consumed_total' => Db::raw('consumed_total + ' . bcadd($amount, '0', 2)),
            'consumed_until' => $until,
        ]) === 1;
        if ($updated) {
            (new Merchant())->forceFill(['id' => $id])->deleteCache();
        }

        return $updated;
    }

    /**
     * @param array{keyword?: string, status?: string, merchant_ids?: list<int>} $filters
     */
    private function filtered(array $filters): Builder
    {
        $query = $this->newQuery();
        if (($filters['status'] ?? '') !== '') {
            $query->where('status', $filters['status']);
        }
        $keyword = $filters['keyword'] ?? '';
        if ($keyword !== '') {
            $ids = $filters['merchant_ids'] ?? [];
            $query->where(static function (Builder $q) use ($keyword, $ids) {
                $like = '%' . addcslashes($keyword, '%_\\') . '%';
                $q->where('phone', 'like', $like)->orWhere('email', 'like', $like);
                if (ctype_digit($keyword)) {
                    $q->orWhere('id', (int) $keyword);
                }
                if ($ids !== []) {
                    $q->orWhereIn('id', $ids);
                }
            });
        }

        return $query;
    }
}
