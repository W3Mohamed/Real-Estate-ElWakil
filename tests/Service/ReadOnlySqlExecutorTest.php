<?php

namespace App\Tests\Service;

use App\Service\ReadOnlySqlExecutor;
use App\Service\SqlQueryValidator;
use App\Service\SqlValidationException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use PhpMyAdmin\SqlParser\Parser;
use PhpMyAdmin\SqlParser\Statements\SelectStatement;
use PHPUnit\Framework\TestCase;

class ReadOnlySqlExecutorTest extends TestCase
{
    public function testAddsServerSideLimitAndReturnsColumnsAndRows(): void
    {
        $result = $this->createMock(Result::class);
        $result->expects(self::once())
            ->method('fetchAllNumeric')
            ->willReturn([[7, 'Appartement']]);

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('executeQuery')
            ->with(self::callback(static function (string $sql): bool {
                $parser = new Parser($sql, true);
                $statement = $parser->statements[0] ?? null;

                return $statement instanceof SelectStatement
                    && $statement->limit !== null
                    && (int) $statement->limit->rowCount === 100;
            }))
            ->willReturn($result);

        $executor = new ReadOnlySqlExecutor($connection, new SqlQueryValidator());
        $response = $executor->execute('SELECT b.id, b.libelle FROM bien AS b');

        self::assertSame(['b.id', 'b.libelle'], $response['columns']);
        self::assertSame([[7, 'Appartement']], $response['rows']);
        self::assertStringContainsString('LIMIT', strtoupper($response['sql']));
    }

    public function testClampsGeneratedLimitToOneHundredRows(): void
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchAllNumeric')->willReturn([]);

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('executeQuery')
            ->with(self::callback(static function (string $sql): bool {
                $parser = new Parser($sql, true);
                $statement = $parser->statements[0] ?? null;

                return $statement instanceof SelectStatement
                    && $statement->limit !== null
                    && (int) $statement->limit->rowCount === 100;
            }))
            ->willReturn($result);

        $executor = new ReadOnlySqlExecutor($connection, new SqlQueryValidator());
        $executor->execute('SELECT id FROM bien LIMIT 5000');
    }

    public function testExecutesAnAllowlistedUnionWithTheServerSideLimit(): void
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchAllNumeric')->willReturn([]);

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('executeQuery')
            ->with(self::callback(static function (string $sql): bool {
                $parser = new Parser($sql, true);
                $statement = $parser->statements[0] ?? null;

                return $statement instanceof SelectStatement
                    && count($statement->union) === 1
                    && $statement->limit !== null
                    && (int) $statement->limit->rowCount === 100;
            }))
            ->willReturn($result);

        $executor = new ReadOnlySqlExecutor($connection, new SqlQueryValidator());
        $response = $executor->execute(
            'SELECT b.id FROM bien AS b UNION ALL SELECT c.id FROM clients AS c',
        );

        self::assertStringContainsString('UNION ALL', strtoupper($response['sql']));
    }

    public function testDoesNotExecuteUpdateStatements(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('executeQuery');
        $this->expectException(SqlValidationException::class);

        (new ReadOnlySqlExecutor($connection, new SqlQueryValidator()))
            ->execute('UPDATE bien SET prix = 40000 WHERE id = 4');
    }
}
