<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use PDO;
use PDOStatement;
use PHPCensor\DatabaseConnection;
use PHPCensor\DatabaseManager;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class DatabaseConnectionTest extends TestCase
{
    public function testConstructorWithNewPDO(): void
    {
        $databaseConnection = new DatabaseConnection('sqlite::memory:');

        $this->assertInstanceOf(DatabaseConnection::class, $databaseConnection);
        $this->assertInstanceOf(PDO::class, $databaseConnection->getPdo());
    }

    public function testConstructorWithExternalPDO(): void
    {
        $pdoConnection = $this->createStub(PDO::class);

        $databaseConnection = new DatabaseConnection('any');
        $databaseConnection->setPdo($pdoConnection);

        $this->assertInstanceOf(DatabaseConnection::class, $databaseConnection);
        $this->assertInstanceOf(PDO::class, $databaseConnection->getPdo());
    }

    public function testQuoteNamesForMySQL(): void
    {
        $pdoConnection = $this->createMock(PDO::class);

        $pdoConnection
            ->expects($this->atLeastOnce())
            ->method('getAttribute')
            ->with(PDO::ATTR_DRIVER_NAME)
            ->willReturn(DatabaseManager::MYSQL_TYPE)
        ;

        $databaseConnection = new DatabaseConnection('mysql');
        $databaseConnection->setPdo($pdoConnection);

        $this->assertSame(
            'SELECT `test_table`.`id`,`test`, `date` FROM `test_table` WHERE `condition` > 2',
            $databaseConnection->quoteNames(
                'SELECT {{test_table}}.{{id}},{{test}}, {{date}} FROM {{test_table}} WHERE {{condition}} > 2'
            )
        );
    }

    public function testQuoteNamesForPostgreSQL(): void
    {
        $pdoConnection = $this->createMock(PDO::class);

        $pdoConnection
            ->expects($this->atLeastOnce())
            ->method('getAttribute')
            ->with(PDO::ATTR_DRIVER_NAME)
            ->willReturn(DatabaseManager::POSTGRESQL_TYPE)
        ;

        $databaseConnection = new DatabaseConnection('pgsql');
        $databaseConnection->setPdo($pdoConnection);

        $this->assertSame(
            'SELECT "test_table"."id","test", "date" FROM "test_table" WHERE "condition" > 2',
            $databaseConnection->quoteNames(
                'SELECT {{test_table}}.{{id}},{{test}}, {{date}} FROM {{test_table}} WHERE {{condition}} > 2'
            )
        );
    }

    #[DataProvider('providePrepareCases')]
    public function testPrepare($result, array $option): void
    {
        $pdoConnection = $this->createMock(PDO::class);

        $pdoConnection
            ->expects($this->atLeastOnce())
            ->method('getAttribute')
            ->with(PDO::ATTR_DRIVER_NAME)
            ->willReturn(DatabaseManager::POSTGRESQL_TYPE)
        ;

        $pdoConnection
            ->expects($this->atLeastOnce())
            ->method('prepare')
            ->with(
                'SELECT "test_table"."id","test", "date" FROM "test_table" WHERE "condition" > 2',
                $option
            )
            ->willReturn($result)
        ;

        $databaseConnection = new DatabaseConnection('pgsql');
        $databaseConnection->setPdo($pdoConnection);

        $this->assertSame(
            $result,
            $databaseConnection->prepare(
                'SELECT {{test_table}}.{{id}},{{test}}, {{date}} FROM {{test_table}} WHERE {{condition}} > 2',
                $option
            )
        );
    }

    public static function providePrepareCases(): iterable
    {
        return [
            [false, [PDO::ATTR_CURSOR]],
            [false, []],
            [new PDOStatement(), [PDO::ATTR_CURSOR]],
            [new PDOStatement(), []],
        ];
    }

    public function testLastInsertIdForPostgreSQL(): void
    {
        $pdoConnection = $this->createMock(PDO::class);

        $pdoConnection
            ->expects($this->atLeastOnce())
            ->method('getAttribute')
            ->with(PDO::ATTR_DRIVER_NAME)
            ->willReturn(DatabaseManager::POSTGRESQL_TYPE)
        ;

        $pdoConnection
            ->expects($this->atLeastOnce())
            ->method('lastInsertId')
            ->with('"test_table_id_seq"')
            ->willReturn('10')
        ;

        $databaseConnection = new DatabaseConnection('pgsql');
        $databaseConnection->setPdo($pdoConnection);

        $this->assertSame(
            10,
            $databaseConnection->lastInsertId('test_table')
        );
    }

    public function testLastInsertIdForPostgreSQLWithNonDefaultSequenceName(): void
    {
        $pdoConnection = $this->createMock(PDO::class);

        $pdoConnection
            ->expects($this->atLeastOnce())
            ->method('getAttribute')
            ->with(PDO::ATTR_DRIVER_NAME)
            ->willReturn(DatabaseManager::POSTGRESQL_TYPE)
        ;

        $pdoConnection
            ->expects($this->atLeastOnce())
            ->method('lastInsertId')
            ->with('"sequence_test_table"')
            ->willReturn('10')
        ;

        $databaseConnection = new DatabaseConnection('pgsql', null, null, null, 'sequence_%s');
        $databaseConnection->setPdo($pdoConnection);

        $this->assertSame(
            10,
            $databaseConnection->lastInsertId('test_table')
        );
    }

    public function testLastInsertIdForMySQL(): void
    {
        $pdoConnection = $this->createMock(PDO::class);

        $pdoConnection
            ->expects($this->atLeastOnce())
            ->method('getAttribute')
            ->with(PDO::ATTR_DRIVER_NAME)
            ->willReturn(DatabaseManager::MYSQL_TYPE)
        ;

        $pdoConnection
            ->method('lastInsertId')
            ->willReturn('11')
        ;

        $databaseConnection = new DatabaseConnection('mysql', null, null, null, 'sequence_%s');
        $databaseConnection->setPdo($pdoConnection);

        $this->assertSame(
            11,
            $databaseConnection->lastInsertId('test_table')
        );
    }

    #[DataProvider('provideExecCases')]
    public function testExec($result): void
    {
        $pdoConnection = $this->createMock(PDO::class);

        $pdoConnection
            ->expects($this->atLeastOnce())
            ->method('getAttribute')
            ->with(PDO::ATTR_DRIVER_NAME)
            ->willReturn(DatabaseManager::POSTGRESQL_TYPE)
        ;

        $pdoConnection
            ->expects($this->atLeastOnce())
            ->method('exec')
            ->with('SELECT "test_table"."id","test", "date" FROM "test_table" WHERE "condition" > 2')
            ->willReturn($result)
        ;

        $databaseConnection = new DatabaseConnection('pgsql');
        $databaseConnection->setPdo($pdoConnection);

        $this->assertSame(
            $result,
            $databaseConnection->exec(
                'SELECT {{test_table}}.{{id}},{{test}}, {{date}} FROM {{test_table}} WHERE {{condition}} > 2'
            )
        );
    }

    public static function provideExecCases(): iterable
    {
        return [
            [false],
            [0],
            [2],
        ];
    }

    #[DataProvider('provideQueryCases')]
    public function testQuery($result): void
    {
        $pdoConnection = $this->createMock(PDO::class);

        $pdoConnection
            ->expects($this->atLeastOnce())
            ->method('getAttribute')
            ->with(PDO::ATTR_DRIVER_NAME)
            ->willReturn(DatabaseManager::POSTGRESQL_TYPE)
        ;

        $pdoConnection
            ->expects($this->atLeastOnce())
            ->method('query')
            ->with('SELECT "test_table"."id","test", "date" FROM "test_table" WHERE "condition" > 2')
            ->willReturn($result)
        ;

        $databaseConnection = new DatabaseConnection('pgsql');
        $databaseConnection->setPdo($pdoConnection);

        $this->assertSame(
            $result,
            $databaseConnection->query(
                'SELECT {{test_table}}.{{id}},{{test}}, {{date}} FROM {{test_table}} WHERE {{condition}} > 2'
            )
        );
    }

    public static function provideQueryCases(): iterable
    {
        return [
            [false],
            [new PDOStatement()],
        ];
    }

    #[DataProvider('booleanResultDataProvider')]
    public function testBeginTransaction(bool $result): void
    {
        $pdoConnection = $this->createStub(PDO::class);

        $pdoConnection
            ->method('beginTransaction')
            ->willReturn($result)
        ;

        $databaseConnection = new DatabaseConnection('any');
        $databaseConnection->setPdo($pdoConnection);

        $this->assertSame($result, $databaseConnection->beginTransaction());
    }

    #[DataProvider('booleanResultDataProvider')]
    public function testCommit(bool $result): void
    {
        $pdoConnection = $this->createStub(PDO::class);

        $pdoConnection
            ->method('commit')
            ->willReturn($result)
        ;

        $databaseConnection = new DatabaseConnection('any');
        $databaseConnection->setPdo($pdoConnection);

        $this->assertSame($result, $databaseConnection->commit());
    }

    #[DataProvider('booleanResultDataProvider')]
    public function testRollback(bool $result): void
    {
        $pdoConnection = $this->createStub(PDO::class);

        $pdoConnection
            ->method('rollback')
            ->willReturn($result)
        ;

        $databaseConnection = new DatabaseConnection('any');
        $databaseConnection->setPdo($pdoConnection);

        $this->assertSame($result, $databaseConnection->rollBack());
    }

    #[DataProvider('booleanResultDataProvider')]
    public function testInTransaction(bool $result): void
    {
        $pdoConnection = $this->createStub(PDO::class);

        $pdoConnection
            ->method('inTransaction')
            ->willReturn($result)
        ;

        $databaseConnection = new DatabaseConnection('any');
        $databaseConnection->setPdo($pdoConnection);

        $this->assertSame($result, $databaseConnection->inTransaction());
    }

    public static function booleanResultDataProvider(): iterable
    {
        return [
            [true],
            [false],
        ];
    }
}
