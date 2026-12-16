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

use App\Crypto\Encryptor;
use App\Dao\AdminOperationLogDao;
use App\Dao\AlipayAccountDao;
use App\Dao\MerchantDao;
use App\Model\AdminUser;
use App\Model\AlipayAccount;
use App\Network\HttpUrl;
use App\Payment\AlipayClient;
use App\Service\AbstractService;
use App\Service\Payment\AlipayTransferService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpMessage\Exception\HttpException;
use Throwable;

/**
 * 收款配置 - 支付宝转账加款账户（可以多个）：开放平台应用（AppID、应用私钥、支付宝公钥，用来按订单号查账务明细）、
 * 收款账号、固定收款码（图片走管理后台的图片上传，存云存储）、单笔限额；新增、编辑、启用 / 停用（不提供删除，历史支付单要用）、
 * 测试连接。应用私钥加密存储、不回显，编辑时留空表示不改。
 * 商户用哪个账户在商户列表的「收款配置」里指定（一个商户一个），没指定就不能用支付宝转账加款。
 */
class AlipayAccountAdminService extends AbstractService
{
    private const MODULE = 'funding';

    #[Inject]
    protected AlipayAccountDao $accountDao;

    #[Inject]
    protected MerchantDao $merchantDao;

    #[Inject]
    protected AlipayTransferService $transferService;

    #[Inject]
    protected Encryptor $encryptor;

