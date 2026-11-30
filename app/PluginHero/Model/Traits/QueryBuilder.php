<?php

declare(strict_types=1);

namespace BeycanPress\CryptoPayLite\PluginHero\Model\Traits;

trait QueryBuilder
{
    /**
     * @var string|null
     */
    private ?string $queryText = null;

    /**
     * @var array<mixed>
     */
    private array $parameters = [];

    /**
     * @param string|null $alias
     * @return self
     */
    protected function createQuery(?string $alias = null): self
    {
        $query = " SELECT * FROM $this->tableName ";
        $this->parameters = [];

        if (!is_null($alias)) {
            $query .= " AS $alias ";
        }

        $this->queryText = $query;
        return $this;
    }

    /**
     * @param string ...$columns
     * @return self
     */
    protected function select(string ...$columns): self
    {
        $this->queryText = str_ireplace('*', implode(', ', $columns), $this->queryText);
        return $this;
    }

    /**
     * @param string $tableName
     * @param string $alias
     * @param string $predicate
     * @return self
     */
    protected function innerJoin(string $tableName, string $alias, string $predicate): self
    {
        $this->addJoin($tableName, $alias, $predicate, 'INNER');
        return $this;
    }

    /**
     * @param string $tableName
     * @param string $alias
     * @param string $predicate
     * @return self
     */
    protected function leftJoin(string $tableName, string $alias, string $predicate): self
    {
        $this->addJoin($tableName, $alias, $predicate, 'LEFT');
        return $this;
    }

    /**
     * @param string $tableName
     * @param string $alias
     * @param string $predicate
     * @return self
     */
    protected function rightJoin(string $tableName, string $alias, string $predicate): self
    {
        $this->addJoin($tableName, $alias, $predicate, 'RIGHT');
        return $this;
    }

    /**
     * @param string $tableName
     * @param string $alias
     * @param string $predicate
     * @return self
     */
    protected function fullJoin(string $tableName, string $alias, string $predicate): self
    {
        $this->addJoin($tableName, $alias, $predicate, 'FULL');
        return $this;
    }

    /**
     * @param string $predicate
     * @param mixed $parameter
     * @return self
     */
    protected function where(string $predicate, mixed $parameter = null): self
    {
        $this->addWhere($predicate, $parameter);
        return $this;
    }

    /**
     * @param string $predicate
     * @param mixed $parameter
     * @return self
     */
    protected function andWhere(string $predicate, mixed $parameter = null): self
    {
        $this->addWhere($predicate, $parameter, 'AND');
        return $this;
    }

    /**
     * @param string $predicate
     * @param mixed $parameter
     * @return self
     */
    protected function orWhere(string $predicate, mixed $parameter = null): self
    {
        $this->addWhere($predicate, $parameter, 'OR');
        return $this;
    }

    /**
     * @param array<mixed> $predicates
     * @return self
     */
    protected function parsePredicates(array $predicates): self
    {
        $type = 'AND';
        $operators = ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'IN', 'NOT IN', 'IS', 'IS NOT', 'BETWEEN'];

