<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use PhpMyAdmin\SqlParser\Components\Expression;
use PhpMyAdmin\SqlParser\Components\Limit;
use PhpMyAdmin\SqlParser\Parser;
use PhpMyAdmin\SqlParser\Statements\SelectStatement;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class ReadOnlySqlExecutor
{
    private const MAX_ROWS = 100;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.ai_reader_connection')]
        private readonly Connection $connection,
        private readonly SqlQueryValidator $validator,
    ) {
    }

    /**
     * @return array{sql: string, columns: list<string>, rows: list<list<mixed>>}
     */
    public function execute(string $sql): array
    {
        $sql = $this->validator->validateSelectOnly($sql);
        $parser = new Parser($sql, true);
        $statement = $parser->statements[0] ?? null;
        if (!$statement instanceof SelectStatement) {
            throw new SqlValidationException('Seules les requêtes SELECT peuvent être exécutées.');
        }

        $this->applyRowLimit($statement);
        $limitedSql = $statement->build();
        $columns = $this->getColumnNames($statement);

        try {
            $rows = $this->connection->executeQuery($limitedSql)->fetchAllNumeric();
        } catch (DbalException $exception) {
            throw new ReadOnlySqlExecutionException(
                'La lecture de la base de données a échoué. Vérifiez la connexion en lecture seule et la requête.',
                0,
                $exception,
            );
        }

        return [
            'sql' => $limitedSql,
            'columns' => $columns,
            'rows' => $rows,
        ];
    }

    private function applyRowLimit(SelectStatement $statement): void
    {
        $limit = $statement->limit;
        if ($limit === null) {
            $statement->limit = new Limit(self::MAX_ROWS);
            return;
        }

        $rowCount = (string) $limit->rowCount;
        $offset = (string) $limit->offset;
        if (!ctype_digit($rowCount) || !ctype_digit($offset)) {
            throw new SqlValidationException('La clause LIMIT doit utiliser des nombres entiers.');
        }

        $statement->limit = new Limit(
            min((int) $rowCount, self::MAX_ROWS),
            (int) $offset,
        );
    }

    /**
     * @return list<string>
     */
    private function getColumnNames(SelectStatement $statement): array
    {
        $columns = [];
        foreach ($statement->expr as $expression) {
            if (!$expression instanceof Expression) {
                throw new SqlValidationException('Les colonnes sélectionnées sont invalides.');
            }

            $columns[] = $expression->alias ?? trim((string) $expression->expr);
        }

        return $columns;
    }
}
