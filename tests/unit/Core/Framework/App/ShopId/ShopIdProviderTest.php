<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\ShopId;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\Exception\ShopIdChangeSuggestedException;
use Shopware\Core\Framework\App\Lifecycle\Registration\AppRegistrationService;
use Shopware\Core\Framework\App\Recovery\AppSecret;
use Shopware\Core\Framework\App\Recovery\AppSecretStore;
use Shopware\Core\Framework\App\ShopId\Fingerprint\AppUrl;
use Shopware\Core\Framework\App\ShopId\FingerprintComparisonResult;
use Shopware\Core\Framework\App\ShopId\FingerprintGenerator;
use Shopware\Core\Framework\App\ShopId\FingerprintMismatch;
use Shopware\Core\Framework\App\ShopId\ShopId;
use Shopware\Core\Framework\App\ShopId\ShopIdChangedEvent;
use Shopware\Core\Framework\App\ShopId\ShopIdDeletedEvent;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\EventDispatcher\CollectingEventDispatcher;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ShopIdProvider::class)]
class ShopIdProviderTest extends TestCase
{
    public function testGeneratesNewShopIdV2WhenNoOldShopIdPresent(): void
    {
        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($matcher = $this->exactly(6))
            ->method('get')
            ->willReturnCallback(static function (...$parameters) use ($matcher) {
                if ($matcher->numberOfInvocations() === 1 || $matcher->numberOfInvocations() === 3 || $matcher->numberOfInvocations() === 5) {
                    static::assertSame(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2, $parameters[0]);

                    return null;
                }

                if ($matcher->numberOfInvocations() === 2 || $matcher->numberOfInvocations() === 4 || $matcher->numberOfInvocations() === 6) {
                    static::assertSame(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY, $parameters[0]);

                    return null;
                }

                static::fail(\sprintf('SystemConfigService was not expected to be called more than %s times', $matcher->numberOfInvocations()));
            });
        $systemConfigService->expects($this->exactly(2))
            ->method('set')
            ->with(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2, static::callback(static function (array $config): bool {
                static::assertSame(2, $config['version'] ?? null);
                static::assertSame([], $config['fingerprints'] ?? null);

                return true;
            }));

        $provider = new ShopIdProvider(
            $systemConfigService,
            $eventDispatcher = new CollectingEventDispatcher(),
            static::createStub(Connection::class),
            static::createStub(FingerprintGenerator::class),
            static::createStub(AppSecretStore::class),
            new MockClock(),
        );

        $shopId = $provider->getShopId();

        static::assertCount(2, $eventDispatcher->getEvents());

        $shopIdChangedEvent = $eventDispatcher->getEvents()[0] ?? null;
        static::assertInstanceOf(ShopIdChangedEvent::class, $shopIdChangedEvent);
        static::assertNull($shopIdChangedEvent->oldShopId);
        static::assertSame($shopId->id, $shopIdChangedEvent->newShopId->id);
    }

    public function testUpgradesShopIdToV2IfShopIdInSystemConfigIsV1(): void
    {
        $shopIdV1Config = [
            'value' => '1234567890',
            'app_url' => 'https://foo.bar',
        ];

        $shopIdV2Config = [
            'id' => $shopIdV1Config['value'],
            'fingerprints' => [],
            'version' => 2,
        ];

        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($matcher = $this->exactly(6))
            ->method('get')
            ->willReturnCallback(static function (...$parameters) use ($matcher, $shopIdV1Config) {
                if ($matcher->numberOfInvocations() === 1 || $matcher->numberOfInvocations() === 3 || $matcher->numberOfInvocations() === 5) {
                    static::assertSame(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2, $parameters[0]);

                    return null;
                }

                if ($matcher->numberOfInvocations() === 2 || $matcher->numberOfInvocations() === 4 || $matcher->numberOfInvocations() === 6) {
                    static::assertSame(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY, $parameters[0]);

                    return $shopIdV1Config;
                }

                static::fail(\sprintf('SystemConfigService was not expected to be called more than %s times', $matcher->numberOfInvocations()));
            });
        $systemConfigService->expects($this->exactly(2))
            ->method('set')
            ->with(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2, $shopIdV2Config);

        $provider = new ShopIdProvider(
            $systemConfigService,
            $eventDispatcher = new CollectingEventDispatcher(),
            static::createStub(Connection::class),
            static::createStub(FingerprintGenerator::class),
            static::createStub(AppSecretStore::class),
            new MockClock(),
        );

        $upgradedShopId = $provider->getShopId();

        // The id is preserved across the V1->V2 upgrade, so no ShopIdChangedEvent is dispatched.
        static::assertCount(0, $eventDispatcher->getEvents());
        static::assertSame($shopIdV1Config['value'], $upgradedShopId->id);
    }

