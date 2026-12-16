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

namespace HyperfTest\Cases\Merchant;

use App\Crypto\Encryptor;
use App\Model\Merchant;
use App\Model\MerchantQualification;
use App\Model\SystemSetting;
use App\Service\Storage\CloudStorageService;
use App\Storage\CloudStorageClient;
use App\Storage\CloudStorageClientFactory;
use Hyperf\Context\ApplicationContext;
use Hyperf\Redis\Redis;
use Hyperf\Testing\Client;
use HyperfTest\HttpTestCase;
use HyperfTest\RebuildsContainer;
use Mockery;

use function Hyperf\Support\make;

/**
 * 商户后台上传图片（POST /merchant/uploads/image）和审核中补充证件照片（PUT /merchant/qualification/images）。
 * 云存储客户端换成 Mockery 双重；测试库共享，原有的 cloud_storage 配置结束后放回。
 *
 * @internal
 * @coversNothing
 */
class UploadControllerTest extends HttpTestCase
{
    use RebuildsContainer;

    private const PASSWORD = 'correct-password';

    /** 1x1 透明 PNG */
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private ?array $originalSetting = null;

    private array $merchantIds = [];

    private array $tmpFiles = [];

    private ?CloudStorageClient $storage = null;

    protected function setUp(): void
    {
        $this->rebuildContainer();
        $this->client = make(Client::class);
        $factory = Mockery::mock(CloudStorageClientFactory::class);
        $factory->shouldReceive('make')->andReturnUsing(fn () => $this->storage);
        ApplicationContext::getContainer()->set(CloudStorageClientFactory::class, $factory);

        $row = SystemSetting::query()->where('key', CloudStorageService::SETTING_KEY)->first();
        $this->originalSetting = $row?->getAttributes();
        SystemSetting::query()->where('key', CloudStorageService::SETTING_KEY)->delete();
    }

    protected function tearDown(): void
    {
        SystemSetting::query()->where('key', CloudStorageService::SETTING_KEY)->delete();
        if ($this->originalSetting !== null) {
            SystemSetting::query()->insert($this->originalSetting);
        }
        $redis = ApplicationContext::getContainer()->get(Redis::class);
        foreach ($this->merchantIds as $id) {
            $redis->del('merchant:upload:' . $id . ':' . date('YmdH'));
        }
        MerchantQualification::whereIn('merchant_id', $this->merchantIds)->delete();
        Merchant::withTrashed()->whereKey($this->merchantIds)->forceDelete();
        foreach ($this->tmpFiles as $file) {
            @unlink($file);
        }
        Mockery::close();

        parent::tearDown();
    }

    public function testUploadGoesToMerchantFolderAndNeedsStorageAndLogin()
    {
        $merchant = $this->createMerchant('pending');
        $token = $this->login($merchant);

        $response = $this->upload($token, $this->pngFile());
        $this->assertSame(409, $response->getStatusCode(), '没配置云存储');
        $this->assertStringContainsString('暂未开放', (string) $response->getBody());

        $this->configureStorage();
        $storage = Mockery::mock(CloudStorageClient::class);
        $storage->shouldReceive('put')->once()
            ->with(Mockery::pattern('#^uploads/merchants/' . $merchant->id . '/\d{8}/[0-9a-f]{32}\.png$#'), base64_decode(self::PNG_BASE64), 'image/png')
            ->andReturnUsing(fn (string $key) => 'https://img.example.com/' . $key);
        $this->storage = $storage;

        $response = $this->upload($token, $this->pngFile());
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringStartsWith('https://img.example.com/uploads/merchants/' . $merchant->id . '/', json_decode((string) $response->getBody(), true)['url']);

        $this->assertSame(422, $this->upload($token, $this->tmpFile('fake.png', '<?php echo 1;'))->getStatusCode(), '按内容判断类型');
        $this->assertSame(401, $this->client->request('POST', '/merchant/uploads/image')->getStatusCode());
    }

    public function testUploadIsRateLimitedPerMerchant()
    {
        $merchant = $this->createMerchant('active');
        $token = $this->login($merchant);
        $this->configureStorage();
        ApplicationContext::getContainer()->get(Redis::class)->set('merchant:upload:' . $merchant->id . ':' . date('YmdH'), '60', ['ex' => 3600]);

        $this->assertSame(429, $this->upload($token, $this->pngFile())->getStatusCode());
    }

