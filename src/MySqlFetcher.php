<?php
/**
 * User: Raphael Pelissier
 * Date: 20-09-21
 * Time: 11:07
 */

namespace Fetcher;


use Exception;
use Fetcher\Field\Field;
use Fetcher\Field\Conjunction;
use Fetcher\Field\FieldType;
use Fetcher\Field\GroupField;
use Fetcher\Field\ObjectField;
use Fetcher\Field\Operator;
use Fetcher\Field\SubFetchField;
use Fetcher\Join\Join;
use PDO;

abstract class MySqlFetcher extends BaseFetcher
{
    static mixed $connection = null;
    static ?\Closure $connectionFactory = null;
    static ?\Closure $postExecutionCallback = null;

    /**
     * @param PDO|\Closure $connection PDO instance or closure that returns one
     * @throws Exception
     */
    public static function setConnection($connection, ?\Closure $postExecutionCall = null): void
    {
        if ($connection instanceof \Closure) {
            static::$connectionFactory = $connection;
            static::$connection = null;
        } elseif ($connection instanceof PDO) {
            static::$connection = $connection;
            static::$connectionFactory = null;
        } else {
            throw new Exception('invalid connection type');
        }
        static::$postExecutionCallback = $postExecutionCall;
    }

    protected static function resolveConnection(): PDO
    {
        if (static::$connection === null && static::$connectionFactory !== null) {
            static::$connection = (static::$connectionFactory)();
        }

        return static::$connection ?? throw new Exception('Connection not set');
    }

    private const LOST_CONNECTION_MESSAGES = [
        'server has gone away',
        'Lost connection',
        'Error while sending',
        'Packets out of order',
        'Broken pipe',
        'Connection reset by peer',
        'Connection timed out',
        'Connection refused',
        'SSL connection has been closed unexpectedly',
        'decryption failed or bad record mac',
    ];

    private static function causedByLostConnection(\Throwable $e): bool
    {
        foreach (self::LOST_CONNECTION_MESSAGES as $message) {
            if (str_contains($e->getMessage(), $message)) {
                return true;
            }
        }
        return false;
    }