    public function testThrowsIfFingerprintsHaveChangedAndHasAppsRegisteredAtAppServers(): void
    {
        $shopId = ShopId::v2('1234567890');

        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($this->once())
            ->method('get')
            ->with(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2)
            ->willReturn((array) $shopId);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchOne')
            ->willReturn(1);

        $fingerprintGenerator = static::createStub(FingerprintGenerator::class);
        $fingerprintGenerator->method('matchFingerprints')
            ->willReturn(new FingerprintComparisonResult(
                [],
                [
                    AppUrl::IDENTIFIER => new FingerprintMismatch(
                        AppUrl::IDENTIFIER,
                        'https://old.url',
                        'https://new.url',
                        100,
                    ),
                ],
                75,
            ));

        $provider = new ShopIdProvider(
            $systemConfigService,
            new CollectingEventDispatcher(),
            $connection,
            $fingerprintGenerator,
            static::createStub(AppSecretStore::class),
            new MockClock(),
        );

        static::expectException(ShopIdChangeSuggestedException::class);
        $provider->getShopId();
    }

    public function testKeepsThrowingWhileFingerprintsStillMismatch(): void
    {
        $systemConfigService = static::createStub(SystemConfigService::class);
        $systemConfigService->method('get')->willReturn((array) ShopId::v2('1234567890'));

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(1);

        $fingerprintGenerator = static::createStub(FingerprintGenerator::class);
        $fingerprintGenerator->method('matchFingerprints')
            ->willReturn(new FingerprintComparisonResult(
                [],
                [
                    AppUrl::IDENTIFIER => new FingerprintMismatch(
                        AppUrl::IDENTIFIER,
                        'https://old.url',
                        'https://new.url',
                        100,
                    ),
                ],
                75,
            ));

        $provider = new ShopIdProvider(
            $systemConfigService,
            new CollectingEventDispatcher(),
            $connection,
            $fingerprintGenerator,
            static::createStub(AppSecretStore::class),
            new MockClock(),
        );

        try {
            $provider->getShopId();
            static::fail('Expected the first call to suggest a ShopId change');
        } catch (ShopIdChangeSuggestedException) {
        }

        static::expectException(ShopIdChangeSuggestedException::class);
        $provider->getShopId();
    }

    public function testUpdatesShopIdIfFingerprintsHaveChangedButHasNoAppsRegisteredAtAppServers(): void
    {
        $shopId = ShopId::v2('1234567890', [
            AppUrl::IDENTIFIER => 'https://old.url',
        ]);

        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($this->exactly(2))
            ->method('get')
            ->with(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2)
            ->willReturnOnConsecutiveCalls((array) $shopId, (array) $shopId);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchOne')
            ->willReturn(0);

        $fingerprintGenerator = $this->createMock(FingerprintGenerator::class);
        $fingerprintGenerator->expects($this->once())
            ->method('matchFingerprints')
            ->willReturn(new FingerprintComparisonResult(
                [],
                [
                    AppUrl::IDENTIFIER => new FingerprintMismatch(
                        AppUrl::IDENTIFIER,
                        'https://old.url',
                        'https://new.url',
                        100,
                    ),
                ],
                75,
            ));
        $fingerprintGenerator->expects($this->once())
            ->method('takeFingerprints')
            ->willReturn([
                AppUrl::IDENTIFIER => 'https://new.url',
            ]);

        $provider = new ShopIdProvider(
            $systemConfigService,
            $eventDispatcher = new CollectingEventDispatcher(),
            $connection,
            $fingerprintGenerator,
            static::createStub(AppSecretStore::class),
            new MockClock(),
        );

        static::assertSame($shopId->id, $provider->getShopId()->id);
        // Fingerprints changed but the id is reused, so this is not a shop identity change.
        static::assertCount(0, $eventDispatcher->getEvents());
    }

    public function testDeletesShopId(): void
    {
        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($matcher = $this->exactly(2))
            ->method('delete')
            ->willReturnCallback(static function (...$parameters) use ($matcher): void {
                if ($matcher->numberOfInvocations() === 1) {
                    static::assertSame(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY, $parameters[0]);
                }

                if ($matcher->numberOfInvocations() === 2) {
                    static::assertSame(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2, $parameters[0]);
                }
            });

        $provider = new ShopIdProvider(
            $systemConfigService,
            $eventDispatcher = new CollectingEventDispatcher(),
            static::createStub(Connection::class),
            static::createStub(FingerprintGenerator::class),
            static::createStub(AppSecretStore::class),
            new MockClock(),
        );

        $provider->deleteShopId();

        static::assertCount(1, $eventDispatcher->getEvents());
        static::assertInstanceOf(ShopIdDeletedEvent::class, $eventDispatcher->getEvents()[0]);
    }

