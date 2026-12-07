<?php

namespace App\Tests\Service;

use App\Service\SqlQueryValidator;
use App\Service\SqlValidationException;
use PHPUnit\Framework\TestCase;

class SqlQueryValidatorTest extends TestCase
{
    public function testAcceptsAnAllowlistedSelectWithExplicitColumns(): void
    {
        $sql = 'SELECT b.id, b.libelle, b.prix FROM bien AS b WHERE b.prix > 30000 LIMIT 100';

        self::assertSame($sql, (new SqlQueryValidator())->validate($sql));
    }

    public function testAcceptsAnAllowlistedJoin(): void
    {
        $sql = 'SELECT b.id, b.libelle FROM bien AS b JOIN clients_bien AS cb ON b.id = cb.bien_id WHERE cb.clients_id = 4';

        self::assertSame($sql, (new SqlQueryValidator())->validate($sql));
    }

    public function testAcceptsWritesOnlyWhenTargetingOneAllowedTableWithAWhereClause(): void
    {
        $validator = new SqlQueryValidator();

        self::assertSame(
            'UPDATE bien SET prix = 40000 WHERE id = 4',
            $validator->validate('UPDATE bien SET prix = 40000 WHERE id = 4'),
        );
        self::assertSame(
            'DELETE FROM images WHERE id = 5',
            $validator->validate('DELETE FROM images WHERE id = 5'),
        );
    }

    /** @dataProvider invalidQueries */
    public function testRejectsUnsafeOrUnsupportedQueries(string $sql): void
    {
        $this->expectException(SqlValidationException::class);

        (new SqlQueryValidator())->validate($sql);
    }

    public static function invalidQueries(): array
    {
        return [
            'select star' => ['SELECT * FROM bien'],
            'qualified select star' => ['SELECT bien.* FROM bien'],
            'disallowed table' => ['SELECT id FROM user'],
            'unknown column' => ['SELECT password FROM bien'],
            'multiple statements' => ['SELECT id FROM bien; DELETE FROM bien WHERE id = 1'],
            'sql comment' => ['SELECT id FROM bien -- comment'],
            'unsafe function' => ['SELECT SLEEP(5) FROM bien'],
            'subquery' => ['SELECT id FROM bien WHERE id IN (SELECT id FROM clients)'],
            'update without where' => ['UPDATE bien SET prix = 40000'],
            'delete without where' => ['DELETE FROM bien'],
            'insert' => ['INSERT INTO bien (libelle) VALUES (\'test\')'],
        ];
    }
}
