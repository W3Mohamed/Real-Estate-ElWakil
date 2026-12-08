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

    public function testAcceptsClientCommuneJoinUsingTheForeignKeyColumn(): void
    {
        $sql = "SELECT c.id, c.nom, co.nom AS commune FROM clients AS c "
            ."LEFT JOIN commune AS co ON co.id = c.commune_id "
            ."WHERE c.`transaction` = 'achat'";

        self::assertSame($sql, (new SqlQueryValidator())->validateSelectOnly($sql));
    }

    public function testAcceptsSensitiveColumnsWhenExplicitlySelected(): void
    {
        $sql = 'SELECT u.password, u.roles FROM `user` AS u';

        self::assertSame($sql, (new SqlQueryValidator())->validateSelectOnly($sql));
    }

    public function testAcceptsUnionAcrossAllowlistedTables(): void
    {
        $sql = 'SELECT b.id FROM bien AS b UNION SELECT c.id FROM clients AS c';

        self::assertSame($sql, (new SqlQueryValidator())->validateSelectOnly($sql));
    }

    public function testAcceptsUnionAllAcrossAllowlistedTables(): void
    {
        $sql = 'SELECT b.id FROM bien AS b UNION ALL SELECT c.id FROM clients AS c';

        self::assertSame($sql, (new SqlQueryValidator())->validateSelectOnly($sql));
    }

    public function testAcceptsUnionDistinctAcrossAllowlistedTables(): void
    {
        $sql = 'SELECT b.id FROM bien AS b UNION DISTINCT SELECT c.id FROM clients AS c';

        self::assertSame($sql, (new SqlQueryValidator())->validateSelectOnly($sql));
    }

    public function testAcceptsClientAndPropertyMatchingCriteria(): void
    {
        $sql = 'SELECT b.id, b.libelle, b.prix FROM bien AS b '
            .'JOIN clients AS c ON c.id = 4 '
            .'LEFT JOIN clients_type AS ct ON ct.clients_id = c.id AND ct.type_id = b.type_id '
            .'LEFT JOIN clients_wilaya AS cw ON cw.clients_id = c.id AND cw.wilaya_id = b.wilaya_id '
            .'WHERE b.prix BETWEEN c.budjet_min AND c.budjet_max '
            .'AND b.`transaction` = c.`transaction` '
            .'AND (c.commune_id = b.commune_id OR cw.clients_id IS NOT NULL) '
            .'AND ct.clients_id IS NOT NULL '
            .'ORDER BY b.date_creation DESC';

        self::assertSame($sql, (new SqlQueryValidator())->validate($sql));
    }

    public function testAcceptsSafeAggregateFunctions(): void
    {
        $sql = 'SELECT COUNT(*) AS total FROM bien';

        self::assertSame($sql, (new SqlQueryValidator())->validate($sql));
    }

    public function testAcceptsInPredicateForClientPropertyTypes(): void
    {
        $sql = "SELECT COUNT(*) FROM clients AS c "
            ."JOIN clients_type AS ct ON ct.clients_id = c.id "
            ."JOIN `type` AS t ON t.id = ct.type_id "
            ."WHERE c.`transaction` = 'achat' AND t.libelle IN ('villa', 'appartement')";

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
            'disallowed table' => ['SELECT id FROM unlisted_table'],
            'invented client commune table' => ['SELECT c.id FROM clients AS c JOIN clients_commune AS cc ON cc.clients_id = c.id'],
            'unknown column' => ['SELECT password FROM bien'],
            'multiple statements' => ['SELECT id FROM bien; DELETE FROM bien WHERE id = 1'],
            'sql comment' => ['SELECT id FROM bien -- comment'],
            'unsafe function' => ['SELECT SLEEP(5) FROM bien'],
            'outfile' => ["SELECT id INTO OUTFILE 'export.txt' FROM bien"],
            'database-qualified identifier' => ['SELECT bien.bien.id FROM bien'],
            'subquery' => ['SELECT id FROM bien WHERE id IN (SELECT id FROM clients)'],
            'subquery inside union branch' => ['SELECT id FROM bien UNION SELECT id FROM clients WHERE id IN (SELECT id FROM clients)'],
            'union disallowed table' => ['SELECT id FROM bien UNION SELECT id FROM clients_commune'],
            'union unknown column' => ['SELECT id FROM bien UNION SELECT password FROM clients'],
            'union unequal columns' => ['SELECT id FROM bien UNION SELECT id, nom FROM clients'],
            'intersect' => ['SELECT id FROM bien INTERSECT SELECT id FROM clients'],
            'except' => ['SELECT id FROM bien EXCEPT SELECT id FROM clients'],
            'update without where' => ['UPDATE bien SET prix = 40000'],
            'delete without where' => ['DELETE FROM bien'],
            'write to read-only table' => ["UPDATE images SET image = 'x' WHERE id = 1"],
            'insert' => ['INSERT INTO bien (libelle) VALUES (\'test\')'],
        ];
    }
}