        foreach ($predicates as $columnName => $parameter) {
            $condition = '=';
            $isPredicate = is_array($parameter);

            if ($isPredicate && is_int($columnName)) {
                $predicate = $parameter;
                $columnName = $predicate[0];
                $condition = mb_strtoupper($predicate[1], 'UTF-8');
                $parameter = $predicate[2];
                $type = isset($predicate[3]) ? mb_strtoupper($predicate[3], 'UTF-8') : $type;
                $type = 'OR' === $type ? 'OR' : 'AND';
            } else {
                $type = 'AND';
            }

            // Column and operator end up in the SQL text, where prepare() cannot protect them. An array under a
            // column name is no predicate: only a request can put it there. Nothing matches any of these.
            if (
                !array_key_exists($columnName, $this->columns)
                || !in_array($condition, $operators, true)
                || is_array($parameter) !== in_array($condition, ['IN', 'NOT IN', 'BETWEEN'], true)
            ) {
                $this->addWhere('1 = 0', null, $type);
                continue;
            }

            $parameterType = $this->getParameterType($parameter);
            if ('IN' == $condition || 'NOT IN' == $condition) {
                if (empty($parameter)) {
                    continue;
                }
                $parameter = array_map('strval', array_values($parameter));
                $parameterType = '(' . implode(',', array_fill(0, count($parameter), '%s')) . ')';
            } elseif ('LIKE' == $condition) {
                $parameterType = '%s';
                $parameter = '%' . $this->db->esc_like((string) $parameter) . '%';
            } elseif ('BETWEEN' == $condition) {
                $parameter = array_values($parameter);
                $parameterType = $this->getParameterType($parameter[0])
                . ' AND ' . $this->getParameterType($parameter[1]);
            } elseif ($isPredicate && 'NULL' == $parameterType) {
                $parameter = null;
            }

            $this->addWhere("`$columnName` $condition $parameterType", $parameter, $type);
        }

        return $this;
    }

    /**
     * @param string $tableName
     * @param string $alias
     * @param string $operator
     * @param string $type
     * @return void
     */
    protected function addJoin(string $tableName, string $alias, string $operator, string $type): void
    {
        $this->queryText .= " $type JOIN $tableName AS $alias ON $operator ";
    }

    /**
     * @param string $predicate
     * @param mixed $parameter
     * @param string $type
     * @return void
     */
    protected function addWhere(string $predicate, mixed $parameter, string $type = 'AND'): void
    {
        if (!is_null($parameter)) {
            $this->setParameter($parameter);
        }

        if (false === strpos($this->queryText, 'WHERE')) {
            $type = 'WHERE';
        }

        $this->queryText .= " $type $predicate ";
    }

    /**
     * @param mixed $parameter
     * @return void
     */
    protected function setParameter(mixed $parameter): void
    {
        if (is_array($parameter)) {
            $this->parameters = array_merge($this->parameters, $parameter);
            return;
        } elseif (is_bool($parameter)) {
            $parameter = $parameter ? 1 : 0;
        }

        $this->parameters[] = $parameter;
    }

    /**
     * @param mixed $parameter
     * @return string
     */
    protected function getParameterType(mixed $parameter): string
    {
        if ('NULL' == $parameter) {
            return 'NULL';
        }

        if (is_string($parameter) || is_array($parameter)) {
            return '%s';
        } elseif (is_float($parameter)) {
            return '%f';
        } elseif (is_int($parameter) || is_bool($parameter)) {
            return '%d';
        } else {
            return '%%';
        }
    }

    /**
     * @param int $number
     * @return self
     */
    protected function limit(int $number): self
    {
        $this->parameters[] = $number;
        $this->queryText .= " LIMIT %d ";
        return $this;
    }

    /**
     * @param int $number
     * @return self
     */
    protected function offset(int $number): self
    {
        $this->parameters[] = $number;
        $this->queryText .= " OFFSET %d ";
        return $this;
    }

    /**
     * @param string ...$columns
     * @return self
     */
    protected function groupBy(string ...$columns): self
    {
        $this->queryText .= " GROUP BY " . implode(', ', $columns) . " ";
        return $this;
    }

    /**
     * @param string $column
     * @param string $predicate
     * @return self
     */
    protected function orderBy(string $column, string $predicate): self
    {
        // Both end up in the SQL text, where prepare() cannot protect them:
        // only a column of this table and ASC/DESC are accepted.
        if (!array_key_exists($column, $this->columns)) {
            $column = 'id';
        }

        $predicate = 'ASC' === strtoupper($predicate) ? 'ASC' : 'DESC';
        $this->queryText .= " ORDER BY `$column` $predicate ";
        return $this;
    }

    /**
     * @return string
     */
    protected function getQuery(): string
    {
        return $this->queryText;
    }

    /**
     * @return array<mixed>
     */
    protected function getParameters(): array
    {
        return $this->parameters;
    }
}
