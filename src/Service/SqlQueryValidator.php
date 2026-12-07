<?php

namespace App\Service;

use PhpMyAdmin\SqlParser\Components\Expression;
use PhpMyAdmin\SqlParser\Components\JoinKeyword;
use PhpMyAdmin\SqlParser\Exceptions\LexerException;
use PhpMyAdmin\SqlParser\Exceptions\ParserException;
use PhpMyAdmin\SqlParser\Parser;
use PhpMyAdmin\SqlParser\Statement;
use PhpMyAdmin\SqlParser\Statements\DeleteStatement;
use PhpMyAdmin\SqlParser\Statements\SelectStatement;
use PhpMyAdmin\SqlParser\Statements\UpdateStatement;
use PhpMyAdmin\SqlParser\Token;
use PhpMyAdmin\SqlParser\TokenType;

final class SqlQueryValidator
{
    private const TABLE_COLUMNS = [
        'bien' => [
            'id', 'type_id', 'libelle', 'prix', 'transaction', 'adresse', 'piece', 'superficie',
            'etage', 'description', 'wilaya_id', 'commune_id', 'bain', 'telephone', 'date_creation', 'papier',
        ],
        'clients' => [
            'id', 'nom', 'telephone', 'budjet_min', 'budjet_max', 'commune_id', 'created_at', 'paiement', 'transaction',
        ],
        'clients_bien' => ['clients_id', 'bien_id'],
        'clients_type' => ['clients_id', 'type_id'],
        'clients_wilaya' => ['clients_id', 'wilaya_id'],
        'commune' => ['id', 'code_postal', 'nom', 'wilaya_id'],
        'wilaya' => ['id', 'code', 'nom'],
        'type' => ['id', 'libelle', 'icon'],
        'images' => ['id', 'bien_id', 'image'],
        'facebook' => ['id', 'bien_id', 'lien'],
    ];

    private const UPDATE_TABLES = [
        'bien', 'clients', 'clients_bien', 'clients_type', 'clients_wilaya',
    ];

    private const DELETE_TABLES = [
        'bien', 'clients', 'clients_bien', 'clients_type', 'clients_wilaya', 'images', 'facebook',
    ];

    private const SAFE_FUNCTIONS = [
        'abs', 'avg', 'cast', 'coalesce', 'count', 'curdate', 'current_date', 'current_time',
        'current_timestamp', 'date', 'datediff', 'day', 'if', 'ifnull', 'lower', 'max', 'min',
        'month', 'now', 'nullif', 'round', 'sum', 'timestampdiff', 'upper', 'year',
    ];

    private const SQL_PREDICATE_KEYWORDS = ['in'];

    public function validate(string $sql): string
    {
        return $this->validateQuery($sql, false);
    }

    public function validateSelectOnly(string $sql): string
    {
        return $this->validateQuery($sql, true);
    }

