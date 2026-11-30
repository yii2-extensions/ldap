<?php

declare(strict_types=1);

namespace yii2\extensions\ldap\tests;

use Closure;
use LdapRecord\{Connection, LdapInterface, LdapResultResponse};
use LdapRecord\Models\Collection;
use LdapRecord\Models\OpenLDAP\{Group, User};
use LdapRecord\Query\Model\Builder;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use yii\base\InvalidConfigException;
use yii2\extensions\ldap\{Directory, DirectoryUnavailableException, UserSynchronizer};
use yii2\extensions\ldap\tests\Support\FixtureDirectory;

use function count;
use function is_array;

use const LDAP_CONTROL_PAGEDRESULTS;
use const LDAP_OPT_SERVER_CONTROLS;

/**
 * Covers explicit configuration, stable keys and failure handling for user sync.
 */
final class UserSynchronizerTest extends TestCase
{
    public function testCompletesSyncWithoutMutatingTheCallersQuery(): void
    {
        $model = (new User())->setConnection('people');

        $ldap = $this->createMock(LdapInterface::class);

        $ldap
            ->method('isBound')
            ->willReturn(true);
        $ldap
            ->method('parseResult')
            ->willReturn(new LdapResultResponse());
        $ldap
            ->expects(self::once())
            ->method('search')
            ->with('dc=example', self::anything(), ['entryuuid', 'cn', 'objectclass'])
            ->willReturn('page');
        $ldap
            ->method('getEntries')
            ->with('page')
            ->willReturn(
                [
                    'count' => 1,
                    [
                        'dn' => 'uid=alice,dc=example',
                        'entryuuid' => [
                            'count' => 1,
                            '1e826a7e-552c-4a72-b770-96b9b93b503d',
                        ],
                        'cn' => [
                            'count' => 1,
                            'Alice',
                        ],
                    ],
                ],
            );

        $pageSizes = [];

        $ldap
            ->method('setOption')
            ->willReturnCallback(
                static function (int $option, mixed $controls) use (&$pageSizes): bool {
                    $control = is_array($controls) ? ($controls[LDAP_CONTROL_PAGEDRESULTS] ?? null) : null;
                    $value = is_array($control) ? ($control['value'] ?? null) : null;

                    if ($option === LDAP_OPT_SERVER_CONTROLS && is_array($value)) {
                        $pageSizes[] = $value['size'] ?? null;
                    }

                    return true;
                },
            );

        $connection = FixtureDirectory::fixture($ldap, 'dc=example');

        $query = $model->newQueryBuilder($connection);

        $query->select(['uid']);

        $directory = $this->createMock(Directory::class);

        $directory
            ->expects(self::once())
            ->method('isReadConnection')
            ->with('people', $connection)
            ->willReturn(true);

        $result = (new UserSynchronizer($directory))
            ->sync(
                $query,
                ['displayName' => 'cn'],
                static function (string $source, string $guid, array $values): void {
                    self::assertSame(
                        ['displayName' => ['Alice']],
                        $values,
                        'Pass attributes under their application field names.',
                    );
                },
            );

        self::assertGreaterThan(
            0,
            count($pageSizes),
            'The query must request paging controls.',
        );

        foreach ($pageSizes as $pageSize) {
            self::assertSame(
                500,
                $pageSize,
                'Use the documented default page size.',
            );
        }

        self::assertSame(
            1,
            $result,
            'Return the count of persisted users.',
        );
        self::assertSame(
            ['entryuuid', 'uid', 'objectclass'],
            $query->getQuery()->getSelects(),
            'Leave the original query untouched.',
        );
    }

    #[TestWith(['page'])]
    #[TestWith(['empty-map'])]
    #[TestWith(['wildcard'])]
    #[TestWith(['wrong-model'])]
    #[TestWith(['unnamed'])]
    #[TestWith(['write'])]
    public function testRefusesInvalidSourceBeforeFetchingAnyPage(string $case): void
    {
        $connection = new Connection();

        $model = $case === 'wrong-model' ? new Group() : new User();

        $model->setConnection($case === 'unnamed' ? null : 'people');

        $query = $this->createMock(Builder::class);

        $query
            ->method('getModel')
            ->willReturn($model);
        $query
            ->method('getQuery')
            ->willReturn($connection->query());
        $query
            ->expects(self::never())
            ->method('chunk');

        $directory = self::createStub(Directory::class);

        $directory
            ->method('isReadConnection')
            ->willReturn($case !== 'write');

        $attributes = match ($case) {
            'empty-map' => [],
            'wildcard' => ['name' => '*'],
            default => ['name' => 'cn'],
        };

        $this->expectException(InvalidConfigException::class);

        (new UserSynchronizer($directory))
            ->sync(
                $query,
                $attributes,
                static function (): void {
                    self::fail(
                        'An invalid source must not persist any user.',
                    );
                },
                $case === 'page' ? 0 : 1,
            );
    }

    #[TestWith(['missing-guid'])]
    #[TestWith(['invalid-row'])]
    public function testStopsOnInvalidDirectoryData(string $case): void
    {
        $model = (new User())->setConnection('people');
        $accepted = (new User())->setRawAttributes(
            [
                'entryuuid' => ['1e826a7e-552c-4a72-b770-96b9b93b503d'],
                'cn' => [
                    'Alice',
                    'A. Example',
                ],
            ],
        );

        $broken = $case === 'missing-guid' ? new User() : 'not a model';

        $connection = new Connection();

        $directory = $this->createMock(Directory::class);

        $directory
            ->expects(self::once())
            ->method('isReadConnection')
            ->with('people', $connection)
            ->willReturn(true);

        $query = self::createStub(Builder::class);

        $query
            ->method('getModel')
            ->willReturn($model);
        $query
            ->method('getQuery')
            ->willReturn($connection->query());
        $query
            ->method('select')
            ->willReturnSelf();
        $query
            ->method('chunk')
            ->willReturnCallback(
                static function (
                    int $size,
                    Closure $callback,
                    bool $critical,
                    bool $isolate,
                ) use ($accepted, $broken): bool {
                    self::assertSame(
                        1,
                        $size,
                        'The configured page size should be passed to LdapRecord.',
                    );
                    self::assertTrue(
                        $critical,
                        'The server must honor paging.',
                    );
                    self::assertTrue(
                        $isolate,
                        'Pagination must not reuse the shared connection.',
                    );

                    $callback(new Collection([$accepted]));
                    $callback(new Collection([$broken]));

                    return true;
                },
            );

        $writes = [];

        try {
            (new UserSynchronizer($directory))
                ->sync(
                    $query,
                    ['name' => 'cn'],
                    static function (string $source, string $guid, array $attributes) use (&$writes): void {
                        $writes[] = [$source, $guid, $attributes];
                    },
                    1,
                );

            self::fail(
                'A corrupt row must fail the sync.',
            );
        } catch (DirectoryUnavailableException) {
            self::assertSame(
                [['people', '1e826a7e-552c-4a72-b770-96b9b93b503d', ['name' => ['Alice', 'A. Example']]]],
                $writes,
                'Earlier writes should remain, but the invalid user must never be persisted.',
            );
        }
    }

}
