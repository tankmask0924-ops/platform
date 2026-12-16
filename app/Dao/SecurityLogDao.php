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

use App\Model\SecurityLog;
use Hyperf\Database\Model\Collection;

class SecurityLogDao extends AbstractDao
{
    protected string $model = SecurityLog::class;

    /**
     * @param array<string, mixed> $attributes
     */
    public function record(array $attributes): SecurityLog
    {
        return $this->newQuery()->create($attributes + ['created_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * @param array{portal?: string, event?: string, username?: string, ip?: string, merchant_id?: int, created_from?: string, created_to?: string} $filters
     * @return array{0: Collection<int, SecurityLog>, 1: int}
     */
    public function paginate(array $filters, int $page, int $perPage): array
    {
        $query = $this->newQuery();
        foreach (['portal', 'event', 'username', 'ip', 'merchant_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['created_from'])) {
            $query->where('created_at', '>=', $filters['created_from']);
        }
        if (isset($filters['created_to'])) {
            $query->where('created_at', '<=', $filters['created_to']);
        }
        $total = (clone $query)->count();

        return [$query->orderByDesc('id')->forPage($page, $perPage)->get(), $total];
    }
}