    private function validateQuery(string $sql, bool $selectOnly): string
    {
        $sql = trim($sql);
        if ($sql === '') {
            throw new SqlValidationException('La requête SQL est vide.');
        }

        try {
            $parser = new Parser($sql, true);
        } catch (LexerException|ParserException $exception) {
            throw new SqlValidationException('La syntaxe SQL générée est invalide.', 0, $exception);
        }

        if ($parser->errors !== [] || count($parser->statements) !== 1) {
            throw new SqlValidationException('Une seule instruction SQL valide est autorisée.');
        }

        $statement = $parser->statements[0];
        if ($statement instanceof SelectStatement) {
            $operation = 'select';
            $this->validateSelect($statement);
        } elseif ($statement instanceof UpdateStatement) {
            if ($selectOnly) {
                throw new SqlValidationException('Seules les requêtes SELECT peuvent être exécutées.');
            }
            $operation = 'update';
            $this->validateUpdate($statement);
        } elseif ($statement instanceof DeleteStatement) {
            if ($selectOnly) {
                throw new SqlValidationException('Seules les requêtes SELECT peuvent être exécutées.');
            }
            $operation = 'delete';
            $this->validateDelete($statement);
        } else {
            throw new SqlValidationException('Seules les requêtes SELECT, UPDATE et DELETE sont autorisées.');
        }

        $tableExpressions = $this->getTableExpressions($statement);
        if ($tableExpressions === []) {
            throw new SqlValidationException('La requête doit utiliser au moins une table autorisée.');
        }

        $tables = [];
        $tableAliases = [];
        $allowedTables = $this->getAllowedTables($operation);
        foreach ($tableExpressions as $expression) {
            if (
                !$expression instanceof Expression
                || $expression->database !== null
                || !is_string($expression->table)
                || $expression->table === ''
            ) {
                throw new SqlValidationException('Les sous-requêtes et les tables qualifiées ne sont pas autorisées.');
            }

            $table = strtolower($expression->table);
            if (!isset(self::TABLE_COLUMNS[$table]) || !isset($allowedTables[$table])) {
                throw new SqlValidationException(sprintf('La table « %s » n’est pas autorisée pour cette opération.', $table));
            }

            $tables[$table] = true;
            if ($expression->alias !== null && $expression->alias !== '') {
                $alias = strtolower($expression->alias);
                if (isset($tableAliases[$alias]) && $tableAliases[$alias] !== $table) {
                    throw new SqlValidationException('Les alias de tables doivent être uniques.');
                }
                $tableAliases[$alias] = $table;
            }
        }

        foreach ($tableAliases as $alias => $table) {
            if (isset($tables[$alias]) && $alias !== $table) {
                throw new SqlValidationException('Un alias ne peut pas masquer une autre table.');
            }
        }

        $allowedIdentifiers = [];
        foreach (array_keys($tables) as $table) {
            foreach (self::TABLE_COLUMNS[$table] as $column) {
                $allowedIdentifiers[$column] = true;
            }
            $allowedIdentifiers[$table] = true;
        }
        foreach (array_keys($tableAliases) as $alias) {
            $allowedIdentifiers[$alias] = true;
        }

        if ($statement instanceof SelectStatement) {
            foreach ($statement->expr as $expression) {
                if (!$expression instanceof Expression) {
                    continue;
                }

                $projection = trim((string) $expression->expr);
                if (
                    $expression->function === null
                    && ($projection === '*' || str_ends_with($projection, '.*'))
                ) {
                    throw new SqlValidationException('SELECT * est interdit ; indique explicitement les colonnes souhaitées.');
                }

                if ($expression->alias !== null && $expression->alias !== '') {
                    $alias = strtolower($expression->alias);
                    if (in_array($alias, ['password', 'roles', 'user', 'promoteur'], true)) {
                        throw new SqlValidationException('Cet alias de colonne n’est pas autorisé.');
                    }
                    $allowedIdentifiers[$alias] = true;
                }
            }
        }

        foreach (self::SAFE_FUNCTIONS as $function) {
            $allowedIdentifiers[$function] = true;
        }

        $this->validateIdentifiers($parser, $allowedIdentifiers);

        if ($statement instanceof UpdateStatement) {
            $targetTable = array_key_first($tables);
            foreach ($statement->set ?? [] as $assignment) {
                $column = strtolower(trim($assignment->column, " \t\n\r\0\x0B`"));
                if (!in_array($column, self::TABLE_COLUMNS[$targetTable], true)) {
                    throw new SqlValidationException(sprintf('La colonne « %s » ne peut pas être modifiée.', $column));
                }
            }
        }

        return $sql;
    }

    private function validateSelect(SelectStatement $statement): void
    {
        if (
            $statement->into !== null
            || $statement->procedure !== null
            || $statement->union !== []
            || ($statement->endOptions?->options ?? []) !== []
        ) {
            throw new SqlValidationException('Cette option SELECT n’est pas autorisée.');
        }

        foreach ($statement->options?->options ?? [] as $option => $value) {
            if (!in_array(strtoupper((string) $option), ['ALL', 'DISTINCT'], true)) {
                throw new SqlValidationException('Cette option SELECT n’est pas autorisée.');
            }
        }
    }

    private function validateUpdate(UpdateStatement $statement): void
    {
        if ($statement->join !== null && $statement->join !== []) {
            throw new SqlValidationException('Les UPDATE avec jointures ne sont pas autorisés.');
        }

        if ($statement->where === null || $statement->where === []) {
            throw new SqlValidationException('Toute requête UPDATE doit contenir une clause WHERE.');
        }
    }

    private function validateDelete(DeleteStatement $statement): void
    {
        if (
            ($statement->join ?? []) !== []
            || ($statement->using ?? null) !== null
            || ($statement->columns ?? []) !== []
        ) {
            throw new SqlValidationException('Les DELETE multi-tables ne sont pas autorisés.');
        }

        if ($statement->where === null || $statement->where === []) {
            throw new SqlValidationException('Toute requête DELETE doit contenir une clause WHERE.');
        }
    }

    /**
     * @return Expression[]
     */
    private function getTableExpressions(Statement $statement): array
    {
        if ($statement instanceof SelectStatement) {
            $expressions = $statement->from;
            foreach ($statement->join ?? [] as $join) {
                if (!$join instanceof JoinKeyword || !$join->expr instanceof Expression) {
                    throw new SqlValidationException('La jointure générée est invalide.');
                }
                $expressions[] = $join->expr;
            }

            return $expressions;
        }

        if ($statement instanceof UpdateStatement) {
            if (count($statement->tables ?? []) !== 1) {
                throw new SqlValidationException('UPDATE doit cibler une seule table.');
            }

            return $statement->tables;
        }

        if ($statement instanceof DeleteStatement) {
            if (count($statement->from ?? []) !== 1) {
                throw new SqlValidationException('DELETE doit cibler une seule table.');
            }

            return $statement->from;
        }

        return [];
    }

