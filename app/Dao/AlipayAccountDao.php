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

use App\Model\AlipayAccount;

class AlipayAccountDao extends AbstractDao
{
    protected string $model = AlipayAccount::class;

    /**
     * @return list<AlipayAccount>
     */
    public function allForAdmin(): array
    {
        return $this->newQuery()->orderBy('status')->orderByDesc('id')->get()->all();
    }
}