    #[Inject]
    protected AdminOperationLogDao $operationLogDao;

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        return array_map(fn (AlipayAccount $a) => $this->format($a), $this->accountDao->allForAdmin());
    }

    /**
     * @param array<string, mixed> $data name / app_id / private_key / alipay_public_key / account / account_name / qr_code / min_amount / max_amount / remark
     * @return array<string, mixed>
     */
    public function create(AdminUser $operator, array $data, ?string $ip): array
    {
        $account = $this->accountDao->create($this->validate($data, null) + ['status' => AlipayAccount::STATUS_ACTIVE]);
        $after = $this->format($account);
        $this->operationLogDao->record($operator->id, self::MODULE, 'create_alipay_account', 'alipay_account', $account->id, null, $after, $ip);

        return $after;
    }

    /**
     * 改了收款账号、收款码、限额只影响之后提交的单，已提交的单用提交时的快照。
     *
     * @param array<string, mixed> $data 同 create()，private_key 留空不改
     * @return array<string, mixed>
     */
    public function update(AdminUser $operator, int $id, array $data, ?string $ip): array
    {
        $account = $this->findOrFail($id);
        $before = $this->format($account);
        $this->accountDao->update($account->id, $this->validate($data, $account));
        $after = $this->format($this->findOrFail($account->id));
        $this->operationLogDao->record($operator->id, self::MODULE, 'update_alipay_account', 'alipay_account', $account->id, $before, $after, $ip);

        return $after;
    }

    /**
     * 停用后指定了它的商户不能再提交转账，已提交的单还能重新查询。
     *
     * @return array<string, mixed>
     */
    public function changeStatus(AdminUser $operator, int $id, mixed $status, ?string $ip): array
    {
        if (! in_array($status, [AlipayAccount::STATUS_ACTIVE, AlipayAccount::STATUS_DISABLED], true)) {
            throw new HttpException(422, 'status 只能是 active 或 disabled');
        }
        $account = $this->findOrFail($id);
        if ($status !== $account->status) {
            $this->accountDao->update($account->id, ['status' => $status]);
            $this->operationLogDao->record($operator->id, self::MODULE, $status === AlipayAccount::STATUS_ACTIVE ? 'enable_alipay_account' : 'disable_alipay_account', 'alipay_account', $account->id, ['status' => $account->status], ['status' => $status], $ip);
        }

        return $this->format($this->findOrFail($account->id));
    }

    /**
     * 用保存的参数查最近一小时的账务明细，确认应用、密钥和接口权限都对。
     *
     * @return array{success: bool, message: string}
     */
    public function test(int $id): array
    {
        $account = $this->findOrFail($id);
        try {
            $items = $this->transferService->client($account)->accountLogs(date('Y-m-d H:i:s', time() - 3600), date('Y-m-d H:i:s', time() + 1));
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }

        return ['success' => true, 'message' => '查询账务明细成功，最近一小时有 ' . count($items) . ' 条流水'];
    }

    /**
     * 商户的支付宝转账配置：这个商户指定的账户，和全部账户（选的时候用）。
     *
     * @return array{alipay_account_id: null|int, accounts: list<array{id: int, name: string, account: string, status: string}>}
     */
    public function forMerchant(int $merchantId): array
    {
        $merchant = $this->merchantDao->find($merchantId) ?? throw new HttpException(404, '商户不存在');

        return [
            'alipay_account_id' => $merchant->alipay_account_id,
            'accounts' => array_map(
                static fn (AlipayAccount $a) => ['id' => $a->id, 'name' => $a->name, 'account' => $a->account, 'status' => $a->status],
                $this->accountDao->allForAdmin()
            ),
        ];
    }

    /**
     * 指定商户用哪个账户，null 表示不能用支付宝转账加款。已提交的单不受影响。
     *
     * @return array<string, mixed> 同 forMerchant()
     */
    public function bindMerchant(AdminUser $operator, int $merchantId, mixed $accountId, ?string $ip): array
    {
        $merchant = $this->merchantDao->find($merchantId) ?? throw new HttpException(404, '商户不存在');
        $accountId = is_numeric($accountId) && (int) $accountId > 0 ? (int) $accountId : null;
        if ($accountId !== null && $this->accountDao->find($accountId) === null) {
            throw new HttpException(422, '支付宝账户不存在');
        }
        $before = $merchant->alipay_account_id;
        if ($before !== $accountId) {
            $merchant->fill(['alipay_account_id' => $accountId])->save();
            $this->operationLogDao->record($operator->id, self::MODULE, 'bind_merchant_alipay_account', 'merchant', $merchant->id, ['alipay_account_id' => $before], ['alipay_account_id' => $accountId], $ip);
        }

        return $this->forMerchant($merchant->id);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function validate(array $data, ?AlipayAccount $existing): array
    {
        $privateKey = $this->text($data['private_key'] ?? null);
        if ($privateKey === '' && $existing === null) {
            throw new HttpException(422, '请填写应用私钥');
        }
        if ($privateKey !== '' && ! AlipayClient::isPrivateKey($privateKey)) {
            throw new HttpException(422, '应用私钥格式不对，请粘贴支付宝密钥工具生成的应用私钥');
        }
        $appId = $this->text($data['app_id'] ?? null);
        if (preg_match('/^\d{16}$/', $appId) !== 1) {
            throw new HttpException(422, 'AppID 是 16 位数字');
        }
        $publicKey = $this->text($data['alipay_public_key'] ?? null);
        if (! AlipayClient::isPublicKey($publicKey)) {
            throw new HttpException(422, '支付宝公钥格式不对（在开放平台「接口加签方式」里复制支付宝公钥，不是应用公钥）');
        }
        $account = $this->text($data['account'] ?? null);
        if (preg_match('/^1\d{10}$/', $account) !== 1 && filter_var($account, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpException(422, '收款支付宝账号填手机号或邮箱');
        }
        $qrCode = $this->text($data['qr_code'] ?? null);
        if ($qrCode === '' && $existing?->qr_code === null) {
            throw new HttpException(422, '请上传收款码');
        }
        if ($qrCode !== '' && (! HttpUrl::isValid($qrCode) || strlen($qrCode) > 512)) {
            throw new HttpException(422, '收款码图片不对，请重新上传');
        }
        $min = $this->money($data['min_amount'] ?? null, '单笔最低金额');
        $max = $this->money($data['max_amount'] ?? null, '单笔最高金额');
        if (bccomp($min, $max, 2) > 0) {
            throw new HttpException(422, '单笔最低金额不能大于最高金额');
        }
        $attrs = [
            'name' => $this->required($data['name'] ?? null, '账户名称'),
            'app_id' => $appId,
            'alipay_public_key' => $publicKey,
            'account' => $account,
            'account_name' => $this->required($data['account_name'] ?? null, '收款人姓名'),
            'min_amount' => $min,
            'max_amount' => $max,
            'remark' => ($remark = mb_substr($this->text($data['remark'] ?? null), 0, 255)) === '' ? null : $remark,
        ];
        if ($privateKey !== '') {
            $attrs['private_key'] = $this->encryptor->encrypt($privateKey);
        }
        if ($qrCode !== '') {
            $attrs['qr_code'] = $qrCode;
        }

        return $attrs;
    }

    private function money(mixed $value, string $label): string
    {
        $value = is_int($value) || is_float($value) ? (string) $value : $this->text($value);
        if (preg_match('/^\d{1,8}(\.\d{1,2})?$/', $value) !== 1 || bccomp($value, '0', 2) <= 0) {
            throw new HttpException(422, "{$label}要大于 0，最多两位小数");
        }

        return bcadd($value, '0', 2);
    }

    private function required(mixed $value, string $label): string
    {
        $text = $this->text($value);
        if ($text === '' || mb_strlen($text) > 64) {
            throw new HttpException(422, "请填写{$label}（最多 64 个字）");
        }

        return $text;
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private function findOrFail(int $id): AlipayAccount
    {
        $account = $this->accountDao->find($id);
        if (! $account instanceof AlipayAccount) {
            throw new HttpException(404, '支付宝账户不存在');
        }

        return $account;
    }

    /**
     * 不返回私钥。
     *
     * @return array<string, mixed>
     */
    private function format(AlipayAccount $a): array
    {
        return [
            'id' => $a->id,
            'name' => $a->name,
            'app_id' => $a->app_id,
            'alipay_public_key' => $a->alipay_public_key,
            'account' => $a->account,
            'account_name' => $a->account_name,
            'qr_code' => $a->qr_code,
            'min_amount' => $a->min_amount,
            'max_amount' => $a->max_amount,
            'status' => $a->status,
            'remark' => $a->remark,
            'created_at' => $a->created_at?->toDateTimeString(),
            'updated_at' => $a->updated_at?->toDateTimeString(),
        ];
    }
}