    /**
     * @return array<string, bool>
     */
    private function getAllowedTables(string $operation): array
    {
        $tables = match ($operation) {
            'update' => self::UPDATE_TABLES,
            'delete' => self::DELETE_TABLES,
            default => array_keys(self::TABLE_COLUMNS),
        };

        return array_fill_keys($tables, true);
    }

    /**
     * @param array<string, bool> $allowedIdentifiers
     */
    private function validateIdentifiers(Parser $parser, array $allowedIdentifiers): void
    {
        $tokens = $parser->list->tokens;
        $statementKeywords = ['SELECT', 'UPDATE', 'DELETE', 'INSERT', 'REPLACE', 'WITH'];
        $statementCount = 0;

        foreach ($tokens as $index => $token) {
            if ($token->type === TokenType::Comment) {
                throw new SqlValidationException('Les commentaires SQL sont interdits.');
            }

            if (
                $token->type === TokenType::Keyword
                && in_array($token->keyword, $statementKeywords, true)
                && ++$statementCount > 1
            ) {
                throw new SqlValidationException('Les sous-requêtes ne sont pas autorisées.');
            }

            if ($this->isThreePartIdentifier($tokens, $index)) {
                throw new SqlValidationException('Les noms de base de données qualifiés ne sont pas autorisés.');
            }

            if (
                $token->type === TokenType::Symbol
                && ($token->flags & (
                    Token::FLAG_SYMBOL_VARIABLE
                    | Token::FLAG_SYMBOL_USER
                    | Token::FLAG_SYMBOL_SYSTEM
                    | Token::FLAG_SYMBOL_PARAMETER
                )) !== 0
            ) {
                throw new SqlValidationException('Les variables SQL ne sont pas autorisées.');
            }

            if ($token->type === TokenType::Keyword && ($token->flags & Token::FLAG_KEYWORD_FUNCTION) !== 0) {
                if (in_array(strtolower((string) $token->keyword), self::SQL_PREDICATE_KEYWORDS, true)) {
                    continue;
                }

                $this->assertSafeFunction((string) $token->keyword);
                continue;
            }

            if (!in_array($token->type, [TokenType::Symbol, TokenType::None], true)) {
                continue;
            }

            $identifier = strtolower((string) $token->value);
            if ($identifier === '') {
                continue;
            }

            if ($this->isFunctionCall($tokens, $index)) {
                $this->assertSafeFunction($identifier);
                continue;
            }

            if (!isset($allowedIdentifiers[$identifier])) {
                throw new SqlValidationException(sprintf('La table ou colonne « %s » n’est pas autorisée.', $identifier));
            }
        }
    }

    /**
     * @param Token[] $tokens
     */
    private function isFunctionCall(array $tokens, int $index): bool
    {
        $next = $this->nextSignificantTokenIndex($tokens, $index);

        return $next !== null
            && $tokens[$next]->type === TokenType::Operator
            && $tokens[$next]->value === '(';
    }

    /**
     * @param Token[] $tokens
     */
    private function isThreePartIdentifier(array $tokens, int $index): bool
    {
        $dot = $this->nextSignificantTokenIndex($tokens, $index);
        if ($dot === null || $tokens[$dot]->type !== TokenType::Operator || $tokens[$dot]->value !== '.') {
            return false;
        }

        $table = $this->nextSignificantTokenIndex($tokens, $dot);
        if ($table === null) {
            return false;
        }

        $secondDot = $this->nextSignificantTokenIndex($tokens, $table);

        return $secondDot !== null
            && $tokens[$secondDot]->type === TokenType::Operator
            && $tokens[$secondDot]->value === '.';
    }

    /**
     * @param Token[] $tokens
     */
    private function nextSignificantTokenIndex(array $tokens, int $index): ?int
    {
        for ($next = $index + 1, $count = count($tokens); $next < $count; ++$next) {
            if ($tokens[$next]->type !== TokenType::Whitespace) {
                return $next;
            }
        }

        return null;
    }

    private function assertSafeFunction(string $function): void
    {
        if (!in_array(strtolower($function), self::SAFE_FUNCTIONS, true)) {
            throw new SqlValidationException(sprintf('La fonction SQL « %s » n’est pas autorisée.', $function));
        }
    }
}