    private function runStatement(PDO $connection): array
    {
        $stmt = $connection->prepare($this->queryString);
        $stmt->execute($this->queryValues);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static array $queryTemplateCache = [];

    protected function buildQuery()
    {
        $this->subFetches = [];
        $this->prepareSubFetches($this->fieldGroup);

        $shapeKey = $this->getQueryShape($this->fieldGroup);

        if (isset(self::$queryTemplateCache[$shapeKey])) {
            $this->queryString = self::$queryTemplateCache[$shapeKey];
            $this->queryValues = $this->extractValues($this->fieldGroup);
            return;
        }

        $values = [];

        $selectString   = $this->getSelectString();
        $joinString     = $this->getJoinString();
        $whereString    = $this->getWhereString($values);
        $limitString    = $this->take?' LIMIT '.$this->take:'';
        $offsetString    = $this->skip?' OFFSET '.$this->skip:'';
        $groupString    = $this->getGroupByString();
        $orderByString  = $this->getOrderByString();

        $query = "SELECT " . $selectString . " FROM " . "`$this->table`" . $joinString . $whereString . $groupString . $orderByString . $limitString . $offsetString;

        $this->queryString = $query;
        $this->queryValues = $values;

        if (!$this->isValidBuild()) {
            throw new Exception();
        }

        self::$queryTemplateCache[$shapeKey] = $this->queryString;
    }

    private function getQueryShape(GroupField $fieldGroup): string
    {
        $fieldShape = $this->getFieldGroupShape($fieldGroup);

        $parts = [
            static::class,
            implode(',', $this->select),
            $this->take,
            $this->skip,
            $this->orderByDirection,
            $this->orderByFields !== null ? json_encode($this->orderByFields) : '',
            $this->groupByFields !== null ? json_encode($this->groupByFields) : '',
            $fieldShape,
        ];

        return md5(implode('|', $parts));
    }

    private function getFieldGroupShape(GroupField $group): string
    {
        $parts = [$group->getConjunction()];
        foreach ($group->getFields() as $field) {
            if ($field instanceof SubFetchField) {
                $parts[] = 'SUB:' . $field->getName() . ':' . $field->getMethod();
                continue;
            } elseif ($field instanceof ObjectField) {
                $shape = $field->getField() . $field->getOperator();
                if (is_array($field->getValue())) {
                    $shape .= '[' . count($field->getValue()) . ']';
                } elseif ($field->getValue() === null) {
                    $shape .= 'NULL';
                }
                if ($field->getJoin() !== null) {
                    $shape .= '@' . $field->getJoin()->getPathAs();
                }
                if ($field->getValueJoin() !== null) {
                    $shape .= '#' . $field->getValueJoin()->getPathAs();
                }
                $parts[] = $shape;
            } elseif ($field instanceof GroupField) {
                $parts[] = '(' . $this->getFieldGroupShape($field) . ')';
            }
        }
        return implode(',', $parts);
    }

    private function extractValues(GroupField $group): array
    {
        $values = [];
        $this->collectValues($group, $values);
        return $values;
    }

    private function collectValues(Field $field, array &$values): void
    {
        if ($field instanceof ObjectField) {
            if (Operator::IsFieldOperator($field->getOperator())) {
                return;
            }
            if ($field->getValue() === null &&
                ($field->getOperator() === Operator::EQUALS || $field->getOperator() === Operator::NOT_EQUALS)) {
                return;
            }
            if (is_array($field->getValue())) {
                foreach ($field->getValue() as $v) {
                    $values[] = $v;
                }
            } else {
                $values[] = $field->getValue();
            }
        } elseif ($field instanceof GroupField) {
            foreach ($field->getFields() as $f) {
                $this->collectValues($f, $values);
            }
        }
    }

    private function prepareSubFetches(GroupField $group): void
    {
        foreach ($group->getFields() as $field) {
            if ($field instanceof SubFetchField) {
                $fetcher = clone $field->getFetcher();

                if (!array_key_exists($field->getJoin()->getPathAs(), $fetcher->joinsToMake)) {
                    $fetcher->joinsToMake[$field->getJoin()->getPathAs()] = $field->getJoin();
                }

                $fieldGroup = new GroupField(Conjunction::AND, []);
                if (!$field->getFetcher()->fieldGroup->isEmpty()) {
                    $fieldGroup->addField($field->getFetcher()->fieldGroup);
                }

                $fetcher->fieldGroup = $fieldGroup;
                if ($field->getMethod() === 'count') {
                    $fetcher->select = [
                        $field->getFetcher()->table . '.' . $field->getFetcher()->key,
                        sprintf('`%s`.`%s` AS `%s`', $this->table, $this->key, $field->getColumnName())
                    ];
                } else {
                    $fetcher->select = $field->getFetcher()->select;
                    $fetcher->select[] = sprintf('`%s`.`%s` AS `%s`', $this->table, $this->key, $field->getColumnName());
                }

                $fetcher->groupByFields = [];

                $this->subFetches[$field->getAs() ?: $field->getName()] = [
                    $field,
                    $fetcher
                ];
            } elseif ($field instanceof GroupField) {
                $this->prepareSubFetches($field);
            }
        }
    }

    protected function executeQuery(): array
    {
        $subFetchedData = [];
        $subFetchFields = [];

        try
        {
            $connection = static::resolveConnection();
            $start = microtime(true);

            try {
                $list = $this->runStatement($connection);
            } catch (\Throwable $e) {
                if (static::$connectionFactory === null || $connection->inTransaction() || !static::causedByLostConnection($e)) {
                    throw $e;
                }
                static::$connection = null;
                $list = $this->runStatement(static::resolveConnection());
            }

            $time = (microtime(true) - $start) * 1000;
            if (static::$postExecutionCallback !== null) {
                call_user_func(static::$postExecutionCallback, $this->queryString, $this->queryValues, $time);
            }
        }
        catch (Exception $e)
        {
            throw new Exception(sprintf(
                "failed to execute query %s", $this->queryString
            ), (int) $e->getCode(), $e);
        }

        if (count($this->subFetches) > 0)
        {
            $keyField = $this->key;
            $keyType = $this->getFields()[$this->key];

            if ($keyType === FieldType::INT) {
                $primaryKeys = array_map(fn ($item) => (int) $item[$keyField], $list);
            } else {
                $primaryKeys = array_map(fn ($item) => $item[$keyField], $list);
            }

            if (count($primaryKeys) > 0)
            {
                foreach ($this->subFetches as $name => [$field, $subFetch]) {
                    /** @var MySqlFetcher $subFetch */
                    $subFetch = $subFetch->where(sprintf('%s.%s', $this->table, $this->key), 'IN', $primaryKeys);

                    $subFetchedData[$name] = [];
                    $subFetchFields[$name] = $field;

                    $subFetch->buildQuery();
                    $data = $subFetch->executeQuery();
                    foreach ($data as $item) {
                        $keyVal = $item[$field->getColumnName()];
                        unset($item[$field->getColumnName()]);
                        $subFetchedData[$name][$keyVal][] = $item;
                    }
                }

                foreach ($list as $index => $item)
                {
                    foreach ($this->subFetches as $name => [$field, $subFetch])
                    {
                        $subData = $subFetchedData[$name];
                        $hasKey = array_key_exists($item[$keyField], $subData);

                        $list[$index][$name] = match ($field->getMethod()) {
                            'count' => $hasKey ? count($subData[$item[$keyField]]) : 0,
                            'first' => $hasKey ? $subData[$item[$keyField]][0] : null,
                            'sum' => $hasKey ? array_reduce($subData[$item[$keyField]], fn ($c, $i) => $c+$i[$field->getMethodField()], 0): 0,
                            default => $hasKey ? $subData[$item[$keyField]] : [],
                        };
                    }
                }
            }
        }

        return $list;
    }

    private function getSelectString()
    {
        return $this->select?implode(', ', $this->select):"`$this->table`".'.*';
    }

    private function getJoinString()
    {
        $joinsMade = [];
        $joinString = '';

        usort($this->joinsToMake, function(Join $a, Join $b) {
            return $b->pathLength() - $a->pathLength();
        });

        foreach ($this->joinsToMake as $joinToMake) {
            $currentFetcher = $this;
            $tableFrom = $originalTableFrom = $this->table;
            $this->tableFetcherLookup[$tableFrom] = $this;

            $tablesAs = [];
            foreach ($joinToMake->getTables() as $tableTo) {
                $tableAs = $joinToMake->getTableAs($tableTo);
                $joinName = $joinToMake->getJoinName($originalTableFrom, $tableTo);
                $joinMethod = 'join'.$this->studly($joinName);

                $fetcherTo = $currentFetcher->getJoins()[$joinName];

                $originalTableFrom = $tableTo;

                if (array_key_exists($tableFrom, $joinsMade) && array_key_exists($tableAs, $joinsMade[$tableFrom])) {
                    $tablesAs = array_merge($tablesAs, $joinsMade[$tableFrom][$tableAs]);
                    $tableTo = $tableAs;
                }
                else {
                    if (!method_exists($currentFetcher, $joinMethod)) {
                        $this->addBuildError(sprintf(
                            '%s misses join method %s', $currentFetcher->getName(), $joinMethod
                        ));
                        continue;
                    }

                    $joinParts = $currentFetcher->{$joinMethod}();
                    if (!is_array($joinParts)) $joinParts = [$joinParts];

                    $lastIndex = count($joinParts)-1;
                    foreach ($joinParts as $joinIndex => $joinPart) {
                        $joinType = $joinToMake->isLeftJoin()?'LEFT JOIN':'JOIN';
                        $originalTable = $fetcherTo::getTable();

                        if (preg_match('/([a-zA-Z_`]+)( AS | as | ON | on )([`a-zA-Z_]+)( ON |)([ a-zA-Z._=\'`"]+)/', $joinPart, $matches)) {
                            if ($matches[2] === ' AS ' || $matches[2] === ' as ') {
                                $joinPart = $matches[5];
                                $tableTo = $matches[3];
                            } elseif ($matches[2] === ' ON ' || $matches[2] === ' on ') {
                                $joinPart = $matches[3].$matches[5];
                                $tableTo = $matches[1];
                            }
                            $originalTable = $matches[1];
                        }
                        $tableTo = str_replace('`', '', $tableTo);
                        $asPart = $tableTo;

                        if ($joinIndex !== $lastIndex && array_key_exists($tableTo, self::$joinsAs)) {
                            $tableAs = self::$joinsAs[$tableTo]['as'];
                        } else {
                            $tableAs = $joinToMake->getTableAs($tableTo);
                        }
                        $filter = array_key_exists($tableTo, self::$joinsAs)?self::$joinsAs[$tableTo]['filter']:null;
                        if ($filter !== null) $joinPart .= ' AND '.$tableTo.'.'.$filter;

                        if ($tableAs!==$originalTable) {
                            $asPart = $originalTable.' AS '.$tableAs;
                            if ($joinName!==$originalTable && $joinIndex === $lastIndex) {
                                $tablesAs[$originalTable] = $joinName;
                                $tablesAs[$joinName] = $tableAs;
                            }
                            else {
                                $tablesAs[$originalTable] = $tableAs;
                            }
                        }
                        elseif ($joinName!==$originalTable && $joinIndex === $lastIndex) {
                            $asPart = $originalTable.' AS '.$joinName;
                            $tablesAs[$originalTable] = $joinName;
                            $tablesAs[$joinName] = $tableAs;
                        }

                        foreach ($tablesAs as $tableA => $tableB) {
                            $tableA = str_replace('`', '', $tableA);
                            $tableB = str_replace('`', '', $tableB);

                            $joinPart = preg_replace(
                                sprintf('/((?:^|[ .]))`?(%s)`?\./', preg_quote($tableA, '/')),
                                '$1`'.$tableB.'`.',
                                $joinPart
                            );
                        }

                        $asPart = str_replace('`', '', $asPart);
                        $asPart = implode(' AS ', array_map(fn($s) => '`'.$s.'`', explode(' AS ', $asPart)));

                        $joinString .= sprintf(' %s %s ON %s', $joinType, $asPart, $joinPart);

                    }

                    $joinsMade[$tableFrom][$tableAs] = $tablesAs;

                }
                $this->tableFetcherLookup[$tableTo] = $currentFetcher = new $fetcherTo();
                $tableFrom = $tableAs;
            }
        }

        return $joinString;
    }

    private function getWhereString(array &$values = [])
    {
        $fieldToStringClosure = function (Field $field) use (&$fieldToStringClosure, &$values) {
            if ($field instanceof ObjectField)
            {
                $join = $field->getJoin();
                if ($join !== null) {
                    $table = $join->pathEndAs();
                } else {
                    $table = $this::getTable();
                }

                if (Operator::IsFieldOperator($field->getOperator()))
                {
                    $valueTable = $field->getValueJoin()?$field->getValueJoin()->pathEndAs():$this::getTable();

                    $simpleOperator = str_replace('$', '', $field->getOperator());
                    return sprintf('`%s`.`%s` %s `%s`.`%s`', $table, $field->getField(), $simpleOperator, $valueTable, $field->getValue());
                }
                else
                {
                    if (is_array($field->getValue())) {
                        $marks = [];
                        foreach ($field->getValue() as $v) {$values[] = $v; $marks[] = '?';}
                        $marks = '('.implode(', ', $marks).')';
                    } elseif ($field->getOperator() === Operator::EQUALS && $field->getValue() === null) {
                        return sprintf('`%s`.`%s` %s', $table, $field->getField(), 'IS NULL');
                    } elseif ($field->getOperator() === Operator::NOT_EQUALS && $field->getValue() === null) {
                        return sprintf('`%s`.`%s` %s', $table, $field->getField(), 'IS NOT NULL');
                    } else {
                        $values[] = $field->getValue();
                        $marks = '?';
                    }

                    return sprintf('`%s`.`%s` %s %s', $table, $field->getField(), $field->getOperator(), $marks);
                }
            }
            elseif ($field instanceof GroupField)
            {
                $fields = [];
                foreach ($field->getFields() as $f) {
                    if ($f instanceof SubFetchField) continue;
                    $fields[] = $fieldToStringClosure($f);
                }
                return '('.implode($field->getConjunction()===Conjunction::AND?' AND ':' OR ', $fields).')';
            }
            elseif ($field instanceof SubFetchField)
            {
                // Sub-fetch setup handled by prepareSubFetches()
            }
            return '';
        };

        $where = substr($fieldToStringClosure($this->fieldGroup), 1, -1);
        if (str_starts_with($where, '() AND ')) {
            $where = substr($where, 7);
        }
        elseif (str_starts_with($where, '(()) AND '))
        {
            $where = substr($where, 9);
        }

        return empty($where)?'':' WHERE '.$where;
    }

    private function getGroupByString()
    {
        if ($this->groupByFields === null) return '';
        $parts = [];
        foreach ($this->groupByFields as $table => $fields) {
            foreach ($fields as $field) {
                $parts[] = "`$table`.`$field`";
            }
        }
        return empty($parts) ? '' : ' GROUP BY ' . implode(', ', $parts);
    }

    private function getOrderByString()
    {
        if ($this->orderByFields === null) return '';
        $parts = [];
        foreach ($this->orderByFields as $table => $fields) {
            foreach ($fields as $field) {
                if ($table === $this->table && ($this->selectedFields[$field][2] ?? null)) {
                    $parts[] = "`$field`";
                    continue;
                }
                $parts[] = "`$table`.`$field`";
            }
        }
        if (empty($parts)) return '';
        return ' ORDER BY ' . implode(', ', $parts) . ($this->orderByDirection === 'desc' ? ' DESC' : ' ASC');
    }
}