    public function testRetainsAppSecretsBeforeDeletingWhenStoredShopIdIsOwned(): void
    {
        $calls = [];

        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($this->once())->method('get')
            ->with(ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2)
            ->willReturn(ShopId::v2('stored-id', [AppUrl::IDENTIFIER => 'https://shop.test'])->toArray());
        $systemConfigService->method('delete')
            ->willReturnCallback(static function (string $key) use (&$calls): void {
                $calls[] = ['delete', $key];
            });

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn(['TestApp' => 'current-secret']);

        $appSecretStore = static::createStub(AppSecretStore::class);
        $appSecretStore->method('find')->willReturnMap([
            [AppRegistrationService::APP_SECRET_TYPE_UNCONFIRMED, 'TestApp', [new AppSecret('TestApp', 'pending-secret')]],
        ]);
        $appSecretStore->method('forget')
            ->willReturnCallback(static function (string $type, string $appName, ?string $secret) use (&$calls): void {
                $calls[] = ['forget', $type, $appName, $secret];
            });
        $appSecretStore->method('add')
            ->willReturnCallback(static function (string $type, AppSecret $secret) use (&$calls): void {
                $calls[] = ['add', $type, $secret];
            });

        $provider = new ShopIdProvider(
            $systemConfigService,
            new CollectingEventDispatcher(),
            $connection,
            $this->fingerprintGeneratorMatching(true),
            $appSecretStore,
            new MockClock('2026-01-01 12:00:00'),
        );

        $provider->deleteShopId();

        $expiresAt = new \DateTimeImmutable('2026-01-04 12:00:00');
        static::assertEquals([
            ['forget', ShopIdProvider::APP_SECRET_TYPE_RECOVERY, 'TestApp', 'pending-secret'],
            ['add', ShopIdProvider::APP_SECRET_TYPE_RECOVERY, new AppSecret('TestApp', 'pending-secret', $expiresAt, ['shopId' => 'stored-id'])],
            ['forget', ShopIdProvider::APP_SECRET_TYPE_RECOVERY, 'TestApp', 'current-secret'],
            ['add', ShopIdProvider::APP_SECRET_TYPE_RECOVERY, new AppSecret('TestApp', 'current-secret', $expiresAt, ['shopId' => 'stored-id'])],
            ['delete', ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY],
            ['delete', ShopIdProvider::SHOP_ID_SYSTEM_CONFIG_KEY_V2],
        ], $calls);
    }

    public function testRetainsNothingWhenFingerprintsMismatch(): void
    {
        $systemConfigService = static::createStub(SystemConfigService::class);
        $systemConfigService->method('get')
            ->willReturn(ShopId::v2('stored-id', [AppUrl::IDENTIFIER => 'https://other.test'])->toArray());

        $appSecretStore = $this->createMock(AppSecretStore::class);
        $appSecretStore->expects($this->never())->method('add');

        $eventDispatcher = new CollectingEventDispatcher();
        $provider = new ShopIdProvider(
            $systemConfigService,
            $eventDispatcher,
            static::createStub(Connection::class),
            $this->fingerprintGeneratorMatching(false),
            $appSecretStore,
            new MockClock(),
        );

        $provider->deleteShopId();

        static::assertCount(1, $eventDispatcher->getEvents());
    }

    public function testDeletesUnreadableShopIdWithoutRetainingSecrets(): void
    {
        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->method('get')->willReturn(['value' => 'broken']);
        $systemConfigService->expects($this->exactly(2))->method('delete');

        $appSecretStore = $this->createMock(AppSecretStore::class);
        $appSecretStore->expects($this->never())->method('add');

        $provider = new ShopIdProvider(
            $systemConfigService,
            new CollectingEventDispatcher(),
            static::createStub(Connection::class),
            $this->fingerprintGeneratorMatching(true),
            $appSecretStore,
            new MockClock(),
        );

        $provider->deleteShopId();
    }

    private function fingerprintGeneratorMatching(bool $matching): FingerprintGenerator
    {
        $mismatches = $matching ? [] : [
            AppUrl::IDENTIFIER => new FingerprintMismatch(AppUrl::IDENTIFIER, 'https://other.test', 'https://shop.test', 100),
        ];

        $fingerprintGenerator = static::createStub(FingerprintGenerator::class);
        $fingerprintGenerator->method('matchFingerprints')
            ->willReturn(new FingerprintComparisonResult([], $mismatches, $matching ? 100 : 0));

        return $fingerprintGenerator;
    }
}