    public function testPendingMerchantCanUpdateQualificationImages()
    {
        $company = $this->createMerchant('pending');
        $qualification = MerchantQualification::create([
            'merchant_id' => $company->id, 'type' => 'company', 'company_name' => '测试公司', 'contact_phone' => '13800000000', 'status' => 'pending',
        ]);
        $token = $this->login($company);

        $body = $this->putImages($token, ['business_license_image' => 'https://img.example.com/license.png']);
        $this->assertSame('https://img.example.com/license.png', $body['qualification']['business_license_image']);
        $this->assertSame('https://img.example.com/license.png', $qualification->refresh()->business_license_image);
        $this->assertSame('测试公司', $qualification->company_name, '其它字段不动');

        $response = $this->putImagesRaw($token, ['business_license_image' => 'javascript:alert(1)']);
        $this->assertSame(422, $response->getStatusCode());

        $individual = $this->createMerchant('pending', 'individual');
        MerchantQualification::create([
            'merchant_id' => $individual->id, 'type' => 'individual', 'id_card_name' => '张三', 'contact_phone' => '13800000001', 'status' => 'pending',
        ]);
        $individualToken = $this->login($individual);
        $this->assertSame(422, $this->putImagesRaw($individualToken, ['id_card_images' => ['https://a/1.png', 'https://a/2.png', 'https://a/3.png']])->getStatusCode(), '最多两张');
        $body = $this->putImages($individualToken, ['id_card_images' => ['https://img.example.com/front.png', 'https://img.example.com/back.png']]);
        $this->assertSame(['https://img.example.com/front.png', 'https://img.example.com/back.png'], $body['qualification']['id_card_images']);

        // 审核通过后不能自己改
        $company->fill(['status' => 'active'])->save();
        $this->assertSame(409, $this->putImagesRaw($token, ['business_license_image' => 'https://img.example.com/x.png'])->getStatusCode());
    }

    private function configureStorage(): void
    {
        SystemSetting::query()->insert([
            'key' => CloudStorageService::SETTING_KEY,
            'value' => json_encode([
                'driver' => 'tencent_cos', 'bucket' => 'images-1250000000', 'region' => 'ap-guangzhou',
                'access_key_id' => 'testSecretId0001', 'access_key_secret' => (new Encryptor())->encrypt('cos-secret-value'),
                'domain' => 'https://img.example.com', 'path_prefix' => 'uploads',
            ]),
            'description' => '云存储',
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function putImages(string $token, array $data): array
    {
        $response = $this->putImagesRaw($token, $data);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true);
    }

    private function putImagesRaw(string $token, array $data)
    {
        return $this->client->request('PUT', '/merchant/qualification/images', [
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'],
            'json' => $data,
        ]);
    }

    private function upload(string $token, string $file)
    {
        return $this->client->request('POST', '/merchant/uploads/image', [
            'headers' => ['Authorization' => 'Bearer ' . $token],
            'multipart' => [['name' => 'file', 'contents' => fopen($file, 'r'), 'filename' => basename($file)]],
        ]);
    }

    private function pngFile(): string
    {
        return $this->tmpFile('pixel-' . uniqid() . '.png', base64_decode(self::PNG_BASE64));
    }

    private function tmpFile(string $name, string $content): string
    {
        $path = BASE_PATH . '/runtime/' . $name;
        file_put_contents($path, $content);
        $this->tmpFiles[] = $path;

        return $path;
    }

    private function createMerchant(string $status, string $type = 'company'): Merchant
    {
        $merchant = Merchant::create([
            'type' => $type,
            'phone' => '187' . random_int(10000000, 99999999),
            'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => $status,
        ]);
        $this->merchantIds[] = $merchant->id;

        return $merchant;
    }

    private function login(Merchant $merchant): string
    {
        $response = $this->client->request('POST', '/merchant/auth/login', [
            'form_params' => ['username' => $merchant->phone, 'password' => self::PASSWORD],
        ]);

        return (string) json_decode((string) $response->getBody(), true)['token'];
    }
}
